<?php

declare(strict_types=1);

// Functions only, no class: ILIAS's classmap is built from this whole directory, and a file that
// declares nothing it can map is harmless to it. See CLAUDE.md before adding a class here.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * The ILIAS client a manual script should authenticate against.
 *
 * `'default'` is only the name the development installation happens to use; a live server has
 * whatever its administrator chose. The scripts therefore ask, in this order:
 *
 * 1. `--client=<id>` on the command line, which is removed from `$argv` so that the script's own
 *    argument parsing never sees it;
 * 2. the `AICONNECT_CLIENT_ID` environment variable;
 * 3. the installation itself: the client directories under the `[clients] path` of `ilias.ini.php`, relative to the ILIAS root
 *    or to its `public/` directory.
 *    If there is exactly one, that is it. If there are several, the `default` entry of that file
 *    wins when it names one of them, and otherwise the script stops and lists them - guessing
 *    would run a test, as root, against the wrong client's database.
 *
 * Must be called before anything else touches `$argv`, and before the ILIAS bootstrap.
 *
 * @param string $ilias_root the ILIAS root, where `ilias.ini.php` lives
 * @param list<string> $argv by reference, `$argv` of the calling script
 */
function aiconnect_test_client_id(string $ilias_root, array &$argv): string
{
    foreach ($argv as $index => $argument) {
        if (str_starts_with((string) $argument, '--client=')) {
            $client = substr((string) $argument, 9);
            unset($argv[$index]);
            $argv = array_values($argv);

            if ($client === '') {
                exit("--client needs a client id.\n");
            }

            return $client;
        }
    }

    $from_environment = getenv('AICONNECT_CLIENT_ID');
    if (is_string($from_environment) && $from_environment !== '') {
        return $from_environment;
    }

    $ini = @parse_ini_file($ilias_root . '/ilias.ini.php', true, INI_SCANNER_RAW) ?: [];
    $clients = is_array($ini['clients'] ?? null) ? $ini['clients'] : [];
    $directory = trim((string) ($clients['path'] ?? 'public/data'), " \"'");
    $inifile = trim((string) ($clients['inifile'] ?? 'client.ini.php'), " \"'");
    $default = trim((string) ($clients['default'] ?? ''), " \"'");

    // The configured path is relative to the ILIAS root on some installations and to `public/` on
    // others, and the two are told apart only by looking, so both are searched.
    $searched = [];
    $found = [];
    foreach ([$ilias_root . '/' . $directory, $ilias_root . '/public/' . $directory] as $base) {
        $searched[] = $base;
        foreach (glob($base . '/*/' . $inifile) ?: [] as $path) {
            $found[] = basename(dirname($path));
        }
    }
    $found = array_values(array_unique($found));
    sort($found);

    if (count($found) === 1) {
        return $found[0];
    }

    if ($default !== '' && in_array($default, $found, true)) {
        return $default;
    }

    exit(
        ($found === []
            ? "No ILIAS client found under " . implode(' or ', $searched) . ".\n"
            : "Several ILIAS clients found (" . implode(', ', $found) . ") and none is the default.\n")
        . "Name one with --client=<id> or the AICONNECT_CLIENT_ID environment variable.\n"
    );
}
