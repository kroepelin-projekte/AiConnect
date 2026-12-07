<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

/**
 * Which pages a written question is asking for.
 *
 * Its own class, and with no ILIAS in it, because this is the part that was wrong in production and
 * the part that will be tuned again. Asked *"wo ist die Benutzerverwaltung?"* the first version
 * answered *Benutzerkontakte* with complete confidence - the page meant is called **ILIAS-Konten**,
 * and the word "Benutzerverwaltung" appears nowhere in ILIAS at all. Everything below is the answer
 * to that, and `tests/Unit/PageSearchTest.php` is what keeps it answered.
 */
final class PageSearch
{
    /**
     * Words shorter than this are dropped from a query. Three, not four: "LTI", "ECS", "PDF" and
     * "SSO" are exactly the kind of thing somebody searches an administration for, and a longer
     * minimum would throw all of them away.
     */
    private const int MIN_WORD_LENGTH = 3;

    /**
     * Words a query is not scored on.
     *
     * Two kinds. The first is the scaffolding of a question, which the model passes through because
     * the user wrote it - "wo stelle ich die Rollen ein" arrives whole. The second is the
     * vocabulary of the administration itself: nearly every one of ILIAS's own descriptions says
     * "Einstellungen", "Verwaltung" or "Administration", so as search terms they separate nothing
     * and "user administration" would otherwise return a third of the installation.
     *
     * A word is only dropped when it is typed on its own. "Benutzerverwaltung" is one word and
     * stays whole, so nothing that carries meaning is lost. "Suche" and "System" are deliberately
     * *not* on the list although they read like scaffolding: *Suche* and *System Check* are page
     * titles, and somebody typing exactly that word is asking for them.
     *
     * When a query consists of nothing else - "zeig mir die Einstellungen" - no word survives, and
     * the caller answers with the list of pages, which is what that question deserves anyway.
     *
     * @var list<string>
     */
    private const array STOPWORDS = [
        // German question and function words
        'wie', 'was', 'wer', 'wann', 'warum', 'wohin', 'welche', 'welcher', 'welches', 'wieso',
        'ich', 'mir', 'mich', 'mein', 'meine', 'meinen', 'man', 'sich', 'kann', 'muss', 'soll',
        'sollte', 'will', 'möchte', 'moechte', 'bitte', 'gibt', 'noch', 'denn', 'auch',
        'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'eines', 'einer',
        'und', 'oder', 'aber', 'für', 'fuer', 'von', 'vom', 'zum', 'zur', 'auf', 'aus', 'bei',
        'mit', 'nach', 'über', 'ueber', 'unter', 'ist', 'sind', 'wird', 'werden', 'hat', 'haben',
        'nicht', 'kein', 'keine', 'hier', 'dort', 'dann',
        // The vocabulary of every administration page
        'seite', 'seiten', 'stelle', 'stellen', 'stellt', 'einstellen', 'einstellung',
        'einstellungen', 'konfigurieren', 'konfiguration', 'finde', 'finden',
        'verwalten', 'verwaltung', 'global', 'globale', 'globalen', 'ilias',
        'administration', 'administrator', 'administrieren', 'admin',
        // English
        'where', 'what', 'how', 'when', 'who', 'which', 'why', 'can', 'does', 'the', 'and', 'for',
        'with', 'from', 'this', 'that', 'page', 'pages', 'set', 'setting', 'settings', 'configure',
        'configuration', 'find', 'manage', 'management',
    ];

    /**
     * The pages a query hits, best first.
     *
     * Scored word against word, not string against string, and in **both** directions. The first
     * version compared the query to a page's whole text, and the live chatbot found what that costs
     * in German: "Benutzerverwaltung" is not a substring of anything ILIAS writes, while the
     * shorter "Benutzer" is a substring of the wrong page's title.
     *
     * German builds words by gluing them together, so the shared part can sit on either side:
     * "Konten" is inside "Anmeldekonten", and "Verwaltung" is inside "Benutzerverwaltung". Matching
     * in one direction only finds half of them.
     *
     * @param list<Page> $pages
     *
     * @return list<Page>
     */
    public function matching(array $pages, string $query): array
    {
        $words = $this->words($query);

        if ($words === []) {
            return [];
        }

        $scored = [];
        foreach ($pages as $index => $page) {
            $title_words = $this->tokenise($page->title);
            $text_words = $this->tokenise($page->searchableText());

            $score = 0;
            foreach ($words as $word) {
                // A title hit counts double: a page called "Rollen" is what somebody searching for
                // "Rollen" means, even when four descriptions mention the word in passing.
                $score += 2 * $this->strength($word, $title_words) + $this->strength($word, $text_words);
            }

            if ($score > 0) {
                // The index keeps the catalogue's own order - alphabetical - as the tie-breaker, so
                // the same query answers the same way twice.
                $scored[] = ['score' => $score, 'index' => $index, 'page' => $page];
            }
        }

        usort(
            $scored,
            static fn(array $a, array $b): int => [$b['score'], $a['index']] <=> [$a['score'], $b['index']],
        );

        return array_column($this->withoutTheWeakOnes($scored), 'page');
    }

    /**
     * Drop the pages that only matched in the weakest way, once a real match exists.
     *
     * A total of 1 means every query word was answered by "a word of this page is part of a word
     * you typed", which is what "Benutzerverwaltung" does to the four pages whose description
     * happens to say "Verwaltung". Listing them beside a page that carries the word itself is not a
     * longer answer, it is a worse one: the model picks from what it is given and has no way to
     * know which of the five the reader meant.
     *
     * When nothing scored better than 1 they are all there is, and a weak answer beats none.
     *
     * @param list<array{score: int, index: int, page: Page}> $scored ordered, best first
     *
     * @return list<array{score: int, index: int, page: Page}>
     */
    private function withoutTheWeakOnes(array $scored): array
    {
        if ($scored === []) {
            return [];
        }

        $threshold = $scored[0]['score'] >= 3 ? 2 : 1;

        return array_values(array_filter(
            $scored,
            static fn(array $entry): bool => $entry['score'] >= $threshold,
        ));
    }

    /**
     * How well one query word is answered by a set of words, at its best.
     *
     * - **3** the same word. Nothing beats it.
     * - **2** the query word is part of a longer one: "Konten" in "Anmeldekonten". The searcher
     *   named the thing and the page says more about it.
     * - **1** a word of the page is part of the query: "Verwaltung" in "Benutzerverwaltung". The
     *   weakest of the three, because the searcher's word was the more specific one and the page
     *   answers only a part of it - which is why every "Verwaltung der ..." page scores here and
     *   none of them beats a real match.
     *
     * The four-character floor on the *contained* word is what keeps this from degenerating: "ein",
     * "der" and "pro" are inside half the German language.
     *
     * @param list<string> $candidates
     */
    private function strength(string $word, array $candidates): int
    {
        $best = 0;

        foreach ($candidates as $candidate) {
            $strength = match (true) {
                $candidate === $word => 3,
                mb_strlen($word) >= 4 && str_contains($candidate, $word) => 2,
                mb_strlen($candidate) >= 4 && str_contains($word, $candidate) => 1,
                default => 0,
            };

            if ($strength > $best) {
                $best = $strength;

                if ($best === 3) {
                    return $best;
                }
            }
        }

        return $best;
    }

    /**
     * The words of a query, without the scaffolding and without repetition.
     *
     * @return list<string>
     */
    private function words(string $query): array
    {
        $stopwords = array_flip(self::STOPWORDS);

        $words = [];
        foreach ($this->tokenise($query) as $part) {
            if (!isset($stopwords[$part])) {
                $words[$part] = true;
            }
        }

        return array_keys($words);
    }

    /**
     * A text as its words, lower-cased. Hyphens and slashes separate like spaces, so "ILIAS-Konten"
     * is two words and a search for "Konten" finds it.
     *
     * @return list<string>
     */
    private function tokenise(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_filter(
            $parts,
            static fn(string $part): bool => mb_strlen($part) >= self::MIN_WORD_LENGTH,
        ));
    }
}
