<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use DateTimeImmutable;
use ilAiConnectPlugin;
use ILIAS\DI\Container;
use ilLink;
use ilLPStatus;
use ilObject;
use ilObjUserTracking;
use Throwable;

/**
 * The asking user's own learning progress - and nobody else's.
 *
 * ILIAS records, per object and per user, whether that user has not started it, is working on it,
 * has finished it or has failed it, and for some object types how far along they are. That is what
 * the *Lernfortschritt* pages show, and it is what a learner asks a chatbot about in plain words:
 * "what have I still got open in this course?", "did my test count?", "what did I finish last
 * week?". None of it is in the vector index - the index holds content, not a person's relationship
 * to it - so the similarity search cannot answer any of those questions and, left alone with them,
 * searches until the round limit stops it.
 *
 * Three rules hold here, and none of them is negotiable:
 *
 * 1. **Only the current user.** The user id comes from the session, never from an argument. There
 *    is deliberately no way for the model to ask about somebody else: a tool that took a user id
 *    would turn every chatbot into a reporting interface for other people's progress, and the
 *    permission that governs that (`lp_other_users`) is not one this plugin should be interpreting.
 * 2. **The administration's privacy switches decide.** Learning progress can be switched off
 *    entirely, user-related data can be switched off on its own, and a learner's view of their own
 *    progress is a third setting. All three are checked before a single row is read, because a
 *    chatbot must not become the way around a setting somebody chose deliberately.
 * 3. **`ilAccess` is the authority on every row.** A status row survives the object it belongs to
 *    being moved into the trash or the user losing access to it, so each object is checked again
 *    here, in this request, exactly as the similarity search checks its hits.
 */
final class LearningProgressTool
{
    /**
     * How many objects are read from the database before filtering, and how many survive into the
     * answer. The first number is the larger one because access checking happens after the query:
     * a user with many courses can easily have status rows for objects they can no longer reach.
     */
    private const int MAX_ROWS_READ = 300;
    private const int MAX_ROWS_REPORTED = 60;

    private Container $dic;

    public function __construct()
    {
        global $DIC;

        $this->dic = $DIC;
    }

    /**
     * The learning progress of the asking user.
     *
     * @param string $status Restrict the answer to one status: "completed", "in_progress", "failed" or "not_attempted". Leave empty for all of them.
     * @param string $title Restrict the answer to objects whose title contains this text. Leave empty for all objects.
     */
    public function __invoke(string $status = '', string $title = ''): string
    {
        try {
            return $this->collect(trim($status), trim($title));
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning('AiConnect learning progress tool failed: ' . $e->getMessage());

            return 'The learning progress could not be read.';
        }
    }

    private function collect(string $status, string $title): string
    {
        if (!ilObjUserTracking::_enabledLearningProgress()) {
            return 'Learning progress is switched off on this installation, so there is nothing to report.';
        }

        if (!ilObjUserTracking::_enabledUserRelatedData() || !ilObjUserTracking::_hasLearningProgressLearner()) {
            return 'This installation does not let users see their own learning progress.';
        }

        $user_id = $this->dic->user()->getId();
        $wanted_status = $this->statusFilter($status);

        if ($status !== '' && $wanted_status === null) {
            return 'Unknown status "' . $status . '". Use "completed", "in_progress", "failed", "not_attempted" or leave it empty.';
        }

        $rows = $this->readRows($user_id, $wanted_status, $title);

        if ($rows === []) {
            return $this->emptyAnswer($wanted_status, $title);
        }

        $readable = ReadableDate::forCurrentUser();
        $lines = [];
        $reported = 0;

        foreach ($rows as $row) {
            $ref_id = $this->readableReference((int) $row['obj_id']);

            if ($ref_id === null) {
                continue;
            }

            if ($reported >= self::MAX_ROWS_REPORTED) {
                $lines[] = '(more objects follow; ask for a single status or a title to narrow this down)';
                break;
            }

            $lines[] = $this->line($row, $ref_id, $readable);
            $reported++;
        }

        if ($reported === 0) {
            return $this->emptyAnswer($wanted_status, $title);
        }

        return 'Learning progress of the asking user (' . $reported
            . ($reported === 1 ? ' entry' : ' entries') . "):\n" . implode("\n", $lines);
    }

    /**
     * One object's progress, as one line.
     *
     * Everything a follow-up question could need is on it: what the object is, where it sits, what
     * the status is, when it last changed and the link to open it. The model is not given a second
     * tool to look any of that up, so leaving a field out here means it cannot be asked about.
     */
    private function line(array $row, int $ref_id, ReadableDate $readable): string
    {
        $parts = [
            '- "' . $row['title'] . '" (' . $this->typeName((string) $row['type']) . ')',
            'status: ' . $this->statusName((int) $row['status']),
        ];

        // A percentage only means something for the modes that count something - a number of
        // visits, a share of the pages, a test score. The other modes leave the column at 0, and
        // "0 %" next to "completed" is a contradiction the model would try to explain.
        $percentage = (int) ($row['percentage'] ?? 0);
        if ($percentage > 0) {
            $parts[] = $percentage . '% done';
        }

        $changed = $this->moment((string) ($row['status_changed'] ?? ''));
        if ($changed !== null) {
            $parts[] = 'last change: ' . $readable->shortDateTime($changed);
        }

        $spent = (int) ($row['spent_seconds'] ?? 0);
        if ($spent > 0) {
            $parts[] = 'time spent: ' . $this->duration($spent);
        }

        $path = $this->path($ref_id);
        if ($path !== '') {
            $parts[] = 'path: ' . $path;
        }

        $link = $this->link($ref_id, (string) $row['type']);
        if ($link !== '') {
            $parts[] = 'link: ' . $link;
        }

        return implode(', ', $parts);
    }

    /**
     * The user's status rows, newest change first.
     *
     * Read straight from `ut_lp_marks` rather than through `ilTrQuery::getObjectsStatusForUser()`,
     * which wants the set of objects handed to it and exists to fill a table of one course's
     * participants. The question here is the other way round - *which* objects does this user have
     * progress in - and that is what this table answers. `status_dirty` rows are skipped: a dirty
     * row is a status ILIAS has marked as needing recalculation, and recalculating it is a write,
     * which a chat request has no business doing.
     *
     * @return list<array<string, mixed>>
     */
    private function readRows(int $user_id, ?int $status, string $title): array
    {
        $db = $this->dic->database();

        // No filter on the object type, deliberately. `ut_lp_marks` holds a row only for an object
        // that has learning progress switched on, which is already the right set - and it includes
        // the types a repository object plugin brings with it, which a hard-coded list would drop
        // the day somebody installs one.
        $where = [
            'm.usr_id = ' . $db->quote($user_id, 'integer'),
            'm.status_dirty = ' . $db->quote(0, 'integer'),
        ];

        if ($status !== null) {
            $where[] = 'm.status = ' . $db->quote($status, 'integer');
        }

        if ($title !== '') {
            $where[] = $db->like('d.title', 'text', '%' . $title . '%');
        }

        $query = 'SELECT m.obj_id, m.status, m.percentage, m.status_changed, d.title, d.type,'
            . ' r.spent_seconds + r.childs_spent_seconds AS spent_seconds'
            . ' FROM ut_lp_marks m'
            . ' JOIN object_data d ON d.obj_id = m.obj_id'
            . ' LEFT JOIN read_event r ON r.obj_id = m.obj_id AND r.usr_id = m.usr_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY m.status_changed DESC, d.title ASC';

        $db->setLimit(self::MAX_ROWS_READ, 0);
        $result = $db->query($query);

        $rows = [];
        while ($row = $db->fetchAssoc($result)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The reference the user may actually open, or null when there is none left.
     *
     * An object can sit in the repository more than once, and the copies do not share permissions;
     * the first one the user may read is the one the link should point at. A status row also
     * outlives its object - deleting a course leaves the marks behind - so a row whose object has
     * no untrashed reference is dropped rather than reported as something the user cannot open.
     */
    private function readableReference(int $obj_id): ?int
    {
        $tree = $this->dic->repositoryTree();
        // Named rather than implied: `checkAccess()` is `checkAccessOfUser()` with the id of
        // whoever `ilAccess` was built with, which is the right person in a browser and the wrong
        // one in a script that becomes somebody else. Spelling the id out costs nothing - it is the
        // same code path - and it is what lets tests/Manual/builtin_tools.php prove that two users
        // get two different answers instead of only appearing to.
        $user_id = $this->dic->user()->getId();

        foreach (ilObject::_getAllReferences($obj_id) as $ref_id) {
            $ref_id = (int) $ref_id;

            if (!$tree->isInTree($ref_id) || $tree->isDeleted($ref_id)) {
                continue;
            }

            if ($this->dic->access()->checkAccessOfUser($user_id, 'read', '', $ref_id)) {
                return $ref_id;
            }
        }

        return null;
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

            // The object itself is already named at the head of the line, and the repository root
            // is called "ILIAS" for everybody, so neither adds anything.
            if ($title !== '' && (int) ($node['child'] ?? 0) !== $ref_id) {
                $titles[] = $title;
            }
        }

        array_shift($titles);

        return implode(' > ', $titles);
    }

    private function link(int $ref_id, string $type): string
    {
        try {
            return (string) ilLink::_getLink($ref_id, $type);
        } catch (Throwable) {
            return '';
        }
    }

    private function typeName(string $type): string
    {
        $lng = $this->dic->language();

        foreach (['obj_' . $type, $type] as $key) {
            if ($lng->exists($key)) {
                return $lng->txt($key);
            }
        }

        return $type;
    }

    private function statusName(int $status): string
    {
        return match ($status) {
            ilLPStatus::LP_STATUS_IN_PROGRESS_NUM => 'in progress',
            ilLPStatus::LP_STATUS_COMPLETED_NUM => 'completed',
            ilLPStatus::LP_STATUS_FAILED_NUM => 'failed',
            default => 'not attempted',
        };
    }

    /**
     * The status the model asked for, as ILIAS numbers it, or null for "all of them".
     *
     * The synonyms are there because the model writes the word the user wrote. It gets the four
     * canonical values in the parameter description, and then a German-speaking user asks for
     * "abgeschlossen" and it passes that straight through. Accepting the obvious variants costs
     * one line each and saves a round trip that would otherwise end in an error message.
     *
     * An unrecognised word is *not* silently read as "not attempted": the caller tells the model
     * what it may use, which is the only way it can correct itself.
     */
    private function statusFilter(string $status): ?int
    {
        $normalised = strtolower(str_replace([' ', '-'], '_', $status));

        return match ($normalised) {
            'completed', 'complete', 'finished', 'done', 'abgeschlossen', 'bestanden'
                => ilLPStatus::LP_STATUS_COMPLETED_NUM,
            'in_progress', 'inprogress', 'started', 'running', 'begonnen', 'in_bearbeitung'
                => ilLPStatus::LP_STATUS_IN_PROGRESS_NUM,
            'failed', 'nicht_bestanden', 'durchgefallen'
                => ilLPStatus::LP_STATUS_FAILED_NUM,
            'not_attempted', 'notattempted', 'open', 'nicht_begonnen', 'offen'
                => ilLPStatus::LP_STATUS_NOT_ATTEMPTED_NUM,
            default => null,
        };
    }

    private function moment(string $timestamp): ?DateTimeImmutable
    {
        if ($timestamp === '' || str_starts_with($timestamp, '0000')) {
            return null;
        }

        try {
            return new DateTimeImmutable($timestamp);
        } catch (Throwable) {
            return null;
        }
    }

    private function duration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($hours > 0) {
            return $hours . ' h ' . $minutes . ' min';
        }

        return max(1, $minutes) . ' min';
    }

    private function emptyAnswer(?int $status, string $title): string
    {
        if ($status === null && $title === '') {
            return 'There is no learning progress recorded for the asking user.';
        }

        return 'No object with recorded learning progress matches that'
            . ($status !== null ? ' status (' . $this->statusName($status) . ')' : '')
            . ($title !== '' ? ' title ("' . $title . '")' : '')
            . '.';
    }
}
