<?php

declare(strict_types=1);

namespace AiConnect\StructuredOutput;

use Symfony\AI\Platform\Contract\JsonSchema\Factory as JsonSchemaFactory;
use Symfony\AI\Platform\StructuredOutput\Serializer;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Turns an arbitrary DTO class into a JSON-schema instruction for the model, then deserializes
 * the model's text response back into an instance of that same class.
 *
 * Deliberately prompt-based rather than relying on a provider's native "guided decoding"
 * (Symfony AI's `response_format` option / `Capability::OUTPUT_STRUCTURED`): none of the models
 * in AiConnect's current model catalogs declare that capability, since it is unverified whether
 * their (vLLM-based) backends actually enforce it. Schema-in-prompt + strict deserialization
 * works with any chat model regardless of that, at the cost of no hard grammar guarantee -
 * malformed output surfaces as a StructuredOutputException instead of silently mismatched JSON.
 */
final class StructuredOutputRenderer
{
    public function __construct(
        private readonly JsonSchemaFactory $schema_factory = new JsonSchemaFactory(),
        private readonly Serializer $serializer = new Serializer(),
    ) {}

    /**
     * Instruction to append to the system prompt so the model answers with JSON matching the
     * given object's class shape.
     */
    public function buildInstruction(object $output_object): string
    {
        $schema = $this->schema_factory->buildProperties($output_object::class);

        return sprintf(
            "Respond with exactly one JSON object matching this JSON schema, and nothing else - "
            . "no explanations, no markdown, no code fences.\n\nJSON schema:\n%s",
            json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * @throws StructuredOutputException When the response isn't valid JSON, or doesn't match the object's shape
     */
    public function populate(object $output_object, string $raw_content): object
    {
        $json = $this->extractJson($raw_content);

        try {
            return $this->serializer->deserialize(
                $json,
                $output_object::class,
                'json',
                [AbstractNormalizer::OBJECT_TO_POPULATE => $output_object],
            );
        } catch (SerializerExceptionInterface $e) {
            throw new StructuredOutputException(sprintf(
                'Cannot deserialize the AI response into "%s".',
                $output_object::class,
            ), previous: $e);
        }
    }

    /**
     * Models occasionally wrap the JSON in markdown code fences despite being told not to.
     * Strips those off, and otherwise trims to the outermost {...} object as a last resort.
     */
    private function extractJson(string $raw_content): string
    {
        $content = trim($raw_content);

        if (str_starts_with($content, '```')) {
            $content = preg_replace('/^```[a-zA-Z]*\n?/', '', $content);
            $content = preg_replace('/\n?```$/', '', $content);
            $content = trim($content);
        }

        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start === false || $end === false || $end < $start) {
            throw new StructuredOutputException('The AI response does not contain a JSON object.');
        }

        return substr($content, $start, $end - $start + 1);
    }
}
