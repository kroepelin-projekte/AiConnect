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
 * Shows what a content provider actually contributes for a given object, without indexing anything.
 *
 * The harvester's providers can only be exercised against a live installation - they read ILIAS
 * objects, COPage pages and RBAC - so this is the counterpart to the unit tests that cover the
 * parts which are pure (PageXmlTextExtractor, TrigramSparseVectorizer). It writes nothing: no
 * embeddings, no Qdrant, no index table.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/content_provider.php <command>
 *
 * Commands:
 *
 *   types                      which object types have a provider registered, and how many objects
 *                              of each type the harvester would walk
 *   plugins                    every active repository object plugin: its type, its name as the
 *                              plugin's own language file gives it, which provider the harvester
 *                              resolves for it, whether it registered a COPage page type (which is
 *                              the only way content of its own reaches the index) and whether its
 *                              type is in the harvested catalogue
 *   dump [--parts] <ref_id> …  run the provider for each ref id and print every document it
 *                              produces, with its hash and the roles that were resolved. Since
 *                              sub-documents a wiki, a glossary and a learning module produce one
 *                              document per page or term on top of the object's own - `--parts`
 *                              lists them with their deep links but without their text, which is
 *                              the only readable way to look at a three-hundred-page wiki
 *   pages [<parent_type>]      every COPage page of that parent type (default: all), with the
 *                              number of characters the extractor gets out of it. The quick way to
 *                              see whether a page contributes anything at all, and the way to spot
 *                              pages whose XML cannot be parsed
 *   orphans                    every ref id the vector store holds, with what ILIAS still thinks of
 *                              it - live, in the trash, or purged - plus the same count for the
 *                              index state table. Nothing removes either when an object is purged,
 *                              so this is how the leftovers are found
 */

use AiConnect\DataHarvester\ProvidesSubDocuments;
use AiConnect\DataHarvester\Config;
use AiConnect\DataHarvester\ContainerContentProvider;
use AiConnect\DataHarvester\ContentPageContentProvider;
use AiConnect\DataHarvester\ContentProviderResolver;
use AiConnect\DataHarvester\FileContentProvider;
use AiConnect\DataHarvester\GlossaryContentProvider;
use AiConnect\DataHarvester\HarvestableTypes;
use AiConnect\DataHarvester\LearningModuleContentProvider;
use AiConnect\DataHarvester\PageXmlTextExtractor;
use AiConnect\DataHarvester\ScormContentProvider;
use AiConnect\DataHarvester\SessionContentProvider;
use AiConnect\DataHarvester\BlogContentProvider;
use AiConnect\DataHarvester\LearningSequenceContentProvider;
use AiConnect\DataHarvester\ForumContentProvider;
use AiConnect\DataHarvester\DataCollectionContentProvider;
use AiConnect\DataHarvester\ExerciseContentProvider;
use AiConnect\DataHarvester\BookingPoolContentProvider;
use AiConnect\DataHarvester\StudyProgrammeContentProvider;
use AiConnect\DataHarvester\PollContentProvider;
use AiConnect\DataHarvester\SurveyContentProvider;
use AiConnect\DataHarvester\MetadataOnlyContentProvider;
use AiConnect\DataHarvester\PluginObjectContentProvider;
use AiConnect\DataHarvester\PluginObjectTypes;
use AiConnect\DataHarvester\WebLinkContentProvider;
use AiConnect\DataHarvester\WikiContentProvider;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

// See the same comment in hybrid_search.php: ILIAS only defines this while answering an HTTP
// request, and every provider builds a goto link through the static_url service, which reads it.
if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', rtrim((string) $DIC['ilIliasIniFile']->readVariable('server', 'http_path'), '/'));
}

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'types';

$plugin_object_types = new PluginObjectTypes($DIC, ilAiConnectPlugin::getLogger());

$resolver = new ContentProviderResolver([
    new ContainerContentProvider(),
    new ContentPageContentProvider(),
    new WikiContentProvider(),
    new GlossaryContentProvider(),
    new WebLinkContentProvider(),
    new SessionContentProvider(),
    new BlogContentProvider(),
    new LearningSequenceContentProvider(),
    new ForumContentProvider(),
    new DataCollectionContentProvider(),
    new ExerciseContentProvider(),
    new BookingPoolContentProvider(),
    new StudyProgrammeContentProvider(),
    new PollContentProvider(),
    new SurveyContentProvider(),
    new MetadataOnlyContentProvider(),
    new ScormContentProvider(),
    new FileContentProvider(),
    new LearningModuleContentProvider(),
    new PluginObjectContentProvider(),
]);

$db = $DIC->database();

switch ($command) {
    case 'types':
        $harvestable_types = new HarvestableTypes(ilAiConnectPlugin::getSettings());
        $selected = $harvestable_types->selected();

        printf(
            "selection: %s\n\n",
            $harvestable_types->isConfigured()
                ? 'configured in the plugin administration'
                : 'never configured - the harvester walks every type below',
        );

        foreach ($harvestable_types->catalogue() as $type) {
            $set = $db->queryF(
                // Offline objects are counted: the harvester indexes them too, and a report that
                // silently left them out would not describe what the harvester actually walks.
                "SELECT COUNT(*) AS n FROM object_data d"
                . " JOIN object_reference r ON d.obj_id = r.obj_id AND r.deleted IS NULL"
                . " WHERE d.type = %s",
                ['text'],
                [$type],
            );
            $row = $db->fetchAssoc($set);

            // A type that is not selected is not only skipped - the sweep removes whatever is
            // still indexed under it, so the marker is worth reading before a cron run.
            printf(
                "%-3s %-6s %4d object(s)\n",
                in_array($type, $selected, true) ? '[x]' : '[ ]',
                $type,
                (int) ($row['n'] ?? 0),
            );
        }
        break;

    case 'plugins':
        $active_plugins = iterator_to_array(
            $DIC['component.repository']->getPluginSlotById('robj')->getActivePlugins(),
            false,
        );

        if ($active_plugins === []) {
            exit("No active repository object plugin. Nothing of milestone P can be exercised here.\n");
        }

        // Which plugin types registered a COPage parent type: the one thing a plugin object can
        // contribute beyond its object row, and it needs no cooperation at all.
        $page_parent_types = [];
        $set = $DIC->database()->query('SELECT parent_type FROM copg_pobj_def');
        while ($row = $DIC->database()->fetchAssoc($set)) {
            $page_parent_types[(string) $row['parent_type']] = (string) $row['parent_type'];
        }

        foreach ($active_plugins as $plugin_info) {
            $type = $plugin_info->getId();

            try {
                $plugin = $DIC['component.factory']->getPlugin($type);
            } catch (\Throwable $e) {
                printf("%-6s %s\n       INSTANTIATION FAILED - %s\n", $type, $plugin_info->getName(), $e->getMessage());
                continue;
            }

            $resolved = $resolver->resolve($type);

            printf("%-6s %s\n", $type, $plugin_info->getName());
            printf("       type name   : %s\n", $plugin->txt('obj_' . $type));
            printf("       provider    : %s\n", get_class($resolved));
            printf(
                "       page type   : %s\n",
                $page_parent_types[$type] ?? 'none registered in copg_pobj_def - metadata only',
            );
            printf("       in catalogue: %s\n", in_array($type, (new HarvestableTypes(ilAiConnectPlugin::getSettings()))->catalogue(), true) ? 'yes' : 'NO - its objects would be swept');

            $set = $db->queryF(
                'SELECT COUNT(*) AS n FROM object_data d'
                . ' JOIN object_reference r ON d.obj_id = r.obj_id AND r.deleted IS NULL'
                . ' WHERE d.type = %s',
                ['text'],
                [$type],
            );
            $row = $db->fetchAssoc($set);
            printf("       objects     : %d\n", (int) ($row['n'] ?? 0));
        }
        break;

    case 'dump':
        if ($arguments === []) {
            exit("Usage: content_provider.php dump [--parts] <ref_id> ...\n");
        }

        // Without --parts a wiki prints three hundred documents and nobody reads any of them. The
        // list is on by default and the full text is the thing to ask for.
        $with_text = in_array('--parts', $arguments, true) === false;
        $arguments = array_values(array_filter($arguments, static fn($a): bool => $a !== '--parts'));

        foreach ($arguments as $argument) {
            $ref_id = (int) $argument;
            $type = \ilObject::_lookupType(\ilObject::_lookupObjectId($ref_id));
            $provider = $resolver->resolve($type);

            echo str_repeat('=', 78) . "\n";

            try {
                // What the harvester itself calls. A provider that does not split yields exactly
                // one document here, so this prints what it always printed.
                $parts = $provider instanceof ProvidesSubDocuments
                    ? $provider->loadParts($ref_id)
                    : [$provider->load($ref_id)];

                $parts = is_array($parts) ? $parts : iterator_to_array($parts, false);
            } catch (\Throwable $e) {
                printf("ref_id %d (%s): FAILED - %s\n", $ref_id, $type, $e->getMessage());
                continue;
            }

            printf("ref_id      : %d\n", $ref_id);
            printf("type        : %s\n", $type);
            printf("source hash : %s\n", $provider->getSourceHash($ref_id) ?? '(none - full load every run)');
            printf("documents   : %d\n", count($parts));
            printf(
                "chars total : %d\n",
                array_sum(array_map(static fn($part): int => mb_strlen($part->normalized_text), $parts)),
            );

            foreach ($parts as $loaded) {
                echo str_repeat('-', 78) . "\n";

                if ($loaded->sub_id === null) {
                    printf("document    : the object itself\n");
                } else {
                    printf("document    : sub %s - %s\n", $loaded->sub_id, $loaded->sub_title ?? '(no title)');
                    printf("sub url     : %s\n", $loaded->sub_url ?? '(none)');
                }

                printf("type        : %s (%s)\n", $loaded->obj_type, $loaded->type_name);
                printf("title       : %s\n", $loaded->title);
                printf("description : %s\n", $loaded->description);
                printf("url         : %s\n", $loaded->url);
                printf("roles       : %s\n", implode(', ', $loaded->roles));
                printf("path        : %s\n", $loaded->path);
                printf("path ref ids: %s\n", implode(', ', $loaded->path_ref_ids));
                printf("offline     : %s\n", $loaded->offline ? 'yes (indexed anyway)' : 'no');
                printf("hash        : %s\n", $loaded->content_hash);
                printf("chars       : %d\n", mb_strlen($loaded->normalized_text));

                if ($with_text) {
                    echo "\n" . $loaded->normalized_text . "\n";
                }
            }
        }
        break;

    case 'pages':
        $parent_type = $arguments[0] ?? null;
        $extractor = new PageXmlTextExtractor();

        $where = $parent_type === null
            ? ''
            : ' WHERE parent_type = ' . $db->quote($parent_type, 'text');

        $set = $db->query(
            "SELECT page_id, parent_id, parent_type, lang, active, content"
            . " FROM page_object" . $where . " ORDER BY parent_type, parent_id, page_id",
        );

        printf("%-6s %8s %8s %5s %6s %8s  %s\n", 'type', 'page_id', 'parent', 'lang', 'active', 'chars', 'first line');
        while ($row = $db->fetchAssoc($set)) {
            $text = $extractor->extract((string) $row['content']);

            if ($text === null) {
                printf(
                    "%-6s %8d %8d %5s %6d  UNPARSABLE\n",
                    $row['parent_type'],
                    (int) $row['page_id'],
                    (int) $row['parent_id'],
                    $row['lang'],
                    (int) $row['active'],
                );
                continue;
            }

            $first_line = strtok($text, "\n") ?: '';

            printf(
                "%-6s %8d %8d %5s %6d %8d  %s\n",
                $row['parent_type'],
                (int) $row['page_id'],
                (int) $row['parent_id'],
                $row['lang'],
                (int) $row['active'],
                mb_strlen($text),
                mb_substr($first_line, 0, 60),
            );
        }
        break;

    case 'orphans':
        $settings = ilAiConnectPlugin::getSettings();
        $host = rtrim((string) $settings->get('store_host', ''), '/');
        $api_key = \AiConnect\Config\Secrets::storeApiKey();

        if ($host === '') {
            exit("The vector store host is not configured.\n");
        }

        $curl = curl_init($host . '/collections/' . Config::COLLECTION_NAME . '/points/scroll');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'api-key: ' . $api_key],
            CURLOPT_POSTFIELDS => json_encode([
                'limit' => 10000,
                'with_payload' => ['ref_id', 'title', 'type'],
                'with_vector' => false,
            ]),
        ]);

        $response = curl_exec($curl);
        if ($response === false) {
            exit('Could not reach the vector store: ' . curl_error($curl) . "\n");
        }

        $points = json_decode((string) $response, true)['result']['points'] ?? [];

        $refs = [];
        foreach ($points as $point) {
            $ref = (int) ($point['payload']['ref_id'] ?? 0);
            $refs[$ref]['chunks'] = ($refs[$ref]['chunks'] ?? 0) + 1;
            $refs[$ref]['title'] = (string) ($point['payload']['title'] ?? '');
            $refs[$ref]['type'] = (string) ($point['payload']['type'] ?? '');
        }
        ksort($refs);

        printf("%-8s %-7s %-6s %-30s %s\n", 'ref_id', 'chunks', 'type', 'title', 'state in ILIAS');
        $purged = 0;
        $trashed = 0;
        foreach ($refs as $ref => $info) {
            $set = $db->queryF('SELECT deleted FROM object_reference WHERE ref_id = %s', ['integer'], [$ref]);
            $row = $db->fetchAssoc($set);

            if ($row === null || $row === false) {
                $state = 'PURGED - nothing will ever remove these points';
                $purged++;
            } elseif ($row['deleted'] !== null) {
                $state = 'in trash';
                $trashed++;
            } else {
                $state = 'live';
            }

            printf(
                "%-8d %-7d %-6s %-30s %s\n",
                $ref,
                $info['chunks'],
                $info['type'],
                mb_substr($info['title'], 0, 29),
                $state,
            );
        }

        $table = \arIndexState::TABLE_NAME;
        $rows = (int) ($db->fetchAssoc($db->query("SELECT COUNT(*) AS n FROM {$table}"))['n'] ?? 0);
        $dangling = (int) ($db->fetchAssoc($db->query(
            "SELECT COUNT(*) AS n FROM {$table} s"
            . " LEFT JOIN object_reference r ON r.ref_id = s.ref_id WHERE r.ref_id IS NULL",
        ))['n'] ?? 0);

        printf("\nvector store : %d ref ids, %d purged, %d in the trash\n", count($refs), $purged, $trashed);
        printf("%-12s : %d rows, %d for a ref id that no longer exists\n", $table, $rows, $dangling);
        break;

    default:
        printf("Unknown command \"%s\". See the comment at the top of this file.\n", $command);
        exit(1);
}
