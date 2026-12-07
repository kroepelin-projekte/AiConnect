<?php

declare(strict_types=1);

namespace AiConnect\Config;

use AiConnect\Mcp\arMcpServer;
use AiConnect\Mcp\McpConnection;
use AiConnect\Mcp\McpException;
use AiConnect\Mcp\ToolCatalogue;
use ilAiConnectConfigGUI;
use ilAiConnectPlugin;
use ILIAS\DI\Container;
use ILIAS\UI\Component\Component;
use ILIAS\UI\Component\Input\Container\Form\Standard as StandardForm;
use ilPlugin;
use ilSetting;

/**
 * The *MCP* tab: the configured servers, what each of them offers, and the actions on them.
 *
 * It lives in its own class because it is the only tab with more than one form and more than one
 * action, and because the configuration GUI was already the longest file in the plugin. Every
 * command still belongs to `ilAiConnectConfigGUI` - ilCtrl dispatches to that class and nothing
 * else - so this class is called from `performCommand()` and builds every link back through it.
 *
 * ## What the tab has to make visible
 *
 * The thing that is easy to get wrong about MCP is that a misconfiguration produces **no error
 * anywhere**: the model is simply not told about a tool, answers from what it knows and sounds
 * exactly as confident as it always does. So the list does not only show what an administrator
 * typed. For every server it shows how many tools are cached, when that was last checked and what
 * went wrong if anything did, and *Werkzeuge anzeigen* shows the names, descriptions and argument
 * schemas the model is actually given. That view is the only way to check this at all from the
 * browser.
 */
final class McpServerTab
{
    public const string PARAM_ID = 'mcp_server_id';

    private readonly ilSetting $settings;

    public function __construct(
        private readonly Container $dic,
        private readonly ilAiConnectConfigGUI $gui,
        private readonly ilAiConnectPlugin|ilPlugin $plugin,
    ) {
        $this->settings = ilAiConnectPlugin::getSettings();
    }

    /**
     * The server list, with the timeout form below it.
     *
     * @return list<Component>
     */
    public function overview(): array
    {
        $f = $this->dic->ui()->factory();
        $servers = arMcpServer::all();
        $components = [];

        if ($servers === []) {
            $components[] = $f->messageBox()->info($this->plugin->txt('mcp_no_servers'));
        } else {
            $items = [];
            $modals = [];

            foreach ($servers as $server) {
                [$item, $modal] = $this->itemFor($server);
                $items[] = $item;
                $modals[] = $modal;
            }

            $components[] = $f->panel()->listing()->standard(
                $this->plugin->txt('mcp_servers_title'),
                [$f->item()->group('', $items)],
            );

            foreach ($modals as $modal) {
                $components[] = $modal;
            }
        }

        $components[] = $this->timeoutForm();

        return $components;
    }

    /**
     * The toolbar of the list: add a server, and refresh every catalogue in one go.
     */
    public function addToolbar(): void
    {
        $f = $this->dic->ui()->factory();

        $this->dic->toolbar()->addComponent(
            $f->button()->standard(
                $this->plugin->txt('mcp_add_server'),
                $this->link(ilAiConnectConfigGUI::MCP_SERVER_FORM),
            ),
        );

        if (arMcpServer::all() !== []) {
            $this->dic->toolbar()->addComponent(
                $f->button()->standard(
                    $this->plugin->txt('mcp_refresh_all'),
                    $this->link(ilAiConnectConfigGUI::MCP_REFRESH_ALL),
                ),
            );
        }
    }

    /**
     * One server as a list item, plus the confirmation modal its delete action needs.
     *
     * @return array{0: Component, 1: Component}
     */
    private function itemFor(arMcpServer $server): array
    {
        $f = $this->dic->ui()->factory();
        $catalogue = new ToolCatalogue($this->settings);
        $tools = $catalogue->cached($server);

        $properties = [
            $this->plugin->txt('mcp_endpoint_label') => $server->getEndpoint(),
            $this->plugin->txt('mcp_prefix_label') => 'mcp_' . ToolCatalogue::prefixOf($server) . '_…',
            $this->plugin->txt('mcp_state_label') => $server->isActive()
                ? $this->plugin->txt('mcp_state_active')
                : $this->plugin->txt('mcp_state_inactive'),
            $this->plugin->txt('mcp_tool_count_label') => (string) count($tools),
            $this->plugin->txt('mcp_roles_label') => $this->roleNames($server),
            $this->plugin->txt('mcp_checked_at_label') => $server->getCheckedAt() === 0
                ? $this->plugin->txt('mcp_never_checked')
                : date('d.m.Y H:i', $server->getCheckedAt()),
        ];

        if ($server->getLastError() !== '') {
            $properties[$this->plugin->txt('mcp_last_error_label')] = $server->getLastError();
        }

        $delete_modal = $f->modal()->interruptive(
            $this->plugin->txt('mcp_delete_server'),
            sprintf($this->plugin->txt('mcp_delete_server_confirm'), $server->getTitle()),
            $this->link(ilAiConnectConfigGUI::MCP_DELETE, $server->getId()),
        );

        $actions = $f->dropdown()->standard([
            $f->button()->shy(
                $this->plugin->txt('mcp_edit_server'),
                $this->link(ilAiConnectConfigGUI::MCP_SERVER_FORM, $server->getId()),
            ),
            $f->button()->shy(
                $this->plugin->txt('mcp_refresh_catalogue'),
                $this->link(ilAiConnectConfigGUI::MCP_REFRESH, $server->getId()),
            ),
            $f->button()->shy(
                $this->plugin->txt('mcp_show_tools'),
                $this->link(ilAiConnectConfigGUI::MCP_SHOW_TOOLS, $server->getId()),
            ),
            $f->button()->shy($this->plugin->txt('mcp_delete_server'), '#')
                ->withOnClick($delete_modal->getShowSignal()),
        ]);

        // An active server with an empty catalogue is the failure that produces no error: it is
        // configured, it is switched on, and the model is told about none of its tools. Saying it
        // here is the only place an administrator would see it.
        $description = $server->isActive() && $tools === []
            ? $this->plugin->txt('mcp_active_without_catalogue')
            : '';

        $item = $f->item()->standard($server->getTitle())
            ->withProperties($properties)
            ->withActions($actions);

        if ($description !== '') {
            $item = $item->withDescription($description);
        }

        return [$item, $delete_modal];
    }

    /**
     * The tools of one server, exactly as the model is given them.
     *
     * The argument schema is shown as JSON rather than prettified into a table, deliberately: what
     * is worth checking is whether the schema the server sent is the one the tool documents, and a
     * rendering that summarises it would hide precisely the part - a missing `required`, a wrong
     * type - that makes a model call a tool wrongly.
     *
     * Rendered as one block of HTML rather than as Kitchen Sink items, because an item's properties
     * are passed through `htmlentities()` by its renderer and a formatted schema would arrive as
     * visible markup. The same reason the token usage table next door is built this way.
     *
     * @return list<Component>
     */
    public function toolList(): array
    {
        $f = $this->dic->ui()->factory();
        $server = $this->requestedServer();

        if ($server === null) {
            return [$f->messageBox()->failure($this->plugin->txt('mcp_server_not_found'))];
        }

        $tools = (new ToolCatalogue($this->settings))->cached($server);

        if ($tools === []) {
            return [
                $f->messageBox()->info($this->plugin->txt('mcp_no_tools_cached')),
                $this->backToListButton(),
            ];
        }

        $remote_label = $this->escape($this->plugin->txt('mcp_remote_name_label'));
        $schema_label = $this->escape($this->plugin->txt('mcp_schema_label'));
        $description_label = $this->escape($this->plugin->txt('mcp_description_label'));

        $html = '<dl style="margin: 0;">';

        foreach ($tools as $tool) {
            $schema = (string) json_encode(
                $tool->input_schema,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );

            $html .= '<dt style="margin-top: 1.5em;"><code>' . $this->escape($tool->exposed_name) . '</code></dt>';
            $html .= '<dd style="margin: .25em 0 0 0;">';
            $html .= '<div>' . $remote_label . ': <code>' . $this->escape($tool->remote_name) . '</code></div>';
            $html .= '<div style="margin-top: .5em;">' . $description_label . ':<br>'
                . nl2br($this->escape($tool->describedWith($server->getHint()))) . '</div>';
            $html .= '<div style="margin-top: .5em;">' . $schema_label . ':</div>';
            $html .= '<pre style="white-space: pre-wrap; margin: .25em 0 0 0; padding: .5em;'
                . ' max-height: 20em; overflow: auto;">' . $this->escape($schema) . '</pre>';
            $html .= '</dd>';
        }

        $html .= '</dl>';

        return [
            $f->panel()->standard(
                sprintf($this->plugin->txt('mcp_tools_of'), $server->getTitle()),
                $f->legacy()->content($html),
            ),
            $this->backToListButton(),
        ];
    }

    private function backToListButton(): Component
    {
        return $this->dic->ui()->factory()->button()->standard(
            $this->plugin->txt('mcp_back_to_list'),
            $this->link(ilAiConnectConfigGUI::SHOW_MCP_CONFIG),
        );
    }

    /**
     * @return array<string, string>
     */
    private function globalRoleOptions(): array
    {
        return GlobalRoles::options($this->dic);
    }

    /**
     * The chosen roles as their titles, for the list.
     *
     * A role that has been deleted since is shown as its id rather than dropped: the row still
     * restricts on it, and a restriction that is invisible is worse than an ugly one.
     */
    private function roleNames(arMcpServer $server): string
    {
        $ids = $server->getRoles();

        if ($ids === []) {
            return $this->plugin->txt('mcp_roles_everyone');
        }

        $options = $this->globalRoleOptions();
        $names = array_map(static fn(string $id): string => $options[$id] ?? '#' . $id, $ids);

        return implode(', ', $names);
    }

    private function nlToBr(string $text): string
    {
        return nl2br(stripcslashes($text));
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The form for one server - new when no id was given, otherwise that one.
     */
    public function serverForm(): StandardForm
    {
        $f = $this->dic->ui()->factory()->input()->field();
        $server = $this->requestedServer();

        $title = $f->text($this->plugin->txt('mcp_title_label'))
            ->withByline($this->plugin->txt('mcp_title_byline'))
            ->withRequired(true)
            ->withValue($server?->getTitle() ?? '');

        $prefix = $f->text($this->plugin->txt('mcp_prefix_label'))
            ->withByline($this->plugin->txt('mcp_prefix_byline'))
            ->withValue($server?->getPrefix() ?? '');

        $endpoint = $f->text($this->plugin->txt('mcp_endpoint_label'))
            ->withByline($this->plugin->txt('mcp_endpoint_byline'))
            ->withRequired(true)
            ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                static fn($value) => is_string($value)
                    && (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')),
                $this->plugin->txt('mcp_endpoint_invalid'),
            ))
            ->withValue($server?->getEndpoint() ?? '');

        $token = $f->password($this->plugin->txt('mcp_token_label'))
            ->withByline($this->plugin->txt('mcp_token_byline'))
            ->withValue($server?->getAuthToken() ?? '');

        $active = $f->checkbox($this->plugin->txt('mcp_server_active_label'))
            ->withByline($this->plugin->txt('mcp_server_active_byline'))
            ->withValue($server?->isActive() ?? false);

        $hint = $f->textarea($this->plugin->txt('mcp_hint_label'))
            ->withByline($this->plugin->txt('mcp_hint_byline'))
            ->withValue($server?->getHint() ?? '');

        $roles = $f->multiSelect(
            $this->plugin->txt('mcp_roles_label'),
            $this->globalRoleOptions(),
            $this->nlToBr($this->plugin->txt('mcp_roles_byline')),
        )->withValue($server?->getRoles() ?? []);

        $section = $f->section(
            [
                'title' => $title,
                'prefix' => $prefix,
                'endpoint' => $endpoint,
                'auth_token' => $token,
                'active' => $active,
                'roles' => $roles,
                'hint' => $hint,
            ],
            $server === null
                ? $this->plugin->txt('mcp_add_server')
                : sprintf($this->plugin->txt('mcp_edit_server_of'), $server->getTitle()),
        );

        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->formAction(ilAiConnectConfigGUI::MCP_SAVE_SERVER, $server?->getId() ?? 0),
            ['server' => $section],
        );
    }

    /**
     * Saves the form and comes back to the list, or redisplays the form with its errors.
     *
     * @return bool true when the server was written, false when the form has to be shown again
     */
    public function saveServer(): bool
    {
        $form = $this->serverForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();

        if ($data === null || $form->getError()) {
            return false;
        }

        $values = $data['server'];
        $server = $this->requestedServer() ?? new arMcpServer();

        $prefix = ToolCatalogue::slug(
            trim((string) $values['prefix']) !== '' ? (string) $values['prefix'] : (string) $values['title'],
        );

        // A prefix shared by two servers would give two tools the same name, and the provider
        // would be sent a tool list with a duplicate - which is a rejected request rather than a
        // confused model. Refused here, with the field named, rather than silently disambiguated.
        if (arMcpServer::prefixTaken($prefix, $server->getId())) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'failure',
                sprintf($this->plugin->txt('mcp_prefix_taken'), $prefix),
            );

            return false;
        }

        $server->setTitle((string) $values['title']);
        $server->setPrefix($prefix);
        $server->setEndpoint(trim((string) $values['endpoint']));
        $server->setAuthToken($values['auth_token']->toString());
        $server->setActive((bool) $values['active']);
        // A browser omits an unticked box entirely, so a form with no role selected at all arrives
        // as null rather than as an empty list - and here the two mean the same thing, everybody,
        // which is why the `?? []` is safe rather than a papered-over distinction.
        $server->setRoles($values['roles'] ?? []);
        $server->setHint((string) $values['hint']);

        if ($server->getId() === 0) {
            $server->create();
        } else {
            $server->update();
        }

        // The catalogue is fetched right away for a server that has just been described, because
        // the alternative is a saved, active server that contributes nothing until somebody finds
        // the second button. A failure here is reported and is not a failure of the save.
        $this->refreshOne($server, false);

        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'success',
            $this->dic->language()->txt('saved_successfully'),
            true,
        );

        return true;
    }

    public function deleteServer(): void
    {
        $server = $this->requestedServer();

        if ($server === null) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'failure',
                $this->plugin->txt('mcp_server_not_found'),
                true,
            );

            return;
        }

        $title = $server->getTitle();
        $server->delete();

        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'success',
            sprintf($this->plugin->txt('mcp_server_deleted'), $title),
            true,
        );
    }

    public function refreshRequested(): void
    {
        $server = $this->requestedServer();

        if ($server === null) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'failure',
                $this->plugin->txt('mcp_server_not_found'),
                true,
            );

            return;
        }

        $this->refreshOne($server, true);
    }

    public function refreshAll(): void
    {
        $servers = arMcpServer::all();

        if ($servers === []) {
            return;
        }

        $succeeded = 0;
        $failed = [];

        foreach ($servers as $server) {
            try {
                (new ToolCatalogue($this->settings))->refresh($server);
                $succeeded++;
            } catch (McpException $e) {
                $failed[] = $server->getTitle();
            }
        }

        if ($failed === []) {
            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'success',
                sprintf($this->plugin->txt('mcp_refresh_all_done'), $succeeded),
                true,
            );

            return;
        }

        // A mixed outcome is reported as a failure, not as a partial success: the reason to press
        // this button is to know that every server answers, and "three of four" is a no.
        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'failure',
            sprintf($this->plugin->txt('mcp_refresh_all_failed'), $succeeded, implode(', ', $failed)),
            true,
        );
    }

    /**
     * @param bool $keep true when the message has to survive a redirect
     */
    private function refreshOne(arMcpServer $server, bool $keep): void
    {
        try {
            $tools = (new ToolCatalogue($this->settings))->refresh($server);

            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'success',
                sprintf($this->plugin->txt('mcp_refresh_done'), count($tools), $server->getTitle()),
                $keep,
            );
        } catch (McpException $e) {
            ilAiConnectPlugin::getLogger()->warning(
                'AiConnect: MCP catalogue refresh failed: ' . $e->getMessage(),
            );

            $this->dic->ui()->mainTemplate()->setOnScreenMessage(
                'failure',
                sprintf($this->plugin->txt('mcp_refresh_failed'), $server->getTitle(), $e->getMessage()),
                $keep,
            );
        }
    }

    /**
     * The one setting that is not per server: how long any of them may take.
     *
     * Global rather than per server because it is a property of the request an ILIAS user is
     * waiting for, not of the server: whatever a slow server's own patience is, a chat page cannot
     * hang for two minutes on its account.
     */
    public function timeoutForm(): StandardForm
    {
        $connection = new McpConnection($this->settings);
        $field = $this->dic->ui()->factory()->input()->field();

        $section = $field->section(
            [
                McpConnection::SETTING_TIMEOUT => $field->numeric($this->plugin->txt('mcp_timeout_label'))
                    ->withByline($this->plugin->txt('mcp_timeout_byline'))
                    ->withAdditionalTransformation($this->dic->refinery()->custom()->constraint(
                        static fn(int $value) => $value >= 1 && $value <= 300,
                        $this->plugin->txt('mcp_timeout_invalid'),
                    ))
                    ->withValue($connection->timeoutSeconds()),
            ],
            $this->plugin->txt('mcp_general_section_label'),
        );

        return $this->dic->ui()->factory()->input()->container()->form()->standard(
            $this->formAction(ilAiConnectConfigGUI::MCP_SAVE_TIMEOUT),
            ['general' => $section],
        );
    }

    public function saveTimeout(): bool
    {
        $form = $this->timeoutForm()->withRequest($this->dic->http()->request());
        $data = $form->getData();

        if ($data === null || $form->getError()) {
            return false;
        }

        $this->settings->set(
            McpConnection::SETTING_TIMEOUT,
            (string) $data['general'][McpConnection::SETTING_TIMEOUT],
        );

        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'success',
            $this->dic->language()->txt('saved_successfully'),
            true,
        );

        return true;
    }

    /**
     * The server the request names, or null when it names none or one that is gone.
     *
     * Reading it every time rather than once in the constructor keeps the two cases - "no id, so a
     * new server" and "an id that no longer exists" - distinguishable at the point where they
     * matter, which is different for the form and for an action.
     */
    public function requestedServer(): ?arMcpServer
    {
        $id = $this->requestedId();

        if ($id === 0) {
            return null;
        }

        $server = arMcpServer::find($id);

        return $server instanceof arMcpServer ? $server : null;
    }

    /**
     * The server id from the query string of the current request.
     *
     * Read from `request()` rather than from `wrapper()->query()`, which would be the more usual
     * spelling. The two are the same thing in a browser, and only there: `Services::wrapper()`
     * hands back a `WrapperFactory` built once when the DIC was assembled, so it does not follow
     * `saveRequest()`. The form next to this reads its values from `request()`, and a tab that
     * reads the id from one request and the values from another is a tab that cannot be exercised
     * outside a browser - which is how `tests/Manual/mcp.php forms` found this.
     */
    private function requestedId(): int
    {
        $raw = $this->dic->http()->request()->getQueryParams()[self::PARAM_ID] ?? null;

        return is_scalar($raw) && ctype_digit((string) $raw) ? (int) $raw : 0;
    }

    private function link(string $cmd, int $id = 0): string
    {
        return $this->target($cmd, $id, false);
    }

    private function formAction(string $cmd, int $id = 0): string
    {
        return $this->target($cmd, $id, true);
    }

    /**
     * A link or form action on the configuration GUI, carrying the server id when there is one.
     *
     * The parameter is cleared again straight away. ilCtrl remembers what has been set per class,
     * so a leftover id would attach itself to every later link on the page - the *Server anlegen*
     * button would open the form for whichever server happened to be rendered before it.
     */
    private function target(string $cmd, int $id, bool $form): string
    {
        $ctrl = $this->dic->ctrl();

        if ($id !== 0) {
            $ctrl->setParameterByClass(ilAiConnectConfigGUI::class, self::PARAM_ID, $id);
        }

        $target = $form
            ? $ctrl->getFormActionByClass(ilAiConnectConfigGUI::class, $cmd)
            : $ctrl->getLinkTargetByClass(ilAiConnectConfigGUI::class, $cmd);

        $ctrl->clearParameterByClass(ilAiConnectConfigGUI::class, self::PARAM_ID);

        return $target;
    }
}
