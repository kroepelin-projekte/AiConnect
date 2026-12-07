<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\ChunkContextTransformer;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Store\Document\Metadata;
use Symfony\AI\Store\Document\TextDocument;

/**
 * The context line every chunk after the first one gets, so that it still knows which object it
 * came from once it is a thousand characters in the middle of a learning module.
 *
 * The property the rest of the design leans on, and the one most easily broken by a well-meaning
 * change: the prefix goes into the content that is embedded and **not** into the `_text` metadata,
 * because the sparse vector and the result snippet are both built from `_text`.
 */
final class ChunkContextTransformerTest extends TestCase
{
    private ChunkContextTransformer $transformer;

    protected function setUp(): void
    {
        $this->transformer = new ChunkContextTransformer();
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function chunk(string $content, array $metadata = []): TextDocument
    {
        return new TextDocument(
            'id-1',
            $content,
            new Metadata([Metadata::KEY_TEXT => $content, ...$metadata]),
        );
    }

    /**
     * @return TextDocument[]
     */
    private function transform(TextDocument ...$documents): array
    {
        return iterator_to_array($this->transformer->transform($documents), false);
    }

    private const array OBJECT = [
        'title' => 'Handbuch Projektmanagement',
        'type_name' => 'Lernmodul',
        'path' => 'ILIAS > Kurse > Projektmanagement',
    ];

    /**
     * The sub title is what makes a chunk from the middle of a wiki worth anything to a model: the
     * wiki's own title says which wiki it was in, the page title says what the passage is about.
     */
    public function testASubDocumentsChunkNamesThePartItCameFrom(): void
    {
        [$result] = $this->transform($this->chunk(
            'Die Haube aus Eischnee wird erst nach dem Backen aufgetragen.',
            [...self::OBJECT, 'sub_title' => 'Baiserhaube'],
        ));

        self::assertStringStartsWith(
            'Context: Handbuch Projektmanagement > Baiserhaube (Lernmodul)',
            $result->getContent(),
        );
    }

    /**
     * Every point written before sub-documents existed has no sub title, and so does every hit from
     * a type that is one document. Neither may produce a dangling separator.
     */
    public function testAnAbsentOrEmptySubTitleChangesNothing(): void
    {
        $expected = 'Context: Handbuch Projektmanagement (Lernmodul) - ILIAS > Kurse > Projektmanagement';

        foreach ([[], ['sub_title' => ''], ['sub_title' => '   ']] as $metadata) {
            [$result] = $this->transform($this->chunk('Meilensteine.', [...self::OBJECT, ...$metadata]));

            self::assertStringStartsWith($expected, $result->getContent());
        }
    }

    public function testAChunkIsPrefixedWithTitleTypeAndPath(): void
    {
        [$result] = $this->transform($this->chunk('Meilensteine werden zu Beginn festgelegt.', self::OBJECT));

        self::assertSame(
            "Context: Handbuch Projektmanagement (Lernmodul) - ILIAS > Kurse > Projektmanagement\n\n"
            . 'Meilensteine werden zu Beginn festgelegt.',
            $result->getContent(),
        );
    }

    public function testTheTextMetadataIsNotTouched(): void
    {
        $original = 'Meilensteine werden zu Beginn festgelegt.';

        [$result] = $this->transform($this->chunk($original, self::OBJECT));

        // The sparse vector and the result snippet are both built from this. Prefixing it would
        // make every chunk of a title-matching object tie at 1.0 on the lexical branch, and would
        // show the title twice in a result row.
        self::assertSame($original, $result->getMetadata()[Metadata::KEY_TEXT]);
    }

    public function testTheIdAndTheRestOfTheMetadataSurvive(): void
    {
        [$result] = $this->transform($this->chunk('text', [...self::OBJECT, 'ref_id' => 42]));

        self::assertSame('id-1', $result->getId());
        self::assertSame(42, $result->getMetadata()['ref_id']);
        self::assertSame('Handbuch Projektmanagement', $result->getMetadata()['title']);
    }

    public function testTheChunkThatAlreadyCarriesTheObjectHeaderIsLeftAlone(): void
    {
        $first = "Title: Handbuch Projektmanagement\nDescription:\nType: lm\n\nContent:\nKapitel 1";

        [$result] = $this->transform($this->chunk($first, self::OBJECT));

        self::assertSame($first, $result->getContent());
    }

    public function testPathAndTypeAreOptional(): void
    {
        [$no_path] = $this->transform($this->chunk('text', ['title' => 'Kochen', 'type_name' => 'Inhaltsseite']));
        self::assertStringStartsWith("Context: Kochen (Inhaltsseite)\n\n", $no_path->getContent());

        [$bare] = $this->transform($this->chunk('text', ['title' => 'Kochen']));
        self::assertStringStartsWith("Context: Kochen\n\n", $bare->getContent());
    }

    public function testAChunkWithoutATitleIsLeftAlone(): void
    {
        // Better an unprefixed chunk than a line that says nothing.
        [$result] = $this->transform($this->chunk('text', ['type_name' => 'Datei', 'path' => 'ILIAS']));

        self::assertSame('text', $result->getContent());
    }

    public function testEveryDocumentIsYieldedExactlyOnce(): void
    {
        $results = $this->transform(
            $this->chunk('eins', self::OBJECT),
            $this->chunk('zwei', self::OBJECT),
            $this->chunk('drei', ['title' => '']),
        );

        self::assertCount(3, $results);
    }
}
