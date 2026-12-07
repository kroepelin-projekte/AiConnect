<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose.
//
// This script lives under the ILIAS document root - `public/Customizing/...` - so the web server
// serves it like any other PHP file, and it authenticates as **root** through
// `ILIAS\Cron\CLI\StartUp`, which has no check of its own. PHP also fills `$argv` from the query
// string in a web request whenever `register_argc_argv` is on (the compiled-in default), so
// `?mail+--as=root` would be a command line argument. Without this guard the whole script would be
// reachable, as root, by anybody who knows the URL - and it *reads other people's mailboxes*.
//
// A web server rule (see tests/.htaccess) says the same thing, but only on Apache and only while
// that file is in place. This one holds everywhere.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * The four built-in tools from the command line, as any user.
 *
 * None of them can be unit tested: each one answers from live ILIAS state - a status row, a
 * calendar the user has configured, a mailbox - and each one is only correct if it answers
 * *differently* for two different users. That is what this script is for, and it is why almost
 * every command takes `--as`: the interesting question is never "does it return something" but
 * "does it return this person's something, and nothing else".
 *
 * Run it from the ILIAS document root:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/builtin_tools.php <command>
 *
 * Commands:
 *
 *   tools [--as=<login|id>]
 *                      what the model is actually offered: every tool in the toolbox with its
 *                      name, its description and its parameter schema. This is the one that
 *                      answers "are they on without the consumer plugin doing anything" - run it
 *                      once as a normal user and once as anonymous, where the three personal
 *                      tools must be absent
 *   datetime [<timezone>]
 *                      the date/time tool, optionally in a named zone
 *   progress [--as=<login|id>] [<status>] [<title>]
 *                      the learning progress tool
 *   calendar [--as=<login|id>] [--debug] [<days_ahead>] [<days_back>]
 *                      the calendar tool. The tool itself answers "could not be read" to any
 *                      exception and only logs it; `--debug` skips that catch and prints the
 *                      exception with its stack trace, which is how a failure on one installation
 *                      is traced to its cause
 *   mail [--as=<login|id>] [<query>] [<folder>] [<limit>]
 *                      the mailbox search tool
 *   due [--as=<login|id>] [<days_ahead>] [<days_back>]
 *                      what is due, overdue entries included
 *   fixtures on|off [--as=<login|id>]
 *                      create, or remove again, the dated objects `due` needs in order to show
 *                      anything: an exercise with a deadline in two days that the user is a member
 *                      of, a test whose examination period closes **today**, a folder that became
 *                      available yesterday, and one whose availability ran out three days ago.
 *                      Nothing else on the installation is touched, and `off` removes exactly what
 *                      `on` created - it keeps a record of the ids rather than guessing them back
 *   pages [--as=<login|id>] [<query>] [<area>]
 *                      the page finder. Run it once as an administrator and once as an ordinary
 *                      user: the second must get the main menu and not one administration page
 *   all --as=<login|id>
 *                      all four in turn, which is the quickest way to see whether switching the
 *                      user changes every answer that should change
 */

use AiConnect\Tools\BuiltIn\CalendarTool;
use AiConnect\Tools\BuiltIn\DateTimeTool;
use AiConnect\Tools\BuiltIn\DueItemsTool;
use AiConnect\Tools\BuiltIn\LearningProgressTool;
use AiConnect\Tools\BuiltIn\MailSearchTool;
use AiConnect\Tools\BuiltIn\PageFinderTool;
use AiConnect\Tools\Tool;
use ILIAS\Cron\CLI\StartUp;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

// ILIAS only defines this while it is answering an HTTP request, and the command line is not one -
// but the learning progress tool builds a goto link for every object it reports, through ILIAS's
// own static_url service, which reads the constant. Without it every link falls away silently and
// the output looks like a bug in the tool. ILIAS's own cron manager defines the constant the same
// way before it runs a job; a script started directly has to do it itself. The value is the one the installation is configured with,
// so a command line run shows what the chatbot would show.
if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', rtrim((string) $DIC['ilIliasIniFile']->readVariable('server', 'http_path'), '/'));
}

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'tools';

/**
 * Pull `--as=<login|id>` out of the argument list and make that user the user of this request.
 *
 * Every one of these tools reads `$DIC->user()` and nothing else - there is deliberately no
 * argument by which the model could name a user - so testing "does it answer for the right person"
 * means becoming that person. Pimple freezes a service once it has been read, which the bootstrap
 * has already done, so the entry is removed before it is set again; `ilAccess` has not been asked
 * anything yet at this point, so nothing is cached against root.
 *
 * `anonymous` is spelled out as a login like any other, because the case worth checking is exactly
 * that one: the three personal tools must not be registered for it.
 *
 * One limit worth knowing before trusting an answer: this reaches everything that asks *by user
 * id* - the learning progress, the calendar, the mailbox and the administration half of the page
 * finder all name the id explicitly for this reason. It does **not** reach the GlobalScreen main
 * menu, whose visibility rules are evaluated against the user the request started with. The menu
 * half of `pages --as=…` is therefore only indicative; in a browser it is correct, because there
 * the asking user *is* the user of the request.
 */
$become = static function (array &$arguments) use ($DIC): string {
    $login = null;

    foreach ($arguments as $index => $argument) {
        if (str_starts_with((string) $argument, '--as=')) {
            $login = substr((string) $argument, 5);
            unset($arguments[$index]);
            break;
        }
    }

    $arguments = array_values($arguments);

    if ($login === null || $login === '') {
        return $DIC->user()->getLogin();
    }

    $user_id = ctype_digit($login) ? (int) $login : (int) ilObjUser::_lookupId($login);

    if ($user_id <= 0) {
        exit("Unknown user '" . $login . "'.\n");
    }

    $user = new ilObjUser($user_id);

    unset($DIC['ilUser']);
    $DIC['ilUser'] = static fn(): ilObjUser => $user;

    return $user->getLogin();
};

/**
 * Where the fixture command writes down what it created.
 *
 * A record rather than a naming convention: `fixtures off` has to remove exactly what `fixtures on`
 * made and nothing that happens to be called something similar. It lives in the plugin's own
 * settings because that needs no writable directory and survives a container restart, and it is
 * removed together with the objects.
 */
const FIXTURE_RECORD_SETTING = 'manual_fixture_due_items';

/**
 * The dated objects the `due` command needs in order to have anything to show.
 *
 * Four of them, chosen so that every branch of the tool is exercised at once:
 *
 * - a **test** whose examination period closes **today at 23:59** - this is the question the tool
 *   was built for, *"wo finde ich den Test, den ich heute schreiben muss?"*;
 * - an **exercise** the user is a member of, with an assignment whose deadline is in two days, so
 *   that ILIAS's own to-do list has something in it;
 * - a **folder** that became available yesterday and stops being available in five days, which is
 *   both a date in the past that is *not* overdue and one in the future;
 * - a **folder** whose availability ran out three days ago, which is overdue.
 */
function fixturesOn(string $who): void
{
    global $DIC;

    $record = fixtureRecord();
    if ($record !== []) {
        exit("Fixtures are already in place. Run 'fixtures off' first.\n");
    }

    $user_id = $DIC->user()->getId();
    $created = ['refs' => [], 'user_id' => $user_id];

    // The record is written after every object rather than once at the end. The first run of this
    // failed halfway - a test object exists before it has the settings row that makes it usable -
    // and left behind something `fixtures off` had no way of knowing about. Persisting as we go
    // means even a half-built set can be removed with the command that is meant for it.
    $remember = static function (array $created): void {
        ilAiConnectPlugin::getSettings()->set(FIXTURE_RECORD_SETTING, json_encode($created, JSON_THROW_ON_ERROR));
    };

    $today_end = (new DateTimeImmutable('today'))->modify('+1 day')->modify('-1 minute');

    // --- a test whose examination period closes today ---
    $test = new ilObjTest();
    $test->setTitle('AiConnect Fälligkeits-Fixture Klausur');
    $test->setDescription('Prüfungszeitraum endet heute. Angelegt von builtin_tools.php.');
    $test->create();
    $test->createReference();
    $test->putInTree(ROOT_FOLDER_ID);
    $test->setPermissions(ROOT_FOLDER_ID);
    $created['refs'][] = $test->getRefId();
    $remember($created);

    // `create()` makes the object; `saveToDb()` makes the *test* - the tst_tests row and the
    // default main settings that every later read expects. Without it the settings repository
    // answers "No main settings for ..." and even deleting the object again fails.
    $test->saveToDb();

    $repository = \ILIAS\Test\TestDIC::dic()['settings.main.repository'];
    $settings = $repository->getForObjFi($test->getId());
    $repository->store(
        $settings->withAccessSettings(
            $settings->getAccessSettings()
                ->withStartTimeEnabled(true)
                ->withStartTime((new DateTimeImmutable('today'))->modify('-3 days'))
                ->withEndTimeEnabled(true)
                ->withEndTime($today_end),
        ),
    );
    printf("test          ref=%-5d examination period ends %s\n", $test->getRefId(), $today_end->format('Y-m-d H:i'));

    // --- an exercise with an open assignment ---
    $exercise = new ilObjExercise();
    $exercise->setTitle('AiConnect Fälligkeits-Fixture Übung');
    $exercise->setDescription('Abgabefrist in zwei Tagen. Angelegt von builtin_tools.php.');
    $exercise->create();
    $exercise->createReference();
    $exercise->putInTree(ROOT_FOLDER_ID);
    $exercise->setPermissions(ROOT_FOLDER_ID);
    // create() does not write exc_data; without saveData() the exercise has no settings row at all.
    $exercise->saveData();
    $created['refs'][] = $exercise->getRefId();
    $remember($created);

    $deadline = (new DateTimeImmutable('today'))->modify('+2 days')->setTime(12, 0);
    $assignment_id = $DIC->database()->nextId('exc_assignment');
    $DIC->database()->insert('exc_assignment', [
        'id' => ['integer', $assignment_id],
        'exc_id' => ['integer', $exercise->getId()],
        'title' => ['text', 'Fixture-Abgabe'],
        'instruction' => ['clob', 'Zwei Seiten, bis übermorgen.'],
        'order_nr' => ['integer', 1],
        'type' => ['integer', 1],
        'deadline_mode' => ['integer', 0],
        // `time_stamp` is the deadline the submitable-assignment query reads, and `start_time`
        // has to be in the past or the assignment has not begun.
        'time_stamp' => ['integer', $deadline->getTimestamp()],
        'start_time' => ['integer', (new DateTimeImmutable('today'))->modify('-1 day')->getTimestamp()],
    ]);
    // Without a membership row the assignment belongs to nobody and ILIAS's to-do list ignores it.
    $DIC->database()->replace(
        'exc_members',
        ['obj_id' => ['integer', $exercise->getId()], 'usr_id' => ['integer', $user_id]],
        ['status' => ['text', 'notgraded']],
    );
    $created['assignment_id'] = $assignment_id;
    $created['exercise_obj_id'] = $exercise->getId();
    $remember($created);
    printf("exercise      ref=%-5d deadline %s for user %d (%s)\n", $exercise->getRefId(), $deadline->format('Y-m-d H:i'), $user_id, $who);

    // --- two folders with availability periods, one running and one expired ---
    foreach ([
        ['AiConnect Fälligkeits-Fixture (läuft)', '-1 day', '+5 days'],
        ['AiConnect Fälligkeits-Fixture (abgelaufen)', '-10 days', '-3 days'],
    ] as [$title, $start_modifier, $end_modifier]) {
        $folder = new ilObjFolder();
        $folder->setTitle($title);
        $folder->setDescription('Verfügbarkeitszeitraum. Angelegt von builtin_tools.php.');
        $folder->create();
        $folder->createReference();
        $folder->putInTree(ROOT_FOLDER_ID);
        $folder->setPermissions(ROOT_FOLDER_ID);
        $created['refs'][] = $folder->getRefId();
        $remember($created);

        $start = (new DateTimeImmutable('today'))->modify($start_modifier)->setTime(8, 0);
        $end = (new DateTimeImmutable('today'))->modify($end_modifier)->setTime(18, 0);

        $DIC->database()->replace(
            'crs_items',
            ['parent_id' => ['integer', ROOT_FOLDER_ID], 'obj_id' => ['integer', $folder->getRefId()]],
            [
                'timing_type' => ['integer', ilObjectActivation::TIMINGS_ACTIVATION],
                'timing_start' => ['integer', $start->getTimestamp()],
                'timing_end' => ['integer', $end->getTimestamp()],
                'changeable' => ['integer', 0],
                'visible' => ['integer', 1],
                'position' => ['integer', 1],
            ],
        );
        printf("folder        ref=%-5d available %s .. %s\n", $folder->getRefId(), $start->format('Y-m-d H:i'), $end->format('Y-m-d H:i'));
    }

    $remember($created);

    printf("\nDone. Now run:  builtin_tools.php due --as=%s\n", $who);
}

/**
 * Remove exactly what fixturesOn() created, then forget the record.
 *
 * Objects are deleted outright rather than moved to the trash: a fixture in the trash is still in
 * the repository, would still be swept by the harvester and would still be here next week.
 */
function fixturesOff(): void
{
    global $DIC;

    $record = fixtureRecord();

    if ($record === []) {
        exit("No fixtures recorded - nothing to remove.\n");
    }

    foreach ($record['refs'] ?? [] as $ref_id) {
        $ref_id = (int) $ref_id;

        $DIC->database()->manipulateF(
            'DELETE FROM crs_items WHERE obj_id = %s',
            ['integer'],
            [$ref_id],
        );

        // Two steps, each on its own, because a half-built object can fail its own delete() - the
        // very case that made this command necessary. Whatever delete() manages is a bonus; the
        // tree entry has to go either way, or the repository keeps showing a node with nothing
        // behind it.
        try {
            $object = ilObjectFactory::getInstanceByRefId($ref_id, false);
            $object?->delete();
        } catch (Throwable $e) {
            printf("ref=%-5d delete() failed (%s), removing the tree entry anyway\n", $ref_id, $e->getMessage());
        }

        try {
            ilTree::_removeEntry(1, $ref_id);
            printf("ref=%-5d removed\n", $ref_id);
        } catch (Throwable $e) {
            printf("ref=%-5d tree entry could not be removed: %s\n", $ref_id, $e->getMessage());
        }
    }

    if (isset($record['assignment_id'])) {
        $DIC->database()->manipulateF(
            'DELETE FROM exc_assignment WHERE id = %s',
            ['integer'],
            [(int) $record['assignment_id']],
        );
    }

    if (isset($record['exercise_obj_id'])) {
        $DIC->database()->manipulateF(
            'DELETE FROM exc_members WHERE obj_id = %s',
            ['integer'],
            [(int) $record['exercise_obj_id']],
        );
    }

    ilAiConnectPlugin::getSettings()->delete(FIXTURE_RECORD_SETTING);

    echo "Fixture record cleared.\n";
}

/**
 * @return array<string, mixed>
 */
function fixtureRecord(): array
{
    $stored = ilAiConnectPlugin::getSettings()->get(FIXTURE_RECORD_SETTING, '');

    if (!is_string($stored) || $stored === '') {
        return [];
    }

    try {
        return (array) json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return [];
    }
}

switch ($command) {
    case 'tools':
        $who = $become($arguments);

        $toolbox = (new Tool(ilAiConnectPlugin::getSettings(), $DIC))->getToolBox();
        $tools = $toolbox->getTools();

        printf(
            "toolbox as '%s' (%d %s, none of them registered by a consumer plugin)\n\n",
            $who,
            count($tools),
            count($tools) === 1 ? 'tool' : 'tools',
        );

        foreach ($tools as $tool) {
            printf("  %s\n", $tool->getName());
            printf("    %s\n", wordwrap($tool->getDescription(), 100, "\n    "));
            printf("    parameters: %s\n\n", json_encode($tool->getParameters()) ?: 'none');
        }
        break;

    case 'datetime':
        $become($arguments);

        echo (new DateTimeTool())((string) ($arguments[0] ?? '')), "\n";
        break;

    case 'progress':
        $who = $become($arguments);

        printf("learning progress as '%s'\n\n", $who);
        echo (new LearningProgressTool())(
            (string) ($arguments[0] ?? ''),
            (string) ($arguments[1] ?? ''),
        ), "\n";
        break;

    case 'calendar':
        $who = $become($arguments);

        $debug = in_array('--debug', $arguments, true);
        $arguments = array_values(array_diff($arguments, ['--debug']));

        printf("calendar as '%s'\n\n", $who);

        if ($debug) {
            // The tool's __invoke() turns every Throwable into one fixed sentence; collect() is
            // where the work is, so calling it directly lets the real exception through.
            $collect = new ReflectionMethod(CalendarTool::class, 'collect');
            echo $collect->invoke(
                new CalendarTool(),
                (int) ($arguments[0] ?? 14),
                (int) ($arguments[1] ?? 0),
            ), "\n";
            break;
        }

        echo (new CalendarTool())(
            (int) ($arguments[0] ?? 14),
            (int) ($arguments[1] ?? 0),
        ), "\n";
        break;

    case 'mail':
        $who = $become($arguments);

        printf("mailbox as '%s'\n\n", $who);
        echo (new MailSearchTool())(
            (string) ($arguments[0] ?? ''),
            (string) ($arguments[1] ?? 'inbox'),
            (int) ($arguments[2] ?? 10),
        ), "\n";
        break;

    case 'pages':
        $who = $become($arguments);

        printf("pages as '%s'\n\n", $who);
        echo (new PageFinderTool())(
            (string) ($arguments[0] ?? ''),
            (string) ($arguments[1] ?? 'all'),
        ), "\n";
        break;

    case 'due':
        $who = $become($arguments);

        printf("due as '%s'\n\n", $who);
        echo (new DueItemsTool())(
            (int) ($arguments[0] ?? 30),
            (int) ($arguments[1] ?? 14),
        ), "\n";
        break;

    case 'fixtures':
        $mode = $arguments[0] ?? '';
        array_shift($arguments);
        $who = $become($arguments);

        if ($mode === 'on') {
            fixturesOn($who);
        } elseif ($mode === 'off') {
            fixturesOff();
        } else {
            exit("Usage: fixtures on|off [--as=<login>]\n");
        }
        break;

    case 'all':
        $who = $become($arguments);

        printf("=== as '%s' ===\n\n", $who);

        printf("--- date and time ---\n%s\n\n", (new DateTimeTool())(''));
        printf("--- learning progress ---\n%s\n\n", (new LearningProgressTool())('', ''));
        printf("--- calendar, next 30 days ---\n%s\n\n", (new CalendarTool())(30, 0));
        printf("--- mailbox, newest inbox mails ---\n%s\n\n", (new MailSearchTool())('', 'inbox', 5));
        printf("--- pages matching \"Rollen\" ---\n%s\n\n", (new PageFinderTool())('Rollen', 'all'));
        printf("--- what is due ---\n%s\n", (new DueItemsTool())(30, 14));
        break;

    default:
        exit("Unknown command '" . $command . "'. See the file header for the list.\n");
}
