<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

/**
 * Guesses what a model is for from its id, and knows the few models that must not be offered.
 *
 * Necessary because `GET /v1/models` answers with ids and nothing else - no type, no capabilities.
 * The patterns are deliberately about **model families**, never about who hosts them: `bge`, `e5`
 * and `mpnet` are embedding models wherever they run.
 *
 * Symfony's own `Bridge\Generic\FallbackModelCatalog` makes the same guess with a single rule - an
 * id containing "embed" - which would take `BAAI/bge-m3` for a chat model. That is the reason this
 * class exists instead of that one.
 *
 * Each select in the administration offers only the models of its kind, so a wrong guess here makes
 * a model unselectable there. The fix is a pattern below - which is why the patterns describe model
 * families and are covered by `tests/Unit/ModelCatalogTest.php`. A model configured before is never
 * lost to a wrong guess: the form keeps it, and the request path does not consult the kind.
 */
final class ModelClassifier
{
    /**
     * Models that are listed by a platform and must not be offered as a chat model, with the reason.
     *
     * Kept by model rather than by provider. An entry is removed once the reason no longer holds.
     *
     * @var array<string, string>
     */
    public const array EXCLUDED = [
        // The model card lists tool calling, but the vLLM tool-call parser for the Llama 3.x chat
        // template does not reliably return structured tool_calls: on some requests the answer is
        // finish_reason "stop" with the tool call as raw JSON in the content, which then leaks into
        // the chat verbatim instead of being executed.
        'meta-llama/Llama-3.3-70B-Instruct' => 'tool calls arrive as raw JSON text (vLLM parser gap)',
    ];

    /** Matched against the lower-cased id. */
    private const array IMAGE_PATTERNS = [
        '/flux/',
        '/stable-diffusion/',
        '/sdxl/',
        '/dall-e/',
        '/gpt-image/',
        '/imagen/',
    ];

    /** Matched against the lower-cased id; `(^|\/)` anchors a pattern to the start of the model's own name. */
    private const array EMBEDDING_PATTERNS = [
        '/embed/',
        '/(^|\/)bge-/',
        '/(^|\/)(multilingual-)?e5-/',
        '/(^|\/)gte-/',
        '/mpnet/',
        '/minilm/',
        '/^sentence-transformers\//',
    ];

    /** Matched against the lower-cased id. */
    private const array OTHER_PATTERNS = [
        '/whisper/',
        '/(^|[\/-])tts/',
        '/rerank/',
        '/guard/',
        '/moderation/',
        // Text recognition in images and PDFs: "LightOnOCR-2-1B", "deepseek-ocr", "mistral-ocr-latest".
        // Anchored at its end so that a model name merely containing the letters is not caught.
        '/ocr([-_.\/]|$)/',
    ];

    public static function classify(string $model_id): ModelKind
    {
        $id = strtolower($model_id);

        return match (true) {
            self::matches($id, self::IMAGE_PATTERNS) => ModelKind::Image,
            self::matches($id, self::OTHER_PATTERNS) => ModelKind::Other,
            self::matches($id, self::EMBEDDING_PATTERNS) => ModelKind::Embeddings,
            default => ModelKind::Chat,
        };
    }

    public static function isExcluded(string $model_id): bool
    {
        return isset(self::EXCLUDED[$model_id]);
    }

    /**
     * @param list<string> $patterns
     */
    private static function matches(string $id, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $id) === 1) {
                return true;
            }
        }

        return false;
    }
}
