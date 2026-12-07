<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use ilAiConnectPlugin;
use ILIAS\DI\Container;
use Throwable;

/**
 * "Where do I find X in this ILIAS?" - answered with a page and a link.
 *
 * Two questions in one tool, because they are the same question asked by two kinds of user:
 *
 * - *"Wo sind meine Notizen?"* - a menu entry. The similarity search cannot answer it: a menu is
 *   not content, it is not in the index, and it is different for every person.
 * - *"Wo stelle ich die Volltextsuche ein?"* - an administration page. The index knows nothing
 *   about the administration either, and a model left alone with the question invents a plausible
 *   path through a menu it has never seen, which is the worst possible answer: it reads like an
 *   instruction and leads nowhere.
 *
 * What makes the administration half work is not the page titles - "Suche" matches nothing anybody
 * would type - but the one-sentence descriptions ILIAS keeps next to them: *Einstellungen zur
 * systemweiten Suche, Personensuche und Volltextsuche (Lucene)*. That sentence is what a search for
 * "Lucene" or "Volltextsuche" finds. Where ILIAS's own wording misses the word people use,
 * `PageCatalogue` adds it from the plugin's language files.
 *
 * What this tool deliberately does **not** claim is to find an individual *setting*. ILIAS has no
 * register of settings - a setting is a label a GUI class builds at runtime, and nothing anywhere
 * records that `max_upload_size` lives on this page rather than that one. The answer is the page,
 * and the page is where the reader then looks. Saying so in the tool's description is what stops
 * the model from inventing the rest.
 */
final class PageFinderTool
{
    /** With a search term: how many matches are worth reading. Beyond this the query was too vague. */
    private const int MAX_MATCHES = 25;

    /** Without one: the whole map, titles and links only. An administration has about seventy pages. */
    private const int MAX_OVERVIEW = 120;

    private Container $dic;

    public function __construct()
    {
        global $DIC;

        $this->dic = $DIC;
    }

    /**
     * Find a page of this ILIAS, including the administration pages when the user may open them.
     *
     * @param string $query What the page should be about, for example "Volltextsuche", "Rollen", "Notizen". Leave empty to get the list of all pages.
     * @param string $area Which pages to look at: "administration" for the administration only, "menu" for the main menu only, "all" for both. Defaults to "all".
     */
    public function __invoke(string $query = '', string $area = 'all'): string
    {
        try {
            return $this->find(trim($query), strtolower(trim($area)) ?: 'all');
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning('AiConnect page finder tool failed: ' . $e->getMessage());

            return 'The pages of this ILIAS could not be read.';
        }
    }

    private function find(string $query, string $area): string
    {
        $area = match ($area) {
            'administration', 'admin', 'verwaltung' => Page::AREA_ADMINISTRATION,
            'menu', 'menü', 'menue', 'hauptmenü', 'hauptmenue' => Page::AREA_MENU,
            default => '',
        };

        $pages = (new PageCatalogue($this->dic))->forArea($area);

        if ($pages === []) {
            return $area === Page::AREA_ADMINISTRATION
                ? 'The asking user may not open any administration page.'
                : 'No pages could be read for the asking user.';
        }

        if ($query === '') {
            return $this->overview($pages);
        }

        $matches = (new PageSearch())->matching($pages, $query);

        if ($matches === []) {
            // Not an empty answer: the model wrote the query out of the user's words, and the
            // titles are what it needs in order to write a better one. Listing them costs less
            // than the round trip that a bare "nothing found" provokes anyway.
            return 'No page matches "' . $query . "\". These are the pages the asking user may open:\n"
                . $this->overview($pages);
        }

        $lines = [];
        foreach (array_slice($matches, 0, self::MAX_MATCHES) as $page) {
            $lines[] = $this->line($page);
        }

        if (count($matches) > self::MAX_MATCHES) {
            $lines[] = '(' . (count($matches) - self::MAX_MATCHES) . ' further, less fitting pages are not listed)';
        }

        return count($lines) . ' matching ' . (count($lines) === 1 ? 'page' : 'pages')
            . " for \"{$query}\":\n" . implode("\n", $lines);
    }

    private function line(Page $page): string
    {
        $parts = ['- ' . $this->areaName($page->area) . ': "' . $page->title . '"'];

        if ($page->description !== '') {
            $parts[] = $page->description;
        }

        if ($page->url !== '') {
            $parts[] = 'link: ' . $page->url;
        }

        return implode(', ', $parts);
    }

    /**
     * The whole map: what each page is called and how to open it, without the descriptions.
     *
     * The descriptions are what makes a *search* work and what makes a *list* unreadable - seventy
     * of them are several thousand tokens for a question nobody asked. A reader who is given the
     * titles and the links can find the rest by opening one.
     *
     * @param list<Page> $pages
     */
    private function overview(array $pages): string
    {
        $by_area = [];
        foreach (array_slice($pages, 0, self::MAX_OVERVIEW) as $page) {
            $by_area[$page->area][] = '  - "' . $page->title . '": ' . $page->url;
        }

        $blocks = [];
        foreach ($by_area as $area => $lines) {
            $blocks[] = $this->areaName($area) . ' (' . count($lines) . "):\n" . implode("\n", $lines);
        }

        $text = implode("\n\n", $blocks);

        if (count($pages) > self::MAX_OVERVIEW) {
            $text .= "\n\n(" . (count($pages) - self::MAX_OVERVIEW) . ' further pages are not listed)';
        }

        return $text;
    }

    private function areaName(string $area): string
    {
        return $area === Page::AREA_ADMINISTRATION ? 'Administration' : 'Main menu';
    }
}
