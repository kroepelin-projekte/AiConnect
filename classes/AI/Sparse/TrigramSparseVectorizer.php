<?php

declare(strict_types=1);

namespace AiConnect\Sparse;

/**
 * Turns text into a character-trigram sparse vector.
 *
 * This is the lexical half of the hybrid retrieval, and it exists because Qdrant's payload text
 * indexes cannot match *inside* a word: their tokenizers ("prefix", "word", "multilingual") all
 * start at a word boundary, so "dokum" never finds "Projektdokumentation" - and a German compound
 * is exactly that case. Character trigrams have no notion of a word boundary at all, so the
 * fragment a type-ahead sees on every keystroke still overlaps the indexed text.
 *
 * Nothing here is learned or embedded. It is the same rule-based computation MariaDB's ngram parser
 * or PostgreSQL's pg_trgm do internally: no model, no inference, no provider call, no cost.
 *
 * ## The weighting, and why the two sides are not symmetric
 *
 * Qdrant scores a sparse pair by dot product, so the two sides can be weighted independently and
 * the *meaning of the resulting score* is a design choice rather than an accident:
 *
 * - a **document** weighs each of its distinct trigrams 1.0 - presence, not frequency;
 * - a **query** weighs each of its distinct trigrams `1 / (number of distinct query trigrams)`.
 *
 * Multiplied out, the score is exactly **the fraction of the query's trigrams that occur in the
 * text**: 1.0 when all of them do, 0.75 for three quarters of them, 0.0 when they share none. It
 * does not depend on how long the text is, which embedding model is configured, or how big the
 * corpus is - which is what makes a fixed `score_threshold` on the lexical branch defensible at all
 * (Config::SPARSE_MIN_SCORE).
 *
 * Term frequency was tried on the way here and dropped, which is worth recording because the
 * obvious instinct is to keep it. Weighing a document trigram `1 + log10(tf)` measurably *narrowed*
 * the gap the threshold has to sit in: measured over this installation's 103 indexed chunks, the
 * query "Rhabarberkuchen" scored its one real match 1.000 and its best false match 0.615 by
 * coverage, but 1.000 against 0.818 once frequency was weighed in - because a long document
 * contains common fragments like "uch" or "che" many times over, and being long is not being
 * relevant. Frequency also reordered genuine matches for the worse: a chunk covering 69% of
 * "project documentation" outranked one covering 88% of it. Coverage alone is both the better
 * ranking signal and the one a threshold can be set against.
 */
final class TrigramSparseVectorizer
{
    /** Three is what pg_trgm, MariaDB's ngram parser and every other trigram index use. */
    public const int GRAM_SIZE = 3;

    /**
     * Sparse vectorisation is linear in the length of the text, and the text it is given is one
     * indexed chunk, normally around chunk_size characters. The cap is a guard against an
     * administrator setting chunk_size to something enormous, not a tuning parameter: past a few
     * thousand characters a chunk has long since stopped producing trigrams it did not already
     * have, so the truncated tail costs work without changing the vector.
     */
    private const int MAX_TEXT_CHARS = 50_000;

    /**
     * Folded before anything else so that "Prüfung" and "Prufung" produce the same trigrams. Only
     * the accents a German installation actually meets are listed; this is a search convenience,
     * not a Unicode normalisation library.
     */
    private const array FOLD = [
        'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss',
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'å' => 'a', 'ã' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'ý' => 'y',
    ];

    /**
     * The vector stored next to a chunk's embedding.
     *
     * Every trigram the text contains weighs the same, however often it occurs - see the class
     * comment for the measurement that settled that.
     */
    public function forDocument(string $text): SparseVector
    {
        $grams = $this->distinctGrams($text);
        if ($grams === []) {
            return SparseVector::empty();
        }

        return SparseVector::fromWeights(array_fill_keys($grams, 1.0));
    }

    /**
     * The vector a search sends. Normalising by the number of distinct query trigrams is what turns
     * the dot product into a coverage fraction; see the class comment.
     */
    public function forQuery(string $text): SparseVector
    {
        $grams = $this->distinctGrams($text);
        if ($grams === []) {
            return SparseVector::empty();
        }

        // Deliberately the count of *distinct* trigrams, not of occurrences: a query that repeats
        // itself ("dokument dokument") asks for the same trigrams twice and must not become harder
        // to satisfy than asking once.
        $weight = 1.0 / (float) count($grams);

        return SparseVector::fromWeights(array_fill_keys($grams, $weight));
    }

    /**
     * @return list<int> the hashed trigrams the text contains, each once
     */
    private function distinctGrams(string $text): array
    {
        $dimensions = [];

        foreach (explode(' ', $this->normalize($text)) as $token) {
            if ($token === '') {
                continue;
            }

            foreach ($this->gramsOf($token) as $gram) {
                $dimensions[$this->dimensionOf($gram)] = true;
            }
        }

        return array_keys($dimensions);
    }

    /**
     * Trigrams of one token, never across two.
     *
     * Crossing a token boundary would mint trigrams like "t d" out of "Projekt Dokumentation" that
     * exist in neither word, and every one of those is a query trigram no document can satisfy -
     * which drags the coverage score of a perfectly good multi-word match below the threshold.
     *
     * A token shorter than three characters yields itself, so that a query for "AI" or "IT" is a
     * lexical query for exactly that, rather than silently nothing.
     *
     * @return list<string>
     */
    private function gramsOf(string $token): array
    {
        $characters = mb_str_split($token, 1, 'UTF-8');
        $length = count($characters);

        if ($length < self::GRAM_SIZE) {
            return [$token];
        }

        $grams = [];
        for ($start = 0; $start <= $length - self::GRAM_SIZE; $start++) {
            $grams[] = implode('', array_slice($characters, $start, self::GRAM_SIZE));
        }

        return $grams;
    }

    /**
     * Hashes a trigram into the u32 dimension space Qdrant indexes sparse vectors by.
     *
     * A hash rather than a vocabulary table on purpose: a table would have to be built, stored,
     * kept in step with the collection and migrated whenever the corpus grows a new trigram, and
     * two installations would disagree about which dimension a trigram lives in. crc32 is fixed
     * forever, needs no state, and is the same on every machine.
     *
     * Collisions are possible and harmless: the whole u32 range is available and German text
     * produces on the order of tens of thousands of distinct trigrams, so a collision is rare, and
     * when one happens it makes the lexical branch very slightly less selective - never wrong, and
     * never visible past the RBAC check that decides what is returned.
     */
    private function dimensionOf(string $gram): int
    {
        return crc32($gram);
    }

    /**
     * Lowercases, folds accents and reduces everything that is not a letter or a digit to a single
     * space, so that "Buch_Projektdokumentation.pdf" and "buch projektdokumentation pdf" produce
     * the same trigrams.
     */
    private function normalize(string $text): string
    {
        if (mb_strlen($text, 'UTF-8') > self::MAX_TEXT_CHARS) {
            $text = mb_substr($text, 0, self::MAX_TEXT_CHARS, 'UTF-8');
        }

        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, self::FOLD);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';

        return trim($text);
    }
}
