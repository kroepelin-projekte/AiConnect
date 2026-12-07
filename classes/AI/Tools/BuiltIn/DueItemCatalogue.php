<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use ilDerivedTaskCollector;
use ILIAS\DI\Container;
use ilLink;
use ilObject;
use ilObjectActivation;
use Throwable;

/**
 * Everything with a date on it that concerns the asking user, from the three places ILIAS keeps it.
 *
 * The three do not know about each other and none of them is enough on its own:
 *
 * 1. **ILIAS's own to-do list** (`ilDerivedTaskCollector`) - exercise submissions, surveys, one's
 *    own unfinished forum and blog drafts. It is the only place that carries a real *deadline*, and
 *    it is what the *To-Dos* entry in the personal workspace shows.
 * 2. **The availability period of a repository object** (`ilObjectActivation`), which applies to
 *    every type there is and is where "this course opens on Monday" lives.
 * 3. **A test's examination period**, which is a setting of its own and has nothing to do with
 *    either of the other two. It is the answer to *"welchen Test muss ich heute schreiben?"*, and
 *    it is in none of the other tools: a test with a period creates no calendar appointment, the
 *    learning progress knows its status and not its dates, and ILIAS's to-do list has no provider
 *    for tests at all.
 *
 * One limit is worth knowing rather than discovering: **a missed exercise deadline is not in ILIAS's
 * to-do list.** The query behind it only returns assignments that can still be submitted, so an
 * assignment whose deadline has passed drops out. That is what the user sees on their own dashboard
 * too, so the chatbot saying the same thing is right rather than incomplete - but it means the
 * overdue entries here come from the two periods, which this class computes itself.
 */
final class DueItemCatalogue
{
    /**
     * How many tests are looked at. A period is only readable per test, and an installation with
     * thousands of them should not spend a chat request on all of them.
     */
    private const int MAX_TESTS = 500;

    public function __construct(
        private readonly Container $dic,
    ) {}

    /**
     * Everything that falls into the period, earliest first.
     *
     * @return list<DueItem>
     */
    public function between(int $from, int $until): array
    {
        $items = [
            ...$this->tasks($from, $until),
            ...$this->activationPeriods($from, $until),
            ...$this->examinationPeriods($from, $until),
        ];

        usort($items, static fn(DueItem $a, DueItem $b): int => $a->moment <=> $b->moment);

        return $items;
    }

    /**
     * ILIAS's own to-do list for this user.
     *
     * The collector asks every provider there is - and a provider is where a component says what it
     * considers a task - so this picks up whatever an installation has installed without knowing
     * any of them. It checks read access itself; the check below is the same one again, because a
     * tool of this plugin does not rely on somebody else's for that.
     *
     * @return list<DueItem>
     */
    private function tasks(int $from, int $until): array
    {
        try {
            $entries = (new ilDerivedTaskCollector($this->dic->task()))->getEntries($this->userId());
        } catch (Throwable $e) {
            $this->warn('the to-do list could not be read: ' . $e->getMessage());

            return [];
        }

        $items = [];
        foreach ($entries as $entry) {
            // An entry without a deadline is a draft: something to finish, with no date attached.
            // It has no place in an answer about a period.
            $moment = $entry->getDeadline();

            if ($moment <= 0 || $moment < $from || $moment > $until) {
                continue;
            }

            $ref_id = $entry->getRefId();

            if (!$this->mayRead($ref_id)) {
                continue;
            }

            $items[] = new DueItem(
                DueItem::KIND_TASK,
                $entry->getTitle(),
                $this->typeName($ref_id),
                $moment,
                $ref_id,
                $entry->getUrl() !== '' ? $entry->getUrl() : $this->link($ref_id),
                $this->path($ref_id),
            );
        }

        return $items;
    }

    /**
     * Objects whose availability starts or ends inside the period.
     *
     * `crs_items` is the table behind `ilObjectActivation`, and its `obj_id` column holds a
     * **ref_id** - read from `ilObjectActivation::getItem()`, which queries it that way, not
     * guessed. Only `TIMINGS_ACTIVATION` rows carry a period that means anything; the other modes
     * leave stale timestamps behind and would fill an answer with dates nobody set.
     *
     * The period is filtered in SQL rather than in PHP because an installation has one of these
     * rows per object in every course.
     *
     * @return list<DueItem>
     */
    private function activationPeriods(int $from, int $until): array
    {
        $db = $this->dic->database();

        try {
            $result = $db->queryF(
                'SELECT ci.obj_id AS ref_id, ci.timing_start, ci.timing_end, d.type, d.title'
                . ' FROM crs_items ci'
                . ' JOIN object_reference r ON r.ref_id = ci.obj_id'
                . ' JOIN object_data d ON d.obj_id = r.obj_id'
                . ' WHERE ci.timing_type = %s AND r.deleted IS NULL'
                . ' AND ((ci.timing_start BETWEEN %s AND %s) OR (ci.timing_end BETWEEN %s AND %s))',
                ['integer', 'integer', 'integer', 'integer', 'integer'],
                [ilObjectActivation::TIMINGS_ACTIVATION, $from, $until, $from, $until],
            );
        } catch (Throwable $e) {
            $this->warn('the activation periods could not be read: ' . $e->getMessage());

            return [];
        }

        $items = [];
        while ($row = $db->fetchAssoc($result)) {
            $ref_id = (int) $row['ref_id'];

            if (!$this->mayRead($ref_id)) {
                continue;
            }

            $title = (string) $row['title'];
            $type_name = $this->typeName($ref_id, (string) $row['type']);
            $url = $this->link($ref_id, (string) $row['type']);
            $path = $this->path($ref_id);

            foreach ([
                DueItem::KIND_AVAILABLE_FROM => (int) $row['timing_start'],
                DueItem::KIND_AVAILABLE_UNTIL => (int) $row['timing_end'],
            ] as $kind => $moment) {
                if ($moment >= $from && $moment <= $until) {
                    $items[] = new DueItem($kind, $title, $type_name, $moment, $ref_id, $url, $path);
                }
            }
        }

        return $items;
    }

    /**
     * Tests whose examination period starts or ends inside the period.
     *
     * Read with one query over `tst_test_settings`, joined the way ILIAS's own
     * `MainSettingsDatabaseRepository` joins it (`tst_tests.settings_id = tst_test_settings.id`).
     * The component's public API reads the settings of **one** test at a time and has no bulk form,
     * so asking it would mean a query per test on an installation that may have hundreds - the same
     * trade the learning progress tool makes with `ut_lp_marks`. Only the two enabled flags and the
     * two timestamps are read; nothing is written and nothing else is interpreted.
     *
     * @return list<DueItem>
     */
    private function examinationPeriods(int $from, int $until): array
    {
        $db = $this->dic->database();

        try {
            $db->setLimit(self::MAX_TESTS, 0);
            $result = $db->queryF(
                'SELECT r.ref_id, d.title, s.starting_time_enabled, s.starting_time,'
                . ' s.ending_time_enabled, s.ending_time'
                . ' FROM object_data d'
                . ' JOIN object_reference r ON r.obj_id = d.obj_id'
                . ' JOIN tst_tests t ON t.obj_fi = d.obj_id'
                . ' JOIN tst_test_settings s ON s.id = t.settings_id'
                . ' WHERE d.type = %s AND r.deleted IS NULL'
                . ' AND ((s.starting_time_enabled = %s AND s.starting_time BETWEEN %s AND %s)'
                . '   OR (s.ending_time_enabled = %s AND s.ending_time BETWEEN %s AND %s))',
                ['text', 'integer', 'integer', 'integer', 'integer', 'integer', 'integer'],
                ['tst', 1, $from, $until, 1, $from, $until],
            );
        } catch (Throwable $e) {
            $this->warn('the examination periods could not be read: ' . $e->getMessage());

            return [];
        }

        $items = [];
        while ($row = $db->fetchAssoc($result)) {
            $ref_id = (int) $row['ref_id'];

            if (!$this->mayRead($ref_id)) {
                continue;
            }

            $title = (string) $row['title'];
            $type_name = $this->typeName($ref_id, 'tst');
            $url = $this->link($ref_id, 'tst');
            $path = $this->path($ref_id);

            foreach ([
                DueItem::KIND_TEST_FROM => [(int) $row['starting_time_enabled'], (int) $row['starting_time']],
                DueItem::KIND_TEST_UNTIL => [(int) $row['ending_time_enabled'], (int) $row['ending_time']],
            ] as $kind => [$enabled, $moment]) {
                if ($enabled === 1 && $moment >= $from && $moment <= $until) {
                    $items[] = new DueItem($kind, $title, $type_name, $moment, $ref_id, $url, $path);
                }
            }
        }

        return $items;
    }

    private function userId(): int
    {
        return $this->dic->user()->getId();
    }

    /**
     * Named rather than implied: `checkAccess()` answers for whoever `ilAccess` was built with,
     * which is the right person in a browser and the wrong one anywhere else.
     */
    private function mayRead(int $ref_id): bool
    {
        if ($ref_id <= 0) {
            return false;
        }

        return $this->dic->access()->checkAccessOfUser($this->userId(), 'read', '', $ref_id);
    }

    private function typeName(int $ref_id, string $type = ''): string
    {
        if ($type === '') {
            $type = ilObject::_lookupType(ilObject::_lookupObjId($ref_id));
        }

        $lng = $this->dic->language();

        foreach (['obj_' . $type, $type] as $key) {
            if ($lng->exists($key)) {
                return $lng->txt($key);
            }
        }

        return $type;
    }

    private function link(int $ref_id, string $type = ''): string
    {
        try {
            if ($type === '') {
                $type = ilObject::_lookupType(ilObject::_lookupObjId($ref_id));
            }

            return (string) ilLink::_getLink($ref_id, $type);
        } catch (Throwable) {
            return '';
        }
    }

    private function path(int $ref_id): string
    {
        try {
            $nodes = $this->dic->repositoryTree()->getNodePath($ref_id);
        } catch (Throwable) {
            return '';
        }

        $titles = [];
        foreach ($nodes as $node) {
            $title = trim((string) ($node['title'] ?? ''));

            if ($title !== '' && (int) ($node['child'] ?? 0) !== $ref_id) {
                $titles[] = $title;
            }
        }

        // The repository root is called the same thing for everybody and says nothing.
        array_shift($titles);

        return implode(' > ', $titles);
    }

    private function warn(string $message): void
    {
        \ilAiConnectPlugin::getLogger()->warning('AiConnect due items: ' . $message);
    }
}
