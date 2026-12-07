<?php

declare(strict_types=1);

use AiConnect\Config\GlobalRoles;
use AiConnect\Config\McpServerTab;
use AiConnect\ImageGeneration\ImageGenerationConfig;
use AiConnect\Config\Secrets;
use AiConnect\Config\SecretsPanel;
use AiConnect\Config\UsageDashboard;
use AiConnect\Config\UsageTableDataRetrieval;
use AiConnect\Platform\Catalog\ModelClassifier;
use AiConnect\Platform\Catalog\ModelKind;
use AiConnect\Platform\ModelId;
use AiConnect\Platform\PlatformConfig;
use AiConnect\PlatformFactory;
use AiConnect\PlatformModelCatalog;
use AiConnect\UnknownPlatformException;
use AiConnect\DataHarvester\AiIndexingContext;
use AiConnect\Usage\arTokenUsage;
use AiConnect\Usage\BudgetConfig;
use ILIAS\Data\DateFormat\FormatBuilder;
use ILIAS\UI\Component\Input\Container\Form\Standard;
use ILIAS\UI\Component\Input\Container\Form\FormInput;
use ILIAS\DI\Container;
use AiConnect\DataHarvester\Config;
use AiConnect\DataHarvester\HarvestableTypes;
use AiConnect\DataHarvester\ForumContentProvider;

/**
 * @ilCtrl_IsCalledBy ilAiConnectConfigGUI: ilObjComponentSettingsGUI
 */
class ilAiConnectConfigGUI extends ilPluginConfigGUI implements ilCtrlSecurityInterface
{
    public const string SHOW_CONFIG = 'configure';
    public const string SAVE_CONFIG = 'saveConfigForm';
    public const string SHOW_INDEX_CONFIG = 'showIndexConfig';
    public const string SAVE_INDEX_CONFIG = 'saveIndexConfig';
    public const string SHOW_TOOL_CONFIG = 'showToolConfig';
    public const string SAVE_TOOL_CONFIG = 'saveToolConfig';
    public const string SHOW_IMAGE_CONFIG = 'showImageConfig';
    public const string SAVE_IMAGE_CONFIG = 'saveImageConfig';
    public const string SHOW_MCP_CONFIG = 'showMcpConfig';
    public const string MCP_SAVE_TIMEOUT = 'saveMcpTimeout';
    public const string MCP_SERVER_FORM = 'showMcpServerForm';
    public const string MCP_SAVE_SERVER = 'saveMcpServer';
    public const string MCP_DELETE = 'deleteMcpServer';
    public const string MCP_REFRESH = 'refreshMcpCatalogue';
    public const string MCP_REFRESH_ALL = 'refreshAllMcpCatalogues';
    public const string MCP_SHOW_TOOLS = 'showMcpTools';
    public const string SHOW_TOKEN_USAGE_TABLE = 'showTokenUsageTable';
    public const string TRUNCATE_INDEX_TABLE = 'truncateIndexTable';
    public const string TRUNCATE_USAGE_TABLE = 'truncateUsageTable';
    public const string RECREATE_COLLECTION = 'recreateCollection';
    public const string DELETE_LEGACY_KEYS = 'deleteLegacyKeys';
    public const string REFRESH_MODEL_CATALOG = 'refreshModelCatalog';

    /**
     * The commands this GUI answers, and which tab each of them belongs under.
     *
     * A map rather than a `switch` with a list of cases, because with six tabs the two questions
     * "is this command mine?" and "which tab is highlighted while it runs?" have to be answered
     * together. A command missing from here is not dispatched at all, which is what keeps an
     * arbitrary `cmd` in the query string from reaching a method.
     *
     * @var array<string, string>
     */
    private const array COMMAND_TABS = [
        self::SHOW_CONFIG => self::SHOW_CONFIG,
        self::SAVE_CONFIG => self::SHOW_CONFIG,
        self::DELETE_LEGACY_KEYS => self::SHOW_CONFIG,
        self::REFRESH_MODEL_CATALOG => self::SHOW_CONFIG,
        self::SHOW_INDEX_CONFIG => self::SHOW_INDEX_CONFIG,
        self::SAVE_INDEX_CONFIG => self::SHOW_INDEX_CONFIG,
        self::TRUNCATE_INDEX_TABLE => self::SHOW_INDEX_CONFIG,
        self::RECREATE_COLLECTION => self::SHOW_INDEX_CONFIG,
        self::SHOW_TOOL_CONFIG => self::SHOW_TOOL_CONFIG,
        self::SAVE_TOOL_CONFIG => self::SHOW_TOOL_CONFIG,
        self::SHOW_IMAGE_CONFIG => self::SHOW_IMAGE_CONFIG,
        self::SAVE_IMAGE_CONFIG => self::SHOW_IMAGE_CONFIG,
        self::SHOW_MCP_CONFIG => self::SHOW_MCP_CONFIG,
        self::MCP_SAVE_TIMEOUT => self::SHOW_MCP_CONFIG,
        self::MCP_SERVER_FORM => self::SHOW_MCP_CONFIG,
        self::MCP_SAVE_SERVER => self::SHOW_MCP_CONFIG,
        self::MCP_DELETE => self::SHOW_MCP_CONFIG,
        self::MCP_REFRESH => self::SHOW_MCP_CONFIG,
        self::MCP_REFRESH_ALL => self::SHOW_MCP_CONFIG,
        self::MCP_SHOW_TOOLS => self::SHOW_MCP_CONFIG,
        self::SHOW_TOKEN_USAGE_TABLE => self::SHOW_TOKEN_USAGE_TABLE,
        self::TRUNCATE_USAGE_TABLE => self::SHOW_TOKEN_USAGE_TABLE,
    ];

    /**
     * The always-on tools, as setting keyword to language-variable stem.
     *
     * The same list as `AiConnect\Tools\Tool::BUILT_IN_TOOLS`, and deliberately a second list
     * rather than a read of that one: this one decides what an administrator is *shown* and has to
     * survive a tool class that cannot be loaded, while that one decides what is registered. They
     * are kept in step by hand, and a tool missing here is a tool that cannot be switched off -
     * which is visible the moment anybody looks at the tab.
     *
     * @var array<string, string>
     */
    private const array BUILT_IN_TOOL_SETTINGS = [
        'builtin_tool_datetime_active' => 'builtin_tool_datetime',
        'builtin_tool_learning_progress_active' => 'builtin_tool_learning_progress',
        'builtin_tool_calendar_active' => 'builtin_tool_calendar',
        'builtin_tool_mail_active' => 'builtin_tool_mail',
        'builtin_tool_due_items_active' => 'builtin_tool_due_items',
        'builtin_tool_pages_active' => 'builtin_tool_pages',
    ];

    private Container $dic;
    private ilSetting $settings;
    private ilAiConnectPlugin|ilPlugin $plugin;
    private McpServerTab $mcp;
    private SecretsPanel $secrets;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
        $this->settings = ilAiConnectPlugin::getSettings();
        $this->plugin = ilObjectPlugin::getPluginObjectByType(ilAiConnectPlugin::PLUGIN_ID);
        $this->mcp = new McpServerTab($this->dic, $this, $this->plugin);
        $this->secrets = new SecretsPanel($this->dic, $this->plugin, $this->settings);
    }

    /**
     * Every command that changes something. ilCtrl requires a valid token for them; without one,
     * `getCmd()` in ilPluginConfigGUI falls back to SHOW_CONFIG, which only reads.
     *
     * The save commands are listed as well, so that every state-changing command of this GUI is
     * covered by this list. The two catalogue refreshes are listed although they only overwrite
     * a cache, because each sends a request with a stored credential to an external server.
     *
     * Read from the ctrl security artifact: after changing it, rebuild with `composer du`.
     *
     * @inheritDoc
     */
    public function getUnsafeGetCommands(): array
    {
        return [
            self::SAVE_CONFIG,
            self::SAVE_INDEX_CONFIG,
            self::SAVE_TOOL_CONFIG,
            self::SAVE_IMAGE_CONFIG,
            self::MCP_SAVE_SERVER,
            self::MCP_SAVE_TIMEOUT,
            self::REFRESH_MODEL_CATALOG,
            self::DELETE_LEGACY_KEYS,
            self::TRUNCATE_INDEX_TABLE,
            self::RECREATE_COLLECTION,
            self::TRUNCATE_USAGE_TABLE,
            self::MCP_DELETE,
            self::MCP_REFRESH,
            self::MCP_REFRESH_ALL,
        ];
    }

    /**
     * @inheritDoc
     */
    public function getSafePostCommands(): array
    {
        return [];
    }

    /**
     * @throws ilCtrlException
     */
    public function performCommand(string $cmd): void
    {
        $this->setTabs();

        $this->dic->ui()->mainTemplate()->addInlineCss("textarea {min-height: 150px;}");

        if (!isset(self::COMMAND_TABS[$cmd])) {
            return;
        }

        // A state-changing command is only accepted when this class is the command class.
        if (
            in_array($cmd, $this->getUnsafeGetCommands(), true)
            && $this->dic->ctrl()->getCmdClass() !== strtolower(self::class)
        ) {
            $cmd = self::SHOW_CONFIG;
        }

        $this->dic->tabs()->activateTab(self::COMMAND_TABS[$cmd]);

        $this->$cmd();
    }

    /**
     * Six tabs, because one form with thirty fields is not a form anybody reads.
     *
     * The split follows what an administrator comes here to do rather than what the settings are
     * stored in: the platform and the budgets are set once, the index is where the harvester and
     * the collection are administered, and MCP is a list of things with actions on them. Each tab
     * is its own Kitchen Sink form with its own save, so saving one cannot touch the values of
     * another - which the single form could, because every field of it was submitted every time.
     *
     * @throws ilCtrlException
     */
    private function setTabs(): void
    {
        $tabs = [
            self::SHOW_CONFIG => $this->plugin->txt('platform_tab'),
            self::SHOW_INDEX_CONFIG => $this->plugin->txt('index_tab'),
            self::SHOW_TOOL_CONFIG => $this->plugin->txt('tools_tab'),
            self::SHOW_IMAGE_CONFIG => $this->plugin->txt('image_tab'),
            self::SHOW_MCP_CONFIG => $this->plugin->txt('mcp_tab'),
            self::SHOW_TOKEN_USAGE_TABLE => $this->plugin->txt('usage_tab'),
        ];

        foreach ($tabs as $cmd => $label) {
            $this->dic->tabs()->addTab(
                $cmd,
                $label,
                $this->dic->ctrl()->getLinkTargetByClass(self::class, $cmd),
            );
        }
    }

    /**
     * The *Einstellungen* tab: the platform, the model, the system prompt and the budgets.
     *
     * @throws ilCtrlException
     */
    private function configure(): void
    {
        // The credentials come first and are not part of the form below them: they are read from
        // a file this GUI cannot write (see AiConnect\Config\Secrets), so all it can do is report
        // what arrived. Everything under them is pointless while the platform key is missing,
        // which is why the state of that file is the first thing on the tab.
        $this->secrets->addToolbar();
        $this->secrets->announceLegacyValues();

        $this->render(array_merge(
            $this->secrets->components(),
            $this->modelCatalogComponents(),
            [$this->initGeneralForm()],
        ));
    }

    /**
     * What the last download of the platform's model list brought, and the button that repeats it.
     *
     * Nothing while the platform itself is not configured: there is nobody to ask, and the panel
     * above already says what is missing.
     *
     * @return list<\ILIAS\UI\Component\Component>
     */
    private function modelCatalogComponents(): array
    {
        if (!PlatformConfig::forChat()->isComplete()) {
            return [];
        }

        $f = $this->dic->ui()->factory();
        $snapshot = PlatformModelCatalog::snapshot();
        $fetched_at = $snapshot->fetchedAt();
        $refresh_button = $f->button()->standard(
            $this->plugin->txt('model_catalog_refresh'),
            $this->dic->ctrl()->getLinkTargetByClass(self::class, self::REFRESH_MODEL_CATALOG),
        );

        // The `.env` file names another platform than the one the list came from: the configured
        // models were chosen for that other platform and may not exist on this one. The button that
        // fixes it goes into the message, so that the message and its action are one thing - and is
        // not repeated below the panel.
        if (PlatformModelCatalog::isStale()) {
            $components = [
                $f->messageBox()->failure($this->plugin->txt('model_catalog_stale'))
                    ->withButtons([$refresh_button]),
            ];
            $refresh_button = null;
        } else {
            $components = [];
        }

        $html = '<p>' . htmlspecialchars(
            $fetched_at === null
                ? $this->plugin->txt('model_catalog_never')
                : sprintf(
                    $this->plugin->txt('model_catalog_status'),
                    count($snapshot->ids()),
                    $this->countOfKind($snapshot->ids(), ModelKind::Chat),
                    $this->countOfKind($snapshot->ids(), ModelKind::Embeddings),
                    ilDatePresentation::formatDate(new ilDateTime($fetched_at, IL_CAL_UNIX)),
                ),
            ENT_QUOTES,
        ) . '</p>';

        if ($snapshot->lastError() !== '') {
            $html .= '<p><strong>' . htmlspecialchars(
                sprintf($this->plugin->txt('model_catalog_error'), $snapshot->lastError()),
                ENT_QUOTES,
            ) . '</strong></p>';
        }

        $html .= '<p>' . $this->nlToBr(htmlspecialchars($this->plugin->txt('model_catalog_byline'), ENT_QUOTES)) . '</p>';

        $components[] = $f->panel()->standard($this->plugin->txt('model_catalog_label'), $f->legacy()->content($html));
        if ($refresh_button !== null) {
            $components[] = $refresh_button;
        }

        return $components;
    }

    /**
     * How many of $ids ModelClassifier puts in $kind - counted on the stored list itself, so that the
     * status line describes it correctly also when it belongs to another platform.
     *
     * @param list<string> $ids
     */
    private function countOfKind(array $ids, ModelKind $kind): int
    {
        return count(array_filter(
            $ids,
            static fn(string $id): bool => ModelClassifier::classify($id) === $kind && !ModelClassifier::isExcluded($id),
        ));
    }

    /**
     * Ask the platform for its model list and keep the answer.
     *
     * The only place that does: no chat request and no page view ever waits for the platform's
     * `/v1/models` (see ModelCatalogSnapshot).
     *
     * @throws ilCtrlException
     */
    private function refreshModelCatalog(): void
    {
        $snapshot = PlatformModelCatalog::snapshot();

        try {
            $ok = $snapshot->refresh(
                (new PlatformFactory($this->settings))->createModelLister(),
                PlatformConfig::forChat(),
            );
        } catch (UnknownPlatformException) {
            $ok = false;
        }

        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            $ok ? 'success' : 'failure',
            $ok
                ? sprintf($this->plugin->txt('model_catalog_refreshed'), count($snapshot->ids()))
                : $this->plugin->txt('model_catalog_refresh_failed'),
            true,
        );

        $this->dic->ctrl()->redirect($this, self::SHOW_CONFIG);
    }

    /**
     * A field for choosing the chat or the embedding model.
     *
     * A select once the platform's model list has been downloaded, offering only the models of the
     * right kind. A model ModelClassifier puts in the wrong kind is therefore not offered; the fix is
     * a pattern in ModelClassifier, which is where every other model family is described too. A
     * configured model the list does not contain is offered, marked as such, so that saving the form
     * does not silently drop it.
     *
     * A text field while there is no list of the configured platform - before the first download,
     * after the URL in the `.env` file changed, or for a platform that has no `/v1/models` at all.
     * The model id is then typed in as the platform documents it.
     */
    private function modelInput(string $label, string $byline, ModelKind $kind, ?string $configured): FormInput
    {
        $field = $this->dic->ui()->factory()->input()->field();
        $configured = ModelId::normalize($configured);

        if (PlatformModelCatalog::currentIds() === []) {
            return $field->text($label, $this->nlToBr($byline . '\n' . $this->plugin->txt('model_input_manual_byline')))
                ->withValue($configured);
        }

        $options = $kind === ModelKind::Embeddings
            ? PlatformModelCatalog::getEmbeddingModels()
            : PlatformModelCatalog::getCompletionModels();

        if ($configured !== '' && !isset($options[$configured])) {
            $options = [$configured => sprintf($this->plugin->txt('model_option_unlisted'), $configured)] + $options;
        }

        $input = $field->select($label, $options, $this->nlToBr($byline));

        return $configured !== '' ? $input->withValue($configured) : $input;
    }

    /**
     * Remove the API keys an installation stored before they moved into the .env file.
     *
     * @throws ilCtrlException
     */
    private function deleteLegacyKeys(): void
    {
        $this->secrets->deleteLegacyValues();

        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'success',
            $this->plugin->txt('secrets_legacy_deleted'),
            true,
        );

        $this->dic->ctrl()->redirect($this, self::SHOW_CONFIG);
    }

    /**
     * The *Suche und Index* tab: the vector store, the harvester and the two actions that reset
     * either of them.
     *
     * The three buttons live here and not on the settings tab because that is what they act on -
     * *Vektor-Collection neu anlegen* next to the chunk size is the button that undoes the work
     * the fields above it configure, and the schema warning is only readable next to the action
     * that fixes it.
     *
     * @throws ilCtrlException
     */
    private function showIndexConfig(): void
    {
        $f = $this->dic->ui()->factory();

        $index_modal = $f->modal()->interruptive(
            $this->plugin->txt('truncate_index_table'),
            $this->plugin->txt('truncate_index_table_confirm'),
            $this->dic->ctrl()->getLinkTargetByClass(self::class, self::TRUNCATE_INDEX_TABLE),
        );

        $recreate_modal = $f->modal()->interruptive(
            $this->plugin->txt('recreate_collection'),
            $this->plugin->txt('recreate_collection_confirm'),
            $this->dic->ctrl()->getLinkTargetByClass(self::class, self::RECREATE_COLLECTION),
        );

        foreach ([
            [$this->plugin->txt('truncate_index_table'), $index_modal],
            [$this->plugin->txt('recreate_collection'), $recreate_modal],
        ] as [$label, $modal]) {
            $this->dic->toolbar()->addComponent(
                $f->button()->standard($label, '#')->withOnClick($modal->getShowSignal()),
            );
        }

        $components = [$this->initIndexForm(), $index_modal, $recreate_modal];

        // The store's key is not on this tab any more - it is in the .env file, reported on the
        // settings tab. An administrator who switches the index on and gets nothing needs to be
        // told that here, where the switch is, and not only over there.
        if ($this->settings->get('store_active') && Secrets::storeApiKey() === '') {
            array_unshift(
                $components,
                $f->messageBox()->failure(
                    sprintf($this->plugin->txt('secrets_store_key_required'), Secrets::STORE_API_KEY),
                ),
            );
        }

        // A collection created before the hybrid schema has its dense vector stored unnamed and no
        // sparse vector at all, so neither the harvester nor a search can address it - and both fail
        // in ways that read like something else (an indexing run of nothing but errors, a search box
        // that finds nothing). Saying so here, next to the button that fixes it, is the difference
        // between a minute and an afternoon.
        if ($this->collectionSchemaIsOutdated() === true) {
            array_unshift(
                $components,
                $f->messageBox()->failure($this->plugin->txt('collection_schema_outdated')),
            );
        }

        $this->render($components);
    }

    /**
     * The *Werkzeuge* tab: the switches for the tools every consumer plugin gets.
     *
     * @throws ilCtrlException
     */
    private function showToolConfig(): void
    {
        $this->render([$this->initToolForm()]);
    }

    /**
     * The *Bildgenerierung* tab: the switch, the model, who may and how many.
     *
     * A tab of its own rather than a section of the settings form, because it is optional in every
     * sense: a platform without image models gets a message here and no form, and saving the
     * platform settings can never touch it.
     *
     * @throws ilCtrlException
     */
    private function showImageConfig(): void
    {
        if (PlatformModelCatalog::getImageModels() === []) {
            $this->render([
                $this->dic->ui()->factory()->messageBox()->info($this->plugin->txt('image_no_models')),
            ]);
            return;
        }

        $this->render([$this->initImageForm()]);
    }

    private function initImageForm(): Standard
    {
        $config = new ImageGenerationConfig($this->settings);
        $field = $this->dic->ui()->factory()->input()->field();
        $models = PlatformModelCatalog::getImageModels();

        $model_input = $field->select($this->plugin->txt('image_model_label'), $models)
            ->withByline($this->nlToBr($this->plugin->txt('image_model_byline')))
            ->withRequired(true);

        if ($config->model() !== null && isset($models[$config->model()])) {
            $model_input = $model_input->withValue($config->model());
        }

        $section = $field->section([
            'image_generation_active' => $field->checkbox(
                $this->plugin->txt('image_generation_active_label'),
                $this->nlToBr($this->plugin->txt('image_generation_active_byline')),
            )->withValue($config->isActive()),
            'image_model' => $model_input,
            'image_generation_roles' => $field->multiSelect(
                $this->plugin->txt('image_generation_roles_label'),
                GlobalRoles::options($this->dic),
                $this->nlToBr($this->plugin->txt('image_generation_roles_byline')),
            )->withValue($config->roles()),
            'image_monthly_limit' => $field->numeric(
                $this->plugin->txt('image_monthly_limit_label'),
                $this->nlToBr($this->plugin->txt('image_monthly_limit_byline')),
            )
                ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                    static fn(int $value) => $value >= 0,
                    $this->plugin->txt('image_limit_error'),
                ))
                ->withValue($config->monthlyLimit()),
            'image_global_monthly_limit_active' => $field->optionalGroup(
                [
                    'image_global_monthly_limit' => $field->numeric('')
                        ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                            static fn(int $value) => $value >= 0,
                            $this->plugin->txt('image_limit_error'),
                        ))
                        ->withValue($config->globalLimit() ?? ImageGenerationConfig::DEFAULT_GLOBAL_LIMIT),
                ],
                $this->plugin->txt('image_global_monthly_limit_label'),
                $this->nlToBr($this->plugin->txt('image_global_monthly_limit_byline')),
            )->withValue(
                $config->isGlobalLimitActive()
                    ? ['image_global_monthly_limit' => $config->globalLimit()]
                    : null,
            ),
        ], $this->plugin->txt('image_section_label'), $this->nlToBr($this->plugin->txt('image_section_byline')));

        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->dic->ctrl()->getFormAction($this, self::SAVE_IMAGE_CONFIG),
            ['image' => $section],
        );
    }

    /**
     * @throws ilCtrlException
     */
    private function saveImageConfig(): void
    {
        if (PlatformModelCatalog::getImageModels() === []) {
            $this->dic->ctrl()->redirect($this, self::SHOW_IMAGE_CONFIG);
        }

        $form = $this->initImageForm()->withRequest($this->dic->http()->request());
        $form_data = $form->getData();
        if ($form_data === null || $form->getError()) {
            $this->render([$form]);
            return;
        }

        $image = $form_data['image'];
        $config = new ImageGenerationConfig($this->settings);

        $this->settings->set(ImageGenerationConfig::SETTING_ACTIVE, $image['image_generation_active'] ? '1' : '0');
        $this->settings->set(ImageGenerationConfig::SETTING_MODEL, (string) $image['image_model']);
        // An unticked multi-select arrives as null. Stored as an empty list, which means nobody -
        // the administrator took every role off, and that is a different answer from "never saved".
        $config->storeRoles($image['image_generation_roles'] ?? []);
        $this->settings->set(ImageGenerationConfig::SETTING_MONTHLY_LIMIT, (string) $image['image_monthly_limit']);

        $global_group = $image['image_global_monthly_limit_active'] ?? [];
        $this->settings->set(ImageGenerationConfig::SETTING_GLOBAL_ACTIVE, !empty($global_group) ? '1' : '0');
        if (isset($global_group['image_global_monthly_limit'])) {
            $this->settings->set(
                ImageGenerationConfig::SETTING_GLOBAL_LIMIT,
                (string) $global_group['image_global_monthly_limit'],
            );
        }

        $this->saved(self::SHOW_IMAGE_CONFIG);
    }

    /**
     * The *MCP* tab: the configured servers and the actions on them.
     *
     * @throws ilCtrlException
     */
    private function showMcpConfig(): void
    {
        $this->mcp->addToolbar();
        $this->render($this->mcp->overview());
    }

    /**
     * @throws ilCtrlException
     */
    private function showMcpServerForm(): void
    {
        $this->render([$this->mcp->serverForm()]);
    }

    /**
     * @throws ilCtrlException
     */
    private function showMcpTools(): void
    {
        $this->render($this->mcp->toolList());
    }

    /**
     * @throws ilCtrlException
     */
    private function saveMcpServer(): void
    {
        if (!$this->mcp->saveServer()) {
            // Straight back to the form, with the values and the errors the request carried. A
            // redirect here would lose both.
            $this->showMcpServerForm();

            return;
        }

        $this->dic->ctrl()->redirect($this, self::SHOW_MCP_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function saveMcpTimeout(): void
    {
        if (!$this->mcp->saveTimeout()) {
            $this->showMcpConfig();

            return;
        }

        $this->dic->ctrl()->redirect($this, self::SHOW_MCP_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function deleteMcpServer(): void
    {
        $this->mcp->deleteServer();
        $this->dic->ctrl()->redirect($this, self::SHOW_MCP_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function refreshMcpCatalogue(): void
    {
        $this->mcp->refreshRequested();
        $this->dic->ctrl()->redirect($this, self::SHOW_MCP_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function refreshAllMcpCatalogues(): void
    {
        $this->mcp->refreshAll();
        $this->dic->ctrl()->redirect($this, self::SHOW_MCP_CONFIG);
    }

    /**
     * @param list<\ILIAS\UI\Component\Component> $components
     */
    private function render(array $components): void
    {
        $this->dic->ui()->mainTemplate()->setContent(
            $this->dic->ui()->renderer()->render($components),
        );
    }

    /**
     * @return bool|null true when the collection exists but predates the hybrid schema, false when
     *                   it is current, null when the question cannot be answered - the store is
     *                   switched off, not configured, or unreachable. Null is deliberately not
     *                   folded into false: "we could not ask" must not be shown as a schema problem
     */
    private function collectionSchemaIsOutdated(): ?bool
    {
        try {
            $store = (new AiIndexingContext(
                Config::COLLECTION_NAME,
                Config::DOCUMENTS_PER_BATCH_FALLBACK,
                Config::EMBEDDING_DIMENSIONS,
                (int) $this->settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK),
                (int) $this->settings->get('overlap', (string) Config::OVERLAP_FALLBACK),
            ))->buildStore();

            if ($store === null) {
                return null;
            }

            $info = $store->collectionInfo();

            // No collection at all is not an outdated one: the next harvester run creates it in the
            // current schema without anybody pressing anything.
            return $info === null ? false : !$store->hasCurrentSchema();
        } catch (\Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning(
                'Could not determine the Qdrant collection schema: ' . $e->getMessage(),
            );

            return null;
        }
    }

    /**
     * Throws the vector collection away, creates it again in the current schema and clears ILIAS's
     * own record of what has been indexed.
     *
     * The two halves belong in one action. Qdrant cannot add a vector field to a collection that
     * holds points, so a schema change means recreating it - and a recreated, empty collection with
     * a *full* index table is the worst of both worlds: the harvester compares content hashes,
     * finds every object unchanged, skips all of them, and the collection stays empty for good.
     */
    private function recreateCollection(): void
    {
        try {
            $store = (new AiIndexingContext(
                Config::COLLECTION_NAME,
                Config::DOCUMENTS_PER_BATCH_FALLBACK,
                Config::EMBEDDING_DIMENSIONS,
                (int) $this->settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK),
                (int) $this->settings->get('overlap', (string) Config::OVERLAP_FALLBACK),
            ))->buildStore();

            if ($store === null) {
                throw new \RuntimeException('The vector store host or API key is not configured.');
            }

            $store->recreate();

            $table_name = arIndexState::TABLE_NAME;
            $this->dic->database()->manipulate("DELETE FROM {$table_name}");

            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'success',
                $this->plugin->txt('collection_recreated'),
                true,
            );
        } catch (\Throwable $e) {
            ilAiConnectPlugin::getLogger()->error('Could not recreate the Qdrant collection: ' . $e->getMessage());

            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'failure',
                sprintf($this->plugin->txt('collection_recreate_failed'), $e->getMessage()),
                true,
            );
        }

        $this->dic->ctrl()->redirect($this, self::SHOW_INDEX_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function truncateIndexTable(): void
    {
        $table_name = arIndexState::TABLE_NAME;
        $this->dic->database()->manipulate("DELETE FROM {$table_name}");
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->plugin->txt('index_table_truncated'), true);
        $this->dic->ctrl()->redirect($this, self::SHOW_INDEX_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function truncateUsageTable(): void
    {
        $table_name = arTokenUsage::TABLE_NAME;
        $this->dic->database()->manipulate("DELETE FROM {$table_name}");
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->plugin->txt('usage_table_truncated'), true);
        $this->dic->ctrl()->redirect($this, self::SHOW_TOKEN_USAGE_TABLE);
    }

    private function nlToBr(string $text): string
    {
        return nl2br(stripcslashes($text));
    }

    /**
     * The explanation of a prompt field, with the recommended text below it as a code block.
     *
     * The recommendation is in the byline and not only in the field's default because a default
     * is visible exactly once: the moment an administrator saves anything, it is gone and there
     * is no way back to it. A reset button would be the other answer and is the worse one - it is
     * a second way to lose a prompt somebody spent an afternoon on, and one more piece of state
     * to keep correct. In the byline the text is simply always there, to read or to copy from.
     *
     * The byline is rendered as HTML - `setVariable()` does not escape, which is why `nl2br()`
     * works in the other bylines - so `<pre>` gives a real code block. The recommendation goes
     * through `htmlspecialchars()` rather than `nl2br()`: `<pre>` keeps the line breaks on its
     * own, and escaping is what stops a future prompt containing a `<` from breaking the page.
     */
    private function promptByline(string $keyword): string
    {
        $explanation = $this->nlToBr($this->plugin->txt($keyword . '_byline'));
        $recommendation = stripcslashes($this->plugin->txt($keyword . '_default'));

        return $explanation
            . '<br><br>' . $this->plugin->txt('prompt_recommendation_label')
            . '<pre style="white-space: pre-wrap; margin-top: .5em; padding: .75em;'
            . ' max-height: 22em; overflow: auto;">'
            . htmlspecialchars($recommendation, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</pre>';
    }

    /**
     * The stored prompt, or the recommended one when nothing has ever been saved.
     *
     * The recommendation lives in the language files (`<keyword>_default`), so it arrives in the
     * language of the installation - a German default on an English installation would be worse
     * than no default at all. `stripcslashes()` turns the `\n` escapes the language file has to
     * use back into the line breaks a textarea wants.
     *
     * `ilSetting::get()` answers an absent keyword with null and one stored as `''` with `''`, so
     * an administrator who deliberately empties the field keeps it empty - the same distinction
     * `HarvestableTypes` relies on.
     */
    private function promptDefault(string $keyword): string
    {
        $stored = $this->settings->get($keyword);

        if ($stored !== null) {
            return $stored;
        }

        return stripcslashes($this->plugin->txt($keyword . '_default'));
    }

    /**
     * The object types an administrator can tick, labelled the way ILIAS labels them everywhere
     * else.
     *
     * `obj_<type>` is ILIAS's canonical key for an object type's name; the bare type key is the
     * fallback for a type that only registers that one, and the id itself the last resort, so a
     * missing translation shows a type id rather than the `-type-` marker.
     *
     * @return array<string, string>
     */
    private function harvestableTypeOptions(): array
    {
        $lng = $this->dic->language();
        $options = [];

        foreach ((new HarvestableTypes($this->settings))->catalogue() as $type) {
            $label = $type;
            foreach (['obj_' . $type, $type] as $key) {
                if ($lng->exists($key)) {
                    $label = $lng->txt($key);
                    break;
                }
            }

            $options[$type] = $label;
        }

        return $options;
    }

    private function initGeneralForm(): Standard
    {
        $budget_config = new BudgetConfig($this->settings);
        $completions_model_input = $this->modelInput(
            $this->plugin->txt('completions_model_label'),
            $this->plugin->txt('completions_model_byline'),
            ModelKind::Chat,
            $this->settings->get('completions_model', ''),
        );

        $embeddings_model_input = $this->modelInput(
            $this->plugin->txt('embeddings_model_label'),
            $this->plugin->txt('embeddings_model_byline'),
            ModelKind::Embeddings,
            $this->settings->get('embeddings_model', ''),
        );

        // section for configuration
        $configuration_section = $this->dic->ui()->factory()->input()->field()->section([
            'completions_model' => $completions_model_input,
            'embeddings_model' => $embeddings_model_input,
            'max_tokens' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('maxtokens_label'))
                ->withByline($this->plugin->txt('maxtokens_byline'))
                ->withValue($this->settings->get('max_tokens', (string) Config::MAX_TOKENS)),
            'system_prompt' => $this->dic->ui()->factory()->input()->field()->textarea($this->plugin->txt('system_prompt_label'))
                ->withByline($this->promptByline('system_prompt'))
                // The recommendation is also the form's value on an installation that has never
                // saved one, so a fresh installation starts configured rather than empty. It is
                // not a runtime fallback: what is stored stays stored, including a deliberately
                // empty prompt, until somebody saves the form.
                ->withValue($this->promptDefault('system_prompt')),
            'monthly_token_budget' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('monthly_token_budget_label'))
                ->withByline($this->nlToBr($this->plugin->txt('monthly_token_budget_byline')))
                ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                    static fn(int $value) => $value >= 0,
                    $this->plugin->txt('monthly_token_budget_error'),
                ))
                ->withValue($budget_config->monthlyBudgetTokens()),
            // Expressed as a share of the monthly budget rather than as a token count of its own:
            // the point of the weekly limit is to spread the month, so it has to follow the
            // monthly figure when that changes instead of drifting out of step with it.
            'weekly_token_budget_active' => $this->dic->ui()->factory()->input()->field()->optionalGroup(
                [
                    'weekly_token_budget_percent' => $this->dic->ui()->factory()->input()->field()->numeric(
                        $this->plugin->txt('weekly_token_budget_percent_label'),
                    )
                        ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                            static fn(int $value) => $value >= BudgetConfig::MIN_WEEKLY_PERCENT
                                && $value <= BudgetConfig::MAX_WEEKLY_PERCENT,
                            // The two bounds are filled in rather than written out, so that they
                            // stay in BudgetConfig and a translation cannot disagree with the
                            // check. The language variable therefore carries two `%s` and may
                            // carry no other per cent sign - write "Prozent", not "%".
                            sprintf(
                                $this->plugin->txt('weekly_token_budget_percent_error'),
                                BudgetConfig::MIN_WEEKLY_PERCENT,
                                BudgetConfig::MAX_WEEKLY_PERCENT,
                            ),
                        ))
                        ->withValue($budget_config->weeklyBudgetPercent()),
                ],
                $this->plugin->txt('weekly_token_budget_label'),
                $this->nlToBr($this->plugin->txt('weekly_token_budget_byline')),
            )->withValue(
                $budget_config->isWeeklyBudgetActive()
                    ? ['weekly_token_budget_percent' => $budget_config->weeklyBudgetPercent()]
                    : null,
            ),
            'global_monthly_token_limit_active' => $this->dic->ui()->factory()->input()->field()->optionalGroup(
                [
                    'global_monthly_token_limit' => $this->dic->ui()->factory()->input()->field()->numeric('')
                        ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                            static fn(int $value) => $value >= 0,
                            $this->plugin->txt('global_monthly_token_limit_error'),
                        ))
                        ->withValue((int) $this->settings->get('global_monthly_token_limit', '1000000000')),
                ],
                $this->plugin->txt('global_monthly_token_limit_label'),
            )->withValue(
                $this->settings->get('global_monthly_token_limit_active', '0') === '0'
                ? null
                : ['global_monthly_token_limit' => $this->settings->get('global_monthly_token_limit', '1000000000')],
            ),

        ], $this->plugin->txt('ai_config_section_label'));

        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->dic->ctrl()->getFormAction($this, self::SAVE_CONFIG),
            ['ai_configuration' => $configuration_section],
        );
    }

    private function initIndexForm(): Standard
    {
        $harvestable_types = new HarvestableTypes($this->settings);

        // section for store
        $store = $this->dic->ui()->factory()->input()->field()->section([
            'store_active' => $this->dic->ui()->factory()->input()->field()->checkbox($this->plugin->txt('store_active_label'))
                ->withValue((bool) $this->settings->get('store_active', '0')),
            'store_host' => $this->dic->ui()->factory()->input()->field()->text($this->plugin->txt('store_host_label'))
                ->withValue($this->settings->get('store_host', '')),
            'chunk_size' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('chunk_size_label'))
                ->withValue((int) $this->settings->get('chunk_size', (string) Config::CHUNK_SIZE_FALLBACK)),
            'overlap' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('overlap_label'))
                ->withValue((int) $this->settings->get('overlap', (string) Config::OVERLAP_FALLBACK)),
            'top_k' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('top_k_label'))
                ->withValue((int) $this->settings->get('top_k', (string) Config::TOP_K_FALLBACK)),
            'max_file_size_mb' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('max_file_size_mb_label'))
                ->withByline($this->plugin->txt('max_file_size_mb_byline'))
                ->withValue((int) $this->settings->get('max_file_size_mb', (string) Config::MAX_FILE_SIZE_MB_FALLBACK)),
            'max_content_chars' => $this->dic->ui()->factory()->input()->field()->numeric($this->plugin->txt('max_content_chars_label'))
                ->withByline($this->plugin->txt('max_content_chars_byline'))
                ->withValue((int) $this->settings->get('max_content_chars', (string) Config::MAX_CONTENT_CHARS_FALLBACK)),
            'forum_index_posts' => $this->dic->ui()->factory()->input()->field()->checkbox(
                $this->plugin->txt('forum_index_posts_label'),
                $this->nlToBr($this->plugin->txt('forum_index_posts_byline')),
            )->withValue($this->settings->get(ForumContentProvider::SETTING_INDEX_POSTS, '1') === '1'),
            'harvested_types' => $this->dic->ui()->factory()->input()->field()->multiSelect(
                $this->plugin->txt('harvested_types_label'),
                $this->harvestableTypeOptions(),
                $this->nlToBr($this->plugin->txt('harvested_types_byline')),
            )->withValue($harvestable_types->selected()),
            // Last field of the one section this tab has, rather than a section of its own: it is
            // the description the model reads before deciding to search the store configured
            // above it, and a heading between the two only made the tab look like two settings
            // pages that happen to share a URL.
            'similarity_search_prompt' => $this->dic->ui()->factory()->input()->field()->textarea($this->plugin->txt('similarity_search_prompt_label'))
                ->withByline($this->promptByline('similarity_search_prompt'))
                ->withValue($this->promptDefault('similarity_search_prompt')),
        ], $this->plugin->txt('store_section_label'));

        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->dic->ctrl()->getFormAction($this, self::SAVE_INDEX_CONFIG),
            ['store' => $store],
        );
    }

    /**
     * The switches of the tools every consumer plugin gets without registering anything.
     *
     * Every checkbox defaults to '1': an installation that predates a tool has no setting stored
     * and is meant to get it.
     */
    private function initToolForm(): Standard
    {
        $field = $this->dic->ui()->factory()->input()->field();
        $inputs = [];

        foreach (self::BUILT_IN_TOOL_SETTINGS as $keyword => $lang) {
            $inputs[$keyword] = $field->checkbox(
                $this->plugin->txt($lang . '_label'),
                $this->nlToBr($this->plugin->txt($lang . '_byline')),
            )->withValue($this->settings->get($keyword, '1') === '1');
        }

        $builtin_tools = $field->section(
            $inputs,
            $this->plugin->txt('builtin_tools_section_label'),
            $this->nlToBr($this->plugin->txt('builtin_tools_section_byline')),
        );

        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->dic->ctrl()->getFormAction($this, self::SAVE_TOOL_CONFIG),
            ['builtin_tools' => $builtin_tools],
        );
    }

    /**
     * @throws ilCtrlException
     */
    private function saveConfigForm(): void
    {
        $form = $this->initGeneralForm()->withRequest($this->dic->http()->request());
        $form_data = $form->getData();
        if ($form_data === null || $form->getError()) {
            $this->render([$form]);
            return;
        }

        $ai_configuration = $form_data['ai_configuration'];

        // Stored as the platform names the model, never with the prefix of earlier versions.
        $this->settings->set('completions_model', ModelId::normalize((string) $ai_configuration['completions_model']));
        $this->settings->set('embeddings_model', ModelId::normalize((string) $ai_configuration['embeddings_model']));
        $this->settings->set('max_tokens', (string) $ai_configuration['max_tokens']);
        $this->settings->set('system_prompt', $ai_configuration['system_prompt']);
        $this->settings->set(
            BudgetConfig::SETTING_MONTHLY_BUDGET,
            (string) $ai_configuration['monthly_token_budget'],
        );

        // An unticked optional group arrives as null, a ticked one as its inner array - the same
        // shape the global limit below relies on.
        $weekly_budget_group = $ai_configuration['weekly_token_budget_active'] ?? [];
        $this->settings->set(
            BudgetConfig::SETTING_WEEKLY_ACTIVE,
            !empty($weekly_budget_group) ? '1' : '0',
        );
        if (isset($weekly_budget_group['weekly_token_budget_percent'])) {
            $this->settings->set(
                BudgetConfig::SETTING_WEEKLY_PERCENT,
                (string) $weekly_budget_group['weekly_token_budget_percent'],
            );
        }

        $global_limit_group = $ai_configuration['global_monthly_token_limit_active'] ?? [];
        $this->settings->set('global_monthly_token_limit_active', !empty($global_limit_group) ? '1' : '0');
        $this->settings->set(
            'global_monthly_token_limit',
            isset($global_limit_group['global_monthly_token_limit'])
                ? (string) $global_limit_group['global_monthly_token_limit']
                : '',
        );

        $this->saved(self::SHOW_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function saveIndexConfig(): void
    {
        $form = $this->initIndexForm()->withRequest($this->dic->http()->request());
        $form_data = $form->getData();
        if ($form_data === null || $form->getError()) {
            $this->render([$form]);
            return;
        }

        $store = $form_data['store'];

        $this->settings->set('store_active', $store['store_active'] ? '1' : '0');
        $this->settings->set('store_host', $store['store_host']);
        $this->settings->set('chunk_size', (string) $store['chunk_size']);
        $this->settings->set('overlap', (string) $store['overlap']);
        $this->settings->set('top_k', (string) $store['top_k']);
        $this->settings->set('max_file_size_mb', (string) $store['max_file_size_mb']);
        $this->settings->set('max_content_chars', (string) $store['max_content_chars']);
        $this->settings->set('similarity_search_prompt', $store['similarity_search_prompt']);
        // A browser omits unchecked boxes entirely, so a form with every type unticked arrives with
        // no value at all and Kitchen Sink reports it as null rather than as an empty list. The
        // `?? []` is what turns that into "the administrator chose nothing", which is a different
        // answer from "never configured" and must not be allowed to collapse into it.
        (new HarvestableTypes($this->settings))->store($store['harvested_types'] ?? []);
        $this->settings->set(ForumContentProvider::SETTING_INDEX_POSTS, $store['forum_index_posts'] ? '1' : '0');

        $this->saved(self::SHOW_INDEX_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function saveToolConfig(): void
    {
        $form = $this->initToolForm()->withRequest($this->dic->http()->request());
        $form_data = $form->getData();
        if ($form_data === null || $form->getError()) {
            $this->render([$form]);
            return;
        }

        $builtin_tools = $form_data['builtin_tools'];

        foreach (array_keys(self::BUILT_IN_TOOL_SETTINGS) as $keyword) {
            $this->settings->set($keyword, $builtin_tools[$keyword] ? '1' : '0');
        }

        $this->saved(self::SHOW_TOOL_CONFIG);
    }

    /**
     * @throws ilCtrlException
     */
    private function saved(string $cmd): void
    {
        $this->dic->ui()->mainTemplate()->setOnScreenMessage('success', $this->dic->language()->txt('saved_successfully'), true);
        $this->dic->ctrl()->redirect($this, $cmd);
    }

    private function showTokenUsageTable(): void
    {
        $usage_modal = $this->dic->ui()->factory()->modal()->interruptive(
            $this->plugin->txt('truncate_usage_table'),
            $this->plugin->txt('truncate_usage_table_confirm'),
            $this->dic->ctrl()->getLinkTargetByClass(self::class, self::TRUNCATE_USAGE_TABLE),
        );

        $this->dic->toolbar()->addComponent(
            $this->dic->ui()->factory()->button()->standard(
                $this->plugin->txt('truncate_usage_table'),
                '#',
            )->withOnClick($usage_modal->getShowSignal()),
        );

        $table = $this->dic->ui()->factory()->table()->data(
            new UsageTableDataRetrieval(),
            $this->plugin->txt('usage_table_header'),
            [
                'date' => $this->dic->ui()->factory()->table()->column()->date($this->plugin->txt('table_date'), (new FormatBuilder())->year()->dash()->month()->dash()->day()->get()),
                'plugin' => $this->dic->ui()->factory()->table()->column()->text($this->plugin->txt('table_plugin')),
                'model' => $this->dic->ui()->factory()->table()->column()->text($this->plugin->txt('table_model')),
                'usage_type' => $this->dic->ui()->factory()->table()->column()->text($this->plugin->txt('table_usage_type')),
                'user_id' => $this->dic->ui()->factory()->table()->column()->text($this->plugin->txt('table_user')),
                'requests' => $this->dic->ui()->factory()->table()->column()->number($this->plugin->txt('table_requests')),
                'input_tokens' => $this->dic->ui()->factory()->table()->column()->number($this->plugin->txt('table_input_tokens')),
                'output_tokens' => $this->dic->ui()->factory()->table()->column()->number($this->plugin->txt('table_output_tokens')),
                'total_tokens' => $this->dic->ui()->factory()->table()->column()->number($this->plugin->txt('table_total_tokens')),
                'image_count' => $this->dic->ui()->factory()->table()->column()->number($this->plugin->txt('table_images')),
            ],
        )->withRequest($this->dic->http()->request());

        // The key figures first, the two tables after: the tables are the record, the figures are
        // the reading of it, and an administrator who opens this tab has a question rather than a
        // row in mind.
        //
        // Caught rather than allowed to escape: the figures are derived, the tables are the data,
        // and a fault in the derivation must not take the record down with it. An administrator
        // who can still read the tables can still answer the question by hand.
        try {
            $dashboard = (new UsageDashboard($this->dic, $this->plugin))->components();
        } catch (\Throwable $e) {
            ilAiConnectPlugin::getLogger()->error('Could not build the usage statistics: ' . $e->getMessage());
            $dashboard = [$this->dic->ui()->factory()->messageBox()->failure($this->plugin->txt('stats_failed'))];
        }

        $info_panel = $this->getInformationPanel();

        $this->render([$usage_modal, ...$dashboard, $info_panel, $table]);
    }

    private function getInformationPanel(): \ILIAS\UI\Component\Panel\Standard
    {
        $this->dic->ui()->mainTemplate()->addInlineCss(
            <<<CSS
        .token-usage-table-wrapper {
            width: 100%;
            overflow-x: auto;
        }
        
        .token-usage-table {
            width: 100%;
            min-width: 40rem;
            border-collapse: collapse;
            table-layout: auto;
        }
        
        .token-usage-table th,
        .token-usage-table td {
            padding: 0.5rem 0.75rem;
            border: 1px solid #d5d9dd;
            white-space: nowrap;
        }
        
        .token-usage-table thead th {
            background: #f7f9fa;
            font-weight: 600;
            text-align: center;
        }
        
        .token-usage-table th:first-child,
        .token-usage-table td:first-child {
            text-align: left;
        }
        
        .token-usage-table th:not(:first-child),
        .token-usage-table td:not(:first-child) {
            text-align: right;
        }
        
        .token-usage-table .token-usage-year-header {
            text-align: center;
            border-bottom: 1px solid #d5d9dd;
        }
        
        .token-usage-table .token-usage-sub-header {
            font-size: 0.9em;
            font-weight: 600;
        }
        
        .token-usage-table .token-usage-total {
            font-weight: 600;
        }
        
        .token-usage-table tbody tr:nth-child(even) {
            background: #fafafa;
        }
        CSS,
        );

        $db = $this->dic->database();
        $table_name = arTokenUsage::TABLE_NAME;

        // Every usage type is counted here, embeddings included. This is the installation's total
        // spend, not a budget figure: the per-user budgets in TokenUsageHandler exclude embeddings
        // on purpose, but the table right below this one lists them, so leaving them out here made
        // the two disagree with no explanation.
        $query = $db->query(
            <<<SQL
        SELECT 
            YEAR(date) AS year,
            MONTH(date) AS month,
            SUM(input_tokens) AS input_tokens,
            SUM(output_tokens) AS output_tokens,
            SUM(total_tokens) AS total_tokens,
            SUM(image_count) AS image_count
        FROM $table_name
        GROUP BY YEAR(date), MONTH(date)
        ORDER BY YEAR(date), MONTH(date)
        SQL,
        );

        $years = [];
        $matrix = [];
        $any_images = false;

        while ($row = $query->fetchAssoc()) {
            $year = (int) $row['year'];
            $month = (int) $row['month'];

            $years[$year] = $year;
            $matrix[$month][$year] = [
                'input_tokens' => (int) $row['input_tokens'],
                'output_tokens' => (int) $row['output_tokens'],
                'total_tokens' => (int) $row['total_tokens'],
                'image_count' => (int) $row['image_count'],
            ];
            $any_images = $any_images || (int) $row['image_count'] > 0;
        }

        // Pictures are counted in pictures, next to the tokens rather than inside them - and only
        // once there are any, so that an installation which never generates one keeps its table.
        $columns_per_year = $any_images ? 4 : 3;

        ksort($years);

        $input_tokens_label = htmlspecialchars($this->plugin->txt('table_input_tokens'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $output_tokens_label = htmlspecialchars($this->plugin->txt('table_output_tokens'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $total_tokens_label = htmlspecialchars($this->plugin->txt('table_total_tokens'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $images_label = htmlspecialchars($this->plugin->txt('table_images'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<div class="token-usage-table-wrapper">';
        $html .= '<table class="token-usage-table">';
        $html .= '<thead>';

        $html .= '<tr>';
        $html .= '<th rowspan="2">Monat</th>';

        foreach ($years as $year) {
            $html .= '<th class="token-usage-year-header" colspan="' . $columns_per_year . '">' . (int) $year . '</th>';
        }

        $html .= '</tr>';

        $html .= '<tr>';

        foreach ($years as $year) {
            $html .= '<th class="token-usage-sub-header">' . $input_tokens_label . '</th>';
            $html .= '<th class="token-usage-sub-header">' . $output_tokens_label . '</th>';
            $html .= '<th class="token-usage-sub-header token-usage-total">' . $total_tokens_label . '</th>';
            if ($any_images) {
                $html .= '<th class="token-usage-sub-header">' . $images_label . '</th>';
            }
        }

        $html .= '</tr>';
        $html .= '</thead><tbody>';

        for ($month = 1; $month <= 12; $month++) {
            $html .= '<tr>';
            // ILIAS' own month names rather than a German list of our own: the same table is
            // read by an English-speaking administrator, and the names exist once in the core.
            $html .= '<td>' . htmlspecialchars(
                \ilCalendarUtil::_numericMonthToString($month),
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8',
            ) . '</td>';

            foreach ($years as $year) {
                $values = $matrix[$month][$year] ?? [
                    'input_tokens' => 0,
                    'output_tokens' => 0,
                    'total_tokens' => 0,
                    'image_count' => 0,
                ];

                $html .= '<td>' . number_format($values['input_tokens'], 0, ',', '.') . '</td>';
                $html .= '<td>' . number_format($values['output_tokens'], 0, ',', '.') . '</td>';
                $html .= '<td class="token-usage-total">' . number_format($values['total_tokens'], 0, ',', '.') . '</td>';
                if ($any_images) {
                    $html .= '<td>' . number_format($values['image_count'], 0, ',', '.') . '</td>';
                }
            }

            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
        $html .= '</div>';

        return $this->dic->ui()->factory()->panel()->standard(
            $this->plugin->txt('token_usage_table_title'),
            $this->dic->ui()->factory()->legacy()->content($html),
        );
    }
}
