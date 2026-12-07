<?php

declare(strict_types=1);

// Command line only, and the check comes before everything else on purpose.
//
// This script lives under the ILIAS document root - `public/Customizing/...` - so the web server
// serves it like any other PHP file, and it authenticates as **root** through
// `ILIAS\Cron\CLI\StartUp`, which has no check of its own. PHP also fills `$argv` from the query
// string in a web request whenever `register_argc_argv` is on (the compiled-in default), so
// `?call+1+delete_everything` would be a command line argument. Without this guard the whole
// script would be reachable, as root, by anybody who knows the URL - and it *calls tools on remote
// servers with the installation's credentials*.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/*
 * The MCP integration from the command line.
 *
 * Nothing about MCP can be unit tested usefully: every answer comes from a server outside this
 * installation, and the failure that matters - a configured server whose tools never reach the
 * model - produces no error anywhere. This script is the place where that becomes visible.
 *
 * Run it from anywhere:
 *
 *   docker compose exec php php public/Customizing/global/plugins/Services/UIComponent/\
 *     UserInterfaceHook/AiConnect/tests/Manual/mcp.php <command>
 *
 * Commands:
 *
 *   servers            every configured server with its endpoint, its state, the size of its
 *                      cached catalogue and its last error. The overview the administration tab
 *                      shows, without a browser
 *   check [<id>]       connect to one server, or to all of them, and refresh the catalogue.
 *                      This is the only command that talks to the network on purpose, and the one
 *                      to run after configuring a server
 *   tools [<id>]       the cached catalogue: every tool with both of its names, the description
 *                      the model reads and the argument schema. Run it after `check`
 *   call <id> <tool> ['<json>']
 *                      call one tool with the given arguments, as the model would. `<tool>` is the
 *                      name the *server* uses, not the prefixed one
 *   toolbox [--as=<login|id>]
 *                      what the model is actually offered: every tool in the toolbox, built-in and
 *                      remote together. This is the command that answers the question this whole
 *                      milestone exists for - whether a consumer plugin gets the MCP tools without
 *                      doing anything - and it is worth running with two different `--as` users:
 *                      the personal built-in tools differ between them, and so do the tools of a
 *                      server restricted to a role only one of them has
 *   forms              the administration tabs without a browser: every form of every tab is
 *                      built and rendered, and the MCP server form is then filled in and saved
 *                      four times - a valid server, one with a prefix that is taken, one with an
 *                      endpoint that is not HTTP, and one with an empty prefix. What it leaves
 *                      behind it deletes again. A browser is still worth one pass for the modals
 *                      and the tab navigation, but everything that can fail in the form itself
 *                      fails here first
 *   wiring             the whole registration mechanism, with two invented servers and no network
 *                      at all: that a runtime JSON schema survives to the provider, that two
 *                      servers offering a tool of the same name stay apart, that a call reaches the
 *                      right one under the name the *server* uses, and that the model's arguments
 *                      arrive. Every one of those fails silently if it breaks, and none of them
 *                      needs a configured server - so this is the command to run after touching
 *                      anything under classes/AI/Tools or classes/Mcp
 *   resolve <id> <tool> '<json>'
 *                      what `McpArgumentResolver` makes of a tool call before it reaches the
 *                      server. It answers the one question that cannot be seen from the outside:
 *                      whether the model's arguments arrive at all, or whether the tool is called
 *                      with nothing - which is what a wrong resolver looks like
 */

use AiConnect\Mcp\arMcpServer;
use AiConnect\Mcp\McpConnection;
use AiConnect\Mcp\McpException;
use AiConnect\Mcp\RemoteTool;
use AiConnect\Mcp\ToolCatalogue;
use AiConnect\Tools\McpArgumentResolver;
use AiConnect\Tools\McpToolFactory;
use AiConnect\Tools\Tool;
use AiConnect\Tests\Support\StubCtrl;
use ILIAS\Cron\CLI\StartUp;
use Symfony\AI\Platform\Result\ToolCall;

// tests/Manual -> plugin root is two levels up; the ILIAS document root is eight levels above that.
$plugin_root = dirname(__DIR__, 2);
$ilias_root = dirname($plugin_root, 8);

require_once dirname(__DIR__) . '/Support/client_id.php';

chdir($ilias_root);
require_once $ilias_root . '/vendor/composer/vendor/autoload.php';

// Required rather than autoloaded: this script runs inside ILIAS, whose classmap is the plugin's
// autoloader, and a helper only the tests use should not have to be in it. See the class comment
// for what happened when a class was declared in this file instead.
require_once __DIR__ . '/../Support/StubCtrl.php';

(new StartUp(aiconnect_test_client_id($ilias_root, $argv), 'root'))->authenticate();

global $DIC;

// See builtin_tools.php: ILIAS only defines this while answering an HTTP request, and a tool that
// builds a goto link needs it. The MCP tools do not, but the built-in ones the `toolbox` command
// lists alongside them do.
if (!defined('ILIAS_HTTP_PATH')) {
    define('ILIAS_HTTP_PATH', rtrim((string) $DIC['ilIliasIniFile']->readVariable('server', 'http_path'), '/'));
}

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'servers';
$settings = ilAiConnectPlugin::getSettings();

/**
 * Pull `--as=<login|id>` out of the argument list and make that user the user of this request.
 *
 * Only `toolbox` needs it, and it needs it for the same reason `builtin_tools.php` does: the
 * personal built-in tools are registered against `$DIC->user()`, so the list they appear in is
 * different for two different people. The MCP tools are not - they are the same for everyone,
 * which is itself worth seeing next to the ones that are not.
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
 * @return list<arMcpServer>
 */
$resolveServers = static function (array $arguments): array {
    if ($arguments === [] || !ctype_digit((string) $arguments[0])) {
        return arMcpServer::all();
    }

    $server = arMcpServer::find((int) $arguments[0]);

    if (!$server instanceof arMcpServer) {
        exit("No MCP server with id " . (int) $arguments[0] . ".\n");
    }

    return [$server];
};

$printTool = static function (RemoteTool $tool, string $hint): void {
    echo '  ', $tool->exposed_name, "\n";
    echo '    on the server: ', $tool->remote_name, "\n";
    echo '    description:   ', str_replace("\n", "\n                   ", $tool->describedWith($hint)), "\n";
    echo '    arguments:     ', json_encode($tool->input_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n\n";
};

switch ($command) {
    case 'servers':
        $servers = arMcpServer::all();

        if ($servers === []) {
            echo "No MCP server is configured.\n";
            break;
        }

        $catalogue = new ToolCatalogue($settings);

        foreach ($servers as $server) {
            $tools = $catalogue->cached($server);

            echo '[', $server->getId(), '] ', $server->getTitle(), "\n";
            echo '  endpoint:  ', $server->getEndpoint(), "\n";
            echo '  prefix:    mcp_', ToolCatalogue::prefixOf($server), "_…\n";
            echo '  state:     ', $server->isActive() ? 'active' : 'inactive', "\n";
            echo '  roles:     ', $server->getRoles() === []
                ? "everybody\n"
                : implode(', ', $server->getRoles()) . "\n";
            echo '  catalogue: ', count($tools), ' tool(s)';
            echo $server->getCheckedAt() === 0
                ? ", never checked\n"
                : ', checked ' . date('Y-m-d H:i', $server->getCheckedAt()) . "\n";

            if ($server->getLastError() !== '') {
                echo '  error:     ', $server->getLastError(), "\n";
            }

            // The failure that produces no error anywhere: configured, switched on, and the model
            // is told about nothing.
            if ($server->isActive() && $tools === []) {
                echo "  WARNING:   active with an empty catalogue - the model gets no tool from this server.\n";
            }

            echo "\n";
        }

        echo 'Timeout: ', (new McpConnection($settings))->timeoutSeconds(), " second(s) per request.\n";
        break;

    case 'check':
        $servers = $resolveServers($arguments);

        if ($servers === []) {
            echo "No MCP server is configured.\n";
            break;
        }

        $catalogue = new ToolCatalogue($settings);

        foreach ($servers as $server) {
            echo '[', $server->getId(), '] ', $server->getTitle(), ' - ', $server->getEndpoint(), "\n";

            try {
                $tools = $catalogue->refresh($server);
                echo '  OK, ', count($tools), " tool(s):\n";

                foreach ($tools as $tool) {
                    echo '    ', $tool->exposed_name, '  (', $tool->remote_name, ")\n";
                }
            } catch (McpException $e) {
                echo '  FAILED: ', $e->getMessage(), "\n";
            }

            echo "\n";
        }
        break;

    case 'tools':
        $servers = $resolveServers($arguments);
        $catalogue = new ToolCatalogue($settings);

        foreach ($servers as $server) {
            $tools = $catalogue->cached($server);

            echo '[', $server->getId(), '] ', $server->getTitle(), ' - ', count($tools), " tool(s)\n\n";

            foreach ($tools as $tool) {
                $printTool($tool, $server->getHint());
            }
        }
        break;

    case 'call':
        if (count($arguments) < 2) {
            exit("Usage: call <server-id> <tool-name-on-the-server> ['<json arguments>']\n");
        }

        $server = arMcpServer::find((int) $arguments[0]);

        if (!$server instanceof arMcpServer) {
            exit("No MCP server with id " . (int) $arguments[0] . ".\n");
        }

        $tool_name = (string) $arguments[1];
        $payload = $arguments[2] ?? '{}';
        $decoded = json_decode($payload, true);

        if (!is_array($decoded)) {
            exit("The arguments have to be a JSON object, got: " . $payload . "\n");
        }

        // Through `McpTool` rather than through the client directly, deliberately: what is worth
        // checking is what the model would be handed back, and that includes the flattening of the
        // content blocks and the sentence a failure turns into.
        $tool = new \AiConnect\Tools\McpTool($server, $settings);

        echo $tool($tool_name, $decoded), "\n";
        break;

    case 'resolve':
        if (count($arguments) < 3) {
            exit("Usage: resolve <server-id> <tool-name-on-the-server> '<json arguments>'\n");
        }

        $server = arMcpServer::find((int) $arguments[0]);

        if (!$server instanceof arMcpServer) {
            exit("No MCP server with id " . (int) $arguments[0] . ".\n");
        }

        $remote_name = (string) $arguments[1];
        $decoded = json_decode((string) $arguments[2], true);

        if (!is_array($decoded)) {
            exit("The arguments have to be a JSON object.\n");
        }

        $catalogue = new ToolCatalogue($settings);
        $tools = $catalogue->cached($server);
        $match = null;

        foreach ($tools as $candidate) {
            if ($candidate->remote_name === $remote_name) {
                $match = $candidate;
                break;
            }
        }

        if ($match === null) {
            exit("The cached catalogue of this server has no tool called '" . $remote_name . "'. Run 'check' first.\n");
        }

        $mcp_tool = new \AiConnect\Tools\McpTool($server, $settings);
        $factory = new McpToolFactory();
        $factory->register($mcp_tool, [$match]);

        $definition = null;
        foreach ($factory->getTool($mcp_tool) as $candidate) {
            $definition = $candidate;
            break;
        }

        $resolved = (new McpArgumentResolver())->resolveArguments(
            $definition,
            new ToolCall('manual-test', $match->exposed_name, $decoded),
        );

        echo "The model would call: ", $match->exposed_name, "\n";
        echo "What reaches McpTool::__invoke():\n";
        echo '  tool_name: ', $resolved['tool_name'] ?? '(missing)', "\n";
        echo '  arguments: ', json_encode($resolved['arguments'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n\n";

        // The whole point of the custom resolver. Without it the default one reflects on
        // `__invoke(string $tool_name, array $arguments)`, finds neither name among the model's
        // arguments, and calls the tool with nothing at all - a search for the empty string rather
        // than an error. So the check is not "is something there" but "is it what the model sent".
        if (($resolved['arguments'] ?? null) !== $decoded) {
            echo "FAILED: the arguments did not survive the resolver.\n";
            exit(1);
        }

        if (($resolved['tool_name'] ?? null) !== $remote_name) {
            echo "FAILED: the remote tool name did not survive the resolver.\n";
            exit(1);
        }

        echo "OK: the arguments and the remote name both arrive unchanged.\n";
        break;

    case 'forms':
        // ilCtrl cannot build a link outside a real request: the path to this GUI comes from the
        // call history (ilAdministrationGUI -> ilObjComponentSettingsGUI -> here), not from the
        // static structure, so every getLinkTarget* throws "cannot find a path". Answering them
        // all with '#' takes the routing out of the picture and leaves what is worth checking from
        // the command line - that every input can be built, rendered and read back.
        $stub = StubCtrl::create();
        unset($DIC['ilCtrl']);
        $DIC['ilCtrl'] = static fn() => $stub;

        $gui = new ilAiConnectConfigGUI();
        $plugin = ilObjectPlugin::getPluginObjectByType(ilAiConnectPlugin::PLUGIN_ID);
        $tab = new \AiConnect\Config\McpServerTab($DIC, $gui, $plugin);

        $failures = 0;
        $check = static function (string $what, bool $ok) use (&$failures): void {
            echo $ok ? 'OK    ' : 'FAIL  ', $what, "\n";
            if (!$ok) {
                $failures++;
            }
        };

        foreach ([
            'general form' => static fn() => (new ReflectionMethod($gui, 'initGeneralForm'))->invoke($gui),
            'index form' => static fn() => (new ReflectionMethod($gui, 'initIndexForm'))->invoke($gui),
            'tool form' => static fn() => (new ReflectionMethod($gui, 'initToolForm'))->invoke($gui),
            'mcp server form' => static fn() => $tab->serverForm(),
            'mcp timeout form' => static fn() => $tab->timeoutForm(),
            'mcp overview' => static fn() => $tab->overview(),
        ] as $name => $build) {
            try {
                $html = $DIC->ui()->renderer()->render($build());
                $check($name . ' renders (' . strlen($html) . ' bytes)', $html !== '');
            } catch (Throwable $e) {
                $check($name . ' renders - ' . $e::class . ': ' . $e->getMessage(), false);
            }
        }

        // The names a form declares are the names its save method reads back, and a mismatch is
        // silent: `$form_data['store']` on a form that calls its section something else is simply
        // null, and the tab saves nothing while reporting success. Checking the two against each
        // other is cheap and needs no POST, so it is done for every tab rather than only for the
        // one that has a round trip below.
        $inputs = static fn($form): array => array_keys($form->getInputs());
        $sectionInputs = static fn($form, string $name): array => array_keys($form->getInputs()[$name]->getInputs());

        $general = (new ReflectionMethod($gui, 'initGeneralForm'))->invoke($gui);
        $index = (new ReflectionMethod($gui, 'initIndexForm'))->invoke($gui);
        $tools = (new ReflectionMethod($gui, 'initToolForm'))->invoke($gui);

        $check('the platform form has the one section its save reads', $inputs($general) === ['ai_configuration']);
        $check('the index form has one section, not two', $inputs($index) === ['store']);
        $check('the tool form has the one section its save reads', $inputs($tools) === ['builtin_tools']);
        $check(
            'the similarity search prompt sits in that one section',
            in_array('similarity_search_prompt', $sectionInputs($index, 'store'), true),
        );
        $check(
            'every built-in switch the save writes is on the form',
            $sectionInputs($tools, 'builtin_tools') === [
                'builtin_tool_datetime_active',
                'builtin_tool_learning_progress_active',
                'builtin_tool_calendar_active',
                'builtin_tool_mail_active',
                'builtin_tool_due_items_active',
                'builtin_tool_pages_active',
            ],
        );
        $check('the MCP timeout form has the one section its save reads', $inputs($tab->timeoutForm()) === ['general']);
        $check('the MCP server form has the one section its save reads', $inputs($tab->serverForm()) === ['server']);
        $check(
            'the role restriction is a field of that section',
            in_array('roles', $sectionInputs($tab->serverForm(), 'server'), true),
        );

        // Kitchen Sink posts one flat key per input, the slashes being part of the name rather
        // than a nesting - `PostDataFromServerRequest` looks the whole name up in the parsed body.
        // A nested array silently produces an empty form, which is how this was found.
        // The id travels in the *query string* of the form action, not in the body - which is what
        // tells `saveServer()` apart an edit from a new server. Passing it here is the only way to
        // exercise the update path from a command line.
        $post = static function (array $fields, int $id = 0) use ($DIC): void {
            $flat = ['form/input_0' => ''];
            foreach ($fields as $key => $value) {
                $flat['form/input_0/' . $key] = $value;
            }

            $query = $id === 0 ? [] : [\AiConnect\Config\McpServerTab::PARAM_ID => (string) $id];

            $DIC->http()->saveRequest(
                $DIC->http()->request()
                    ->withMethod('POST')
                    ->withQueryParams($query)
                    ->withParsedBody($flat),
            );
        };

        $before = count(arMcpServer::all());
        $endpoint = 'http://127.0.0.1:1/';

        $post([
            'input_1' => 'AiConnect Formularprobe',
            'input_2' => 'formularprobe',
            'input_3' => $endpoint,
            'input_4' => 'geheim',
            'input_5' => 'checked',
            'input_6' => ['2'],
            'input_7' => 'Ein Hinweis.',
        ]);
        $saved = $tab->saveServer();

        $written = null;
        foreach (arMcpServer::all() as $candidate) {
            if ($candidate->getPrefix() === 'formularprobe') {
                $written = $candidate;
            }
        }

        $check('a valid server is saved', $saved && count(arMcpServer::all()) === $before + 1);
        $check(
            'every value arrives, the password field included',
            $written !== null
                && $written->getTitle() === 'AiConnect Formularprobe'
                && $written->getEndpoint() === $endpoint
                && $written->getAuthToken() === 'geheim'
                && $written->isActive()
                && $written->getRoles() === ['2']
                && $written->getHint() === 'Ein Hinweis.',
        );
        $check(
            'and the restriction takes effect',
            $written !== null && $written->isAllowedFor(['2']) && !$written->isAllowedFor(['3']),
        );
        // The endpoint points at a closed port on purpose, so the catalogue fetch that a save
        // triggers has to fail - and the failure has to be recorded on the row rather than
        // stopping the save.
        $check(
            'a save whose catalogue fetch fails still saves, and records why',
            $written !== null && $written->getLastError() !== '' && $written->getCheckedAt() > 0,
        );

        // The same row again, by id: an edit has to update rather than create a second server, and
        // the prefix it already holds must not count as taken against itself.
        $post([
            'input_1' => 'AiConnect Formularprobe, umbenannt',
            'input_2' => 'formularprobe',
            'input_3' => $endpoint,
            'input_4' => 'geheim',
            'input_5' => 'checked',
            'input_6' => [],
            'input_7' => 'Ein Hinweis.',
        ], $written?->getId() ?? 0);
        $count = count(arMcpServer::all());
        $edited = $tab->saveServer();
        $reloaded = $written === null ? null : arMcpServer::find($written->getId());

        $check(
            'an edit updates the row instead of adding one',
            $edited && count(arMcpServer::all()) === $count
                && $reloaded?->getTitle() === 'AiConnect Formularprobe, umbenannt',
        );
        // A browser omits an unticked box entirely, so clearing the last role posts nothing at all.
        // That has to arrive as "everybody" rather than as "leave it as it was".
        $check('clearing every role opens the server again', $reloaded?->getRoles() === []);

        $post([
            'input_1' => 'Zweite Probe',
            'input_2' => 'formularprobe',
            'input_3' => $endpoint,
            'input_4' => '',
            'input_5' => 'checked',
            'input_6' => [],
            'input_7' => '',
        ]);
        $count = count(arMcpServer::all());
        $check('a prefix that is taken is refused', !$tab->saveServer() && count(arMcpServer::all()) === $count);

        $post([
            'input_1' => 'Dritte Probe',
            'input_2' => 'dritte',
            'input_3' => 'ftp://example.org/',
            'input_4' => '',
            'input_5' => 'checked',
            'input_6' => [],
            'input_7' => '',
        ]);
        $count = count(arMcpServer::all());
        $check('an endpoint that is not HTTP is refused', !$tab->saveServer() && count(arMcpServer::all()) === $count);

        $post([
            'input_1' => 'Probe ohne Präfix',
            'input_2' => '',
            'input_3' => $endpoint,
            'input_4' => '',
            'input_5' => '',
            'input_6' => [],
            'input_7' => '',
        ]);
        $tab->saveServer();
        $derived = null;
        foreach (arMcpServer::all() as $candidate) {
            if ($candidate->getTitle() === 'Probe ohne Präfix') {
                $derived = $candidate;
            }
        }
        $check(
            'an empty prefix is derived from the title: ' . ($derived?->getPrefix() ?? '(none)'),
            $derived?->getPrefix() === 'probe_ohne_praefix',
        );
        $check('an unticked box arrives as inactive', $derived !== null && !$derived->isActive());

        foreach (arMcpServer::all() as $candidate) {
            if (in_array($candidate->getPrefix(), ['formularprobe', 'probe_ohne_praefix', 'dritte'], true)) {
                $candidate->delete();
            }
        }

        $check('the probe removed everything it created', count(arMcpServer::all()) === $before);

        echo "\n", $failures === 0 ? "all checks passed\n" : $failures . " check(s) failed\n";
        exit($failures === 0 ? 0 : 1);

    case 'wiring':
        // Two servers that do not exist, so that the mechanism can be checked on an installation
        // with no MCP server configured and without asking anybody's server for anything. Nothing
        // is saved: `register()` reads the row's title, hint and id, and an unsaved ActiveRecord
        // answers all three.
        $first = (new arMcpServer())->setTitle('Erster')->setPrefix('one')->setActive(true);
        $second = (new arMcpServer())->setTitle('Zweiter')->setPrefix('two')->setActive(true)
            ->setHint('Nur für Fragen zur Muttergesellschaft.');
        $restricted = (new arMcpServer())->setTitle('Nur für Rolle 4711')->setPrefix('geschlossen')
            ->setActive(true)->setRoles([4711]);

        $schema_search = [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string', 'description' => 'what to look for']],
            'required' => ['query'],
        ];
        $schema_fetch = [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer'], 'deep' => ['type' => 'boolean']],
            'required' => ['id'],
        ];

        $tool_one = new \AiConnect\Tools\McpTool($first, $settings);
        $tool_two = new \AiConnect\Tools\McpTool($second, $settings);

        $factory = new McpToolFactory();
        $factory->register($tool_one, [
            new RemoteTool('search', 'mcp_one_search', 'Sucht im ersten Server.', $schema_search),
        ]);
        $factory->register($tool_two, [
            new RemoteTool('search', 'mcp_two_search', 'Sucht im zweiten Server.', $schema_search),
            new RemoteTool('fetch', 'mcp_two_fetch', 'Holt einen Datensatz.', $schema_fetch),
        ]);

        $toolbox = new \Symfony\AI\Agent\Toolbox\Toolbox(
            [$tool_one, $tool_two],
            new \Symfony\AI\Agent\Toolbox\ToolFactory\ChainFactory([
                new \Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory(),
                $factory,
            ]),
            new McpArgumentResolver(),
        );

        $failures = 0;
        $check = static function (string $what, bool $ok) use (&$failures): void {
            echo $ok ? 'OK    ' : 'FAIL  ', $what, "\n";
            if (!$ok) {
                $failures++;
            }
        };

        $definitions = $toolbox->getTools();
        $names = array_map(static fn($definition) => $definition->getName(), $definitions);

        $check(
            'three tools are offered, one per registration: ' . implode(', ', $names),
            $names === ['mcp_one_search', 'mcp_two_search', 'mcp_two_fetch'],
        );

        $parameters = [];
        foreach ($definitions as $definition) {
            $parameters[$definition->getName()] = $definition->getParameters();
        }

        // The reason MemoryToolFactory cannot do this: it builds parameters by reflecting on a PHP
        // method, and there is no method with these arguments anywhere.
        $check('the runtime schema reaches the provider unchanged', $parameters['mcp_two_fetch'] === $schema_fetch);

        $descriptions = [];
        foreach ($definitions as $definition) {
            $descriptions[$definition->getName()] = $definition->getDescription();
        }

        $check(
            'the administration hint is put in front of the server\'s own description',
            str_starts_with($descriptions['mcp_two_fetch'], 'Nur für Fragen zur Muttergesellschaft.')
                && str_contains($descriptions['mcp_two_fetch'], 'Holt einen Datensatz.'),
        );
        $check(
            'a server without a hint keeps the server\'s description alone',
            $descriptions['mcp_one_search'] === 'Sucht im ersten Server.',
        );

        // Both servers are unreachable, which is what makes these checks possible at all: what is
        // being checked is *which* instance was asked and under which name, and the sentence an
        // unreachable server hands back names both. It also checks the rule that a built-in tool
        // follows and a remote one has to follow too - that a tool never throws, however broken
        // the thing behind it is.
        $two_answer = (string) $toolbox->execute(
            new ToolCall('wiring-1', 'mcp_two_fetch', ['id' => 42, 'deep' => true]),
        )->getResult();

        $check(
            'the call went out under the name the server uses, not the prefixed one',
            str_contains($two_answer, '"fetch"') && !str_contains($two_answer, 'mcp_two_fetch'),
        );

        // The two identically named tools are the case the previous single-server code got wrong
        // with no error anywhere: registered by class string, both names would have been mapped to
        // whichever instance the toolbox saw last, and every call to either server would have gone
        // to one of them.
        $one_answer = (string) $toolbox->execute(
            new ToolCall('wiring-2', 'mcp_one_search', ['query' => 'hallo']),
        )->getResult();

        $check(
            'the second server\'s tool reached the second server',
            str_contains($two_answer, 'Zweiter') && !str_contains($two_answer, 'Erster'),
        );
        $check(
            'the identically named tool of the first server reached the first server',
            str_contains($one_answer, 'Erster') && !str_contains($one_answer, 'Zweiter'),
        );

        // And the arguments, which is the half a wrong resolver loses silently.
        $fetch_definition = null;
        foreach ($definitions as $definition) {
            if ($definition->getName() === 'mcp_two_fetch') {
                $fetch_definition = $definition;
                break;
            }
        }

        $resolved = (new McpArgumentResolver())->resolveArguments(
            $fetch_definition,
            new ToolCall('wiring-3', 'mcp_two_fetch', ['id' => 42, 'deep' => true]),
        );

        $check('the remote name survives the resolver', ($resolved['tool_name'] ?? null) === 'fetch');
        $check(
            'the model\'s arguments survive the resolver',
            ($resolved['arguments'] ?? null) === ['id' => 42, 'deep' => true],
        );

        // The role gate. Empty means everybody, because a column that defaulted to "nobody" would
        // have silenced every server configured before it existed, without an error anywhere.
        $check('a server with no roles set is open to everybody', $first->isAllowedFor([]));
        $check('a restricted server is closed to somebody without the role', !$restricted->isAllowedFor(['3', '5']));
        $check('a restricted server is open to somebody with it', $restricted->isAllowedFor(['3', '4711']));
        $check('the comparison survives ids arriving as strings', $restricted->isAllowedFor(['4711']));

        // And the second half of it: the check in the tool itself, which covers the case that the
        // registration check cannot - a Model that outlives the request it was built in.
        $refused = (new \AiConnect\Tools\McpTool($restricted, $settings, ['3']))('anything', []);
        $allowed = (new \AiConnect\Tools\McpTool($restricted, $settings, ['4711']))('anything', []);

        $check(
            'the tool of a restricted server refuses a user without the role',
            str_contains($refused, 'not available to this user'),
        );
        $check(
            'and tries to connect for a user with it',
            !str_contains($allowed, 'not available to this user'),
        );

        echo "\n", $failures === 0 ? "all checks passed\n" : $failures . " check(s) failed\n";
        exit($failures === 0 ? 0 : 1);

    case 'toolbox':
        $who = $become($arguments);
        $toolbox = (new Tool($settings, $DIC))->getToolBox();
        $tools = $toolbox->getTools();

        echo 'Tools offered to the model as ', $who, ' (', count($tools), " in total):\n\n";

        foreach ($tools as $definition) {
            $remote = $definition->getMetadataValue(McpToolFactory::METADATA_REMOTE_TOOL);

            echo $definition->getName();
            echo $remote === null
                ? "  (built in)\n"
                : '  (MCP server ' . $definition->getMetadataValue(McpToolFactory::METADATA_SERVER_ID)
                    . ', called "' . $remote . '" there)' . "\n";
            echo '  ', str_replace("\n", "\n  ", $definition->getDescription()), "\n";
            echo '  arguments: ', json_encode($definition->getParameters(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n\n";
        }

        // A duplicate name is not a confused model but a rejected request: every provider requires
        // the tool names in one request to be unique. Two servers sharing a prefix is how it
        // happens, and the administration refuses that - this is the check that the refusal holds.
        $names = array_map(static fn($definition) => $definition->getName(), $tools);
        $duplicates = array_keys(array_filter(array_count_values($names), static fn(int $n) => $n > 1));

        if ($duplicates !== []) {
            echo "FAILED: these tool names are offered more than once: ", implode(', ', $duplicates), "\n";
            exit(1);
        }

        echo "OK: every tool name is unique.\n";
        break;

    default:
        echo "Unknown command '", $command, "'. See the comment at the top of this file.\n";
        exit(1);
}
