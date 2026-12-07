<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Which PHP extensions this plugin needs, and which of them this PHP has.
 *
 * Needs no ILIAS bootstrap and no database, so it runs anywhere:
 *
 *   php8.4 Customizing/global/plugins/Services/UIComponent/UserInterfaceHook/AiConnect/tests/Manual/php_modules.php
 *
 * It answers for the **command line** PHP. The web server's PHP (FPM, mod_php) is a separate
 * installation with its own `php.ini` on most systems, and the chat runs there - compare it with
 * `php-fpm8.4 -m`, or with the module list of `phpinfo()`.
 *
 * `extension_loaded()` is the test, never `class_exists()`: ILIAS ships Symfony polyfills that
 * declare `IntlDateFormatter`, `Normalizer` and the `mb_*` functions without the extension being
 * there, and the intl one throws for every locale but "en". That is how the calendar tool failed.
 */

/** name => [what happens without it, how bad] */
const REQUIRED = [
    'zip' => ['Word files (.docx) yield no text in the index', 'ILIAS requires it'],
    'zlib' => ['compressed PDF streams cannot be read - PDFs are indexed without text, silently', 'smalot/pdfparser'],
    'fileinfo' => ['file types cannot be detected; the AI libraries refuse to load', 'symfony/ai-*, mcp/sdk'],
    'dom' => ['page and Word content cannot be parsed', 'ILIAS requires it'],
    'libxml' => ['same as dom', 'ILIAS requires it'],
    'curl' => ['HTTP calls fall back to PHP streams: slower, fewer options', 'ILIAS requires it'],
    'json' => ['nothing works', 'ILIAS requires it'],
    'pcre' => ['nothing works', 'core'],
    'iconv' => ['PDF text encoding; the mbstring polyfill needs it', 'smalot/pdfparser'],
];

/** name => what is degraded without it. The polyfill keeps things running, but not identically. */
const RECOMMENDED = [
    'intl' => 'dates in the built-in tools come out with English weekday and month names (the polyfill cannot do any other language)',
    'mbstring' => 'the trigram index and every text cut run through a slower PHP polyfill; cron and web must not differ, or lower-casing of unusual characters can',
    'ctype' => 'a polyfill takes over',
    'openssl' => 'https connections to the AI platform, Qdrant and MCP servers',
];

printf("PHP %s (%s), php.ini: %s\n\n", PHP_VERSION, PHP_SAPI, php_ini_loaded_file() ?: '-');

$missing = 0;

echo "Required\n";
foreach (REQUIRED as $name => [$effect, $source]) {
    $ok = extension_loaded($name);
    $missing += $ok ? 0 : 1;
    printf("  %-8s %-8s %s\n", $name, $ok ? 'ok' : 'MISSING', $ok ? '' : $effect . ' (' . $source . ')');
}

echo "\nRecommended\n";
foreach (RECOMMENDED as $name => $effect) {
    $ok = extension_loaded($name);
    printf("  %-8s %-8s %s\n", $name, $ok ? 'ok' : 'missing', $ok ? '' : $effect);
}

echo "\n", $missing === 0 ? "Nothing required is missing.\n" : $missing . " required extension(s) missing.\n";
exit($missing === 0 ? 0 : 1);
