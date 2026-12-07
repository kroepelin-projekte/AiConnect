<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose.
//
// This script lives under the ILIAS document root - `public/Customizing/...` - so the web server
// serves it like any other PHP file, and it authenticates as **root** through
// `ILIAS\Cron\CLI\StartUp`, which has no check of its own. PHP also fills `$argv` from the query
// string in a web request whenever `register_argc_argv` is on (the compiled-in default), so
// `?generate+x` would be a command line argument. Without this guard the whole script would be
// reachable, as root, by anybody who knows the URL - and this one *spends money*.
//
// A web server rule (see tests/.htaccess) says the same thing, but only on Apache and only while
// that file is in place. This one holds everywhere.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * Image generation from the command line, as any user.
 *
 * What matters is the same as for the built-in tools: that two users get two different answers.
 * An administrator is allowed and a plain user is not, until the role list says otherwise, and a
 * limit is counted per person. So nearly every command takes `--as`.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/image_generation.php <command>
 *
 * Commands that need no network and spend nothing:
 *
 *   show [--as=<login|id>]  the stored settings, what follows from them, and whether this user may
 *                           generate - and if not, which gate closed
 *   wiring                  that image models and chat models never meet: no FLUX model in the
 *                           completion or embedding select (nor among the "other" models offered
 *                           below them), no chat model in the image select, the chat platform's
 *                           catalogue does not know FLUX, and the image platform does not know a
 *                           chat model
 *   constraints             what each image model accepts, and a few requests checked against it
 *   limits [--as=…]         sets the monthly limit to what the user has already used - for this run
 *                           only - and asks for one picture, which must be refused before anything
 *                           is sent. It never sends: an allowed user hits the limit, anybody else
 *                           the permission gate in front of it
 *   metadata <in> <out>     writes the AI marking into a PNG or JPEG file and reads it back
 *   active on|off           the switch, as the configuration tab writes it
 *   languages               reload the plugin's language files into the database - what
 *                           Administration » Plugins » AiConnect » Reload Languages does
 *
 * The one command that sends a request and is billed per picture:
 *
 *   generate <prompt> --out=<dir> [--model=<id>] [--count=<n>] [--size=WxH] [--format=<f>] [--as=…]
 *                           writes the pictures into <dir>, which must not be under the document
 *                           root, and prints the usage row it produced. `--model` takes the model id
 *                           ("black-forest-labs/FLUX.2-klein-4B") and is set for this run only -
 *                           the saved setting is restored afterwards.
 */

use AiConnect\ImageGeneration\Bridge\ImageGenerationModel;
use AiConnect\ImageGeneration\ImageGenerationConfig;
use AiConnect\ImageGeneration\ImageGenerator;
use AiConnect\ImageGeneration\ImageProvenance;
use AiConnect\ImageGeneration\ImageRequest;
use AiConnect\Platform\Catalog\HeuristicModelCatalog;
use AiConnect\Platform\Catalog\ModelKind;
use AiConnect\PlatformFactory;
use AiConnect\PlatformModelCatalog;
use AiConnect\PluginIdentity;
use AiConnect\Usage\arTokenUsage;
use AiConnect\Usage\TokenUsageHandler;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'show';

/**
 * Pull `--name=value` out of the argument list.
 */
$option = static function (array &$arguments, string $name): ?string {
    foreach ($arguments as $index => $argument) {
        if (str_starts_with((string) $argument, '--' . $name . '=')) {
            unset($arguments[$index]);
            $arguments = array_values($arguments);

            return substr((string) $argument, strlen($name) + 3);
        }
    }

    return null;
};

/**
 * Make `--as=<login|id>` the user of this request - see builtin_tools.php for why the service entry
 * has to be removed before it can be set again.
 */
$become = static function (array &$arguments) use ($DIC, $option): string {
    $login = $option($arguments, 'as');

    if ($login === null || $login === '') {
        return $DIC->user()->getLogin();
    }

    $user_id = ctype_digit($login) ? (int) $login : (int) ilObjUser::_lookupId($login);

    if ($user_id <= 0) {
        exit("Unknown user '" . $login . "'.\n");
    }

    $user = new ilObjUser($user_id);

    unset($DIC['ilUser']);
    $DIC['ilUser'] = static fn(): ilObjUser => $user;

    return $user->getLogin();
};

$settings = ilAiConnectPlugin::getSettings();
$config = new ImageGenerationConfig($settings);
$check = static function (string $label, bool $ok): bool {
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $label);

    return $ok;
};

switch ($command) {
    case 'show':
        $login = $become($arguments);
        $generator = new ImageGenerator($settings, $DIC);

        printf("stored settings\n");
        foreach ([
            ImageGenerationConfig::SETTING_ACTIVE,
            ImageGenerationConfig::SETTING_MODEL,
            ImageGenerationConfig::SETTING_ROLES,
            ImageGenerationConfig::SETTING_MONTHLY_LIMIT,
            ImageGenerationConfig::SETTING_GLOBAL_ACTIVE,
            ImageGenerationConfig::SETTING_GLOBAL_LIMIT,
        ] as $key) {
            $raw = $settings->get($key);
            printf("  %-36s %s\n", $key, $raw === null ? '(never saved)' : "'" . $raw . "'");
        }

        printf("\nwhat follows from them\n");
        printf("  active                               %s\n", $config->isActive() ? 'yes' : 'no');
        printf("  model                                %s\n", $config->model() ?? '(no platform offers images)');
        printf("  roles                                %s\n", $config->roles() === [] ? '(nobody)' : implode(', ', $config->roles()));
        printf("  per user per month                   %d\n", $config->monthlyLimit());
        printf("  installation per month               %s\n", $config->globalLimit() === null ? 'off' : (string) $config->globalLimit());

        $status = $generator->status();
        printf("\nas %s (id %d)\n", $login, $DIC->user()->getId());
        printf("  allowed                              %s\n", $generator->isAllowed() ? 'yes' : 'no - ' . $generator->refusal());
        printf("  used this month                      %d of %d\n", $status->monthly_used, $status->monthly_limit);
        if ($status->global_limit !== null) {
            printf("  installation this month              %d of %d\n", $status->global_used, $status->global_limit);
        }
        printf("  may still ask for                    %d\n", $status->remaining());
        break;

    case 'wiring':
        $failures = 0;
        $images = PlatformModelCatalog::getImageModels();
        $chat = PlatformModelCatalog::getCompletionModels() + PlatformModelCatalog::getEmbeddingModels()
            + PlatformModelCatalog::getOtherModels(ModelKind::Chat)
            + PlatformModelCatalog::getOtherModels(ModelKind::Embeddings);

        printf("image models: %s\n\n", $images === [] ? '(none)' : implode(', ', array_keys($images)));

        $failures += (int) !$check('at least one image model is offered', $images !== []);
        $failures += (int) !$check('no image model in the completion or embedding select', array_intersect_key($images, $chat) === []);
        $failures += (int) !$check('no chat or embedding model in the image select', array_intersect_key($chat, $images) === []);

        $chat_catalog = PlatformModelCatalog::symfonyCatalog();
        foreach (array_keys($images) as $name) {
            try {
                $chat_catalog->getModel($name);
                $known = true;
            } catch (Throwable) {
                $known = false;
            }
            $failures += (int) !$check('the chat platform does not know ' . $name, !$known);

            $model = PlatformFactory::imageCatalog()?->getModel($name);
            $failures += (int) !$check('the image catalogue builds ' . $name . ' as an ImageGenerationModel', $model instanceof ImageGenerationModel);
        }

        $image_catalog = PlatformFactory::imageCatalog();
        foreach (array_keys(PlatformModelCatalog::getCompletionModels()) as $name) {
            try {
                $image_catalog?->getModel($name);
                $known = true;
            } catch (Throwable) {
                $known = false;
            }
            $failures += (int) !$check('the image platform does not know ' . $name, !$known);
        }

        $failures += (int) !$check(
            'the chat catalogue refuses a picture model even when nobody downloaded a model list',
            (static function (): bool {
                try {
                    (new HeuristicModelCatalog())->getModel('black-forest-labs/FLUX.1-schnell');

                    return false;
                } catch (Throwable) {
                    return true;
                }
            })(),
        );

        printf("\n%s\n", $failures === 0 ? 'all good' : $failures . ' failed');
        exit($failures === 0 ? 0 : 1);

    case 'constraints':
        foreach (array_keys(PlatformModelCatalog::getImageModels()) as $id) {
            $c = PlatformFactory::imageCatalog()->constraintsFor($id);

            printf("%s\n", $id);
            printf("  pictures per request   1-%d\n", $c->max_images);
            printf("  sizes                  %s\n", $c->hasFixedSizes()
                ? implode(', ', $c->sizes)
                : sprintf('%d-%d per side, multiples of %d', $c->min_side, $c->max_side, $c->side_step));
            printf("  default size           %s\n", $c->default_size);
            printf("  formats                %s\n", $c->formats === [] ? '(the model decides)' : implode(', ', $c->formats));

            foreach ([
                new ImageRequest(),
                new ImageRequest(2),
                new ImageRequest(1, '512x512'),
                new ImageRequest(1, '1008x640', 'png'),
                new ImageRequest(1, '1000x640'),
                new ImageRequest(1, null, 'webp'),
            ] as $request) {
                printf(
                    "  n=%d size=%-9s format=%-5s  %s\n",
                    $request->count,
                    $request->size ?? '-',
                    $request->format ?? '-',
                    $c->violation($request) ?? 'accepted',
                );
            }
            printf("\n");
        }
        break;

    case 'limits':
        $login = $become($arguments);
        $generator = new ImageGenerator($settings, $DIC);
        $used = $generator->status()->monthly_used;

        // The limit is set to exactly what this user has already used, for this run only, so that
        // a request for a single picture - which every model accepts - is one too many. Asking for
        // "remaining + 1" instead would be capped by a model that takes one picture per request, and
        // a capped request is a request that goes out and is billed.
        $saved_limit = $settings->get(ImageGenerationConfig::SETTING_MONTHLY_LIMIT);
        $settings->set(ImageGenerationConfig::SETTING_MONTHLY_LIMIT, (string) $used);
        $rows_before = arTokenUsage::where(['usage_type' => TokenUsageHandler::USAGE_TYPE_IMAGE])->count();

        try {
            $generator = new ImageGenerator($settings, $DIC);
            printf(
                "as %s: allowed %s, limit set to %d for this run, %d used, asking for 1\n",
                $login,
                $generator->isAllowed() ? 'yes' : 'no (' . $generator->refusal() . ')',
                $used,
                $used,
            );

            $generator->generate(new PluginIdentity('AiConnectTest'), 'a lighthouse at dusk', new ImageRequest());
            printf("  NOT refused - a request was sent\n");
            $failed = true;
        } catch (Throwable $e) {
            printf("  refused with %s\n  %s\n", (new ReflectionClass($e))->getShortName(), $e->getMessage());
            $failed = false;
        } finally {
            $saved_limit === null
                ? $settings->delete(ImageGenerationConfig::SETTING_MONTHLY_LIMIT)
                : $settings->set(ImageGenerationConfig::SETTING_MONTHLY_LIMIT, $saved_limit);
        }

        $rows_after = arTokenUsage::where(['usage_type' => TokenUsageHandler::USAGE_TYPE_IMAGE])->count();
        $failed = !$check('nothing was counted, so nothing was sent', $rows_before === $rows_after) || $failed;
        exit($failed ? 1 : 0);

    case 'metadata':
        [$in, $out] = $arguments + [null, null];

        if ($in === null || $out === null) {
            exit("Usage: metadata <in.png|in.jpg> <out>\n");
        }

        $bytes = (string) file_get_contents($in);
        $marked = ImageProvenance::mark($bytes, 'test-model', 'Mit KI erzeugt (test)');

        if ($marked === null) {
            printf("not marked: not PNG/JPEG, or already carries XMP or a C2PA manifest\n");
            exit(1);
        }

        file_put_contents($out, $marked);
        printf("written %s (%d bytes more)\n", $out, strlen($marked) - strlen($bytes));
        $check('the marking can be read back', ImageProvenance::isMarked((string) file_get_contents($out)));
        $check('the file is still a picture', getimagesize($out) !== false);
        break;

    case 'active':
        $value = $arguments[0] ?? '';

        if (!in_array($value, ['on', 'off'], true)) {
            exit("Usage: active on|off\n");
        }

        $settings->set(ImageGenerationConfig::SETTING_ACTIVE, $value === 'on' ? '1' : '0');
        printf("image generation is now %s\n", $value);
        break;

    case 'languages':
        // ilPlugin keeps its language handler protected; the handler itself only needs the
        // plugin's info record, which the component repository hands out.
        (new ilPluginLanguage($DIC['component.repository']->getPluginById(ilAiConnectPlugin::PLUGIN_ID)))->updateLanguages();
        printf("languages reloaded\n");
        break;

    case 'generate':
        $login = $become($arguments);
        $out = $option($arguments, 'out');
        $model = $option($arguments, 'model');
        $count = (int) ($option($arguments, 'count') ?? '1');
        $size = $option($arguments, 'size');
        $format = $option($arguments, 'format');
        $prompt = trim(implode(' ', $arguments));

        if ($prompt === '' || $out === null) {
            exit("Usage: generate <prompt> --out=<dir> [--model=<id>] [--count=<n>] [--size=WxH] [--format=<f>] [--as=<login|id>]\n");
        }

        $out = rtrim($out, '/');
        if (!is_dir($out) || !is_writable($out)) {
            exit("Not a writable directory: " . $out . "\n");
        }
        if (str_starts_with((string) realpath($out), (string) realpath($ilias_root))) {
            exit("Refusing to write under the ILIAS root - the web server would serve the pictures.\n");
        }

        $saved_model = $settings->get(ImageGenerationConfig::SETTING_MODEL);
        if ($model !== null) {
            $settings->set(ImageGenerationConfig::SETTING_MODEL, $model);
        }

        try {
            $generator = new ImageGenerator($settings, $DIC);
            printf("as %s with %s\n", $login, $generator->model());

            $started = microtime(true);
            $images = $generator->generate(new PluginIdentity('AiConnectTest'), $prompt, new ImageRequest($count, $size, $format));
            printf("%d picture(s) in %.1f s\n", count($images), microtime(true) - $started);

            foreach ($images as $i => $image) {
                $path = sprintf('%s/aiconnect_%s_%d.%s', $out, date('Ymd_His'), $i + 1, $image->extension());
                file_put_contents($path, $image->bytes);
                $size_info = getimagesizefromstring($image->bytes);

                printf(
                    "  %s  %s  %dx%d  %d bytes  marked: %s\n",
                    $path,
                    $image->mime_type,
                    $size_info[0] ?? 0,
                    $size_info[1] ?? 0,
                    strlen($image->bytes),
                    $image->marked ? 'yes' : 'no',
                );
            }

            printf("  label: %s\n", $images[0]->label ?? '-');

            $row = arTokenUsage::where([
                'date' => date('Y-m-d'),
                'model' => $generator->model(),
                'user_id' => $DIC->user()->getId(),
                'usage_type' => TokenUsageHandler::USAGE_TYPE_IMAGE,
            ])->first();

            if ($row instanceof arTokenUsage) {
                printf(
                    "usage row today: requests %d, pictures %d, tokens %d/%d/%d\n",
                    $row->getRequests(),
                    $row->getImageCount(),
                    $row->getInputTokens(),
                    $row->getOutputTokens(),
                    $row->getTotalTokens(),
                );
            } else {
                printf("NO usage row was written\n");
            }
        } finally {
            if ($model !== null) {
                $saved_model === null
                    ? $settings->delete(ImageGenerationConfig::SETTING_MODEL)
                    : $settings->set(ImageGenerationConfig::SETTING_MODEL, $saved_model);
            }
        }
        break;

    default:
        exit("Unknown command '" . $command . "'. See the comment at the top of this file.\n");
}
