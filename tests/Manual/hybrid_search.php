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
 * Drives the hybrid vector search from the command line, as root, against the live installation.
 *
 * Everything this touches needs a configured platform, a reachable Qdrant and real ILIAS content,
 * which is exactly why it cannot be a unit test - and why the numbers it prints are evidence to
 * read rather than something to assert on in CI.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/hybrid_search.php <command>
 *
 * Commands:
 *
 *   status              what the collection looks like: schema, point count, payload indexes
 *   recreate           throw the collection away, create it in the current schema, clear the
 *                      index table so the harvester refills it - the scripted twin of the
 *                      "Recreate Vector Collection" button in the plugin configuration
 *   harvest            run the DataHarvester once, printing its statistics
 * *   retriever <query>  run the chatbot's similarity-search path (Symfony Retriever over the same
 *                      store) - the second consumer of the collection, and the one that fails
 *                      silently rather than loudly when the schema changes
 *   search [--min=<cosine>] <query> ..
 *                      run each query and print the ranked result with all three scores. --min is
 *                      the semantic relevance floor a consumer would pass; it reaches the semantic
 *                      branch only, which is what a lexical match has to survive
 */

use AiConnect\AccessControlledStore;
use AiConnect\DataHarvester\AiIndexingContext;
use AiConnect\DataHarvester\Config;
use AiConnect\PluginIdentity;
use AiConnect\Search\VectorSearchRequest;
use ILIAS\Cron\CLI\StartUp;
use Symfony\AI\Store\Retriever;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

// ILIAS defines this while it is answering an HTTP request, and its cron manager defines it from
// ilias.ini.php before it runs a job - but a script started directly gets neither, and the harvester builds a goto link for every object it indexes through
// ILIAS's own static_url service, which reads the constant. Without it every single object fails
// with "Undefined constant ILIAS_HTTP_PATH" and the run reports nothing but failures. The script
// supplies the value the installation is configured with, exactly as ILIAS's cron manager does.
if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', rtrim((string) $DIC['ilIliasIniFile']->readVariable('server', 'http_path'), '/'));
}

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'status';

$settings = ilAiConnectPlugin::getSettings();

$context = new AiIndexingContext(
    Config::COLLECTION_NAME,
    (int) $settings->get('documents_per_batch', (string) Config::DOCUMENTS_PER_BATCH_FALLBACK),
    Config::EMBEDDING_DIMENSIONS,
    (int) $settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK),
    (int) $settings->get('overlap', (string) Config::OVERLAP_FALLBACK),
);

switch ($command) {
    case 'status':
        $store = $context->buildStore();
        if ($store === null) {
            exit("The vector store host or API key is not configured.\n");
        }

        $info = $store->collectionInfo();
        if ($info === null) {
            exit("The collection does not exist yet; the next harvester run creates it.\n");
        }

        printf("schema          : %s\n", $store->hasCurrentSchema() ? 'hybrid (dense + sparse)' : 'OUTDATED - recreate it');
        printf("points          : %d\n", (int) ($info['points_count'] ?? 0));
        printf("dense vectors   : %s\n", json_encode($info['config']['params']['vectors'] ?? null));
        printf("sparse vectors  : %s\n", json_encode($info['config']['params']['sparse_vectors'] ?? null));
        printf("payload indexes : %s\n", implode(', ', array_keys($info['payload_schema'] ?? [])) ?: '-');
        break;

    case 'recreate':
        $store = $context->buildStore();
        if ($store === null) {
            exit("The vector store host or API key is not configured.\n");
        }

        $store->recreate();
        $DIC->database()->manipulate('DELETE FROM ' . arIndexState::TABLE_NAME);

        echo "Collection recreated and index table cleared.\n";
        break;

    case 'harvest':
        $job = new AiConnectDataHarvesterCronJob();
        $result = $job->run();

        printf("%s\n%s\n", $result->getStatus() === 0 ? 'CRASHED' : 'OK', strip_tags(str_replace('<br>', "\n", $result->getMessage())));
        break;

    case 'search':
        // The relevance floor a consumer would pass; it reaches only the semantic branch, so this
        // is also how one checks that a lexical match is *not* silently cut off by it.
        $min_score = 0.0;
        foreach ($arguments as $index => $argument) {
            if (str_starts_with($argument, '--min=')) {
                $min_score = (float) substr($argument, 6);
                unset($arguments[$index]);
            }
        }
        $arguments = array_values($arguments);

        if ($arguments === []) {
            exit("Usage: search [--min=<cosine>] <query> [<query> ...]\n");
        }

        $plugin = $DIC['component.factory']->getPlugin(ilAiConnectPlugin::PLUGIN_ID);
        if (!$plugin instanceof ilAiConnectPlugin || !$plugin->isActive()) {
            exit("The AiConnect plugin is not installed or not active.\n");
        }

        $search = $plugin->getVectorSearch();

        foreach ($arguments as $query) {
            printf("\n=== %s ===\n", $query);
            printf("%-4s %-8s %-8s %-8s %s\n", '#', 'cosine', 'lexical', 'fused', 'document');

            $hits = $search->search(
                new PluginIdentity('AiConnect'),
                new VectorSearchRequest(query: $query, limit: 10, min_score: $min_score),
            );

            if ($hits === []) {
                echo "(nothing)\n";
                continue;
            }

            foreach ($hits as $rank => $hit) {
                printf(
                    "%-4d %-8.4f %-8.4f %-8.4f %s [%s]\n",
                    $rank + 1,
                    $hit->score,
                    $hit->lexical_score,
                    $hit->fused_score,
                    // displayTitle() rather than the title, so a hit from inside a wiki says which
                    // page it came from - which is the whole point of sub-documents and the thing
                    // one wants to read off this table.
                    $hit->displayTitle(),
                    $hit->type,
                );

                if ($hit->sub_url !== null) {
                    printf("%-4s %s\n", '', $hit->sub_url);
                }
            }

            // Since sub-documents one object can occupy several rows. That is intended - a wiki
            // with three good pages has three good answers - but it is also the thing to watch,
            // because a large wiki can push everything else out of a ten-row list. A consumer that
            // wants one row per object groups by ref_id itself; this line says whether it would
            // have to.
            $objects = count(array_unique(array_map(static fn($hit): int => $hit->ref_id, $hits)));
            printf("     (%d document(s) from %d object(s))\n", count($hits), $objects);
        }
        break;

    case 'retriever':
        // The chatbot's similarity-search tool does not go through QdrantVectorSearch at all: it
        // builds a Symfony AI Retriever over the same store, wrapped in AccessControlledStore for
        // the role prefilter (AiConnect\Tools\Tool::addSimilaritySearchTool). That is the second
        // consumer of the collection schema, and the one that breaks silently - a query without a
        // "using" clause simply matches nothing once the dense vector is named - so it is exercised
        // here with the same three lines the tool uses.
        if ($arguments === []) {
            exit("Usage: retriever <query>\n");
        }

        $store = $context->getStore();
        if ($store === null) {
            exit("The vector store host or API key is not configured.\n");
        }

        $roles = array_map('strval', $DIC->rbac()->review()->assignedRoles($DIC->user()->getId()));
        $retriever = new Retriever(
            new AccessControlledStore($store, $roles, (int) $settings->get('top_k', (string) Config::TOP_K_FALLBACK)),
            $context->getVectorizer(),
        );

        foreach ($arguments as $query) {
            printf("\n=== %s ===\n", $query);

            foreach ($retriever->retrieve($query) as $document) {
                printf(
                    "%-8.4f %s [%s]\n",
                    $document->getScore() ?? 0.0,
                    (string) ($document->getMetadata()['title'] ?? '?'),
                    (string) ($document->getMetadata()['type'] ?? '?'),
                );
            }
        }
        break;

    default:
        exit("Unknown command \"{$command}\".\n");
}
