<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Config\Secrets;
use AiConnect\Platform\ApiStandard;
use AiConnect\Platform\PlatformConfig;
use PHPUnit\Framework\TestCase;

/**
 * The platform as the .env file describes it: URL, API standard and key.
 *
 * Two of these guard decisions that are easy to undo by accident:
 *
 * - `missingUrlIsAProblemAndHasNoDefault` - there is deliberately no built-in URL. A fallback to
 *   one provider's endpoint would send the key and every prompt there without anybody having said
 *   so.
 * - `unknownStandardIsNotGuessed` - `openai` is not taken for `openai_compatible`, because it would
 *   quietly change meaning the day a standard of that name exists.
 */
final class PlatformConfigTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/aiconnect-platform-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700, true);
    }

    protected function tearDown(): void
    {
        $file = $this->directory . '/' . Secrets::FILE_NAME;
        if (is_file($file)) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testCompleteConfiguration(): void
    {
        $config = PlatformConfig::forChat($this->secrets(
            "AICONNECT_PLATFORM_API=openai_compatible\n"
            . "AICONNECT_PLATFORM_BASE_URL=https://ai.example.org\n"
            . "AICONNECT_PLATFORM_API_KEY=k\n",
        ));

        self::assertNull($config->problem());
        self::assertTrue($config->isComplete());
        self::assertSame('https://ai.example.org', $config->base_url);
        self::assertSame(ApiStandard::OpenAiCompatible, $config->standard);
    }

    public function testAbsentStandardMeansTheDefault(): void
    {
        $config = PlatformConfig::forChat($this->secrets(
            "AICONNECT_PLATFORM_BASE_URL=https://ai.example.org\nAICONNECT_PLATFORM_API_KEY=k\n",
        ));

        self::assertSame(ApiStandard::DEFAULT, $config->standard);
        self::assertTrue($config->isComplete());
    }

    public function testMissingUrlIsAProblemAndHasNoDefault(): void
    {
        $config = PlatformConfig::forChat($this->secrets("AICONNECT_PLATFORM_API_KEY=k\n"));

        self::assertSame(PlatformConfig::PROBLEM_NO_URL, $config->problem());
        self::assertSame('', $config->base_url);
    }

    public function testInvalidUrlIsAProblem(): void
    {
        $config = PlatformConfig::forChat($this->secrets(
            "AICONNECT_PLATFORM_BASE_URL=ai.example.org\nAICONNECT_PLATFORM_API_KEY=k\n",
        ));

        self::assertSame(PlatformConfig::PROBLEM_INVALID_URL, $config->problem());
    }

    public function testUnknownStandardIsNotGuessed(): void
    {
        $config = PlatformConfig::forChat($this->secrets(
            "AICONNECT_PLATFORM_API=openai\n"
            . "AICONNECT_PLATFORM_BASE_URL=https://ai.example.org\n"
            . "AICONNECT_PLATFORM_API_KEY=k\n",
        ));

        self::assertNull($config->standard);
        self::assertSame('openai', $config->configured_standard);
        self::assertSame(PlatformConfig::PROBLEM_UNKNOWN_API, $config->problem());
    }

    public function testStandardIsReadForgivingAboutCaseAndBlanks(): void
    {
        self::assertSame(ApiStandard::OpenAiCompatible, ApiStandard::fromConfig('  OpenAI_Compatible '));
        self::assertSame(['openai_compatible'], ApiStandard::allowedValues());
    }

    public function testMissingKeyIsTheLastProblemReported(): void
    {
        $config = PlatformConfig::forChat($this->secrets("AICONNECT_PLATFORM_BASE_URL=https://ai.example.org\n"));

        self::assertSame(PlatformConfig::PROBLEM_NO_KEY, $config->problem());
    }

    public function testAllThreePurposesReadTheSameLinesToday(): void
    {
        $secrets = $this->secrets("AICONNECT_PLATFORM_BASE_URL=https://ai.example.org/v1/\nAICONNECT_PLATFORM_API_KEY=k\n");

        self::assertEquals(PlatformConfig::forChat($secrets), PlatformConfig::forEmbeddings($secrets));
        self::assertEquals(PlatformConfig::forChat($secrets), PlatformConfig::forImages($secrets));
    }

    public function testBaseUrlIsNormalized(): void
    {
        self::assertSame('https://ai.example.org', PlatformConfig::normalizeBaseUrl('https://ai.example.org/'));
        self::assertSame('https://ai.example.org', PlatformConfig::normalizeBaseUrl(' https://ai.example.org/v1/ '));
        self::assertSame('https://ai.example.org/proxy', PlatformConfig::normalizeBaseUrl('https://ai.example.org/proxy/V1'));
        self::assertSame('https://ai.example.org/v10', PlatformConfig::normalizeBaseUrl('https://ai.example.org/v10'));
    }

    private function secrets(string $content): Secrets
    {
        file_put_contents($this->directory . '/' . Secrets::FILE_NAME, $content);

        return new Secrets($this->directory);
    }
}
