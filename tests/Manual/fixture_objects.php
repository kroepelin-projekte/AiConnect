<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose.
//
// This script lives under the ILIAS document root - `public/Customizing/...` - so the web server
// serves it like any other PHP file, and it authenticates as **root** through
// `ILIAS\Cron\CLI\StartUp`, which has no check of its own. PHP also fills `$argv` from the query
// string in a web request whenever `register_argc_argv` is on (the compiled-in default), so
// `?dump+42` would be a command line argument. Without this guard the whole script would be
// reachable, as root, by anybody who knows the URL.
//
// A web server rule (see tests/.htaccess) says the same thing, but only on Apache and only while
// that file is in place. This one holds everywhere.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * Creates (or removes) the repository objects the manual harvester tests need.
 *
 * The harvester tests need a page carrying a bold word, an internal and an external link, two
 * heading levels and a bulleted list, for a deactivated page that must contribute nothing, and for
 * a group and a folder - none of which a fresh installation has. Building them by hand through the
 * page editor is slow and never quite the same twice, so they are built here instead.
 *
 * Everything lands inside one folder, so `remove` is a single subtree deletion.
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/fixture_objects.php <command> [<parent_ref_id>]
 *
 *   create [<parent_ref_id>]   build the fixtures under that container (default: the repository root)
 *   lm                         add an ILIAS learning module with two chapters and three pages to
 *                              an existing fixture folder. `create` does this too; this command
 *                              exists because the fixtures on the development installation were
 *                              built before it was part of them
 *   a4                         (re)build the media pool snippet and rewrite the three fixture
 *                              pages with the elements plan A4 added - tabs, a table caption, a
 *                              file list, a figure caption and a content include. Separate from
 *                              `create` for the same reason `plugins` is: the pages were built
 *                              before these elements existed, and rebuilding everything to get
 *                              them would re-embed fifty objects
 *   plugins                    add one object per active repository object plugin to an existing
 *                              fixture folder. `create` already does this, but a plugin is usually
 *                              activated after the fixtures were built - and rebuilding all of them
 *                              to get one more object would re-embed fifty
 *   large [<pages>] [<terms>]  add a wiki and a glossary of a realistic size (300 each by default)
 *                              to an existing fixture folder, for the max_content_chars measurement
 *                              in milestone W5. Deliberately not part of `create`: it costs a few
 *                              hundred embeddings and no other test needs it
 *   show                       print what exists, with ref ids
 *   remove                     delete the fixture folder and everything in it, permanently
 */

use ILIAS\Cron\CLI\StartUp;

// ilDclTableView::createOrGetStandardView(), which ilObjDataCollection::create() calls, retrieves
// `ref_id` from the query string *before* checking whether it is there - so creating a data
// collection outside an HTTP request throws "The value NULL can not be transformed into an
// integer". Seeding the query before ILIAS builds its request object is the only way around it
// from the command line; it has to happen here, because the request is captured from the globals
// during initialisation and cannot be changed afterwards. The value is only used to look up the
// parent roles for the table's standard view. An ILIAS core bug.
//
// The client is resolved first for the same reason: `--client=<id>` is taken out of `$argv`, and the
// position of `ref_id` must be read after that has happened.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';
$client_id = aiconnect_test_client_id($ilias_root, $argv);

$_GET['ref_id'] = (int) ($argv[2] ?? 1);
$_SERVER['QUERY_STRING'] = 'ref_id=' . $_GET['ref_id'];

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp($client_id, 'root'))->authenticate();

global $DIC;

if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', rtrim((string) $DIC['ilIliasIniFile']->readVariable('server', 'http_path'), '/'));
}

const FOLDER_TITLE = 'AiConnect Testordner';
const GROUP_TITLE = 'AiConnect Testgruppe';
const PAGE_TITLE = 'AiConnect Extraktionstest';
const HIDDEN_PAGE_TITLE = 'AiConnect Deaktivierte Seite';
const WIKI_TITLE = 'AiConnect Testwiki';
const GLOSSARY_TITLE = 'AiConnect Testglossar';
const MEDIA_POOL_TITLE = 'AiConnect Testmedienpool';
const LEARNING_MODULE_TITLE = 'AiConnect Testlernmodul';

/**
 * The learning module's structure: chapter title => [page title => paragraph text].
 *
 * Two chapters and three pages, which is the smallest shape that exercises everything the provider
 * has to get right: pages sit under *chapters* rather than under the module, so the tree has a
 * level the flat `page_object` query has to be indifferent to; the titles come from `lm_data`
 * rather than from `page_object`, which is what the overridden `pageSignature()` exists for; and
 * three pages are enough to see the split produce three documents and three deep links.
 */
const LEARNING_MODULE_PAGES = [
    'Kapitel 1: Grundlagen' => [
        'Mehlsorten unterscheiden' => 'Type 405 ist feiner gemahlen als Type 1050 und bindet weniger Wasser. '
            . 'Fuer einen Hefezopf wird Sperlingsmehl bevorzugt.',
        'Triebmittel im Vergleich' => 'Hefe arbeitet langsam und aromatisch, Backpulver schnell und neutral. '
            . 'Sauerteig braucht Fuehrung, dankt sie aber mit Kruste.',
    ],
    'Kapitel 2: Praxis' => [
        'Kneten und Ruhen' => 'Der Teig wird geknetet, bis er sich vom Schuesselrand loest, '
            . 'und ruht danach abgedeckt bei Zimmertemperatur. Die Gaerprobe heisst Fingertest.',
    ],
];
const WEB_LINK_TITLE = 'AiConnect Testlinks';
const SESSION_TITLE = 'AiConnect Testsitzung';
const SESSION_FULLDAY_TITLE = '';

/**
 * Web links: title => [description, target, internal, active].
 *
 * One of each kind the provider has to tell apart - an ordinary external link, an internal one
 * whose target is an identifier rather than a URL, and an inactive one that must not be indexed.
 */
const WEB_LINKS = [
    'Rhabarberkunde' => ['Alles ueber die Pflanze und ihre Verarbeitung.', 'https://example.org/rhabarber', false, true],
    'Zum Testordner' => ['Ein interner Verweis auf den Fixture-Ordner.', '', true, true],
    'Alte Quelle' => ['Dieser Link ist deaktiviert und darf nicht im Index landen.', 'https://example.org/veraltet', false, false],
];

/** Wiki pages: title => the paragraph text of that page. */
const WIKI_PAGES = [
    'Startseite' => 'Dieses Wiki beschreibt den Umgang mit <Strong>Rhabarber</Strong> in der Backstube.',
    'Rhabarber' => 'Rhabarber ist botanisch ein <Emph>Gemuese</Emph> und wird wie Obst verarbeitet.',
    'Baiserhaube' => 'Die Haube aus Eischnee wird erst nach dem Backen aufgetragen.',
];

/** Glossary terms: term => the definition text. */
const GLOSSARY_TERMS = [
    'Blindbacken' => 'Ein Teigboden wird ohne Belag vorgebacken, damit er nicht durchweicht.',
    'Eischnee' => 'Aufgeschlagenes <Strong>Eiweiss</Strong>, das Luft bindet und ein Gebaeck lockert.',
    'Kuvertuere' => 'Schokolade mit hohem Kakaobutteranteil, die beim Schmelzen duenn fliesst.',
];

const BLOG_TITLE = 'AiConnect Testblog';
const LSO_TITLE = 'AiConnect Testlernsequenz';
const FORUM_TITLE = 'AiConnect Testforum';
const POLL_TITLE = 'AiConnect Testabstimmung';
const SURVEY_TITLE = 'AiConnect Testumfrage';
const EXERCISE_TITLE = 'AiConnect Testuebung';
const BOOKING_TITLE = 'AiConnect Testbuchungspool';
const PROGRAMME_TITLE = 'AiConnect Teststudienprogramm';
const DCL_TITLE = 'AiConnect Testdatensammlung';

/** Blog postings: title => text. The first is published, the second stays a draft. */
const BLOG_POSTINGS = [
    'Rhabarber richtig schaelen' => 'Die Faeden loesen sich am besten von der Schnittkante her.',
    'Noch nicht fertig' => 'Dieser Entwurf darf nicht im Index landen.',
];

const LSO_INTRO = 'Diese Lernsequenz fuehrt in drei Schritten durch das Backen.';
const LSO_EXTRO = 'Zum Abschluss vergleichen Sie Ihr Ergebnis mit dem Musterbild.';

const FORUM_THREAD = 'Warum faellt mein Baiser zusammen';

/**
 * Forum posts: [message, pos_status, pos_cens, pos_activation_date].
 *
 * Only the first may ever be indexed. The other three are the three ways ILIAS hides a post from
 * ordinary readers, and each one is a separate reason.
 */
const FORUM_POSTS = [
    ['Zu wenig geschlagenes Eiweiss ist meist die Ursache.', 1, 0, null],
    ['Dieser Beitrag wartet auf Freischaltung.', 0, 0, null],
    ['Dieser zensierte Originaltext darf nirgends erscheinen.', 1, 1, null],
    ['Dieser Beitrag wird erst spaeter sichtbar.', 1, 0, '2099-01-01 00:00:00'],
];

const POLL_QUESTION = 'Welchen Kuchen backen wir als naechstes';
const POLL_ANSWERS = ['Rhabarberkuchen', 'Kaesekuchen', 'Zwetschgendatschi'];

const SURVEY_INTRO = 'Diese Umfrage fragt nach Ihren Backgewohnheiten.';
const SURVEY_OUTRO = 'Vielen Dank fuer Ihre Teilnahme.';

/**
 * One real question, with recognisable text, so that "a survey's questions are not indexed" is a
 * measurement rather than a reading of the provider.
 *
 * Until this was added the fixture survey had no questions at all - `svy_question` was empty - so
 * the rule could only be checked by reading the code. The same shape as the test and question pool
 * fixtures, which put an "answer key" where a provider could reach it precisely so that a search
 * can prove it does not.
 */
const SURVEY_QUESTION_TITLE = 'Streuselvorliebe';
const SURVEY_QUESTION_TEXT = 'Wie haeufig backen Sie mit Marzipanrohmasse?';
const SURVEY_QUESTION_ANSWERS = ['Nie im Leben', 'Zu jedem Fondanttoertchen'];

/** Exercise assignments: title => instruction. */
const EXERCISE_ASSIGNMENTS = [
    'Aufgabe 1: Teig' => 'Bereiten Sie einen Muerbeteig vor und fotografieren Sie das Ergebnis.',
    'Aufgabe 2: Baiser' => 'Schlagen Sie Eischnee bis er steht und beschreiben Sie Ihr Vorgehen.',
];

/** Bookable objects: title => description. */
const BOOKING_OBJECTS = [
    'Backofen A' => 'Umluftofen mit Dampffunktion, fuer bis zu vier Bleche.',
    'Ruehrmaschine' => 'Planetenruehrwerk mit Schneebesen und Knethaken.',
];

/** Programme modules: title => [points, status]. 10 is draft, 20 is active. */
const PROGRAMME_MODULES = [
    'Modul Grundlagen' => [5, 20],
    'Modul Entwurf' => [3, 10],
];

/** Data collection records: field title => value. */
const DCL_RECORDS = [
    ['Fachgebiet' => 'Datenschutz', 'Zustaendig' => 'Abteilung Recht'],
    ['Fachgebiet' => 'Backtechnik', 'Zustaendig' => 'Lehrkueche'],
];

const DCL_OWN_RECORDS = [
    ['Fachgebiet' => 'Vertraulich', 'Zustaendig' => 'Nur der Eigentuemer'],
];

const TEST_TITLE = 'AiConnect Testtest';
const QUESTION_POOL_TITLE = 'AiConnect Testfragenpool';
const CHATROOM_TITLE = 'AiConnect Testchatraum';

/**
 * Text that must never reach the index, placed in every spot a provider could plausibly read it
 * from. Each string is distinctive enough to search for on its own.
 */
const SECRET_TEST_PAGE = 'Musterloesung: zuerst den Teig ungesuesst ansetzen, dann Baiser aufsetzen.';
const SECRET_POOL_PAGE = 'Richtige Antwort auf die Kuvertuerefrage ist Kakaobutteranteil.';
const SECRET_CHAT_MESSAGE = 'Privatnachricht: ich habe die Pruefung leider nicht bestanden.';

/**
 * The large wiki and glossary milestone W5 asks for.
 *
 * W1 and W2 were verified against three pages and three terms, which says nothing about the shape
 * the index actually has: a wiki is **one** document (W-decision 1), so a wiki of any size is
 * capped by `max_content_chars` and everything past the cap is simply not indexed. That cap cannot
 * be seen at all until a wiki is big enough to hit it.
 *
 * Both are built outside the `create` command, because they cost a few hundred embeddings and are a
 * measurement rather than a fixture the other tests need.
 */
const LARGE_WIKI_TITLE = 'AiConnect Grosswiki';
const LARGE_GLOSSARY_TITLE = 'AiConnect Grossglossar';
const LARGE_WIKI_PAGES = 300;
const LARGE_GLOSSARY_TERMS = 300;

/**
 * Characters of prose per generated page. 300 x 1400 is about 420.000 characters, just past the
 * 400.000 `max_content_chars` default - which is the point: the truncation has to be observable.
 */
const LARGE_PAGE_CHARS = 1400;

/** The words the generated prose is built from. Nothing here is meant to be read, only embedded. */
const LARGE_VOCABULARY = [
    'Teig', 'Ofen', 'Blech', 'Hefe', 'Butter', 'Zucker', 'Mehl', 'Salz', 'Milch', 'Eier',
    'ruehren', 'kneten', 'ausrollen', 'backen', 'abkuehlen', 'bestreichen', 'bestreuen', 'wenden',
    'Backstube', 'Kuehlschrank', 'Waage', 'Schuessel', 'Teigschaber', 'Rezept', 'Temperatur', 'Zeit',
];

/** The syllables a marker word is built from. Three of them give 1000 distinct words. */
const LARGE_MARKER_SYLLABLES = ['ba', 'ke', 'ri', 'zo', 'mu', 'lan', 'tep', 'sil', 'gro', 'wen'];

/**
 * A word that occurs in exactly one generated page or term and nowhere else in the installation.
 *
 * This is what makes the cap measurable: search for the marker of page 5 and of page 295, and the
 * difference between the two answers is exactly where `max_content_chars` cut the document.
 */
function largeMarker(int $index): string
{
    $syllables = LARGE_MARKER_SYLLABLES;
    $base = count($syllables);

    return ucfirst(
        $syllables[$index % $base]
        . $syllables[intdiv($index, $base) % $base]
        . $syllables[intdiv($index, $base * $base) % $base],
    );
}

/**
 * Deterministic prose for the given page.
 *
 * Deterministic on purpose: a wiki whose text changed between two runs would be re-embedded every
 * run, which would make every later measurement meaningless (see W-decision 3, the same reason the
 * pages are ordered by title).
 */
function largeFixtureText(int $index, int $chars): string
{
    $vocabulary = LARGE_VOCABULARY;
    $size = count($vocabulary);

    // A small odd stride per page, so two pages never produce the same sentence.
    $stride = 1 + ($index * 2) % ($size - 1);

    $text = largeMarker($index) . ' bezeichnet einen Arbeitsschritt in der Backstube. ';
    $position = $index;

    while (mb_strlen($text) < $chars) {
        $sentence = [];
        for ($word = 0; $word < 12; $word++) {
            $sentence[] = $vocabulary[$position % $size];
            $position += $stride;
        }
        $text .= ucfirst(implode(' ', $sentence)) . '. ';
    }

    return rtrim($text);
}

/**
 * A wiki and a glossary of a realistic size, side by side in the fixture folder.
 *
 * @return array{0: int, 1: int} wiki ref id, glossary ref id
 */
function createLargeWikiAndGlossary(int $parent_ref_id, int $pages, int $terms): array
{
    $wiki = new ilObjWiki();
    $wiki->setTitle(LARGE_WIKI_TITLE);
    $wiki->setDescription('Exercises max_content_chars against a wiki of a realistic size.');
    $wiki->setStartPage(largeMarker(0));
    $wiki->setIntroduction('<p>Ein Wiki mit ' . $pages . ' Seiten, fuer die Messung in W5.</p>');
    $wiki->setOnline(true);
    $wiki_ref = putInRepository($wiki, $parent_ref_id);

    for ($index = 0; $index < $pages; $index++) {
        $title = largeMarker($index);

        $page_id = ilWikiPage::getPageIdForTitle($wiki->getId(), $title)
            ?? $wiki->createWikiPage($title)->getId();

        $page = new ilWikiPage($page_id);
        $page->setXMLContent(simplePageXml(largeFixtureText($index, LARGE_PAGE_CHARS)));
        $page->update();

        if (($index + 1) % 50 === 0) {
            printf("  wiki page %d/%d\n", $index + 1, $pages);
        }
    }

    $glossary = new ilObjGlossary();
    $glossary->setTitle(LARGE_GLOSSARY_TITLE);
    $glossary->setDescription('Exercises max_content_chars against a glossary of a realistic size.');
    $glossary->setOnline(true);
    $glossary_ref = putInRepository($glossary, $parent_ref_id);

    for ($index = 0; $index < $terms; $index++) {
        $term = new ilGlossaryTerm();
        $term->setGlossaryId($glossary->getId());
        $term->setTerm(largeMarker($index));
        $term->setLanguage('de');
        $term->create();

        $definition_page = new ilGlossaryDefPage($term->getId());
        $definition_page->setXMLContent(simplePageXml(largeFixtureText($index, LARGE_PAGE_CHARS)));
        $definition_page->update();

        if (($index + 1) % 50 === 0) {
            printf("  glossary term %d/%d\n", $index + 1, $terms);
        }
    }

    return [$wiki_ref, $glossary_ref];
}

/**
 * The repository object every active repository object plugin gets, for milestone P.
 *
 * `Simulationsplanspiel` occurs in no other fixture: a plugin object without COPage pages is
 * indexed from its header alone, so the search test needs one word in that header that can only
 * have come from here.
 */
const PLUGIN_OBJECT_TITLE_PREFIX = 'AiConnect Testpluginobjekt';
const PLUGIN_OBJECT_DESCRIPTION = 'Simulationsplanspiel zur Bewirtschaftung einer Backstube.';

const DOCX_TITLE = 'AiConnect Testdokument.docx';

/** The text the fixture Word document contains, one entry per paragraph. */
const DOCX_PARAGRAPHS = [
    ['Rhabarberkuchen in Wordform', 'Heading1'],
    ['Dieses Dokument prueft, ob Text aus einer Word-Datei im Index landet.', null],
    ['Zutaten', 'Heading2'],
    ['Fuer den Belag wird Schlagsahne mit Vanillezucker verruehrt.', null],
];

/**
 * A page exercising everything the extractor is supposed to handle, and one thing it is supposed to
 * ignore: the `Plugged` element, whose stored properties are ids and timestamps.
 *
 * The second half is plan A4: the text a page carries outside its paragraphs. Every piece of it
 * has a marker word that occurs nowhere else on this installation, so a search can prove that it
 * reached the index rather than a character count suggesting it did:
 *
 * | Element | Marker |
 * |---|---|
 * | `TabCaption` | `Teigfuehrung`, `Ofenfuehrung` |
 * | `Table` title and caption | `Backzeitentabelle`, `Umluftwerte` |
 * | `FileList` title and file name | `Arbeitsblaetter`, `Blechbelegung.pdf` |
 * | `MediaObject` caption and alt text | `Gehprobe`, `Teigschuessel` |
 * | `ContentInclude` → the media pool snippet | `Hygienehinweis` |
 * | `PluggedProperty`, text values | `Schnittfeste Fuellung`, `Streuselhaube` |
 * | `PluggedProperty`, machinery | `uxt_theme_dev#:#file-view`, the serialised `items`, the constant - none of them indexed |
 *
 * And two that must *not* be there: the table's `Summary` (written for screen readers) and the
 * fullscreen alias item's repeat of the caption.
 *
 * @param int $snippet_page_id the media pool page the ContentInclude points at; 0 leaves the
 *                             include out, which is what the callers that run before the pool
 *                             exists would need
 */
function fixturePageXml(int $link_target_ref_id, int $snippet_page_id = 0): string
{
    $include = $snippet_page_id > 0
        ? '<PageContent><ContentInclude ContentType="mep" ContentId="' . $snippet_page_id . '" InstId=""/></PageContent>'
        : '';

    return '<PageObject>'
        . '<PageContent><Paragraph Language="de" Characteristic="Headline1">'
        . 'Rhabarberkuchen nach Grossmutters Art'
        . '</Paragraph></PageContent>'
        . '<PageContent><Paragraph Language="de">'
        . 'Der Teig wird <Strong>ungesuesst</Strong> angeruehrt und <Emph>mindestens zwei Stunden</Emph> '
        . 'kalt gestellt. Siehe <IntLink Target="il__obj_' . $link_target_ref_id . '" Type="RepositoryItem">'
        . 'Uebungsbereich</IntLink> und <ExtLink Href="https://example.org/baiser">Baiserhaube</ExtLink>.'
        . '<br/>Danach kommt er in den Ofen.'
        . '</Paragraph></PageContent>'
        . '<PageContent><Paragraph Language="de" Characteristic="Headline2">Zutaten</Paragraph></PageContent>'
        . '<PageContent><Paragraph Language="de">Man benoetigt:'
        . '<SimpleBulletList>'
        . '<SimpleListItem>500 g <Strong>Rhabarber</Strong></SimpleListItem>'
        . '<SimpleListItem>drei Eier</SimpleListItem>'
        . '</SimpleBulletList>'
        . '</Paragraph></PageContent>'
        // Two page component plugin elements, one of each kind. The first keeps its content in
        // its own tables and puts nothing but an id in the page - it must contribute nothing. The
        // second keeps its text in the property bag, which is the kind that is indexed. The plugin
        // names are never resolved (nothing instantiates a plugin here), so the second one is a
        // stand-in for any plugin that stores its text this way.
        . '<PageContent><Plugged PluginName="AiConnectPageContent" PluginVersion="0.19.0">'
        . '<PluggedProperty Name="element_id">4711</PluggedProperty>'
        . '<PluggedProperty Name="updated_at">2026-09-03 22:02:30</PluggedProperty>'
        . '</Plugged></PageContent>'
        . '<PageContent><Plugged PluginName="AiConnectFixtureTextPlugin" PluginVersion="1.0.0">'
        . '<PluggedProperty Name="collection_id">1</PluggedProperty>'
        . '<PluggedProperty Name="text_1">Schnittfeste Fuellung</PluggedProperty>'
        . '<PluggedProperty Name="text_2">&lt;p&gt;Die Fuellung muss &lt;b&gt;Streuselhaube&lt;/b&gt; tragen koennen.&lt;/p&gt;</PluggedProperty>'
        . '<PluggedProperty Name="theme">uxt_theme_dev#:#file-view</PluggedProperty>'
        . '<PluggedProperty Name="items">a:1:{i:0;s:2:"92";}</PluggedProperty>'
        . '<PluggedProperty Name="container_mode">CONTAINER_CURRENT_RECURSIVE</PluggedProperty>'
        . '</Plugged></PageContent>'
        // Tabs: the caption is serialised after the content, which is the case the extractor has
        // to reorder.
        . '<PageContent><Tabs Type="HorizontalAccordion" Behavior="FirstOpen">'
        . '<Tab PCID="tab1"><PageContent><Paragraph Language="de">'
        . 'Der Teig ruht kuehl.</Paragraph></PageContent><TabCaption>Teigfuehrung</TabCaption></Tab>'
        . '<Tab PCID="tab2"><PageContent><Paragraph Language="de">'
        . 'Der Ofen wird vorgeheizt.</Paragraph></PageContent><TabCaption>Ofenfuehrung</TabCaption></Tab>'
        . '</Tabs></PageContent>'
        // Table: title and caption are indexed, the screen reader summary is not.
        . '<PageContent><Table Language="de"><Title>Backzeitentabelle</Title>'
        . '<Caption Align="bottom">Umluftwerte fuer ein Blech</Caption>'
        . '<Summary>Diese Zusammenfassung darf nicht im Index landen</Summary>'
        . '<TableRow><TableData><PageContent><Paragraph Language="de">40 Minuten</Paragraph>'
        . '</PageContent></TableData></TableRow></Table></PageContent>'
        // File list: the name of the attachment, not its id and not its MIME type.
        . '<PageContent><FileList><Title>Arbeitsblaetter</Title>'
        . '<FileItem><Identifier Catalog="ILIAS" Entry="il__file_4711"/>'
        . '<Location Type="LocalFile">Blechbelegung.pdf</Location>'
        . '<Format>application/pdf</Format></FileItem></FileList></PageContent>'
        // Media object: the caption once, although two alias items carry it, plus the alt text.
        . '<PageContent><MediaObject><MediaAlias OriginId="il__mob_4711"/>'
        . '<MediaAliasItem Purpose="Standard"><Caption Align="bottom">Gehprobe nach zwei Stunden'
        . '</Caption><TextRepresentation>Eine Teigschuessel von oben</TextRepresentation>'
        . '</MediaAliasItem>'
        . '<MediaAliasItem Purpose="Fullscreen"><Caption Align="bottom">Gehprobe nach zwei Stunden'
        . '</Caption></MediaAliasItem></MediaObject></PageContent>'
        . $include
        . '</PageObject>';
}

/** The one paragraph a media pool snippet holds. */
function snippetPageXml(): string
{
    return '<PageObject><PageContent><Paragraph Language="de">'
        . 'Hygienehinweis: Arbeitsflaechen vor dem Ausrollen desinfizieren.'
        . '</Paragraph></PageContent></PageObject>';
}

/**
 * An ILIAS learning module with two chapters and three pages.
 *
 * Built because this installation had none, so `lm` was the one type whose split into
 * sub-documents had never run against a real object. It is also the
 * only type whose pages hang in a tree of their own (`lm_tree`), so it is worth having as a
 * fixture beyond that one box.
 *
 * The page rows are written by `ilLMPageObject::create()` itself, so the XML goes in afterwards
 * through `ilLMPage::update()` rather than through the `createFromXML()` the other fixtures use -
 * calling that here would insert a second `page_object` row for the same key.
 *
 * @return array{0: int, 1: int} the module's ref id and how many pages it holds
 */
function createLearningModule(int $parent_ref_id): array
{
    $lm = new ilObjLearningModule();
    $lm->setTitle(LEARNING_MODULE_TITLE);
    $lm->setDescription('Exercises the learning module provider and its page split.');
    $lm_ref = putInRepository($lm, $parent_ref_id);

    // Without a tree of its own the module has no root to hang chapters from, and
    // ilLMObject::putInTree() silently does nothing.
    $lm->createLMTree();
    $lm->setOfflineStatus(false);
    $lm->update();

    $pages = 0;

    foreach (LEARNING_MODULE_PAGES as $chapter_title => $chapter_pages) {
        $chapter = new ilStructureObject($lm);
        $chapter->setTitle($chapter_title);
        $chapter->setLMId($lm->getId());
        $chapter->create();
        ilLMObject::putInTree($chapter, $lm->getId());

        foreach ($chapter_pages as $page_title => $text) {
            $page = new ilLMPageObject($lm);
            $page->setTitle($page_title);
            $page->setLMId($lm->getId());
            $page->create();
            ilLMObject::putInTree($page, $chapter->getId());

            // create() already made the page_object row; this fills it.
            $lm_page = new ilLMPage($page->getId());
            $lm_page->setXMLContent(simplePageXml($text));
            $lm_page->update();

            $pages++;
        }
    }

    return [$lm_ref, $pages];
}

/**
 * A media pool holding one snippet, for the `<ContentInclude>` on the fixture pages.
 *
 * `mep` is deliberately not a harvested type - a media pool is not a destination a user navigates
 * to, and its snippets reach the index through the pages that include them. So this object exists
 * only to give those pages something real to point at, and it must **not** show up in the index
 * itself, which is one of the things the A4 test checks.
 *
 * @return array{0: int, 1: int} the pool's ref id and the snippet's page id
 */
function createMediaPool(int $parent_ref_id): array
{
    $pool = new ilObjMediaPool();
    $pool->setTitle(MEDIA_POOL_TITLE);
    $pool->setDescription('Holds the snippet the fixture pages include. Not indexed itself.');
    $pool_ref = putInRepository($pool, $parent_ref_id);

    // A snippet is a mep_item of type "pg" plus a page carrying its id. The tree entry is what
    // makes it visible in the pool; without it the page exists but the pool shows nothing.
    $item = new ilMediaPoolItem();
    $item->setTitle('Hygienehinweis');
    $item->setType('pg');
    $item->create();

    $pool->insertInTree($item->getId());

    $page = new ilMediaPoolPage();
    $page->setPool($pool);
    writePage($page, $pool->getId(), $item->getId(), snippetPageXml());

    return [$pool_ref, $item->getId()];
}

/** One paragraph, as the minimal valid page a fixture needs. */
function simplePageXml(string $text): string
{
    return '<PageObject><PageContent><Paragraph Language="de">' . $text . '</Paragraph></PageContent></PageObject>';
}

function putInRepository(ilObject $object, int $parent_ref_id): int
{
    $object->create();
    $object->createReference();
    $object->putInTree($parent_ref_id);
    $object->setPermissions($parent_ref_id);

    return $object->getRefId();
}

function writePage(ilPageObject $page, int $parent_id, int $page_id, string $xml): void
{
    $page->setParentId($parent_id);
    $page->setId($page_id);
    $page->setLanguage('-');
    $page->setXMLContent($xml);
    $page->createFromXML();
}

/**
 * A session with one appointment.
 *
 * The appointment is written straight into `event_appointment` rather than through
 * `ilSessionAppointment`, which stores a timed appointment in UTC after converting it from the
 * current user's time zone - here the root account's, which would make the fixture's dates depend
 * on a setting that has nothing to do with the test.
 */
function createSession(
    int $parent_ref_id,
    string $title,
    string $description,
    string $location,
    string $details,
    string $start,
    string $end,
    bool $fullday,
): int {
    global $DIC;

    $session = new ilObjSession();
    $session->setTitle($title);
    $session->setDescription($description);
    $session->setLocation($location);
    $session->setDetails($details);
    $session_ref = putInRepository($session, $parent_ref_id);

    $DIC->database()->insert('event_appointment', [
        'appointment_id' => ['integer', $DIC->database()->nextId('event_appointment')],
        // Not event.event_id: ilObjSession reads its appointments by obj_id.
        'event_id' => ['integer', $session->getId()],
        'e_start' => ['timestamp', $start],
        'e_end' => ['timestamp', $end],
        'fulltime' => ['integer', (int) $fullday],
    ]);

    return $session_ref;
}

/**
 * A blog with two postings: one published, one still a draft.
 *
 * A posting's text is a COPage page whose page id is the posting id, so the page is written the
 * same way every other fixture page is. The draft is made a draft by deactivating that page, which
 * is exactly what ILIAS does.
 */
function createBlog(int $parent_ref_id): int
{
    global $DIC;

    $blog = new ilObjBlog();
    $blog->setTitle(BLOG_TITLE);
    $blog->setDescription('Exercises the blog provider.');
    $blog_ref = putInRepository($blog, $parent_ref_id);

    $published = true;
    foreach (BLOG_POSTINGS as $posting_title => $text) {
        $posting = new ilBlogPosting();
        $posting->setBlogId($blog->getId());
        $posting->setTitle($posting_title);
        $posting->setActive($published);
        // Not create(true): that is import mode, which skips ilPageObject::create() and leaves the
        // posting without the COPage page its text lives in.
        $posting->create();

        $DIC->database()->manipulateF(
            'UPDATE page_object SET content = %s, active = %s'
            . ' WHERE page_id = %s AND parent_type = %s',
            ['text', 'integer', 'integer', 'text'],
            [simplePageXml($text), (int) $published, $posting->getId(), 'blp'],
        );

        $published = false;
    }

    return $blog_ref;
}

/**
 * A learning sequence with an intro page, an extro page and one item to sequence.
 *
 * Both pages are keyed by the object id rather than by an id of their own - see
 * LSOMigratePageIdsIntro in the ILIAS core, which is what set them that way.
 */
function createLearningSequence(int $parent_ref_id): int
{
    global $DIC;

    $lso = new ilObjLearningSequence();
    $lso->setTitle(LSO_TITLE);
    $lso->setDescription('Exercises the learning sequence provider.');
    $lso_ref = putInRepository($lso, $parent_ref_id);

    foreach (['lsoi' => LSO_INTRO, 'lsoe' => LSO_EXTRO] as $parent_type => $text) {
        $DIC->database()->insert('page_object', [
            'page_id' => ['integer', $lso->getId()],
            'parent_id' => ['integer', $lso->getId()],
            'parent_type' => ['text', $parent_type],
            'lang' => ['text', '-'],
            'content' => ['clob', simplePageXml($text)],
            'active' => ['integer', 1],
            'last_change' => ['timestamp', date('Y-m-d H:i:s')],
        ]);
    }

    $DIC->database()->insert('lso_settings', [
        'obj_id' => ['integer', $lso->getId()],
        'abstract' => ['clob', 'Kurzfassung: In drei Schritten zum eigenen Rhabarberkuchen.'],
        'extro' => ['clob', 'Geschafft - viel Erfolg beim Nachbacken.'],
        'gallery' => ['integer', 0],
    ]);

    $step = new ilObjContentPage();
    $step->setTitle('Schritt 1: Teig vorbereiten');
    $step->setDescription('Ein Schritt der Lernsequenz.');
    putInRepository($step, $lso_ref);

    return $lso_ref;
}

/**
 * A forum with one thread and four posts, three of which must never be indexed.
 *
 * The `frm_posts` rows are written directly, because the three invisibility cases *are* the
 * columns being set here and `ilForum::generatePost()` would drive notifications and news along
 * the way, which this fixture does not want.
 *
 * The **post tree** is not optional, though, and leaving it out was a defect in this fixture for
 * as long as it existed: `frm_posts_tree` is what makes a thread openable, and without it
 * `ilForumTopic::getPostRootNode()` throws "Could not find first posting by id" the moment anybody
 * follows a link to the thread. The harvester never noticed - it reads `frm_posts` - so the thread
 * indexed perfectly and could not be opened. Found by clicking the deep link the harvester
 * produces. The tree is therefore built through `ilForum`'s own
 * `addPostTree()` and `insertPostNode()` rather than by writing a nested set by hand.
 */
function createForum(int $parent_ref_id): int
{
    global $DIC;

    $db = $DIC->database();

    $forum = new ilObjForum();
    $forum->setTitle(FORUM_TITLE);
    $forum->setDescription('Exercises the forum provider.');
    $forum_ref = putInRepository($forum, $parent_ref_id);

    $set = $db->queryF('SELECT top_pk FROM frm_data WHERE top_frm_fk = %s', ['integer'], [$forum->getId()]);
    $row = $db->fetchAssoc($set);
    $top_pk = (int) ($row['top_pk'] ?? 0);
    if ($top_pk === 0) {
        exit("The forum did not create its frm_data row; cannot build the fixture.\n");
    }

    $db->manipulateF(
        'UPDATE frm_data SET top_description = %s WHERE top_pk = %s',
        ['text', 'integer'],
        ['In diesem Forum geht es um Backfragen.', $top_pk],
    );

    $thread_id = $db->nextId('frm_threads');
    $db->insert('frm_threads', [
        'thr_pk' => ['integer', $thread_id],
        'thr_top_fk' => ['integer', $top_pk],
        'thr_subject' => ['text', FORUM_THREAD],
        'thr_date' => ['timestamp', date('Y-m-d H:i:s')],
        'thr_num_posts' => ['integer', count(FORUM_POSTS)],
        'thr_author_id' => ['integer', 6],
        'thr_display_user_id' => ['integer', 6],
    ]);

    $forum_api = new ilForum();
    $root_post_id = 0;

    foreach (FORUM_POSTS as [$message, $status, $censored, $activation]) {
        $post_id = $db->nextId('frm_posts');
        $db->insert('frm_posts', [
            'pos_pk' => ['integer', $post_id],
            'pos_top_fk' => ['integer', $top_pk],
            'pos_thr_fk' => ['integer', $thread_id],
            'pos_subject' => ['text', 'Re: ' . FORUM_THREAD],
            'pos_message' => ['clob', $message],
            'pos_date' => ['timestamp', date('Y-m-d H:i:s')],
            'pos_update' => ['timestamp', date('Y-m-d H:i:s')],
            'pos_status' => ['integer', $status],
            'pos_cens' => ['integer', $censored],
            'pos_cens_com' => ['text', $censored ? 'Dieser Beitrag wurde zensiert.' : ''],
            'pos_activation_date' => $activation === null ? ['timestamp', null] : ['timestamp', $activation],
            'pos_usr_alias' => ['text', 'Testautor'],
            'pos_author_id' => ['integer', 6],
            'pos_display_user_id' => ['integer', 6],
        ]);

        if ($root_post_id === 0) {
            $root_post_id = $post_id;
            $forum_api->addPostTree($thread_id, $post_id);
            continue;
        }

        $forum_api->insertPostNode($post_id, $root_post_id, $thread_id);
    }

    return $forum_ref;
}

function createPoll(int $parent_ref_id): int
{
    global $DIC;

    $poll = new ilObjPoll();
    $poll->setTitle(POLL_TITLE);
    $poll->setDescription('Exercises the poll provider.');
    $poll_ref = putInRepository($poll, $parent_ref_id);

    $DIC->database()->manipulateF(
        'UPDATE il_poll SET question = %s WHERE id = %s',
        ['text', 'integer'],
        [POLL_QUESTION, $poll->getId()],
    );

    $position = 0;
    foreach (POLL_ANSWERS as $answer) {
        $DIC->database()->insert('il_poll_answer', [
            'id' => ['integer', $DIC->database()->nextId('il_poll_answer')],
            'poll_id' => ['integer', $poll->getId()],
            'answer' => ['text', $answer],
            'pos' => ['integer', $position += 10],
        ]);
    }

    return $poll_ref;
}

function createSurvey(int $parent_ref_id): int
{
    global $DIC;

    $survey = new ilObjSurvey();
    $survey->setTitle(SURVEY_TITLE);
    $survey->setDescription('Exercises the survey provider.');
    $survey_ref = putInRepository($survey, $parent_ref_id);
    $survey->saveToDb();

    $DIC->database()->manipulateF(
        'UPDATE svy_svy SET introduction = %s, outro = %s WHERE obj_fi = %s',
        ['text', 'text', 'integer'],
        [SURVEY_INTRO, SURVEY_OUTRO, $survey->getId()],
    );

    // A real question, through the real API, so the negative test has something to fail on.
    $question = new SurveyMultipleChoiceQuestion();
    $question->setTitle(SURVEY_QUESTION_TITLE);
    $question->setQuestiontext(SURVEY_QUESTION_TEXT);
    $question->setAuthor('AiConnect Fixture');
    $question->setOwner($DIC->user()->getId());
    $question->setObjId($survey->getId());

    foreach (SURVEY_QUESTION_ANSWERS as $answer) {
        $question->categories->addCategory($answer);
    }

    $question->saveToDb();
    $survey->addQuestion($question->getId());

    return $survey_ref;
}

function createExercise(int $parent_ref_id): int
{
    global $DIC;

    $exercise = new ilObjExercise();
    $exercise->setTitle(EXERCISE_TITLE);
    $exercise->setDescription('Exercises the exercise provider.');
    $exercise->setInstruction('Bitte reichen Sie zwei Aufgaben ein.');
    $exercise_ref = putInRepository($exercise, $parent_ref_id);

    // ilObjExercise::create() does not write exc_data; saveData() is what inserts that row, so
    // without this the exercise's own instruction would never exist to be indexed.
    $exercise->saveData();

    $order = 0;
    foreach (EXERCISE_ASSIGNMENTS as $title => $instruction) {
        $DIC->database()->insert('exc_assignment', [
            'id' => ['integer', $DIC->database()->nextId('exc_assignment')],
            'exc_id' => ['integer', $exercise->getId()],
            'title' => ['text', $title],
            'instruction' => ['clob', $instruction],
            'order_nr' => ['integer', ++$order],
            'type' => ['integer', 1],
        ]);
    }

    return $exercise_ref;
}

function createBookingPool(int $parent_ref_id): int
{
    global $DIC;

    $pool = new ilObjBookingPool();
    $pool->setTitle(BOOKING_TITLE);
    $pool->setDescription('Exercises the booking pool provider.');
    $pool_ref = putInRepository($pool, $parent_ref_id);

    $schedule_id = $DIC->database()->nextId('booking_schedule');
    $DIC->database()->insert('booking_schedule', [
        'booking_schedule_id' => ['integer', $schedule_id],
        'title' => ['text', 'Werktags vormittags'],
        'pool_id' => ['integer', $pool->getId()],
        'schedule_type' => ['text', 'time_period'],
    ]);

    foreach (BOOKING_OBJECTS as $title => $description) {
        $DIC->database()->insert('booking_object', [
            'booking_object_id' => ['integer', $DIC->database()->nextId('booking_object')],
            'title' => ['text', $title],
            'description' => ['text', $description],
            'pool_id' => ['integer', $pool->getId()],
            'schedule_id' => ['integer', $schedule_id],
            'nr_items' => ['integer', 1],
        ]);
    }

    return $pool_ref;
}

/**
 * A study programme with two sub-programmes, one of them still a draft.
 */
function createStudyProgramme(int $parent_ref_id): int
{
    global $DIC;

    $programme = new ilObjStudyProgramme();
    $programme->setTitle(PROGRAMME_TITLE);
    $programme->setDescription('Exercises the study programme provider.');
    $programme_ref = putInRepository($programme, $parent_ref_id);
    programmeSettings($programme->getId(), 0, 20);

    foreach (PROGRAMME_MODULES as $title => [$points, $status]) {
        $module = new ilObjStudyProgramme();
        $module->setTitle($title);
        $module->setDescription('Ein Modul des Studienprogramms.');
        putInRepository($module, $programme_ref);
        programmeSettings($module->getId(), $points, $status);
    }

    return $programme_ref;
}

function programmeSettings(int $obj_id, int $points, int $status): void
{
    global $DIC;

    // ilObjStudyProgramme::create() writes its own row, so this updates rather than inserts.
    $DIC->database()->manipulateF(
        'UPDATE prg_settings SET points = %s, status = %s WHERE obj_id = %s',
        ['integer', 'integer', 'integer'],
        [$points, $status, $obj_id],
    );
}

/**
 * A data collection with two tables: one ordinary, one with view_own_records_perm set.
 *
 * The second table exists so the test can show that its records stay out of the index while its
 * name and columns still appear - the distinction the provider is built around.
 */
function createDataCollection(int $parent_ref_id): int
{
    $collection = new ilObjDataCollection();
    $collection->setTitle(DCL_TITLE);
    $collection->setDescription('Exercises the data collection provider.');
    $collection_ref = putInRepository($collection, $parent_ref_id);

    // ilObjDataCollection::create() adds a default table whose title is a language key resolved at
    // display time; on the command line no language is loaded and it ends up literally called
    // "-dcl_title_standard-". Renaming it keeps the fixture readable and out of the assertions.
    global $DIC;
    $DIC->database()->manipulateF(
        'UPDATE il_dcl_table SET title = %s WHERE obj_id = %s',
        ['text', 'integer'],
        ['Standardtabelle', $collection->getId()],
    );

    dclTable($collection->getId(), 'Ansprechpartner', false, DCL_RECORDS);
    dclTable($collection->getId(), 'Nur eigene Eintraege', true, DCL_OWN_RECORDS);

    return $collection_ref;
}

/**
 * @param array<int, array<string, string>> $records
 */
function dclTable(int $obj_id, string $title, bool $own_records_only, array $records): void
{
    global $DIC;

    $table = new ilDclTable();
    $table->setObjId($obj_id);
    $table->setTitle($title);
    $table->setIsVisible(true);
    $table->setViewOwnRecordsPerm($own_records_only);
    $table->doCreate();

    $fields = [];
    foreach (array_keys($records[0]) as $field_title) {
        $field = new ilDclTextFieldModel();
        $field->setTableId($table->getId());
        $field->setTitle($field_title);
        $field->setDatatypeId(ilDclDatatype::INPUTFORMAT_TEXT);
        $field->doCreate();
        $fields[$field_title] = $field;
    }

    foreach ($records as $values) {
        // doCreate() writes these straight into the insert, so every one of them has to be set:
        // an unset owner arrives as null and ilDB refuses to quote it as an integer.
        $record = new ilDclBaseRecordModel();
        $record->setTableId($table->getId());
        $record->setOwner((int) $DIC->user()->getId());
        $record->setLastEditBy((int) $DIC->user()->getId());
        $record->setCreateDate(new ilDateTime(time(), IL_CAL_UNIX));
        $record->setLastUpdate(new ilDateTime(time(), IL_CAL_UNIX));
        $record->doCreate();

        foreach ($values as $field_title => $value) {
            $record_field = ilDclCache::getRecordFieldCache($record, $fields[$field_title]);
            $record_field->setValue($value);
            $record_field->doUpdate();
        }
    }

    giveTableViewADetailedView($table->getId());
}

/**
 * Puts one paragraph into the table view's detailed view page.
 *
 * Without it a record has no page to be opened on, and the deep link the harvester builds would
 * land on *permission_denied* - `ilDclDetailedViewDefinition::isActive()` is false while the page
 * carries no enabled content element, which is its state until an author builds one. The provider
 * knows this and simply omits the link in that case, so the fixture needs a table view on **both**
 * sides of the question: this one has a detailed view, and the data collections an installation
 * already has (whose views are empty) are the other case.
 *
 * The page row itself is created with the table view, so its content is replaced rather than
 * inserted. One paragraph is all `isActive()` asks for; a realistic detailed view would arrange
 * the field placeholders, which is an author's job and not a fixture's.
 */
function giveTableViewADetailedView(int $table_id): void
{
    global $DIC;

    $view = ilDclTableView::where(['table_id' => $table_id])->orderBy('id')->first();
    if (!$view instanceof ilDclTableView) {
        return;
    }

    $DIC->database()->manipulateF(
        'UPDATE page_object SET content = %s, last_change = %s'
        . ' WHERE parent_type = %s AND page_id = %s',
        ['clob', 'timestamp', 'text', 'integer'],
        [
            '<PageObject><PageContent PCID="dcldetail"><Paragraph Language="de">'
            . 'Detailansicht des Datensatzes.</Paragraph></PageContent></PageObject>',
            date('Y-m-d H:i:s'),
            ilDclDetailedViewDefinition::PARENT_TYPE,
            $view->getId(),
        ],
    );
}

/**
 * A test carrying its "answer key" on a COPage page under the parent type `tst`.
 *
 * In this ILIAS version the test's introduction *is* such a page - `tst_tests` has no
 * `introduction` column any more, only `introduction_page_id` - which is exactly the trap the plan
 * names: `tst` is a COPage parent type, so `getPageContent()` would fetch it happily if any
 * provider ever asked it to.
 *
 * The questions themselves are not built. No provider queries `qpl_questions` at all, so a question
 * would exercise nothing this page does not.
 */
function createTest(int $parent_ref_id): int
{
    $test = new ilObjTest();
    $test->setTitle(TEST_TITLE);
    $test->setDescription('Exercises the metadata-only provider.');
    $test_ref = putInRepository($test, $parent_ref_id);

    writeStandalonePage($test->getId(), 'tst', SECRET_TEST_PAGE);

    return $test_ref;
}

function createQuestionPool(int $parent_ref_id): int
{
    $pool = new ilObjQuestionPool();
    $pool->setTitle(QUESTION_POOL_TITLE);
    $pool->setDescription('Exercises the metadata-only provider.');
    $pool_ref = putInRepository($pool, $parent_ref_id);

    writeStandalonePage($pool->getId(), 'qpl', SECRET_POOL_PAGE);

    return $pool_ref;
}

function createChatroom(int $parent_ref_id): int
{
    global $DIC;

    $db = $DIC->database();

    $chatroom = new ilObjChatroom();
    $chatroom->setTitle(CHATROOM_TITLE);
    $chatroom->setDescription('Exercises the metadata-only provider.');
    $chatroom_ref = putInRepository($chatroom, $parent_ref_id);

    $row = $db->fetchAssoc($db->queryF(
        'SELECT room_id FROM chatroom_settings WHERE object_id = %s',
        ['integer'],
        [$chatroom->getId()],
    ));

    $room_id = (int) ($row['room_id'] ?? 0);
    if ($room_id === 0) {
        // Not every ILIAS version creates the room row with the object; the history needs one, and
        // a chat message that exists nowhere would make the negative test vacuous.
        $room_id = $db->nextId('chatroom_settings');
        $db->insert('chatroom_settings', [
            'room_id' => ['integer', $room_id],
            'object_id' => ['integer', $chatroom->getId()],
            'room_type' => ['text', 'repository'],
            'enable_history' => ['integer', 1],
        ]);
    }

    $db->insert('chatroom_history', [
        'hist_id' => ['integer', $db->nextId('chatroom_history')],
        'room_id' => ['integer', $room_id],
        'message' => ['text', SECRET_CHAT_MESSAGE],
        'timestamp' => ['integer', time()],
    ]);

    return $chatroom_ref;
}

/**
 * Writes a COPage page for an object that has no page editor in this fixture, keyed the way ILIAS
 * keys it: page id and parent id are both the object id.
 */
function writeStandalonePage(int $obj_id, string $parent_type, string $text): void
{
    global $DIC;

    $DIC->database()->insert('page_object', [
        'page_id' => ['integer', $obj_id],
        'parent_id' => ['integer', $obj_id],
        'parent_type' => ['text', $parent_type],
        'lang' => ['text', '-'],
        'content' => ['clob', simplePageXml($text)],
        'active' => ['integer', 1],
        'last_change' => ['timestamp', date('Y-m-d H:i:s')],
    ]);
}

/**
 * A file object holding a real `.docx`, so the whole path can be exercised: upload, detection,
 * extraction, indexing, search.
 *
 * The document is written here rather than checked in, for the same reason the unit test writes its
 * own: a `.docx` is a ZIP with one XML entry, and building it in code keeps what it contains in
 * plain sight.
 */
function createWordFile(int $parent_ref_id): int
{
    $path = sys_get_temp_dir() . '/aiconnect-fixture.docx';

    $body = '';
    foreach (DOCX_PARAGRAPHS as [$text, $style]) {
        $properties = $style === null ? '' : '<w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>';
        $body .= '<w:p>' . $properties . '<w:r><w:t xml:space="preserve">'
            . htmlspecialchars($text, ENT_XML1) . '</w:t></w:r></w:p>';
    }

    $archive = new ZipArchive();
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $archive->addFromString('[Content_Types].xml', '<Types/>');
    $archive->addFromString(
        'word/document.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:body>' . $body . '</w:body></w:document>',
    );
    $archive->close();

    $file = new ilObjFile();
    $file->setTitle(DOCX_TITLE);
    $file->setFileName(DOCX_TITLE);
    $file->setDescription('Exercises the Word extraction in FileContentProvider.');
    $file_ref = putInRepository($file, $parent_ref_id);

    $stream = \ILIAS\Filesystem\Stream\Streams::ofResource(fopen($path, 'rb'));
    $file->appendStream($stream, DOCX_TITLE);
    $file->update();

    @unlink($path);

    return $file_ref;
}

/**
 * One repository object for every **active repository object plugin**.
 *
 * `PluginObjectContentProvider` can only be exercised against a type that does not exist until a
 * plugin is installed and activated. So this builder has nothing to build on an installation
 * without one, and says so rather than failing: the plugin list is a property of the installation,
 * not of the fixture.
 *
 * The object class is resolved the way ILIAS resolves it itself, through
 * `ilObjectDefinition::getClassName()`, so this works for whichever plugin an installation happens
 * to have rather than only for the one that was installed when it was written. Creation is the same
 * four calls `ilObjectPluginGUI::afterSave()` makes - a plugin object is an `ilObject2` and needs
 * nothing special.
 *
 * The description carries a word that occurs nowhere else in the fixtures, because what the
 * fallback indexes for a plugin without pages is exactly the object header - so the search test has
 * to have something in that header to search for.
 *
 * @return array<string, int> plugin type => ref id
 */
function createPluginObjects(int $parent_ref_id): array
{
    global $DIC;

    $created = [];

    foreach ($DIC['component.repository']->getPluginSlotById('robj')->getActivePlugins() as $plugin_info) {
        $type = $plugin_info->getId();
        $class = 'ilObj' . $DIC['objDefinition']->getClassName($type);

        if (!class_exists($class)) {
            printf("WARNING plugin %s: no object class %s\n", $type, $class);
            continue;
        }

        $object = new $class();
        $object->setTitle(sprintf('%s %s', PLUGIN_OBJECT_TITLE_PREFIX, $plugin_info->getName()));
        $object->setDescription(PLUGIN_OBJECT_DESCRIPTION);

        $created[$type] = putInRepository($object, $parent_ref_id);
    }

    if ($created === []) {
        print("no active repository object plugin - nothing to build for milestone P\n");
    }

    return $created;
}

function findFixtureFolder(): ?int
{
    global $DIC;

    $set = $DIC->database()->queryF(
        'SELECT r.ref_id FROM object_data d JOIN object_reference r ON r.obj_id = d.obj_id'
        . ' WHERE d.type = %s AND d.title = %s AND r.deleted IS NULL',
        ['text', 'text'],
        ['fold', FOLDER_TITLE],
    );

    $row = $DIC->database()->fetchAssoc($set);

    return $row ? (int) $row['ref_id'] : null;
}

/**
 * The ref id of one fixture object, by type and title.
 */
function findFixtureObject(string $type, string $title): ?int
{
    global $DIC;

    $set = $DIC->database()->queryF(
        'SELECT r.ref_id FROM object_data d JOIN object_reference r ON r.obj_id = d.obj_id'
        . ' WHERE d.type = %s AND d.title = %s AND r.deleted IS NULL',
        ['text', 'text'],
        [$type, $title],
    );

    $row = $DIC->database()->fetchAssoc($set);

    return $row ? (int) $row['ref_id'] : null;
}

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'show';

switch ($command) {
    case 'create':
        if (findFixtureFolder() !== null) {
            exit("The fixtures already exist. Run \"remove\" first, or \"show\" to see them.\n");
        }

        $parent_ref_id = (int) ($arguments[0] ?? ROOT_FOLDER_ID);

        $folder = new ilObjFolder();
        $folder->setTitle(FOLDER_TITLE);
        $folder->setDescription('Fixtures for the AiConnect harvester tests. Safe to delete.');
        $folder_ref = putInRepository($folder, $parent_ref_id);

        // The media pool first: the pages below include one of its snippets, so its page id has to
        // exist before their XML is written.
        [$media_pool_ref, $snippet_page_id] = createMediaPool($folder_ref);

        // The folder gets the rich page, under the COPage parent type every container shares.
        writePage(
            new ilContainerPage(),
            $folder->getId(),
            $folder->getId(),
            fixturePageXml($parent_ref_id, $snippet_page_id),
        );

        $group = new ilObjGroup();
        $group->setTitle(GROUP_TITLE);
        $group->setDescription('Exercises the container provider for grp.');
        $group_ref = putInRepository($group, $folder_ref);

        $page_object = new ilObjContentPage();
        $page_object->setTitle(PAGE_TITLE);
        $page_object->setDescription('Exercises the page extractor for copa.');
        $page_ref = putInRepository($page_object, $folder_ref);
        writePage(
            new ilContentPagePage(),
            $page_object->getId(),
            $page_object->getId(),
            fixturePageXml($parent_ref_id, $snippet_page_id),
        );

        $hidden = new ilObjContentPage();
        $hidden->setTitle(HIDDEN_PAGE_TITLE);
        $hidden->setDescription('Its page is deactivated and must contribute nothing.');
        $hidden_ref = putInRepository($hidden, $folder_ref);
        writePage(
            new ilContentPagePage(),
            $hidden->getId(),
            $hidden->getId(),
            fixturePageXml($parent_ref_id, $snippet_page_id),
        );

        // Deactivate that one page. ilPageObject writes `active` on update, so it is set directly
        // rather than through a round trip that would also rewrite the content.
        $DIC->database()->manipulateF(
            'UPDATE page_object SET active = %s WHERE page_id = %s AND parent_type = %s',
            ['integer', 'integer', 'text'],
            [0, $hidden->getId(), 'copa'],
        );

        // A wiki: its own introduction plus three pages, so the provider has titles to turn into
        // headings and more than one page to concatenate.
        $wiki = new ilObjWiki();
        $wiki->setTitle(WIKI_TITLE);
        $wiki->setDescription('Exercises the wiki provider.');
        $wiki->setStartPage('Startseite');
        $wiki->setIntroduction('<p>Eine kurze <b>Einleitung</b> zum Testwiki.</p>');
        $wiki->setOnline(true);
        $wiki_ref = putInRepository($wiki, $folder_ref);

        foreach (WIKI_PAGES as $wiki_page_title => $text) {
            // The start page already exists, created by ilObjWiki::create().
            $page_id = ilWikiPage::getPageIdForTitle($wiki->getId(), $wiki_page_title)
                ?? $wiki->createWikiPage($wiki_page_title)->getId();

            // Re-read the page rather than using the object create() just returned: that one has
            // already built its DOM from the empty page, and ilPageObject::update() serialises the
            // DOM, not whatever setXMLContent() was handed afterwards.
            $wiki_page = new ilWikiPage($page_id);
            $wiki_page->setXMLContent(simplePageXml($text));
            $wiki_page->update();
        }

        // A glossary: three terms, each with a definition page keyed by the term id.
        $glossary = new ilObjGlossary();
        $glossary->setTitle(GLOSSARY_TITLE);
        $glossary->setDescription('Exercises the glossary provider.');
        $glossary->setOnline(true);
        $glossary_ref = putInRepository($glossary, $folder_ref);

        foreach (GLOSSARY_TERMS as $term_text => $definition) {
            $term = new ilGlossaryTerm();
            $term->setGlossaryId($glossary->getId());
            $term->setTerm($term_text);
            $term->setLanguage('de');
            // create() makes the definition page itself, keyed by the term id - so the page is
            // filled here rather than created a second time.
            $term->create();

            $definition_page = new ilGlossaryDefPage($term->getId());
            $definition_page->setXMLContent(simplePageXml($definition));
            $definition_page->update();
        }

        // A web link object: three items, of which only two may ever reach the index.
        $web_link = new ilObjLinkResource();
        $web_link->setTitle(WEB_LINK_TITLE);
        $web_link->setDescription('Exercises the web link provider.');
        $web_link_ref = putInRepository($web_link, $folder_ref);

        // A new web link object is offline until somebody publishes it. The harvester indexes
        // offline objects on purpose, so leaving it that way would
        // quietly turn this fixture into a test of that instead of a test of the link list.
        // ilObject::setOfflineStatus() is deprecated in ILIAS 11 and only changes an in-memory
        // property; the online flag is its own stored object property now, and it needs the
        // object to exist, so this comes after create().
        $web_link_properties = $web_link->getObjectProperties();
        $web_link_properties->storePropertyIsOnline(
            $web_link_properties->getPropertyIsOnline()->withOnline(),
        );

        $link_repository = new ilWebLinkDatabaseRepository($web_link->getId());
        foreach (WEB_LINKS as $link_title => [$link_description, $target, $internal, $active]) {
            $link_repository->createItem(new ilWebLinkDraftItem(
                $internal,
                $link_title,
                $link_description,
                // An internal target is "<type>|<ref_id>", which is only known once the folder
                // exists - hence the placeholder in the table above.
                $internal ? 'fold|' . $folder_ref : $target,
                $active,
                [],
            ));
        }

        // Two sessions: one with a time of day, one full-day and without a title of its own, which
        // is the case where the provider has to invent a heading from the date.
        $session_ref = createSession(
            $folder_ref,
            SESSION_TITLE,
            'Exercises the session provider.',
            'Backstube, Raum 2',
            'Wir backen einen Rhabarberkuchen und ueben die Baiserhaube.',
            '2026-09-15 08:00:00',
            '2026-09-15 10:30:00',
            false,
        );

        $fullday_session_ref = createSession(
            $folder_ref,
            SESSION_FULLDAY_TITLE,
            'A session without a title of its own.',
            'Lehrkueche',
            'Ganztaegiger Workshop zum Blindbacken.',
            '2026-09-17 00:00:00',
            '2026-09-17 00:00:00',
            true,
        );

        $tier2 = [];
        foreach ([
            'blog' => 'createBlog',
            'lso' => 'createLearningSequence',
            'frm' => 'createForum',
            'poll' => 'createPoll',
            'svy' => 'createSurvey',
            'exc' => 'createExercise',
            'book' => 'createBookingPool',
            'prg' => 'createStudyProgramme',
            'dcl' => 'createDataCollection',
            'tst' => 'createTest',
            'qpl' => 'createQuestionPool',
            'chtr' => 'createChatroom',
            'docx' => 'createWordFile',
        ] as $tier2_type => $builder) {
            printf("building %s ...\n", $tier2_type);
            $tier2[$tier2_type] = $builder($folder_ref);
        }

        printf("folder   ref %d  %s\n", $folder_ref, FOLDER_TITLE);
        printf("group    ref %d  %s\n", $group_ref, GROUP_TITLE);
        printf("wiki     ref %d  %s (%d pages)\n", $wiki_ref, WIKI_TITLE, count(WIKI_PAGES));
        printf("glo      ref %d  %s (%d terms)\n", $glossary_ref, GLOSSARY_TITLE, count(GLOSSARY_TERMS));
        printf("copa     ref %d  %s\n", $page_ref, PAGE_TITLE);
        printf("copa     ref %d  %s (page deactivated)\n", $hidden_ref, HIDDEN_PAGE_TITLE);
        printf(
            "mep      ref %d  %s (snippet page %d, included by the pages above; not indexed itself)\n",
            $media_pool_ref,
            MEDIA_POOL_TITLE,
            $snippet_page_id,
        );
        [$lm_ref, $lm_pages] = createLearningModule($folder_ref);
        printf("lm       ref %d  %s (%d pages in 2 chapters)\n", $lm_ref, LEARNING_MODULE_TITLE, $lm_pages);
        printf("webr     ref %d  %s (%d links, one inactive)\n", $web_link_ref, WEB_LINK_TITLE, count(WEB_LINKS));
        printf("sess     ref %d  %s\n", $session_ref, SESSION_TITLE);
        printf("sess     ref %d  (no title, full day)\n", $fullday_session_ref);
        foreach ($tier2 as $tier2_type => $tier2_ref) {
            printf("%-8s ref %d\n", $tier2_type, $tier2_ref);
        }
        foreach (createPluginObjects($folder_ref) as $plugin_type => $plugin_ref) {
            printf("%-8s ref %d  (repository object plugin)\n", $plugin_type, $plugin_ref);
        }
        break;

    case 'lm':
        // Standalone for the same reason `a4` and `plugins` are: this installation's fixtures were
        // built before the learning module was part of them, and rebuilding all of them to gain
        // one object would re-embed fifty and throw away the large wiki.
        $folder_ref = findFixtureFolder();
        if ($folder_ref === null) {
            exit("No fixtures. Run \"create\".\n");
        }

        if (findFixtureObject('lm', LEARNING_MODULE_TITLE) !== null) {
            exit("The learning module already exists. \"remove\" and \"create\" to rebuild it.\n");
        }

        [$lm_ref, $lm_pages] = createLearningModule($folder_ref);
        printf("lm       ref %d  %s (%d pages in 2 chapters)\n", $lm_ref, LEARNING_MODULE_TITLE, $lm_pages);
        break;

    case 'a4':
        // Same reasoning as "plugins": these elements were added to the fixture page after the
        // fixtures were built, and rebuilding all of them to get five more lines of page XML
        // would re-embed fifty objects and throw away the large wiki.
        $folder_ref = findFixtureFolder();
        if ($folder_ref === null) {
            exit("No fixtures. Run \"create\".\n");
        }

        $media_pool_ref = findFixtureObject('mep', MEDIA_POOL_TITLE);
        if ($media_pool_ref === null) {
            [$media_pool_ref, $snippet_page_id] = createMediaPool($folder_ref);
            printf("mep      ref %d  %s (snippet page %d)\n", $media_pool_ref, MEDIA_POOL_TITLE, $snippet_page_id);
        } else {
            $pool = new ilObjMediaPool(ilObject::_lookupObjectId($media_pool_ref), false);
            $snippet_page_id = (int) ($pool->getPoolTree()->getChilds($pool->getPoolTree()->getRootId())[0]['child'] ?? 0);
            printf("mep      ref %d  %s (snippet page %d, reused)\n", $media_pool_ref, MEDIA_POOL_TITLE, $snippet_page_id);
        }

        $folder_obj_id = ilObject::_lookupObjectId($folder_ref);
        $rewritten = [['cont', $folder_obj_id, new ilContainerPage()]];

        foreach ([PAGE_TITLE, HIDDEN_PAGE_TITLE] as $copa_title) {
            $copa_ref = findFixtureObject('copa', $copa_title);
            if ($copa_ref !== null) {
                $rewritten[] = ['copa', ilObject::_lookupObjectId($copa_ref), new ilContentPagePage()];
            }
        }

        foreach ($rewritten as [$parent_type, $obj_id, $page]) {
            // The page already exists, so its XML is replaced in place: createFromXML() would
            // insert a second row for the same key.
            $DIC->database()->manipulateF(
                'UPDATE page_object SET content = %s, last_change = %s WHERE page_id = %s AND parent_type = %s',
                ['clob', 'timestamp', 'integer', 'text'],
                [fixturePageXml($folder_ref, $snippet_page_id), date('Y-m-d H:i:s'), $obj_id, $parent_type],
            );

            printf("%-8s obj %d  page rewritten with the A4 elements\n", $parent_type, $obj_id);
        }

        break;

    case 'plugins':
        $folder_ref = findFixtureFolder();
        if ($folder_ref === null) {
            exit("No fixtures. Run \"create\".\n");
        }

        foreach (createPluginObjects($folder_ref) as $plugin_type => $plugin_ref) {
            printf("%-8s ref %d  (repository object plugin)\n", $plugin_type, $plugin_ref);
        }
        break;

    case 'large':
        $folder_ref = findFixtureFolder();
        if ($folder_ref === null) {
            exit("No fixtures. Run \"create\".\n");
        }

        $pages = (int) ($arguments[0] ?? LARGE_WIKI_PAGES);
        $terms = (int) ($arguments[1] ?? LARGE_GLOSSARY_TERMS);

        [$large_wiki_ref, $large_glossary_ref] = createLargeWikiAndGlossary($folder_ref, $pages, $terms);

        printf("wiki     ref %d  %s (%d pages)\n", $large_wiki_ref, LARGE_WIKI_TITLE, $pages);
        printf("glo      ref %d  %s (%d terms)\n", $large_glossary_ref, LARGE_GLOSSARY_TITLE, $terms);
        printf(
            "markers  first %s, last %s - search for both to see where max_content_chars cut\n",
            largeMarker(0),
            largeMarker(max($pages, $terms) - 1),
        );
        break;

    case 'show':
        $folder_ref = findFixtureFolder();
        if ($folder_ref === null) {
            exit("No fixtures. Run \"create\".\n");
        }

        printf("folder   ref %d  %s\n", $folder_ref, FOLDER_TITLE);
        foreach ($DIC->repositoryTree()->getSubTree($DIC->repositoryTree()->getNodeData($folder_ref)) as $node) {
            if ((int) $node['ref_id'] === $folder_ref) {
                continue;
            }
            printf("  %-6s ref %d  %s\n", $node['type'], $node['ref_id'], $node['title']);
        }
        break;

    case 'remove':
        $folder_ref = findFixtureFolder();
        if ($folder_ref === null) {
            exit("No fixtures to remove.\n");
        }

        $tree = $DIC->repositoryTree();
        $nodes = $tree->getSubTree($tree->getNodeData($folder_ref));

        // Deepest first, so a container is never deleted before its contents.
        usort($nodes, static fn(array $a, array $b): int => (int) $b['depth'] <=> (int) $a['depth']);

        foreach ($nodes as $node) {
            $object = ilObjectFactory::getInstanceByRefId((int) $node['ref_id'], false);
            if ($object === null) {
                continue;
            }

            // One object that cannot delete itself - a half-built fixture from a failed run, say -
            // must not leave the rest of the subtree behind. The tree entry goes either way, so a
            // repeated "remove" always terminates.
            try {
                $object->delete();
            } catch (Throwable $e) {
                printf("WARNING %-6s ref %d  %s\n", $node['type'], $node['ref_id'], $e->getMessage());
            }

            ilTree::_removeEntry($tree->getTreeId(), (int) $node['ref_id']);
            printf("deleted %-6s ref %d  %s\n", $node['type'], $node['ref_id'], $node['title']);
        }
        break;

    default:
        printf("Unknown command \"%s\". See the comment at the top of this file.\n", $command);
        exit(1);
}
