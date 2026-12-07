<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Config\Secrets;
use PHPUnit\Framework\TestCase;

/**
 * Reading the two API keys out of the plugin's .env file.
 *
 * Three of these are the reason the class exists rather than a call to Dotenv at each use site.
 *
 * - `doesNotTouchTheProcessEnvironment` guards the choice of the array-backed repository. The
 *   mutable variants leak a key into every subprocess ILIAS spawns and into `phpinfo()`, and on a
 *   multi-client installation into the next client bootstrapped in the same process.
 * - `unparsableFileIsReportedAndNotGuessedAt` guards `load()` over `safeLoad()`: a typo has to be
 *   a reported error, not a key that is silently empty.
 * - `neverThrows` guards the contract `ilAiConnectPlugin::isActive()` depends on - it asks for the
 *   platform key on every request of every page, where nothing catches anything.
 */
final class SecretsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/aiconnect-secrets-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700, true);
    }

    protected function tearDown(): void
    {
        $file = $this->directory . '/' . Secrets::FILE_NAME;

        if (is_file($file)) {
            chmod($file, 0o600);
            unlink($file);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testMissingFileIsNotAnError(): void
    {
        $secrets = new Secrets($this->directory);

        self::assertFalse($secrets->fileExists());
        self::assertNull($secrets->error());
        self::assertSame('', $secrets->get(Secrets::PLATFORM_API_KEY));
        self::assertFalse($secrets->has(Secrets::PLATFORM_API_KEY));
    }

    public function testBothKeysAreRead(): void
    {
        $secrets = $this->write(
            "# the plugin's credentials\n"
            . "AICONNECT_PLATFORM_API_KEY=\"pk-123\"\n"
            . "AICONNECT_STORE_API_KEY=qk-456\n",
        );

        self::assertTrue($secrets->fileExists());
        self::assertNull($secrets->error());
        self::assertSame('pk-123', $secrets->get(Secrets::PLATFORM_API_KEY));
        self::assertSame('qk-456', $secrets->get(Secrets::STORE_API_KEY));
    }

    public function testOneKeyMayBeAbsent(): void
    {
        $secrets = $this->write("AICONNECT_PLATFORM_API_KEY=pk-123\n");

        self::assertTrue($secrets->has(Secrets::PLATFORM_API_KEY));
        self::assertFalse($secrets->has(Secrets::STORE_API_KEY));
        self::assertSame('', $secrets->get(Secrets::STORE_API_KEY));
    }

    /**
     * A bare name parses to null and an empty assignment to '' - both mean "not configured" here,
     * because the platform rejects them identically.
     */
    public function testEmptyAndBareEntriesReadAsUnset(): void
    {
        $secrets = $this->write("AICONNECT_PLATFORM_API_KEY\nAICONNECT_STORE_API_KEY=\n");

        self::assertFalse($secrets->has(Secrets::PLATFORM_API_KEY));
        self::assertFalse($secrets->has(Secrets::STORE_API_KEY));
    }

    /**
     * A key pasted with a stray space either side is the same key. Nothing else would explain a
     * 401 from a value that looks right in the file.
     */
    public function testValuesAreTrimmed(): void
    {
        $secrets = $this->write("AICONNECT_PLATFORM_API_KEY=\" pk-123 \"\n");

        self::assertSame('pk-123', $secrets->get(Secrets::PLATFORM_API_KEY));
    }

    public function testUnparsableFileIsReportedAndNotGuessedAt(): void
    {
        $secrets = $this->write("not a valid \"line\nAICONNECT_PLATFORM_API_KEY=pk-123\n");

        self::assertSame(Secrets::ERROR_UNPARSABLE, $secrets->error());
        self::assertSame('', $secrets->get(Secrets::PLATFORM_API_KEY));
    }

    public function testUnreadableFileIsReported(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads a 0200 file regardless of its mode.');
        }

        $file = $this->directory . '/' . Secrets::FILE_NAME;
        file_put_contents($file, "AICONNECT_PLATFORM_API_KEY=pk-123\n");
        chmod($file, 0o200);

        $secrets = new Secrets($this->directory);

        self::assertSame(Secrets::ERROR_UNREADABLE, $secrets->error());
        self::assertSame('', $secrets->get(Secrets::PLATFORM_API_KEY));
    }

    public function testDoesNotTouchTheProcessEnvironment(): void
    {
        $this->write("AICONNECT_PLATFORM_API_KEY=pk-secret\n");

        self::assertFalse(getenv(Secrets::PLATFORM_API_KEY));
        self::assertArrayNotHasKey(Secrets::PLATFORM_API_KEY, $_ENV);
        self::assertArrayNotHasKey(Secrets::PLATFORM_API_KEY, $_SERVER);
    }

    public function testReportsPermissionsSoAWorldReadableFileIsNoticed(): void
    {
        $file = $this->directory . '/' . Secrets::FILE_NAME;
        file_put_contents($file, "AICONNECT_PLATFORM_API_KEY=pk-123\n");

        chmod($file, 0o600);
        $secrets = new Secrets($this->directory);
        self::assertSame('0600', $secrets->permissions());
        self::assertFalse($secrets->isWorldReadable());

        chmod($file, 0o644);
        $secrets = new Secrets($this->directory);
        self::assertSame('0644', $secrets->permissions());
        self::assertTrue($secrets->isWorldReadable());
    }

    public function testPathIsShownEvenWhenTheFileIsNotThere(): void
    {
        self::assertSame(
            $this->directory . '/' . Secrets::FILE_NAME,
            (new Secrets($this->directory))->path(),
        );
    }

    /**
     * Whatever is wrong, isActive() gets an answer rather than an exception.
     */
    public function testNeverThrows(): void
    {
        foreach ([
            "AICONNECT_PLATFORM_API_KEY=pk-123\n",
            "\"\n",
            "AICONNECT_PLATFORM_API_KEY=\${UNDEFINED_VARIABLE}\n",
            str_repeat("A=1\n", 1000),
        ] as $content) {
            $secrets = $this->write($content);

            self::assertIsString($secrets->get(Secrets::PLATFORM_API_KEY));
        }

        self::assertIsString((new Secrets($this->directory . '/does-not-exist'))->get(Secrets::STORE_API_KEY));
    }

    private function write(string $content): Secrets
    {
        $file = $this->directory . '/' . Secrets::FILE_NAME;
        file_put_contents($file, $content);
        chmod($file, 0o600);

        return new Secrets($this->directory);
    }
}
