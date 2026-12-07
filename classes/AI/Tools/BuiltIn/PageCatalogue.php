<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use ILIAS\DI\Container;
use ILIAS\GlobalScreen\Scope\MainMenu\Factory\hasAction;
use ILIAS\GlobalScreen\Scope\MainMenu\Factory\hasTitle;
use Throwable;

/**
 * The pages of this ILIAS the current user may open: the entries of their main menu, and - if they
 * are an administrator - the pages of the administration.
 *
 * Both halves are read live, for the user of this request, and neither is cached anywhere. That is
 * the point: an installation's administration changes with every plugin that is installed, and a
 * menu changes with the roles a person holds, so anything written down in advance would be a list
 * that is quietly wrong for somebody.
 *
 * The two halves come from different places on purpose, and the reason is worth keeping:
 *
 * - **The menu** comes from GlobalScreen, which is the only thing that knows what a menu contains -
 *   plugins add to it, and its visibility rules are per user. `collectOnce()` is idempotent and the
 *   collector is a singleton for the request, so asking it here costs nothing on a page that has
 *   already rendered its own menu.
 * - **The administration** comes from the repository tree, *not* from the menu, although the menu
 *   has an administration section. Its entries are links inside a list that the menu loads
 *   asynchronously: they are simply not there until somebody opens that section in a browser, and a
 *   run over the collector finds the ten group headings and none of the seventy pages under them.
 *   The tree has all of them, with an RBAC check per node.
 */
final class PageCatalogue
{
    /**
     * The administration's own language module. Without it every administration page is called
     * `-obj_seas-` and has no description at all - the labels are not in `object_data`, where the
     * titles are technical English (`__PrivacySecurity`, `Search settings`).
     */
    private const string ADMINISTRATION_LANGUAGE_MODULE = 'administration';

    private bool $language_module_loaded = false;

    public function __construct(
        private readonly Container $dic,
    ) {}

    /**
     * @return list<Page>
     */
    public function all(): array
    {
        return [...$this->menuPages(), ...$this->administrationPages()];
    }

    /**
     * @param string $area one of Page::AREA_*, or '' for everything
     *
     * @return list<Page>
     */
    public function forArea(string $area): array
    {
        return match ($area) {
            Page::AREA_MENU => $this->menuPages(),
            Page::AREA_ADMINISTRATION => $this->administrationPages(),
            default => $this->all(),
        };
    }

    /**
     * The main menu as this user sees it.
     *
     * Only entries that actually lead somewhere: the menu also holds group headings and slates that
     * open a panel rather than a page, and those have no action. Telling somebody to "go to
     * Kommunikation" without a link is worse than not mentioning it.
     *
     * @return list<Page>
     */
    public function menuPages(): array
    {
        try {
            $collector = $this->dic->globalScreen()->collector()->mainmenu();
            $collector->collectOnce();

            $pages = [];
            $seen = [];

            foreach ($collector->getRawItems() as $item) {
                if (!$item instanceof hasTitle || !$item instanceof hasAction) {
                    continue;
                }

                $title = trim($item->getTitle());
                $action = trim($item->getAction());

                if ($title === '' || $action === '') {
                    continue;
                }

                $url = $this->absolute($action);

                // The same target can be reached from two entries - the dashboard's calendar and
                // the personal workspace's, for one. A reader wants the page once.
                if (isset($seen[$url])) {
                    continue;
                }

                $seen[$url] = true;
                $pages[] = new Page(Page::AREA_MENU, $title, '', $url);
            }

            usort($pages, static fn(Page $a, Page $b): int => strcasecmp($a->title, $b->title));

            return $pages;
        } catch (Throwable $e) {
            $this->warn('the main menu could not be read: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * The administration pages this user may open.
     *
     * Empty for everybody who is not an administrator, and that is an RBAC answer rather than a
     * rule of this plugin's: `checkAccess('read', $ref_id)` is asked for every single node, which
     * is what the administration menu asks too. An installation that has given a delegated role
     * read access to the user administration and nothing else gets exactly that one page.
     *
     * @return list<Page>
     */
    public function administrationPages(): array
    {
        try {
            $this->loadAdministrationLanguageModule();

            // The id is taken once and every check is made against it by name. `checkAccess()`
            // without a user id answers for whoever `ilRbacSystem` was built with at the start of
            // the request, which is the right person in a browser and emphatically not in a script
            // that becomes somebody else - and "it only leaks in the test harness" is not a
            // sentence worth writing under a list of administration pages.
            $user_id = $this->dic->user()->getId();
            $rbac = $this->dic->rbac()->system();

            $pages = [];

            foreach ($this->dic->repositoryTree()->getChilds(SYSTEM_FOLDER_ID) as $node) {
                $ref_id = (int) ($node['ref_id'] ?? 0);
                $type = (string) ($node['type'] ?? '');

                if ($ref_id === 0 || $type === '') {
                    continue;
                }

                if (!$rbac->checkAccessOfUser($user_id, 'read', $ref_id)) {
                    continue;
                }

                $pages[] = new Page(
                    Page::AREA_ADMINISTRATION,
                    $this->administrationTitle($type, (string) ($node['title'] ?? '')),
                    $this->administrationDescription($type),
                    $this->administrationUrl($ref_id),
                    $this->administrationKeywords($type),
                );
            }

            if ($pages !== [] && $rbac->checkAccessOfUser($user_id, 'visible,read', SYSTEM_FOLDER_ID)) {
                // The administration's own entry point, so "where is the administration?" has an
                // answer of its own rather than only seventy answers about what is in it.
                array_unshift($pages, new Page(
                    Page::AREA_ADMINISTRATION,
                    $this->translate('administration', 'Administration'),
                    $this->translate('adm_overview', ''),
                    $this->administrationUrl(SYSTEM_FOLDER_ID),
                ));
            }

            usort($pages, static fn(Page $a, Page $b): int => strcasecmp($a->title, $b->title));

            return $pages;
        } catch (Throwable $e) {
            $this->warn('the administration tree could not be read: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * What the administration calls this page.
     *
     * `obj_<type>` is ILIAS's canonical key and is what the administration menu shows. The title in
     * `object_data` is the last resort and a poor one - it is the technical English name
     * (`__PrivacySecurity`, `User accounts`) that no reader of a German installation would
     * recognise.
     *
     * Organisational units are the one type the core translates differently: its `obj_orgu` is the
     * *repository object* ("Organisationseinheit"), while the administration node is the whole
     * administration of them. `AdministrationMainBarProvider` special-cases it in exactly this way.
     */
    private function administrationTitle(string $type, string $tree_title): string
    {
        if ($type === 'orgu') {
            return $this->translate('objs_orgu', $tree_title);
        }

        return $this->translate('obj_' . $type, $tree_title !== '' ? $tree_title : $type);
    }

    /**
     * The one sentence ILIAS itself puts under the title in the administration overview - and the
     * reason this tool can answer "where do I configure the full text search?" at all. A title
     * alone would only ever match somebody who already knows what the page is called.
     */
    private function administrationDescription(string $type): string
    {
        return $this->translate('obj_' . $type . '_desc', '');
    }

    /**
     * The words people use for this page that ILIAS does not.
     *
     * Found by the live chatbot rather than by planning: asked *"wo ist die Benutzerverwaltung?"*
     * it answered with *Benutzerkontakte*, because ILIAS 11 calls that page **ILIAS-Konten** and
     * the word "Benutzerverwaltung" appears nowhere in its language files - not under this page,
     * not under any other. No amount of matching can bridge a word that is not there.
     *
     * So the plugin supplies the missing ones, as language variables named
     * `builtin_tool_pages_alias_<type>`: translated like everything else, absent for the pages that
     * do not need them, and - because plugin language variables can be edited in the language
     * administration - extensible by an installation that finds its people asking for a page by a
     * name of their own. They are never printed; they exist only to be searched.
     */
    private function administrationKeywords(string $type): string
    {
        try {
            $plugin = $this->dic['component.factory']->getPlugin(\ilAiConnectPlugin::PLUGIN_ID);
            $keywords = trim($plugin->txt('builtin_tool_pages_alias_' . $type));

            // A plugin language variable that does not exist comes back as `-key-`, which as a
            // list of search words would make the page match the query "builtin".
            return str_starts_with($keywords, '-') ? '' : $keywords;
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * The link the administration menu itself uses.
     *
     * Not a goto link: `ilAdministrationGUI::jump()` says in its own doc comment that it exists for
     * the nodes of the administration menu, and it is the entry point that resolves a node to its
     * settings GUI. A goto link for an administration type is at best untested.
     */
    private function administrationUrl(int $ref_id): string
    {
        return $this->absolute('ilias.php?baseClass=ilAdministrationGUI&ref_id=' . $ref_id . '&cmd=jump');
    }

    /**
     * A language variable, or the fallback when the installation has no translation for it.
     *
     * `ilLanguage::txt()` answers a missing variable with `-key-`, which as a page title would send
     * a reader looking for a page called "-obj_impr-". Asking `exists()` first is what keeps that
     * out of an answer.
     */
    private function translate(string $key, string $fallback): string
    {
        $lng = $this->dic->language();

        return $lng->exists($key) ? trim($lng->txt($key)) : $fallback;
    }

    private function loadAdministrationLanguageModule(): void
    {
        if ($this->language_module_loaded) {
            return;
        }

        $this->dic->language()->loadLanguageModule(self::ADMINISTRATION_LANGUAGE_MODULE);
        $this->language_module_loaded = true;
    }

    /**
     * A link a reader can paste into a browser.
     *
     * GlobalScreen hands out relative actions (`ilias.php?baseClass=…`) as often as absolute ones,
     * and a relative link in a chat answer leads nowhere. `ILIAS_HTTP_PATH` only exists while ILIAS
     * answers an HTTP request, which is the only situation this tool runs in - on the command line
     * the link stays relative rather than being prefixed with something invented.
     */
    private function absolute(string $action): string
    {
        if ($action === '' || preg_match('#^(https?:)?//#i', $action) === 1) {
            return $action;
        }

        if (!defined('ILIAS_HTTP_PATH')) {
            return $action;
        }

        return rtrim((string) ILIAS_HTTP_PATH, '/') . '/' . ltrim($action, '/');
    }

    private function warn(string $message): void
    {
        \ilAiConnectPlugin::getLogger()->warning('AiConnect page catalogue: ' . $message);
    }
}
