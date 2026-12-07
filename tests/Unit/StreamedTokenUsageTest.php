<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Usage\TokenUsageTrackingPlatform;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

/**
 * A streamed answer reports its token usage in its last chunk, so the tracking platform can only
 * record it once the stream has been read to the end. Before that fix, ChatModel::stream() booked
 * nothing at all.
 */
final class StreamedTokenUsageTest extends TestCase
{
    public function testUsageIsRecordedOnceTheStreamHasBeenRead(): void
    {
        $tracking = new TokenUsageTrackingPlatform($this->platformStreaming([
            new TextDelta('Hallo'),
            new TextDelta(' Welt'),
            new TokenUsage(promptTokens: 12, completionTokens: 5, totalTokens: 17),
        ]));

        $result = $tracking->invoke('any-model', 'Hallo?', ['stream' => true])->getResult();
        self::assertInstanceOf(StreamResult::class, $result);
        self::assertNull($tracking->getAggregatedUsage(), 'Nothing is known before the stream is read.');

        $text = '';
        foreach ($result->getContent() as $delta) {
            self::assertInstanceOf(TextDelta::class, $delta, 'The usage chunk is not passed to the consumer.');
            $text .= $delta->getText();
        }

        self::assertSame('Hallo Welt', $text);
        $usage = $tracking->getAggregatedUsage();
        self::assertNotNull($usage);
        self::assertSame(12, $usage->getPromptTokens());
        self::assertSame(5, $usage->getCompletionTokens());
        self::assertSame(17, $usage->getTotalTokens());
        self::assertSame(1, $tracking->getRoundCount());
    }

    public function testToolCallsOfAStreamedRoundAreCounted(): void
    {
        $tracking = new TokenUsageTrackingPlatform($this->platformStreaming([
            new ToolCallComplete([new ToolCall('call_1', 'similarity_search', ['query' => 'x'])]),
            new TokenUsage(promptTokens: 30, completionTokens: 8, totalTokens: 38),
        ]));

        $result = $tracking->invoke('any-model', 'Suche x', ['stream' => true])->getResult();
        foreach ($result->getContent() as $ignored) {
        }

        self::assertSame(1, $tracking->getToolCallCount());
        self::assertSame(38, $tracking->getAggregatedUsage()?->getTotalTokens());
    }

    public function testAStreamWithoutUsageChunkRecordsNothing(): void
    {
        $tracking = new TokenUsageTrackingPlatform($this->platformStreaming([new TextDelta('Hallo')]));

        foreach ($tracking->invoke('any-model', 'Hallo?', ['stream' => true])->getResult()->getContent() as $ignored) {
        }

        self::assertNull($tracking->getAggregatedUsage());
    }

    /**
     * @param list<object> $deltas
     */
    private function platformStreaming(array $deltas): PlatformInterface
    {
        $converter = new class ($deltas) implements ResultConverterInterface {
            public function __construct(private readonly array $deltas) {}

            public function supports(Model $model): bool
            {
                return true;
            }

            public function convert(RawResultInterface $result, array $options = []): ResultInterface
            {
                $deltas = $this->deltas;

                return new StreamResult((static function () use ($deltas): \Generator {
                    yield from $deltas;
                })());
            }

            public function getTokenUsageExtractor(): ?TokenUsageExtractorInterface
            {
                return null;
            }
        };

        return new class ($converter) implements PlatformInterface {
            public function __construct(private readonly ResultConverterInterface $converter) {}

            public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
            {
                return new DeferredResult($this->converter, new InMemoryRawResult(), $options);
            }

            public function getModelCatalog(): ModelCatalogInterface
            {
                throw new \LogicException('Not needed here.');
            }
        };
    }
}
