<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose. See the same guard in
// hybrid_search.php for the full reasoning: this file is under the document root and the bootstrap
// below authenticates as root.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * What the plugin reads out of <client data dir>/AiConnect/.env, from the command line.
 *
 * The configuration GUI answers the same question, and for the web server that is enough. This
 * script exists for the other reader: the **cron user**. A file the web server can read and the
 * cron user cannot is the failure that looks like nothing at all - the GUI says everything is
 * fine, the chatbot works, and the harvester silently indexes nothing because it builds no store.
 * Running this as that user is the only way to see it.
 *
 * Run it as the user in question, from the ILIAS document root:
 *
 *   sudo -u www-data php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/secrets.php
 *
 * **No key is printed, by any code path in this file.** A value that is there is reported as "set"
 * with its length and its last four characters, which is enough to tell two keys apart and to spot
 * a truncated paste, and not enough to use. There was a `legacy` command here that printed the
 * leftovers of an upgraded installation as ready-made .env lines; it is gone, because a migration
 * crutch that prints credentials is not worth keeping past the migration. Those two rows are
 * readable with one SQL statement by anybody who could have run this script.
 */

use AiConnect\Config\Secrets;
use AiConnect\Platform\ApiStandard;
use AiConnect\Platform\PlatformConfig;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

$secrets = Secrets::instance();

printf("user            : %s (uid %d)\n", get_current_user(), function_exists('posix_geteuid') ? posix_geteuid() : -1);
printf("file            : %s\n", $secrets->path() ?: '- the client data directory is not known -');
printf("exists          : %s\n", $secrets->fileExists() ? 'yes' : 'no');
printf("permissions     : %s\n", $secrets->permissions() ?: '-');
printf("readable        : %s\n", $secrets->error() === null ? 'yes' : 'NO - ' . $secrets->error());

if ($secrets->isWorldReadable()) {
    print "WARNING         : readable by every user on this machine; chmod 600 it\n";
}

foreach (Secrets::NAMES as $name) {
    $value = $secrets->get($name);

    // The URL and the API standard are not secret and are printed whole; a key never is.
    printf(
        "%-28s: %s\n",
        $name,
        match (true) {
            $value === '' => in_array($name, Secrets::DISPLAYABLE, true) ? 'not set' : 'MISSING',
            in_array($name, Secrets::DISPLAYABLE, true) => $value,
            default => sprintf('set (%d characters, ending in ...%s)', strlen($value), substr($value, -4)),
        },
    );
}

$platform = PlatformConfig::forChat($secrets);
printf(
    "%-28s: %s\n",
    'platform',
    $platform->problem() === null
        ? sprintf('%s at %s', $platform->standard?->value, $platform->base_url)
        : 'NOT USABLE - ' . $platform->problem()
            . ($platform->problem() === PlatformConfig::PROBLEM_UNKNOWN_API
                ? ' (allowed: ' . implode(', ', ApiStandard::allowedValues()) . ')'
                : ''),
);

// The two consumers, answered separately: the platform key decides whether the plugin runs at all,
// the store key only whether the index does.
print "\n";
global $DIC;
printf(
    "plugin active   : %s\n",
    $DIC['component.factory']->getPlugin(ilAiConnectPlugin::PLUGIN_ID)->isActive() ? 'yes' : 'no',
);
printf(
    "index usable    : %s\n",
    $secrets->has(Secrets::STORE_API_KEY) && (string) ilAiConnectPlugin::getSettings()->get('store_host', '') !== ''
        ? 'yes'
        : 'no - store host or store key missing',
);
