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
 * Drives the event-driven half of the harvester from the command line: the work queue the ILIAS
 * event listener writes into, and the cron job that empties it.
 *
 * The listener itself cannot be exercised here - it only runs inside the request that changed an
 * object, and reproducing that from a script would prove nothing about the real path. What this
 * does instead is everything on *either* side of it: put a reference on the queue by hand, watch
 * the queue, run the job that works it off, and take an object out of the index the way a deletion
 * does. Combined with creating, changing and deleting objects in the browser, that covers the
 * chain.
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/index_queue.php <command>
 *
 * Commands:
 *
 *   show                      what is on the queue, oldest first
 *   enqueue <ref_id> ...      put references on the queue as an event would, type filter and all
 *   run                       run the queue cron job once, printing its statistics
 *   remove <ref_id> ...       take references out of the index, points and bookkeeping, the way
 *                             the listener does when an object is deleted
 *   interpret <component> <event> <ref_id>
 *                             what the listener would make of that event - the mapping, without
 *                             touching anything
 */

use AiConnect\DataHarvester\HarvestableTypes;
use AiConnect\DataHarvester\IndexQueue;
use AiConnect\DataHarvester\IndexRemover;
use AiConnect\DataHarvester\RepositoryEventInterpreter;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

// See the same block in hybrid_search.php: the harvester builds a goto link for every object it
// indexes, and the service behind it reads a constant ILIAS only defines while answering an HTTP
// request. Without this every object of a command line run fails.
if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', rtrim((string) $DIC['ilIliasIniFile']->readVariable('server', 'http_path'), '/'));
}

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'show';

// The queue table is created by DatabaseUpdateSteps::step_7(), which runs during the ILIAS setup
// update - not when the plugin is merely reactivated. Saying so here is worth more than the
// "table does not exist" further down would be.
if (!$DIC->database()->tableExists(arIndexQueue::TABLE_NAME)) {
    exit(
        "The table " . arIndexQueue::TABLE_NAME . " does not exist yet. Run the ILIAS setup update\n"
        . "(php cli/setup.php update in the ILIAS root) and try again.\n"
    );
}

$queue = new IndexQueue($DIC->database());

switch ($command) {
    case 'show':
        $rows = arIndexQueue::orderBy('enqueued_at')->get();

        printf("%d object(s) on the queue\n\n", \count($rows));

        /** @var arIndexQueue $row */
        foreach ($rows as $row) {
            printf(
                "  ref_id %-8d %-24s %s (%s)\n",
                $row->getRefId(),
                $row->getReason(),
                date('Y-m-d H:i:s', $row->getEnqueuedAt()),
                ilObject::_lookupType(ilObject::_lookupObjId($row->getRefId())) ?: 'gone',
            );
        }
        break;

    case 'enqueue':
        $ref_ids = array_map('intval', $arguments);

        if ($ref_ids === []) {
            exit("Usage: enqueue <ref_id> [<ref_id> ...]\n");
        }

        $types = (new HarvestableTypes(ilAiConnectPlugin::getSettings()))->selected();
        $queued = $queue->enqueue($ref_ids, $types, 'manual');

        printf(
            "%d of %d reference(s) queued; the rest are not harvestable (wrong type, trashed or gone).\n",
            $queued,
            \count($ref_ids),
        );
        break;

    case 'run':
        $job = new AiConnectIndexQueueCronJob();
        $result = $job->run();

        printf(
            "%s\n%s\n",
            $result->getStatus() === 0 ? 'CRASHED' : 'OK',
            strip_tags(str_replace('<br>', "\n", $result->getMessage())),
        );
        break;

    case 'remove':
        $ref_ids = array_map('intval', $arguments);

        if ($ref_ids === []) {
            exit("Usage: remove <ref_id> [<ref_id> ...]\n");
        }

        $removed = (new IndexRemover($DIC->database(), ilAiConnectPlugin::getLogger()))->remove($ref_ids);
        $queue->forget($ref_ids);

        printf("%d object(s) removed from the index.\n", $removed);
        break;

    case 'interpret':
        [$component, $event, $ref_id] = [$arguments[0] ?? '', $arguments[1] ?? '', (int) ($arguments[2] ?? 0)];

        if ($component === '' || $event === '') {
            exit("Usage: interpret <component> <event> <ref_id>\n");
        }

        $interpreted = RepositoryEventInterpreter::interpret($component, $event, ['ref_id' => $ref_id]);

        printf(
            "%s / %s (ref_id %d) -> %s\n",
            $component,
            $event,
            $ref_id,
            $interpreted === null ? 'ignored' : $interpreted->action->value . ' ref_id ' . $interpreted->ref_id,
        );
        break;

    default:
        exit("Unknown command '{$command}'. See the comment at the top of this file.\n");
}
