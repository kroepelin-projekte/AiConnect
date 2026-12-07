<?php

namespace AiConnect\Setup;

use AiConnect\Mcp\arMcpServer;
use AiConnect\Platform\ModelId;
use AiConnect\Usage\arTokenUsage;
use AiConnect\Usage\arTokenUsageLog;
use arIndexQueue;
use arIndexState;
use ilDatabaseUpdateSteps;

class DatabaseUpdateSteps implements ilDatabaseUpdateSteps
{
    protected \ilDBInterface $db;

    public function prepare(\ilDBInterface $db): void
    {
        $this->db = $db;
    }

    public function step_1(): void
    {
        $fields = [
            'id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'date' => [
                'notnull' => true,
                'type' => 'date',
            ],
            'plugin' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
            ],
            'model' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
            ],
            'user_id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'requests' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'input_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'output_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'total_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'usage_type' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '64',
            ],
        ];

        if (!$this->db->tableExists(arTokenUsage::TABLE_NAME)) {
            $this->db->createTable(arTokenUsage::TABLE_NAME, $fields);
            $this->db->addPrimaryKey(arTokenUsage::TABLE_NAME, ['id']);

            if (!$this->db->sequenceExists(arTokenUsage::TABLE_NAME)) {
                $this->db->createSequence(arTokenUsage::TABLE_NAME);
            }
        }
    }

    public function step_2(): void
    {
        $fields = [
            'id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'ref_id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'obj_id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'type' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '50',
            ],
            'content_hash' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
            ],
            'external_document_id' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
            ],
            'last_indexed_at' => [
                'notnull' => true,
                'type' => 'date',
            ],
        ];

        if (!$this->db->tableExists(arIndexState::TABLE_NAME)) {
            $this->db->createTable(arIndexState::TABLE_NAME, $fields);
            $this->db->addPrimaryKey(arIndexState::TABLE_NAME, ['id']);
            $this->db->addIndex(arIndexState::TABLE_NAME, ['ref_id'], 'i1');

            if (!$this->db->sequenceExists(arIndexState::TABLE_NAME)) {
                $this->db->createSequence(arIndexState::TABLE_NAME);
            }
        }
    }

    public function step_3(): void
    {
        if (!$this->db->tableColumnExists(arTokenUsage::TABLE_NAME, 'usage_type')) {
            $this->db->addTableColumn(arTokenUsage::TABLE_NAME, 'usage_type', [
                'notnull' => true,
                'type' => 'text',
                'length' => '64',
                'default' => '',
            ]);
        }
    }

    public function step_4(): void
    {
        if (!$this->db->tableColumnExists(arTokenUsage::TABLE_NAME, 'input_tokens')) {
            $this->db->addTableColumn(arTokenUsage::TABLE_NAME, 'input_tokens', [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
                'default' => 0,
            ]);
        }

        if (!$this->db->tableColumnExists(arTokenUsage::TABLE_NAME, 'output_tokens')) {
            $this->db->addTableColumn(arTokenUsage::TABLE_NAME, 'output_tokens', [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
                'default' => 0,
            ]);
        }
    }

    public function step_5(): void
    {
        $fields = [
            'id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'ts' => [
                'notnull' => true,
                'type' => 'timestamp',
            ],
            'plugin' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
            ],
            'model' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
            ],
            'usage_type' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '64',
            ],
            'user_id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'input_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'output_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'thinking_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'tool_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'total_tokens' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'rounds' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'tool_calls' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'finish_reason' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '32',
            ],
        ];

        if (!$this->db->tableExists(arTokenUsageLog::TABLE_NAME)) {
            $this->db->createTable(arTokenUsageLog::TABLE_NAME, $fields);
            $this->db->addPrimaryKey(arTokenUsageLog::TABLE_NAME, ['id']);
            $this->db->addIndex(arTokenUsageLog::TABLE_NAME, ['user_id'], 'i1');
            $this->db->addIndex(arTokenUsageLog::TABLE_NAME, ['ts'], 'i2');

            if (!$this->db->sequenceExists(arTokenUsageLog::TABLE_NAME)) {
                $this->db->createSequence(arTokenUsageLog::TABLE_NAME);
            }
        }
    }

    /**
     * Sub-documents: an indexed object may now consist of several parts, each with its own row.
     *
     * Two columns and one index, and nothing is deleted or rewritten. That is deliberate. The
     * existing rows describe whole objects, which is exactly what `sub_id = ''` means, and their
     * `content_hash` keeps pointing at points that are still in the collection - so the upgrade
     * needs neither the Qdrant collection recreated nor the index table emptied. What happens
     * instead is that the first run after the upgrade finds `source_hash = ''` for every object,
     * loads each one once, and rewrites only those whose parts actually changed shape: for a wiki
     * that is all of them, for a category nothing at all.
     *
     * `sub_id` is text and not null with an empty default, because the whole-object case has to be
     * a value that an index can compare. See the field's comment in `arIndexState`.
     */
    public function step_6(): void
    {
        if (!$this->db->tableColumnExists(arIndexState::TABLE_NAME, 'sub_id')) {
            $this->db->addTableColumn(arIndexState::TABLE_NAME, 'sub_id', [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
                'default' => '',
            ]);
        }

        if (!$this->db->tableColumnExists(arIndexState::TABLE_NAME, 'source_hash')) {
            $this->db->addTableColumn(arIndexState::TABLE_NAME, 'source_hash', [
                'notnull' => true,
                'type' => 'text',
                'length' => '255',
                'default' => '',
            ]);
        }

        // The lookup the harvester does once per object is now "every row of this object", and the
        // one it does per part is "this object, this part". `i1` on ref_id alone still serves the
        // first; this serves the second, which on a wiki runs three hundred times per changed run.
        if (!$this->db->indexExistsByFields(arIndexState::TABLE_NAME, ['ref_id', 'sub_id'])) {
            $this->db->addIndex(arIndexState::TABLE_NAME, ['ref_id', 'sub_id'], 'i2');
        }
    }

    /**
     * The work list the ILIAS event listener writes into.
     *
     * Deliberately outside `kpg_aico_index_state`: that table records what **is** in the collection
     * and is read on the hot path of every harvester run, while this one records what should be
     * *looked at* and is written from ordinary web requests. Mixing them would mean an event had to
     * touch the bookkeeping of the index to say "this may have changed", which is the one thing a
     * request must not do.
     *
     * `ref_id` is the primary key with no sequence, so a second event for the same object replaces
     * the first rather than queueing the same work twice - see `arIndexQueue`.
     */
    public function step_7(): void
    {
        $fields = [
            'ref_id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'reason' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '64',
                'default' => '',
            ],
            'enqueued_at' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '8',
                'default' => 0,
            ],
        ];

        if (!$this->db->tableExists(arIndexQueue::TABLE_NAME)) {
            $this->db->createTable(arIndexQueue::TABLE_NAME, $fields);
            $this->db->addPrimaryKey(arIndexQueue::TABLE_NAME, ['ref_id']);
            // The queue is read "oldest first, up to N" on every run of the queue cron job.
            $this->db->addIndex(arIndexQueue::TABLE_NAME, ['enqueued_at'], 'i1');
        }
    }

    /**
     * The configured MCP servers, and the one that was configured before this table existed.
     *
     * Until now MCP was four `ilSetting` keys - `mcp_active`, `mcp_host`, `mcp_api_token` and
     * `mcp_tool_prompt` - which can describe exactly one server. The table replaces them, and the
     * second half of this step carries that one server over so that an installation which had it
     * configured does not silently lose it.
     *
     * The migration reads the `settings` table with SQL rather than through `ilSetting`, because a
     * database update step runs with a database handle and nothing else - no DIC, no ILIAS
     * services. The module name is the one `ilAiConnectPlugin::getSettings()` uses, which is
     * `new ilSetting(self::class)`, so the class name.
     *
     * The old keys are **left in place**. They cost nothing, and deleting configuration during an
     * upgrade is not something to do for tidiness - if this step turns out to have got the
     * migration wrong, the original values are still readable.
     */
    public function step_8(): void
    {
        $fields = [
            'id' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '4',
            ],
            'title' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '128',
                'default' => '',
            ],
            'prefix' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '32',
                'default' => '',
            ],
            'active' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '1',
                'default' => 0,
            ],
            'endpoint' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '512',
                'default' => '',
            ],
            'auth_token' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '512',
                'default' => '',
            ],
            'hint' => [
                'notnull' => false,
                'type' => 'clob',
            ],
            'catalogue' => [
                'notnull' => false,
                'type' => 'clob',
            ],
            'checked_at' => [
                'notnull' => true,
                'type' => 'integer',
                'length' => '8',
                'default' => 0,
            ],
            'last_error' => [
                'notnull' => true,
                'type' => 'text',
                'length' => '1024',
                'default' => '',
            ],
        ];

        if ($this->db->tableExists(arMcpServer::TABLE_NAME)) {
            return;
        }

        $this->db->createTable(arMcpServer::TABLE_NAME, $fields);
        $this->db->addPrimaryKey(arMcpServer::TABLE_NAME, ['id']);

        if (!$this->db->sequenceExists(arMcpServer::TABLE_NAME)) {
            $this->db->createSequence(arMcpServer::TABLE_NAME);
        }

        $this->migrateSingleMcpServer();
    }

    /**
     * Turns the four legacy `mcp_*` settings into the first row of the server table.
     *
     * Nothing is written when there was no host: an installation that never configured MCP gets an
     * empty table rather than a placeholder row that an administrator then has to understand.
     *
     * The carried-over server keeps its `mcp_active` flag, so one that was switched off stays
     * switched off. Its catalogue is empty, which means it contributes no tools until somebody
     * refreshes it in the new tab - and that is the honest state: the old code never asked the
     * server what it offered, so there is nothing to carry over.
     */
    private function migrateSingleMcpServer(): void
    {
        $module = 'ilAiConnectPlugin';
        $keys = ['mcp_active', 'mcp_host', 'mcp_api_token', 'mcp_tool_prompt'];
        $values = [];

        // Built with quote() rather than queryF(): `in()` returns a finished SQL fragment with the
        // values already quoted, and queryF() runs the whole string through vsprintf afterwards -
        // so a value containing a percent sign would break the query rather than be escaped.
        $result = $this->db->query(
            'SELECT keyword, value FROM settings WHERE module = ' . $this->db->quote($module, 'text')
            . ' AND ' . $this->db->in('keyword', $keys, false, 'text'),
        );

        while ($row = $this->db->fetchAssoc($result)) {
            $values[(string) $row['keyword']] = (string) ($row['value'] ?? '');
        }

        $host = trim($values['mcp_host'] ?? '');

        if ($host === '') {
            return;
        }

        $id = $this->db->nextId(arMcpServer::TABLE_NAME);

        $this->db->insert(arMcpServer::TABLE_NAME, [
            'id' => ['integer', $id],
            'title' => ['text', 'MCP'],
            'prefix' => ['text', 'mcp'],
            'active' => ['integer', ($values['mcp_active'] ?? '0') === '1' ? 1 : 0],
            'endpoint' => ['text', $host],
            'auth_token' => ['text', $values['mcp_api_token'] ?? ''],
            'hint' => ['clob', $values['mcp_tool_prompt'] ?? ''],
            'catalogue' => ['clob', ''],
            'checked_at' => ['integer', 0],
            'last_error' => ['text', ''],
        ]);
    }

    /**
     * Which roles may use an MCP server's tools.
     *
     * A column rather than a table, because it is a short list of ids read once per request and
     * never joined against - the same shape `harvested_types` has in `ilSetting`.
     *
     * The default is the **empty** string, which means everybody. A column defaulting to "nobody"
     * would be the safer-sounding choice and the wrong one here: every server configured before
     * this step would stop contributing tools, silently, with no error anywhere - which is the one
     * failure mode the MCP tab exists to make visible. An administration that wants to restrict a
     * server says so.
     */
    public function step_9(): void
    {
        if ($this->db->tableColumnExists(arMcpServer::TABLE_NAME, 'roles')) {
            return;
        }

        $this->db->addTableColumn(arMcpServer::TABLE_NAME, 'roles', [
            'notnull' => true,
            'type' => 'text',
            'length' => '512',
            'default' => '',
        ]);
    }

    /**
     * A count of generated pictures on both usage tables.
     *
     * A column rather than a number of tokens: the monthly table on the *Token Verbrauch* tab sums
     * `total_tokens` over every usage type on purpose, and a picture written into it would make the
     * one table that explains the bill wrong by an amount nobody can read off it. Default 0, so every
     * row written before this step - and every row that is not a picture - counts none.
     */
    public function step_10(): void
    {
        foreach ([arTokenUsage::TABLE_NAME, arTokenUsageLog::TABLE_NAME] as $table) {
            if (!$this->db->tableExists($table) || $this->db->tableColumnExists($table, 'image_count')) {
                continue;
            }

            $this->db->addTableColumn($table, 'image_count', [
                'notnull' => true,
                'type' => 'integer',
                'length' => 4,
                'default' => 0,
            ]);
        }
    }

    /**
     * The three configured models lose the `"<Platform>: "` prefix earlier versions stored.
     *
     * Since the platform is configured in the plugin's .env file there is only one, and the prefix
     * named something that no longer exists. Every reader goes through `ModelId::normalize()` as well
     * - so an installation whose plugin was updated before this step ran keeps working, and so does
     * a database restored from before it. This step only makes the stored values say what they mean.
     *
     * The usage tables are left as they are: their `model` column records what was used at the time.
     *
     * SQL rather than `ilSetting`, for the reason given at step_8: the setup has no `ilSetting` it
     * could construct for the plugin's module.
     */
    public function step_11(): void
    {
        $module = 'ilAiConnectPlugin';
        $keys = ['completions_model', 'embeddings_model', 'image_model'];

        $result = $this->db->query(
            'SELECT keyword, value FROM settings WHERE module = ' . $this->db->quote($module, 'text')
            . ' AND ' . $this->db->in('keyword', $keys, false, 'text'),
        );

        $updates = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $value = (string) ($row['value'] ?? '');
            $normalized = ModelId::normalize($value);
            if ($normalized !== $value) {
                $updates[(string) $row['keyword']] = $normalized;
            }
        }

        foreach ($updates as $keyword => $value) {
            $this->db->update(
                'settings',
                ['value' => ['text', $value]],
                ['module' => ['text', $module], 'keyword' => ['text', $keyword]],
            );
        }
    }
}
