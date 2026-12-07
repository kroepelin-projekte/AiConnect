<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\Sparse\SparseVector;
use AiConnect\Sparse\TrigramSparseVectorizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lexical half of the hybrid retrieval, tested without a Qdrant.
 *
 * What is asserted here is not "the numbers are these numbers" but the two properties the rest of
 * the design leans on: a query scores against a text roughly in proportion to how many of its
 * trigrams that text contains, and that proportion does not depend on how long the text is. The
 * fixed score threshold on the lexical branch is only defensible while both hold.
 */
final class TrigramSparseVectorizerTest extends TestCase
{
    private TrigramSparseVectorizer $vectorizer;

    protected function setUp(): void
    {
        $this->vectorizer = new TrigramSparseVectorizer();
    }

    public function testEmptyTextProducesAnEmptyVector(): void
    {
        $this->assertTrue($this->vectorizer->forDocument('')->isEmpty());
        $this->assertTrue($this->vectorizer->forQuery('   ')->isEmpty());
        $this->assertTrue($this->vectorizer->forQuery('--- ...')->isEmpty());
    }

    public function testIndicesAreAscendingAndUnique(): void
    {
        $vector = $this->vectorizer->forDocument('Projektdokumentation für das Sommersemester');

        $sorted = $vector->indices;
        sort($sorted);

        $this->assertSame($sorted, $vector->indices);
        $this->assertSame(count($vector->indices), count(array_unique($vector->indices)));
        $this->assertSame(count($vector->indices), count($vector->values));
    }

    public function testIndicesFitTheUnsigned32BitSpaceQdrantExpects(): void
    {
        $vector = $this->vectorizer->forDocument('Projektdokumentation Ärztekammer 42');

        foreach ($vector->indices as $index) {
            $this->assertGreaterThanOrEqual(0, $index);
            $this->assertLessThanOrEqual(4_294_967_295, $index);
        }
    }

    /**
     * The failure this whole feature exists for: a fragment that starts in the middle of a German
     * compound. A word tokenizer cannot match it; trigrams do.
     */
    public function testAFragmentInsideACompoundWordScoresFully(): void
    {
        $document = $this->vectorizer->forDocument('Buch_Projektdokumentation.pdf');

        $this->assertSame(1.0, round($this->score($this->vectorizer->forQuery('dokum'), $document), 6));
        $this->assertSame(1.0, round($this->score($this->vectorizer->forQuery('projektdok'), $document), 6));
        $this->assertSame(1.0, round($this->score($this->vectorizer->forQuery('buch'), $document), 6));
    }

    public function testAnUnrelatedQueryScoresFarBelowTheThreshold(): void
    {
        $document = $this->vectorizer->forDocument('Buch_Projektdokumentation.pdf');

        $this->assertLessThan(0.3, $this->score($this->vectorizer->forQuery('xqzzy flurbl'), $document));
        $this->assertLessThan(0.3, $this->score($this->vectorizer->forQuery('Bananenbrot Rezept'), $document));
    }

    /**
     * The property the fixed threshold rests on. The same query against the same words must not
     * score differently only because one of the two texts is long.
     */
    public function testTheScoreDoesNotDependOnTheLengthOfTheDocument(): void
    {
        $short = $this->vectorizer->forDocument('Projektdokumentation');
        $long = $this->vectorizer->forDocument(
            'Projektdokumentation ' . str_repeat('völlig unbeteiligter Fließtext über andere Themen ', 200),
        );

        $query = $this->vectorizer->forQuery('dokum');

        $this->assertSame(1.0, round($this->score($query, $short), 6));
        $this->assertSame(1.0, round($this->score($query, $long), 6));
    }

    public function testPartialCoverageScoresProportionally(): void
    {
        // "doku" is two trigrams, "dok" and "oku". A text with the first but not the second must
        // land near one half rather than at zero or at one.
        $document = $this->vectorizer->forDocument('dokX');
        $score = $this->score($this->vectorizer->forQuery('doku'), $document);

        $this->assertGreaterThan(0.4, $score);
        $this->assertLessThan(0.6, $score);
    }

    /**
     * Frequency deliberately does not count. A long text contains common fragments many times over,
     * and being long is not being relevant - weighing frequency in was measured to narrow the gap
     * the lexical threshold has to sit in, and to reorder genuine matches for the worse.
     */
    public function testRepetitionDoesNotChangeTheScore(): void
    {
        $once = $this->vectorizer->forDocument('Dokumentation');
        $often = $this->vectorizer->forDocument(str_repeat('Dokumentation ', 10));

        $query = $this->vectorizer->forQuery('dokum');

        $this->assertSame($this->score($query, $once), $this->score($query, $often));
    }

    /**
     * The property the whole score contract rests on: the number is a fraction of the *query*, so
     * it never leaves [0, 1] and a caller can read it as a percentage without knowing anything about
     * the corpus.
     */
    public function testTheScoreNeverLeavesTheUnitInterval(): void
    {
        $document = $this->vectorizer->forDocument(str_repeat('Projektdokumentation Dokument ', 50));

        foreach (['dokum', 'projekt', 'Projekt Dokumentation', 'xy', 'Bananenbrot'] as $query) {
            $score = $this->score($this->vectorizer->forQuery($query), $document);

            $this->assertGreaterThanOrEqual(0.0, $score);
            $this->assertLessThanOrEqual(1.0, $score);
        }
    }

    #[DataProvider('equivalentSpellings')]
    public function testSpellingsThatShouldMatchProduceTheSameVector(string $left, string $right): void
    {
        $this->assertSame(
            $this->vectorizer->forQuery($left)->toQdrant(),
            $this->vectorizer->forQuery($right)->toQdrant(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function equivalentSpellings(): iterable
    {
        yield 'case' => ['Projektdokumentation', 'PROJEKTDOKUMENTATION'];
        yield 'umlaut folded' => ['Prüfung', 'Prufung'];
        yield 'sharp s folded' => ['Straße', 'Strasse'];
        yield 'punctuation is a separator' => ['Buch_Projektdokumentation.pdf', 'buch projektdokumentation pdf'];
        yield 'whitespace is collapsed' => ["Kurs\n\n  Handbuch", 'Kurs Handbuch'];
    }

    public function testAShortTokenIsStillSearchable(): void
    {
        $document = $this->vectorizer->forDocument('Einführung in KI und IT');

        $this->assertSame(1.0, round($this->score($this->vectorizer->forQuery('KI'), $document), 6));
        $this->assertSame(0.0, $this->score($this->vectorizer->forQuery('XY'), $document));
    }

    /**
     * Trigrams are never minted across a word boundary, because a query trigram that exists in
     * neither of the two words is one no document can ever satisfy - it would only depress the
     * coverage score of a perfectly good multi-word match.
     */
    public function testAMultiWordQueryIsSatisfiedByTheSameWordsRunTogether(): void
    {
        $document = $this->vectorizer->forDocument('Projektdokumentation');
        $score = $this->score($this->vectorizer->forQuery('Projekt Dokumentation'), $document);

        $this->assertSame(1.0, round($score, 6));
    }

    public function testLongTextIsTruncatedRatherThanVectorizedWithoutBound(): void
    {
        // The guard must not change the vector of text that stays within it, and must not blow up
        // on text that does not.
        $vector = $this->vectorizer->forDocument(str_repeat('Dokumentation ', 20_000));

        $this->assertFalse($vector->isEmpty());
        $this->assertSame(1.0, round($this->score($this->vectorizer->forQuery('dokum'), $vector), 6));
    }

    /**
     * The dot product Qdrant computes for a sparse pair.
     */
    private function score(SparseVector $query, SparseVector $document): float
    {
        $document_weights = array_combine($document->indices, $document->values);

        $score = 0.0;
        foreach ($query->indices as $position => $index) {
            $score += $query->values[$position] * ($document_weights[$index] ?? 0.0);
        }

        return $score;
    }
}
