<?php

declare(strict_types=1);

// Command line only, before everything else: this script lives under the ILIAS document root and
// authenticates as root. See budget.php for the full reasoning.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * Streams a short answer and shows whether its token usage was counted.
 *
 * A streamed answer reports its usage in the last chunk, and only when the request asks for it
 * with `stream_options.include_usage` - Symfony's generic bridge does. These two commands separate
 * the two possible faults: a platform that does not send the usage, and a plugin that does not
 * book it.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/stream.php <command>
 *
 * Commands:
 *
 *   raw [<model id>]    one streamed request straight to the platform, without Symfony, and the
 *                       last chunks as they arrived - the question is whether one carries "usage"
 *   model [<model id>]  the same through AiConnectModelInterface::stream(), then the newest row of
 *                       the request log, which is what that call booked
 *
 * Both send one short request and spend a few hundred tokens at most. The allowance is 500
 * rather than 50 because a reasoning model spends its first tokens thinking, and with too few
 * left it ends with finish_reason "length" before writing a word. Without a model id the configured
 * chat model is used.
 */

use AiConnect\Chat\ChatPlatform;
use AiConnect\Platform\ModelId;
use AiConnect\Platform\PlatformConfig;
use AiConnect\PluginIdentity;
use ILIAS\Cron\CLI\StartUp;

$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? '';
$model_id = $arguments[0] ?? ModelId::normalize((string) ilAiConnectPlugin::getSettings()->get(ChatPlatform::SETTING_MODEL, ''));
$question = 'Zähle von eins bis fünf, nur die Zahlwörter.';

switch ($command) {
    case 'raw':
        $config = PlatformConfig::forChat();
        if (!$config->isComplete()) {
            exit("The platform is not configured: " . $config->problem() . "\n");
        }

        $handle = curl_init(PlatformConfig::normalizeBaseUrl($config->base_url) . '/v1/chat/completions');
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $config->api_key],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $model_id,
                'messages' => [['role' => 'user', 'content' => $question]],
                'max_tokens' => 500,
                'stream' => true,
                'stream_options' => ['include_usage' => true],
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $body = (string) curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        printf("model   %s\nstatus  %d\n\n", $model_id, $status);

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $body)),
            static fn(string $line): bool => str_starts_with($line, 'data:'),
        ));

        if ($lines === []) {
            exit("No stream came back:\n" . mb_substr($body, 0, 500) . "\n");
        }

        printf("%d chunks, the last three:\n", count($lines));
        foreach (array_slice($lines, -3) as $line) {
            echo '  ', $line, "\n";
        }

        $usage = null;
        foreach ($lines as $line) {
            $data = json_decode(substr($line, 5), true);
            if (is_array($data) && isset($data['usage']) && is_array($data['usage'])) {
                $usage = $data['usage'];
            }
        }

        echo "\n", $usage === null
            ? "NO usage in the stream: the platform does not report it for streamed answers.\n"
            : 'usage: ' . json_encode($usage) . "\n";
        break;

    case 'model':
        $plugin = $DIC['component.factory']->getPlugin(ilAiConnectPlugin::PLUGIN_ID);
        if (!$plugin instanceof ilAiConnectPlugin || !$plugin->isActive()) {
            exit("The AiConnect plugin is not installed or not active.\n");
        }

        $db = $DIC->database();
        $newest_id = static function () use ($db): int {
            $row = $db->fetchAssoc($db->query('SELECT MAX(id) AS id FROM kpg_aico_token_usage_log'));

            return (int) ($row['id'] ?? 0);
        };
        $before = $newest_id();

        // stream() sets the HTTP headers a browser needs, so it is called before anything is printed.
        $stream = $plugin->getPlatform()->getModel($model_id !== '' ? $model_id : null)->stream(
            new PluginIdentity('AiConnect'),
            [['role' => 'user', 'content' => $question]],
            ['max_tokens' => 500],
        );
        printf("model   %s\nanswer  ", $model_id);
        foreach ($stream as $delta) {
            if ($delta instanceof \Symfony\AI\Platform\Result\Stream\Delta\TextDelta) {
                echo $delta->getText();
            }
        }
        echo "\n\n";

        $after = $newest_id();
        if ($after === $before) {
            exit("NOTHING was booked: no new row in kpg_aico_token_usage_log.\n");
        }

        $row = $db->fetchAssoc($db->queryF(
            'SELECT * FROM kpg_aico_token_usage_log WHERE id = %s',
            ['integer'],
            [$after],
        ));
        printf(
            "booked  input=%d output=%d total=%d rounds=%d finish_reason=%s plugin=%s\n",
            $row['input_tokens'],
            $row['output_tokens'],
            $row['total_tokens'],
            $row['rounds'],
            $row['finish_reason'],
            $row['plugin'],
        );
        break;

    default:
        exit("Usage: stream.php raw|model [<model id>]\n");
}
