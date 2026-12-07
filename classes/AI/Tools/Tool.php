<?php

declare(strict_types=1);

namespace AiConnect\Tools;

use AiConnect\AccessControlledStore;
use AiConnect\DataHarvester\AiIndexingContext;
use AiConnect\DataHarvester\Config;
use AiConnect\Mcp\arMcpServer;
use AiConnect\Mcp\ToolCatalogue;
use AiConnect\Tools\BuiltIn\CalendarTool;
use AiConnect\Tools\BuiltIn\DateTimeTool;
use AiConnect\Tools\BuiltIn\DueItemsTool;
use AiConnect\Tools\BuiltIn\LearningProgressTool;
use AiConnect\Tools\BuiltIn\MailSearchTool;
use AiConnect\Tools\BuiltIn\PageFinderTool;
use AiConnect\UnknownPlatformException;
use ilAiConnectPlugin;
use ILIAS\DI\Container;
use ilSetting;
use Symfony\AI\Agent\Bridge\SimilaritySearch\SimilaritySearch;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolFactory\ChainFactory;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Store\Retriever;
use Symfony\AI\Store\StoreInterface;
use Throwable;

class Tool
{
    /**
     * The tools every consumer gets without asking for them.
     *
     * `addSimilaritySearchTool()` is opt-in because it costs something to set up - a configured
     * vector store - and because not every consumer wants the model searching the repository.
     * These are different: they answer questions about the asking user and about the clock, they
     * need nothing but ILIAS itself, and a consumer that had to remember to register them would
     * simply not - which is how a chatbot ends up insisting it cannot know what day it is.
     *
     * The tools of the configured MCP servers join them, for the same reason and by the same
     * route - see `addMcpServerTools()`.
     *
     * Each entry carries
     *
     * - `name`     the name the model calls it by. It reaches the provider as written, so it stays
     *              within `[a-zA-Z0-9_-]` and is prefixed `ilias_` to say where the answer comes
     *              from - a model with an MCP server attached may well see a second calendar tool.
     * - `setting`  the administration switch, read as "on unless it says 0". A new installation
     *              therefore has all four without anybody configuring anything, and an
     *              administration that has to switch one off - the mailbox is the obvious
     *              candidate - can.
     * - `lang`     the language variable holding the description the model reads. It decides *when*
     *              the tool is called and is the one piece of these tools that is translated, so
     *              that a German installation describes them in German.
     * - `personal` whether the tool answers with something that belongs to one person. Those are
     *              not registered for the anonymous account: it is shared by everyone who is not
     *              logged in, so "my appointments" has no meaning there, and any answer would be
     *              about whatever ILIAS happens to have recorded against that account.
     *
     * @var array<class-string, array{name: string, setting: string, lang: string, personal: bool}>
     */
    private const array BUILT_IN_TOOLS = [
        DateTimeTool::class => [
            'name' => 'ilias_current_datetime',
            'setting' => 'builtin_tool_datetime_active',
            'lang' => 'builtin_tool_datetime_description',
            'personal' => false,
        ],
        LearningProgressTool::class => [
            'name' => 'ilias_learning_progress',
            'setting' => 'builtin_tool_learning_progress_active',
            'lang' => 'builtin_tool_learning_progress_description',
            'personal' => true,
        ],
        CalendarTool::class => [
            'name' => 'ilias_calendar_appointments',
            'setting' => 'builtin_tool_calendar_active',
            'lang' => 'builtin_tool_calendar_description',
            'personal' => true,
        ],
        MailSearchTool::class => [
            'name' => 'ilias_mail_search',
            'setting' => 'builtin_tool_mail_active',
            'lang' => 'builtin_tool_mail_description',
            'personal' => true,
        ],
        DueItemsTool::class => [
            'name' => 'ilias_due_items',
            'setting' => 'builtin_tool_due_items_active',
            'lang' => 'builtin_tool_due_items_description',
            'personal' => true,
        ],
        // Not `personal`: it answers "where is X in this ILIAS", which is navigation help rather
        // than somebody's data. What it shows is decided per request anyway - the menu is the
        // asking user's own, and every administration page is checked against RBAC - so the
        // anonymous account simply gets the guest menu, which is the correct answer for it.
        PageFinderTool::class => [
            'name' => 'ilias_find_page',
            'setting' => 'builtin_tool_pages_active',
            'lang' => 'builtin_tool_pages_description',
            'personal' => false,
        ],
    ];

    /**
     * The English descriptions, for an installation whose language variables have not been
     * reloaded yet and for a language the plugin does not translate. Deliberately a copy of the
     * English language file rather than a pointer to it: this has to work when the language table
     * cannot answer at all.
     *
     * @var array<string, string>
     */
    private const array FALLBACK_DESCRIPTIONS = [
        'builtin_tool_datetime_description' => 'Returns the current date, time, weekday and calendar week in the user\'s time zone. Call this before answering anything that depends on "today", "tomorrow", "this week" or on whether a date has passed - you have no clock of your own.',
        'builtin_tool_learning_progress_description' => 'Returns the asking user\'s own learning progress in ILIAS: which courses, learning modules, tests and other objects they have not started, are working on, have completed or have failed, with the percentage, the last change and a link. Call this for questions about what the user has done, finished or still has open. It never returns anyone else\'s progress.',
        'builtin_tool_calendar_description' => 'Returns the appointments in the asking user\'s own ILIAS calendar - personal appointments, course and group appointments, sessions and exercise deadlines - for a period around today, with date, time, location and calendar. Call this for questions about appointments, deadlines or what is coming up. Ask for the current date first if you need to work out the period.',
        'builtin_tool_mail_description' => 'Searches the asking user\'s own ILIAS mailbox for a word or phrase in the subject or the message text and returns the matching mails with sender, date, subject and an excerpt. Call this for questions about what somebody wrote to the user or what the user was told by mail. It never reads anyone else\'s mailbox.',
        'builtin_tool_due_items_description' => 'Returns everything with a date on it that concerns the asking user, overdue entries included: their open tasks with deadlines (exercise submissions, surveys, own drafts), the availability periods of objects that start or end soon, and the examination periods of tests. Call this for "what do I have to do?", "what is due?", "which test do I have to sit today?" and anything about deadlines. Ask for the current date first if you need to work out a period.',
        'builtin_tool_pages_description' => 'Finds a page of this ILIAS installation and returns its link: entries of the user\'s main menu, and - for administrators - the pages of the administration with the topics each one covers. Call this for "where do I find ...?" and "where do I configure ...?". Never invent a menu path; ask here instead. It finds the page a setting lives on, not the individual setting, so name the page in your answer and leave the last step to the reader.',
    ];

    private array $tools = [];
    private AiIndexingContext $ai;
    private array $user_roles;
    private MemoryToolFactory $tool_factory;
    private McpToolFactory $mcp_factory;
    private ?AccessControlledStore $store = null;
    private int $top_k;

    /**
     * @throws UnknownPlatformException
     */
    public function __construct(
        private readonly ilSetting $settings,
        private readonly Container $dic,
    ) {
        $this->ai = new AiIndexingContext(
            Config::COLLECTION_NAME,
            // documents_per_batch is irrelevant for retrieval (Tool only reads from the store),
            // so the fallback constant is fine here - it's never used.
            Config::DOCUMENTS_PER_BATCH_FALLBACK,
            Config::EMBEDDING_DIMENSIONS,
            (int) $this->settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK),
            (int) $this->settings->get('overlap', (string) Config::OVERLAP_FALLBACK),
        );

        // Get string array of all roles of user.
        $this->user_roles = array_map(
            'strval',
            $this->dic->rbac()->review()->assignedRoles($this->dic->user()->getId()),
        );

        $this->top_k = (int) $this->settings->get('top_k', (string) Config::TOP_K_FALLBACK);

        // Store decorator. Adds filtering to qdrant query.
        $store = $this->ai->getStore();
        if ($store instanceof StoreInterface) {
            $this->store = new AccessControlledStore($store, $this->user_roles, $this->top_k);
        }

        $this->tool_factory = new MemoryToolFactory();
        $this->mcp_factory = new McpToolFactory();

        $this->addBuiltInTools();
        $this->addMcpServerTools();
    }

    /**
     * Register the always-on tools.
     *
     * Called from the constructor, so every Model has them from the moment it exists - there is no
     * order of calls in which a consumer could end up without them, and no way to forget.
     *
     * Nothing in here may throw. A tool that cannot be described is one tool the model does not
     * have; a constructor that throws is a consumer plugin that cannot ask the model anything at
     * all, and the two are not remotely the same size of problem.
     */
    private function addBuiltInTools(): void
    {
        $user_id = $this->dic->user()->getId();
        $anonymous = $user_id === 0 || (defined('ANONYMOUS_USER_ID') && $user_id === ANONYMOUS_USER_ID);

        foreach (self::BUILT_IN_TOOLS as $class => $definition) {
            if ($definition['personal'] && $anonymous) {
                continue;
            }

            // Absent means on: the switches are introduced with these tools, so every installation
            // that already exists has no row for them and is meant to get them.
            if ($this->settings->get($definition['setting'], '1') !== '1') {
                continue;
            }

            try {
                $this->tool_factory->addTool(
                    $class,
                    $definition['name'],
                    $this->describe($definition['lang']),
                );

                $this->tools[] = new $class();
            } catch (Throwable $e) {
                ilAiConnectPlugin::getLogger()->warning(sprintf(
                    'AiConnect: built-in tool %s could not be registered: %s',
                    $definition['name'],
                    $e->getMessage(),
                ));
            }
        }
    }

    /**
     * The description the model reads, from the plugin's language files.
     *
     * Language variables are cached in the database and a new one renders as `-key-` until
     * *Reload Languages* has been run. That marker as a tool description would be worse than a bad
     * description: the model would have no idea what the tool is for and would either never call it
     * or call it for everything. So the marker is recognised and the compiled-in English text is
     * used instead - which is also what an installation gets whose language the plugin does not
     * translate.
     */
    private function describe(string $lang_key): string
    {
        try {
            $plugin = $this->dic['component.factory']->getPlugin(ilAiConnectPlugin::PLUGIN_ID);
            $text = trim($plugin->txt($lang_key));

            if ($text !== '' && !str_starts_with($text, '-') && !str_contains($text, 'MISSING')) {
                return $text;
            }
        } catch (Throwable) {
            // fall through to the built-in text
        }

        return self::FALLBACK_DESCRIPTIONS[$lang_key] ?? '';
    }

    /**
     * The registrations of the configured MCP servers.
     *
     * Always on, exactly like the built-in tools, and for the same reason: a consumer plugin that
     * had to remember to ask for them would not, and an administrator who has configured a server
     * has already said that they want it used. The per-server *aktiv* switch is where that decision
     * is taken back.
     *
     * **Nothing here touches the network.** The tool names, descriptions and schemas come from the
     * catalogue cached on the server's row, so a chat message costs no round trip however many
     * servers are configured and however many of them are currently down. The connection happens
     * inside `McpTool::__invoke()`, in the request that actually calls a tool.
     *
     * **A server restricted to roles is skipped here, not refused later.** Somebody without the
     * role is never told the tool exists: the model cannot offer it, cannot mention it, and the
     * description costs them no tokens. Refusing at call time would leave the model with a tool it
     * runs into and is turned away from, which makes for a worse answer than not having it. This is
     * also the only gate there is - an MCP server has no ILIAS permission concept behind it, unlike
     * the vector index, where `ilAccess` checks every hit again.
     *
     * Nothing here may throw either - a consumer plugin that cannot build a `Model` cannot ask the
     * model anything at all, which is a far bigger problem than a missing tool.
     */
    private function addMcpServerTools(): void
    {
        try {
            $servers = arMcpServer::active();
        } catch (Throwable $e) {
            // Before the database update step has run there is no table, and every Model would
            // otherwise die on a missing one.
            ilAiConnectPlugin::getLogger()->warning(
                'AiConnect: the configured MCP servers could not be read: ' . $e->getMessage(),
            );

            return;
        }

        $catalogue = new ToolCatalogue($this->settings);

        foreach ($servers as $server) {
            try {
                if (!$server->isAllowedFor($this->user_roles)) {
                    continue;
                }

                $remote_tools = $catalogue->cached($server);

                if ($remote_tools === []) {
                    // A server whose catalogue has never been fetched contributes nothing. Saying
                    // so in the log is the only way the administration finds out, because there is
                    // no error anywhere else - the model simply does not have the tools.
                    ilAiConnectPlugin::getLogger()->info(sprintf(
                        'AiConnect: the MCP server "%s" (%d) is active but has no cached tool catalogue.',
                        $server->getTitle(),
                        $server->getId(),
                    ));

                    continue;
                }

                $tool = new McpTool($server, $this->settings, $this->user_roles);
                $this->mcp_factory->register($tool, $remote_tools);
                $this->tools[] = $tool;
            } catch (Throwable $e) {
                ilAiConnectPlugin::getLogger()->warning(sprintf(
                    'AiConnect: the MCP server "%s" (%d) could not be registered: %s',
                    $server->getTitle(),
                    $server->getId(),
                    $e->getMessage(),
                ));
            }
        }
    }

    /**
     * The toolbox the agent is built with.
     *
     * Two of the three arguments are there because of MCP and are not interchangeable with the
     * defaults:
     *
     * - the **factory** is a chain, because `MemoryToolFactory` answers by class name or object and
     *   `McpToolFactory` only by object, and a tool the first cannot place has to reach the second;
     * - the **argument resolver** is the MCP one, because the default resolves a call by reflecting
     *   on the target method and would call every remote tool with no arguments at all. See
     *   `McpArgumentResolver` for why that fails quietly rather than loudly.
     *
     * When no MCP server contributes anything, both fall back to exactly the previous behaviour:
     * the chain has one usable factory and the resolver delegates every call.
     */
    public function getToolBox(): Toolbox
    {
        if ($this->mcp_factory->isEmpty()) {
            return new Toolbox($this->tools, $this->tool_factory);
        }

        return new Toolbox(
            $this->tools,
            new ChainFactory([$this->tool_factory, $this->mcp_factory]),
            new McpArgumentResolver(),
        );
    }

    public function addSimilaritySearchTool(): void
    {
        if (!$this->settings->get('store_active') || !$this->store) {
            return;
        }

        $retriever = new Retriever(
            $this->store,
            $this->ai->getVectorizer(),
        );

        $similaritySearch = new AccessControlledSimilaritySearch(
            new SimilaritySearch($retriever),
        );

        $this->tool_factory->addTool(
            AccessControlledSimilaritySearch::class,
            Config::COLLECTION_NAME,
            $this->settings->get('similarity_search_prompt', ''),
        );

        $this->tools[] = $similaritySearch;
    }

    /**
     * Kept so that a consumer that used to call this still compiles, and does nothing.
     *
     * The configured servers are registered in the constructor now (`addMcpServerTools()`), so
     * there is nothing left for a consumer to ask for. It is not removed because removing it would
     * break a plugin outside this repository for no gain, and it is not deprecated in favour of
     * anything because there is no replacement to point at - the tools are simply already there.
     *
     * @deprecated MCP servers are registered from the administration configuration.
     */
    public function addMcpTool(): void {}

    public function addTool(string $class, string $name, string $description, string $method): void
    {
        $this->tool_factory->addTool(
            $class,
            $name,
            $description,
            $method,
        );
        $this->tools[] = new $class();
    }
}
