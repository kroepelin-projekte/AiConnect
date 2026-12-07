<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Platform\Catalog\HeuristicModelCatalog;
use AiConnect\Platform\Catalog\ModelClassifier;
use AiConnect\Platform\Catalog\ModelKind;
use AiConnect\Platform\ModelId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Exception\ModelNotFoundException;

/**
 * Model ids, what they are taken for, and the catalogue that answers for any of them.
 *
 * - `legacyPrefixIsRemoved` / `colonInsideAnIdIsKept` guard the reading of values saved by earlier
 *   versions, which must never fail and must never damage an id that has a colon of its own.
 * - `bgeIsAnEmbeddingModel` is the case Symfony's own fallback catalogue gets wrong, and the reason
 *   ModelClassifier exists.
 * - `anyIdResolves` guards the promise that a configured model never becomes an error inside the
 *   plugin, whatever the last catalogue download said - except a picture model, which the chat
 *   platform must never route (`pictureModelsAreNotResolvedForChat`).
 */
final class ModelCatalogTest extends TestCase
{
    public function testLegacyPrefixIsRemoved(): void
    {
        self::assertSame('mistralai/Mistral-Nemo-Instruct-2407', ModelId::normalize('Provider: mistralai/Mistral-Nemo-Instruct-2407'));
        self::assertSame('BAAI/bge-m3', ModelId::normalize('Some_Platform-2: BAAI/bge-m3'));
        self::assertSame('BAAI/bge-m3', ModelId::normalize('BAAI/bge-m3'));
        self::assertSame('', ModelId::normalize(null));
        self::assertSame('', ModelId::normalize('  '));
    }

    public function testColonInsideAnIdIsKept(): void
    {
        self::assertSame('llama3:8b', ModelId::normalize('llama3:8b'));
        self::assertSame('llama3:8b', ModelId::normalize('Local: llama3:8b'));
    }

    /**
     * @return iterable<string, array{string, ModelKind}>
     */
    public static function classifications(): iterable
    {
        yield 'bge' => ['BAAI/bge-m3', ModelKind::Embeddings];
        yield 'bge large' => ['BAAI/bge-large-en-v1.5', ModelKind::Embeddings];
        yield 'sentence transformers' => ['sentence-transformers/paraphrase-multilingual-mpnet-base-v2', ModelKind::Embeddings];
        yield 'openai embedding' => ['text-embedding-3-small', ModelKind::Embeddings];
        yield 'e5' => ['intfloat/multilingual-e5-large', ModelKind::Embeddings];
        yield 'flux' => ['black-forest-labs/FLUX.1-schnell', ModelKind::Image];
        yield 'whisper' => ['openai/whisper-large-v3', ModelKind::Other];
        yield 'guard' => ['meta-llama/Llama-Guard-3-8B', ModelKind::Other];
        yield 'ocr' => ['lightonai/LightOnOCR-2-1B', ModelKind::Other];
        yield 'ocr lower case' => ['deepseek-ai/DeepSeek-OCR', ModelKind::Other];
        yield 'ocr with suffix' => ['mistral-ocr-latest', ModelKind::Other];
        yield 'mistral' => ['mistralai/Mistral-Nemo-Instruct-2407', ModelKind::Chat];
        yield 'qwen' => ['Qwen/Qwen3.5-397B-A17B', ModelKind::Chat];
        yield 'gpt-oss' => ['openai/gpt-oss-120b', ModelKind::Chat];
    }

    #[DataProvider('classifications')]
    public function testClassification(string $id, ModelKind $expected): void
    {
        self::assertSame($expected, ModelClassifier::classify($id));
    }

    public function testExcludedModelsAreKnown(): void
    {
        self::assertTrue(ModelClassifier::isExcluded('meta-llama/Llama-3.3-70B-Instruct'));
        self::assertFalse(ModelClassifier::isExcluded('mistralai/Mistral-Nemo-Instruct-2407'));
    }

    public function testBgeIsAnEmbeddingModel(): void
    {
        self::assertInstanceOf(EmbeddingsModel::class, (new HeuristicModelCatalog())->getModel('BAAI/bge-m3'));
    }

    public function testAnyIdResolves(): void
    {
        $catalog = new HeuristicModelCatalog();

        $model = $catalog->getModel('some-vendor/a-model-nobody-has-heard-of');
        self::assertInstanceOf(CompletionsModel::class, $model);
        self::assertSame('some-vendor/a-model-nobody-has-heard-of', $model->getName());
    }

    public function testPictureModelsAreNotResolvedForChat(): void
    {
        $this->expectException(ModelNotFoundException::class);

        (new HeuristicModelCatalog())->getModel('black-forest-labs/FLUX.1-schnell');
    }
}
