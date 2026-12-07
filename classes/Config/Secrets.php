<?php

declare(strict_types=1);

namespace AiConnect\Config;

use Dotenv\Dotenv;

/**
 * The plugin's credentials and the platform they belong to, read from
 * `<client data dir>/AiConnect/.env`.
 *
 * Everything else an administrator configures lives in `ilSetting`. These four do not. The two keys
 * because an API key is a bearer credential; the platform's URL and API standard because whoever
 * can change where the requests go can send that key, and every user's prompt, somewhere else -
 * they are a decision of whoever deploys the installation, not of whoever administers it. The URL
 * and the standard are not secret and may be shown; the keys never are.
 *
 * On the keys: In `ilSetting` it sits in the
 * `settings` table in clear text, which means it is in every database dump, every replica and
 * every copy of production somebody made to reproduce a bug. A file outside the document root is
 * one thing to protect - `chmod 600`, excluded from the backup or encrypted in it - and it is the
 * thing a deployment already knows how to hand to an application.
 *
 * Three properties of this class are load-bearing.
 *
 * 1. **The values never reach the process environment.** `Dotenv::createArrayBacked()` parses into
 *    an array and touches neither `$_ENV`, `$_SERVER` nor `getenv()`. The mutable variants would
 *    be wrong twice over here: ILIAS is multi-client, so one process can bootstrap a second
 *    client whose keys are different ones, and `putenv()` is inherited by every subprocess ILIAS
 *    spawns (convert, zip, unzip, ffmpeg) besides showing up in `phpinfo()` and in some error
 *    pages.
 * 2. **Nothing here throws.** `ilAiConnectPlugin::isActive()` asks for the platform key on every
 *    request of every page of the installation, long before anything could catch an exception. A
 *    missing file, an unreadable one and an unparsable one are all answered with an empty string
 *    and a reason that the configuration GUI can render.
 * 3. **The file is read once per request.** It is a file on disk in the hot path; the instance is
 *    cached. `reload()` is for the GUI's *check again* button and for the manual test scripts.
 *
 * The parser's own message is never kept. It quotes the offending line, which is the line holding
 * the key - a detail that has no business in a log file or a rendered page. What the reason codes
 * say plus the path is enough to go and look at the file.
 */
final class Secrets
{
    public const string PLATFORM_API = 'AICONNECT_PLATFORM_API';
    public const string PLATFORM_BASE_URL = 'AICONNECT_PLATFORM_BASE_URL';
    public const string PLATFORM_API_KEY = 'AICONNECT_PLATFORM_API_KEY';
    public const string STORE_API_KEY = 'AICONNECT_STORE_API_KEY';

    /**
     * The variables this plugin reads, in the order the configuration GUI lists them.
     *
     * @var list<string>
     */
    public const array NAMES = [
        self::PLATFORM_API,
        self::PLATFORM_BASE_URL,
        self::PLATFORM_API_KEY,
        self::STORE_API_KEY,
    ];

    /**
     * The variables whose value the configuration GUI may print. Everything not listed here is a
     * credential and is only ever reported as set or missing.
     *
     * @var list<string>
     */
    public const array DISPLAYABLE = [
        self::PLATFORM_API,
        self::PLATFORM_BASE_URL,
    ];

    /** The client data directory holds one directory per plugin; this is ours. */
    public const string DIRECTORY_NAME = 'AiConnect';
    public const string FILE_NAME = '.env';

    /** ILIAS has not been bootstrapped far enough to know where the client's data lives. */
    public const string ERROR_NO_DATA_DIR = 'no_data_dir';
    /** The file is there, but the web server or the cron user may not read it. */
    public const string ERROR_UNREADABLE = 'unreadable';
    /** The file is there and readable, but is not a valid dotenv file. */
    public const string ERROR_UNPARSABLE = 'unparsable';

    private static ?self $instance = null;

    /** @var array<string, string> */
    private array $values = [];

    private ?string $directory = null;
    private bool $file_exists = false;
    private ?string $error = null;

    /**
     * @param string|null $directory the directory holding the file; null resolves it from the
     *                               ILIAS client currently bootstrapped, which is what every
     *                               caller but a test wants
     */
    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? self::directory();

        if ($this->directory === null) {
            $this->error = self::ERROR_NO_DATA_DIR;

            return;
        }

        $this->read();
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Read the file again.
     *
     * The GUI's *check again* button, and the manual scripts that write a file and then want to
     * see it. Nothing in a normal request needs this.
     */
    public static function reload(): self
    {
        self::$instance = null;

        return self::instance();
    }

    public static function platformApiKey(): string
    {
        return self::instance()->get(self::PLATFORM_API_KEY);
    }

    public static function storeApiKey(): string
    {
        return self::instance()->get(self::STORE_API_KEY);
    }

    /**
     * The value of a variable, or `''` when it is absent, empty or the file could not be read.
     *
     * One answer for all four cases on purpose: every caller does the same thing with them, and a
     * null would only invite a caller to treat "not configured" as different from "configured
     * empty" when the platform rejects both identically.
     */
    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== '';
    }

    /**
     * The absolute path of the file, whether or not it exists - the GUI shows it so that an
     * administrator knows where to create it.
     *
     * Empty only when ILIAS does not know its own data directory, which is the ERROR_NO_DATA_DIR
     * case and is reported separately.
     */
    public function path(): string
    {
        return $this->directory === null ? '' : $this->directory . '/' . self::FILE_NAME;
    }

    public function fileExists(): bool
    {
        return $this->file_exists;
    }

    /**
     * @return string|null one of the ERROR_* constants, or null when the file was read - which
     *                     includes the case of a file that does not exist yet
     */
    public function error(): ?string
    {
        return $this->error;
    }

    /**
     * Whether anybody on the machine may read the file.
     *
     * Worth saying out loud in the GUI: a credential file that is world-readable protects nothing
     * the database did not already. Only the "other" read bit is checked, because that one is
     * never deliberate - a group read bit can be, when the cron user and the web server user share
     * a group and neither owns the file.
     */
    public function isWorldReadable(): bool
    {
        if (!$this->file_exists) {
            return false;
        }

        $mode = @fileperms($this->path());

        return $mode !== false && ($mode & 0o004) !== 0;
    }

    /**
     * The file's permission bits as `0600`, or `''` when they cannot be read.
     */
    public function permissions(): string
    {
        if (!$this->file_exists) {
            return '';
        }

        $mode = @fileperms($this->path());

        return $mode === false ? '' : '0' . substr(decoct($mode), -3);
    }

    private function read(): void
    {
        $path = $this->path();

        // Not an error: an installation that has not been configured yet has no file, and the GUI
        // says so in its own words rather than as a failure.
        if (!is_file($path)) {
            return;
        }

        $this->file_exists = true;

        if (!is_readable($path)) {
            $this->error = self::ERROR_UNREADABLE;

            return;
        }

        try {
            // load(), not safeLoad(): the only thing safeLoad() swallows is the missing file, which
            // is handled above, and swallowing a parse error would turn a typo into a key that is
            // silently empty.
            $values = Dotenv::createArrayBacked($this->directory, self::FILE_NAME)->load();
        } catch (\Throwable) {
            $this->error = self::ERROR_UNPARSABLE;

            return;
        }

        foreach ($values as $name => $value) {
            // A bare `NAME` line parses to null. Empty is the right reading of it.
            $this->values[$name] = trim((string) $value);
        }
    }

    /**
     * @return string|null the plugin's directory inside the client's data directory, or null when
     *                     ILIAS has not defined where that is
     */
    private static function directory(): ?string
    {
        if (defined('CLIENT_DATA_DIR') && CLIENT_DATA_DIR !== '') {
            return rtrim((string) CLIENT_DATA_DIR, '/') . '/' . self::DIRECTORY_NAME;
        }

        // The setup and a few CLI entry points define the two halves without defining the whole.
        if (defined('ILIAS_DATA_DIR') && ILIAS_DATA_DIR !== '' && defined('CLIENT_ID') && CLIENT_ID !== '') {
            return rtrim((string) ILIAS_DATA_DIR, '/') . '/' . CLIENT_ID . '/' . self::DIRECTORY_NAME;
        }

        return null;
    }
}
