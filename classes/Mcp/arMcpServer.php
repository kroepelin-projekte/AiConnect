<?php

declare(strict_types=1);

namespace AiConnect\Mcp;

use ActiveRecord;

/**
 * One configured MCP server.
 *
 * A table rather than four `ilSetting` keys, because the point of this milestone is that there may
 * be any number of them. The row carries three different kinds of thing and it is worth keeping
 * them apart when reading the class:
 *
 * - what an administrator typed - title, prefix, endpoint, token, the active flag and the hint;
 * - what the server last said about itself - `catalogue`, the cached result of `tools/list`;
 * - what happened the last time somebody asked - `checked_at` and `last_error`.
 *
 * Only the first kind is configuration. The other two are a cache and a diagnosis, and both may be
 * thrown away at any time: the *Katalog aktualisieren* action rebuilds them, and an empty cache
 * means the server contributes no tools until somebody does.
 *
 * ## Why the catalogue is cached at all
 *
 * Registering a remote tool means knowing its name, its description and its JSON schema, and the
 * only source for those is the server. Asking it inside the request that is about to call the model
 * would mean an `initialize` and a `tools/list` round trip per server on **every** chat message,
 * before the first token is generated - and a server that has gone away would add its connection
 * timeout to every request. So the catalogue is fetched when an administrator asks for it and read
 * from this row afterwards. The cost of that decision is that a tool added on the server side is
 * invisible until the catalogue is refreshed, which is an administration task and is stated as such
 * in the tab.
 */
class arMcpServer extends ActiveRecord
{
    public const string TABLE_NAME = 'kpg_aico_mcp_server';

    /**
     * **Untyped on purpose**, like every ActiveRecord primary key in this plugin: `arCalledClassCache`
     * answers a static call such as `get()` by building a throwaway instance with `new <class>(null)`
     * and `ActiveRecord::__construct()` assigns that null straight to the primary property, which a
     * typed `int` rejects with a TypeError.
     *
     * @var int
     *
     * @con_is_primary true
     * @con_sequence   true
     * @con_is_unique  true
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  integer
     * @con_length     4
     */
    protected $id = 0;

    /**
     * What the administration calls this server. Shown in the tab and nowhere else - the model
     * never sees it.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     128
     */
    protected string $title = '';

    /**
     * The short name that goes into every tool name this server contributes, so that two servers
     * offering a `search` tool do not collide and so that a reader of a token log can tell where a
     * call went. Kept to `[a-z0-9_]` because it reaches the AI provider as part of the tool name.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     32
     */
    protected string $prefix = '';

    /**
     * Whether this server's tools are offered to the model. An inactive server keeps its catalogue
     * and its credentials and contributes nothing - which is the switch to reach for when a server
     * misbehaves, rather than deleting the row.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  integer
     * @con_length     1
     */
    protected int $active = 0;

    /**
     * The HTTP endpoint of the server. HTTP only, deliberately: the other transport the SDK offers
     * is stdio, and that would mean the web server spawning a process per chat request.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     512
     */
    protected string $endpoint = '';

    /**
     * The bearer token, sent as `Authorization: Bearer <token>`. Empty means no authorisation
     * header at all rather than an empty one.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     512
     */
    protected string $auth_token = '';

    /**
     * The global role ids that may use this server's tools, comma separated, or empty for
     * everybody.
     *
     * This is the **only** gate in front of a remote tool, and it is worth being clear about why.
     * For the vector index the `roles` payload filter is a performance prefilter and
     * `ilAccess::checkAccess()` is the authority, running per hit and per request. An MCP server
     * has no ILIAS permission concept at all: whatever it answers, the asking person gets. So this
     * list is not a convenience filter over something that is checked again elsewhere - there is
     * no elsewhere.
     *
     * Empty means everybody, because an empty filter that filtered would make every server
     * configured before this column existed go silent, with no error anywhere - which is the exact
     * failure the MCP tab was built to make visible.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     512
     */
    protected string $roles = '';

    /**
     * An optional sentence the administration adds to every tool description of this server.
     *
     * It exists because a description is written by whoever wrote the server and says what the tool
     * does, not when an ILIAS user should be sent to it. "Use this only for questions about the
     * course catalogue of the parent organisation" is the kind of thing that belongs here and that
     * nobody can put on the server side.
     *
     * @con_has_field  true
     * @con_is_notnull false
     * @con_fieldtype  clob
     */
    protected ?string $hint = '';

    /**
     * The cached `tools/list` answer, as the JSON produced by `ToolCatalogue`: a list of objects
     * with the remote name, the name the model sees, the description and the input schema.
     *
     * @con_has_field  true
     * @con_is_notnull false
     * @con_fieldtype  clob
     */
    protected ?string $catalogue = '';

    /**
     * Unix time of the last catalogue refresh attempt, successful or not. An integer rather than a
     * date because it is only ever displayed and compared.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  integer
     * @con_length     8
     */
    protected int $checked_at = 0;

    /**
     * What went wrong on that attempt, or an empty string when it succeeded. Kept in the row rather
     * than only in the log because the administration needs to see it next to the server it belongs
     * to, and because a chat request that finds no tools has to be explainable afterwards.
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  text
     * @con_length     1024
     */
    protected string $last_error = '';

    public static function returnDbTableName(): string
    {
        return self::TABLE_NAME;
    }

    /**
     * Every configured server, in a stable order.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        /** @var list<self> $servers */
        $servers = array_values(self::orderBy('title', 'ASC')->get());

        return $servers;
    }

    /**
     * The servers whose tools are offered to the model.
     *
     * A server without an endpoint is filtered out here rather than trusted to fail later: it is
     * what a half-finished row looks like, and the only thing it could contribute is a connection
     * error inside somebody's chat request.
     *
     * @return list<self>
     */
    public static function active(): array
    {
        return array_values(array_filter(
            self::all(),
            static fn(self $server) => $server->isActive() && trim($server->getEndpoint()) !== '',
        ));
    }

    public static function prefixTaken(string $prefix, int $except_id = 0): bool
    {
        foreach (self::all() as $server) {
            if ($server->getId() !== $except_id && $server->getPrefix() === $prefix) {
                return true;
            }
        }

        return false;
    }

    public function getId(): int
    {
        // Cast rather than trust: the property is untyped (see above) and ilDB hands integer
        // columns back as strings.
        return (int) $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    public function getPrefix(): string
    {
        return $this->prefix;
    }

    public function setPrefix(string $prefix): self
    {
        $this->prefix = $prefix;
        return $this;
    }

    public function isActive(): bool
    {
        return (int) $this->active === 1;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active ? 1 : 0;
        return $this;
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    public function setEndpoint(string $endpoint): self
    {
        $this->endpoint = $endpoint;
        return $this;
    }

    public function getAuthToken(): string
    {
        return $this->auth_token;
    }

    public function setAuthToken(string $auth_token): self
    {
        $this->auth_token = $auth_token;
        return $this;
    }

    /**
     * @return list<string> the role ids, as strings, because that is what
     *                      `ilRbacReview::assignedRoles()` is compared against
     */
    public function getRoles(): array
    {
        $roles = array_filter(array_map('trim', explode(',', $this->roles)), static fn(string $id) => $id !== '');

        return array_values($roles);
    }

    /**
     * @param list<string|int> $roles
     */
    public function setRoles(array $roles): self
    {
        $clean = [];
        foreach ($roles as $role) {
            $id = (int) $role;
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }

        $this->roles = implode(',', array_values($clean));

        return $this;
    }

    /**
     * Whether somebody with these roles is offered this server's tools.
     *
     * The comparison is over role **ids** rather than titles, because a title can be renamed and a
     * translated one differs per language. `ilRbacReview::assignedRoles()` returns local roles too,
     * so a course-local role works here as well - it just cannot be picked in the administration,
     * where offering every local role of the installation would be a list nobody can use.
     *
     * @param list<string> $user_role_ids
     */
    public function isAllowedFor(array $user_role_ids): bool
    {
        $allowed = $this->getRoles();

        if ($allowed === []) {
            return true;
        }

        return array_intersect($allowed, $user_role_ids) !== [];
    }

    public function getHint(): string
    {
        return (string) $this->hint;
    }

    public function setHint(string $hint): self
    {
        $this->hint = $hint;
        return $this;
    }

    public function getCatalogueJson(): string
    {
        return (string) $this->catalogue;
    }

    public function setCatalogueJson(string $catalogue): self
    {
        $this->catalogue = $catalogue;
        return $this;
    }

    public function getCheckedAt(): int
    {
        return (int) $this->checked_at;
    }

    public function setCheckedAt(int $checked_at): self
    {
        $this->checked_at = $checked_at;
        return $this;
    }

    public function getLastError(): string
    {
        return $this->last_error;
    }

    public function setLastError(string $last_error): self
    {
        // The column is 1024 characters and a connection error can be longer than that - a stack of
        // cURL messages, or an HTML error page. Truncating here rather than letting ilDB do it
        // silently keeps the row writable whatever the server answers with.
        $this->last_error = mb_substr($last_error, 0, 1000);
        return $this;
    }
}
