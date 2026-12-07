<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;
use Symfony\AI\Store\Document\TransformerInterface;

/**
 * Gives every chunk a line saying which object it came from, before it is embedded.
 *
 * ## The problem
 *
 * The harvester writes one document per object: a header (title, description, type, location)
 * followed by the object's text. `TextSplitTransformer` then cuts that into chunks of
 * `chunk_size` characters. Chunk 1 therefore carries the header; chunks 2..n are naked prose. A
 * chunk from the middle of a learning module has, as far as the embedding model is concerned, no
 * idea which module it belongs to or where that module sits - so a query naming the course it is in
 * cannot pull it up, and the chatbot is handed a passage without being told what it is a passage of.
 *
 * ## What this changes, and what it deliberately does not
 *
 * Only the document's **content** is prefixed, which is the string the vectorizer embeds
 * (`Vectorizer::vectorizeEmbeddableDocuments()` maps over `getContent()`). The `_text` metadata is
 * left exactly as `TextSplitTransformer` set it, and that is not an oversight - two things read it:
 *
 * - `HybridQdrantStore` builds the chunk's sparse vector from it. Putting the title in every chunk
 *   would make every chunk of a title-matching object score 1.0 on the lexical branch, turning the
 *   one signal that distinguishes them into a tie.
 * - `QdrantVectorSearch` returns it as the result snippet. A snippet should be the text that
 *   matched, not a repetition of the title above it.
 *
 * So the context reaches the embedding, where it helps, and stays out of the payload, where it
 * would not.
 */
final class ChunkContextTransformer implements TransformerInterface
{
    /**
     * Chunks already beginning with the object header get nothing added - that is chunk 1, which
     * carries the full header anyway, and prefixing it would say the same thing twice within a
     * hundred characters.
     */
    private const string HEADER_MARKER = 'Title:';

    public function transform(iterable $documents, array $options = []): iterable
    {
        foreach ($documents as $document) {
            if (!$document instanceof TextDocument) {
                yield $document;

                continue;
            }

            $content = $document->getContent();
            if (str_starts_with(ltrim($content), self::HEADER_MARKER)) {
                yield $document;

                continue;
            }

            $context = $this->contextLine($document->getMetadata());
            if ($context === '') {
                yield $document;

                continue;
            }

            yield $document->withContent($context . "\n\n" . $content);
        }
    }

    /**
     * One line, in the same vocabulary as the object header, so that a model reading either sees
     * the same words for the same things.
     */
    private function contextLine(Metadata $metadata): string
    {
        $title = trim((string) ($metadata['title'] ?? ''));
        $type_name = trim((string) ($metadata['type_name'] ?? ''));
        $path = trim((string) ($metadata['path'] ?? ''));
        $sub_title = trim((string) ($metadata['sub_title'] ?? ''));

        if ($title === '') {
            // Nothing worth saying. Better an unprefixed chunk than a line reading "Context: ()".
            return '';
        }

        $context = 'Context: ' . $title;

        // A sub-document's own name, where there is one. This is the whole reason a chunk from the
        // middle of a wiki is worth anything to a model: "Baiserhaube" says what the passage is
        // about, where the wiki's title only says which wiki it was in.
        if ($sub_title !== '') {
            $context .= ' > ' . $sub_title;
        }

        if ($type_name !== '') {
            $context .= ' (' . $type_name . ')';
        }

        if ($path !== '') {
            $context .= ' - ' . $path;
        }

        return $context;
    }
}
