<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A data collection: its tables, the columns they have, and - where it is safe - their records.
 *
 * ## The shape of the data
 *
 * ```
 * object_data (type 'dcl', obj_id)
 *   └─ il_dcl_table   id, obj_id, title, description, is_visible,
 *                     view_own_records_perm, limited, limit_start, limit_end
 *       ├─ il_dcl_field  id, table_id, title, description
 *       └─ il_dcl_record id, table_id, owner, last_update
 *           └─ il_dcl_record_field → il_dcl_stloc1/2/3_value
 * ```
 *
 * A cell's value is three joins down, in one of three storage tables chosen by the field's
 * datatype, and for a `reference` or `ilias_reference` field the stored value is an id rather than
 * text. Records are therefore read through the field models (`getPlainText()`), never through raw
 * SQL - the model is the only thing that knows how to turn a stored value back into what a user
 * sees.
 *
 * ## Which tables may contribute records, and which may not
 *
 * Table names and column names are safe in every case and are always indexed: they are what
 * somebody searching for "wo steht die Liste der Ansprechpartner" is actually matching. Records are
 * different, and three table-level settings each veto them outright:
 *
 * | Setting | Records indexed? |
 * |---|---|
 * | `view_own_records_perm = 1` | **Never.** Each user sees only the rows they own. The `roles` prefilter is role-based and `checkAccess('read')` is object-based; neither can express "owner", so there is no way to index these safely. |
 * | `is_visible = 0` | No - the table is hidden in the interface. |
 * | `limited = 1` | No - visibility depends on the clock and the harvester runs hourly, so an index built now would still be serving rows after the window shut. |
 *
 * ## One document per record, and the cap that is gone with it
 *
 * A data collection is the one object in the repository that can produce thousands of documents
 * on its own. While the index was keyed by `ref_id` all of them were one document, truncated by
 * `max_content_chars` at whatever row the limit happened to fall on, and the fifty-per-table cap
 * was the honest stopgap: partial on purpose rather than cut off mid-row.
 *
 * Since sub-documents each record is its own document, with the record id as `sub_id` and a deep
 * link to its detailed view, and the cap is gone - it could now only mean records that are
 * silently not indexed. The collection itself stays one document too, carrying the table names,
 * their descriptions and their columns, which is what somebody searching for "wo steht die Liste
 * der Ansprechpartner" is matching.
 */
final class DataCollectionContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'dcl';

    /** How long the stand-in title of a record may get before the record id is used instead. */
    private const int MAX_SUB_TITLE_CHARS = 80;

    /**
     * Whether a table view's detailed view can be opened, by table view id.
     *
     * @var array<int, bool>
     */
    private array $detailed_view_usable = [];

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    /**
     * The collection itself: its tables, their descriptions and their column names.
     *
     * The records are documents of their own. What stays here is the structure, and that is what
     * somebody searching for "wo steht die Liste der Ansprechpartner" is actually matching.
     */
    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $type = $obj->getType();
        $raw_content = $this->initObjectContent($obj);
        $raw_content .= "Content: {$this->getTables($obj->getId())}\n";

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $obj->getTitle(),
            description: $obj->getDescription(),
            raw_text: $raw_content,
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    private function getTables(int $obj_id): string
    {
        $max_chars = $this->getMaxContentChars();
        $text = '';

        foreach ($this->getTableRows($obj_id) as $table) {
            if ($max_chars > 0 && mb_strlen($text) >= $max_chars) {
                break;
            }

            $title = trim((string) ($table['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $text .= '## ' . $title . "\n";

            $description = trim((string) ($table['description'] ?? ''));
            if ($description !== '') {
                $text .= $description . "\n";
            }

            $fields = $this->getFieldTitles((int) $table['id']);
            if ($fields !== []) {
                $text .= 'Spalten: ' . implode(', ', $fields) . "\n";
            }

            $text .= "\n";
        }

        return $text;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getTableRows(int $obj_id): array
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT id, title, description, is_visible, view_own_records_perm, limited'
            . ' FROM il_dcl_table WHERE obj_id = %s ORDER BY table_order, id',
            ['integer'],
            [$obj_id],
        );

        $tables = [];
        while ($row = $db->fetchAssoc($set)) {
            $tables[] = $row;
        }

        return $tables;
    }

    /**
     * @param array<string, mixed> $table
     */
    private function mayIndexRecords(array $table): bool
    {
        return !(bool) ($table['view_own_records_perm'] ?? false)
            && (bool) ($table['is_visible'] ?? false)
            && !(bool) ($table['limited'] ?? false);
    }

    /**
     * @return list<string>
     */
    private function getFieldTitles(int $table_id): array
    {
        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT title FROM il_dcl_field WHERE table_id = %s ORDER BY id',
            ['integer'],
            [$table_id],
        );

        $fields = [];
        while ($row = $db->fetchAssoc($set)) {
            $title = trim((string) ($row['title'] ?? ''));
            if ($title !== '') {
                $fields[] = $title;
            }
        }

        return $fields;
    }

    /**
     * The collection, then one document per record.
     *
     * A record is the natural document here: short, self-contained and shaped like an answer -
     * closer to a glossary term than to a page of prose, which is exactly what retrieval likes.
     * Only the tables that pass all three visibility settings contribute records; for the others
     * the object document still carries their name and their columns.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        $obj = $this->getObject($ref_id);
        $type = $obj->getType();
        $collection_title = $obj->getTitle();
        $url = $this->getUrl($ref_id, $type);

        foreach ($this->getTableRows($obj->getId()) as $table) {
            if (!$this->mayIndexRecords($table)) {
                continue;
            }

            $table_id = (int) $table['id'];
            $table_title = trim((string) ($table['title'] ?? ''));

            foreach ($this->recordTexts($table_id) as $record_id => $lines) {
                yield $this->buildLoadedContent(
                    ref_id: $ref_id,
                    obj_type: $type,
                    url: $url,
                    title: $collection_title,
                    description: $obj->getDescription(),
                    raw_text: $this->initObjectContent($obj, $table_title === '' ? null : $table_title)
                        . 'Content: ' . ($table_title === '' ? '' : 'Tabelle: ' . $table_title . "\n")
                        . $lines . "\n",
                    metadata: [
                        'ref_id' => $ref_id,
                        'type' => $type,
                    ],
                    sub_id: (string) $record_id,
                    sub_title: $this->recordTitle($table_title, $lines, $record_id),
                    sub_url: $this->recordUrl($ref_id, $table_id, $record_id),
                );
            }
        }
    }

    /**
     * Every record of one table as labelled lines, keyed by record id.
     *
     * "Feldname: Wert" per line rather than a comma-separated row, because a record read that way
     * is self-contained: a chunk of it still says which column each value belongs to, where a bare
     * row would be a list of values with the header several hundred characters above.
     *
     * The values go through the **field models** (`getPlainText()`), never raw SQL: a `reference`
     * or `ilias_reference` field stores an id, and only the model turns it back into the text a
     * user sees.
     *
     * There is no cap left. `MAX_RECORDS_PER_TABLE` existed because a data collection was one
     * document and its records had nowhere else to be - fifty was the number at which one object
     * stopped crowding out the rest of the index. Each record is its own document now, so the cap
     * would only mean records that are silently not indexed, which is the failure sub-documents
     * were built to end.
     *
     * @return \Generator<int, string>
     */
    private function recordTexts(int $table_id): \Generator
    {
        try {
            $table = \ilDclCache::getTableCache($table_id);
            $records = $table->getRecords();
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect DataCollectionContentProvider: could not read the records of table_id=%d: %s',
                $table_id,
                $e->getMessage(),
            ));

            return;
        }

        foreach ($records as $record) {
            $lines = '';

            try {
                foreach ($record->getRecordFields() as $record_field) {
                    $value = trim((string) $record_field->getPlainText());
                    if ($value === '') {
                        continue;
                    }

                    $lines .= $record_field->getField()->getTitle() . ': ' . $value . "\n";
                }
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'AiConnect DataCollectionContentProvider: skipping a record of table_id=%d: %s',
                    $table_id,
                    $e->getMessage(),
                ));

                continue;
            }

            if ($lines === '') {
                continue;
            }

            yield (int) $record->getId() => $lines;
        }
    }

    /**
     * A cheap signal for "the detailed view page of this table's view changed".
     *
     * The view id and the page's `last_change`, which moves whenever an author edits the page -
     * including the edit that first gives it content and so first makes the records linkable. It
     * is deliberately a timestamp rather than `hasUsableDetailedView()`: this runs for every table
     * on every harvester run, and a plain query beats building a page object and parsing its DOM.
     */
    private function detailedViewStamp(int $table_id): string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT v.id, p.last_change FROM il_dcl_tableview AS v'
            . ' LEFT JOIN page_object AS p ON p.page_id = v.id AND p.parent_type = %s'
            . ' WHERE v.table_id = %s ORDER BY v.id',
            ['text', 'integer'],
            [\ilDclDetailedViewDefinition::PARENT_TYPE, $table_id],
        );

        $stamps = [];
        while ($row = $db->fetchAssoc($set)) {
            $stamps[] = ((string) $row['id']) . '@' . ((string) ($row['last_change'] ?? ''));
        }

        return implode(',', $stamps);
    }

    /**
     * Whether this table view has a detailed view a reader can actually open.
     *
     * Memoised: a table's records all share one view, so without this a table with a thousand
     * rows would build the same page object a thousand times.
     */
    private function hasUsableDetailedView(int $tableview_id): bool
    {
        if (array_key_exists($tableview_id, $this->detailed_view_usable)) {
            return $this->detailed_view_usable[$tableview_id];
        }

        try {
            $usable = (new \ilDclDetailedViewDefinition($tableview_id))->isActive();
        } catch (\Throwable $e) {
            // A view whose page cannot even be built has no detailed view to open.
            $usable = false;
        }

        return $this->detailed_view_usable[$tableview_id] = $usable;
    }

    /**
     * What a result row calls one record.
     *
     * A record has no title of its own, so the first value it carries stands in for one - it is
     * the leftmost column, which in practice is what the table is keyed by. The table's name goes
     * in front so that a row in a result list says which list the entry is from. The record id is
     * the fallback for a record whose first value is unreadably long or missing.
     */
    private function recordTitle(string $table_title, string $lines, int $record_id): string
    {
        $first = trim(strtok($lines, "\n") ?: '');
        $value = trim((string) substr($first, (int) strpos($first, ':') + 1));

        if ($value === '' || mb_strlen($value) > self::MAX_SUB_TITLE_CHARS) {
            $value = '#' . $record_id;
        }

        return $table_title === '' ? $value : $table_title . ': ' . $value;
    }

    /**
     * The deep link to one record's detailed view.
     *
     * `ilObjDataCollectionGUI::_goto()` parses `dcl_<ref_id>_<table_id>_<view_id>_<record_id>` and
     * redirects to `ilDclDetailedViewGUI::renderRecord` when the record id is there. The view id
     * is not optional in practice - the detailed view is defined per table view - so the table's
     * first view is looked up rather than passed as 0.
     *
     * Deliberately **not** `ilDclTableView::createOrGetStandardView()`, although that is the
     * method whose name fits: its create branch reads `ref_id` from the query string and throws
     * outside an HTTP request (an ILIAS core bug). A table
     * without a view is answered with no link instead - indexing must not create anything.
     *
     * ## Why the detailed view has to be asked, not assumed
     *
     * `renderRecord` refuses with *permission_denied* unless the table view's detailed view is
     * **active**, and `ilDclDetailedViewDefinition::isActive()` means more than the page's `active`
     * column: it is false while the page carries no enabled content element, which is its state
     * until an author builds one. A data collection's tables have no detailed view by default.
     *
     * Linking there anyway is worse than not linking: the reader follows a search hit and is told
     * they have no permission, for a record the record list would have shown them. So the question
     * is put to ILIAS's own class - the same one `ilDclDetailedViewGUI::checkAccess()` asks, minus
     * the GUI around it - and a view without a usable detailed view gets no deep link. The hit
     * then links to the collection, which is what `VectorSearchHit::targetUrl()` falls back to.
     */
    private function recordUrl(int $ref_id, int $table_id, int $record_id): ?string
    {
        if ($record_id <= 0 || $table_id <= 0) {
            return null;
        }

        try {
            // ActiveRecord::get() keys its result by primary key, so the first entry is not at 0.
            $view = \ilDclTableView::where(['table_id' => $table_id])->orderBy('id')->first();

            if (!$view instanceof \ilDclTableView) {
                return null;
            }

            if (!$this->hasUsableDetailedView((int) $view->getId())) {
                return null;
            }

            return \ilLink::_getLink($ref_id, self::TYPE, [
                'table_id' => $table_id,
                'tableview_id' => $view->getId(),
                'record_id' => $record_id,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not build the deep link for record %d of table_id=%d: %s',
                $record_id,
                $table_id,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * Built from the table definitions and `il_dcl_record.last_update`.
     *
     * The definitions are hashed by value - they are a handful of short rows and have no timestamp
     * of their own - while the records, which can be thousands, are summarised by a count and a
     * high-water mark per table. Editing a record moves `last_update`; adding or deleting one moves
     * the count. Only tables that may contribute records are counted, so flipping one of the three
     * settings changes the signature through the definition hash and the records appear or vanish
     * on the next run.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        $db = $this->dic->database();
        $parts = [];

        foreach ($this->getTableRows($obj_id) as $table) {
            $table_id = (int) $table['id'];

            $parts[] = implode('/', [
                (string) $table_id,
                (string) ($table['title'] ?? ''),
                (string) ($table['description'] ?? ''),
                (string) ($table['is_visible'] ?? ''),
                (string) ($table['view_own_records_perm'] ?? ''),
                (string) ($table['limited'] ?? ''),
                implode(',', $this->getFieldTitles($table_id)),
                // Whether the records of this table get a deep link at all depends on the table
                // view's detailed view page, and nothing else in this signature can see it. An
                // author building that page turns every record's link on; without this the
                // records would keep their linkless payload until something else changed.
                $this->detailedViewStamp($table_id),
            ]);

            if (!$this->mayIndexRecords($table)) {
                continue;
            }

            $set = $db->queryF(
                'SELECT COUNT(*) AS records, MAX(last_update) AS newest FROM il_dcl_record WHERE table_id = %s',
                ['integer'],
                [$table_id],
            );

            $row = $db->fetchAssoc($set) ?: [];
            $parts[] = ((string) ($row['records'] ?? '0')) . '@' . ((string) ($row['newest'] ?? ''));
        }

        return $this->hashText(implode("\n", $parts));
    }
}
