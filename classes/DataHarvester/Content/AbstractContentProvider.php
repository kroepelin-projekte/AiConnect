<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use ilAiConnectPlugin;
use ILIAS\Data\ReferenceId;
use ILIAS\DI\Container;
use ILIAS\StaticURL\Services;
use ilObject;

abstract class AbstractContentProvider implements ObjectContentProviderInterface, ProvidesSubDocuments
{
    /**
     * One document per object, which is what all but three providers want.
     *
     * A provider that has parts worth indexing separately overrides this; everything else inherits
     * exactly the behaviour it had before sub-documents existed, down to the document id.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);
    }

    /**
     * The `page_object.lang` value of a page that has no translations, which is what the vast
     * majority of pages carry.
     */
    protected const string PAGE_LANG_DEFAULT = '-';

    /**
     * The COPage parent type a `<ContentInclude>` points at: a media pool snippet.
     */
    private const string CONTENT_INCLUDE_PARENT_TYPE = 'mep';

    /**
     * Media pool snippets already looked up, `type:id` => raw XML or null for "there is none".
     *
     * @var array<string, string|null>
     */
    private array $content_include_xml = [];

    protected Container $dic;
    protected \ilLogger $logger;
    protected \ilSetting $settings;
    protected PageXmlTextExtractor $page_text_extractor;

    /** @var array{0: string, 1: array<int>} */
    private array $path_cache = ['', []];
    private ?int $path_cache_ref_id = null;

    private bool $offline_cache = false;
    private ?int $offline_cache_ref_id = null;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
        $this->logger = ilAiConnectPlugin::getLogger();
        $this->settings = ilAiConnectPlugin::getSettings();
        $this->page_text_extractor = new PageXmlTextExtractor();
    }

    protected function getObject(int $ref_id): ilObject
    {
        try {
            $obj = \ilObjectFactory::getInstanceByRefId($ref_id, false);
        } catch (\Throwable $e) {
            $this->logger ->warning(
                'AiConnectChat: failed to instantiate object',
                ['ref_id' => $ref_id, 'error' => $e->getMessage()],
            );
            throw new \RuntimeException('Failed to load obj by ref_id=' . $ref_id, 0, $e);
        }

        if ($obj === null) {
            $this->logger ->warning(
                'AiConnectChat: object not found',
                ['ref_id' => $ref_id],
            );
            throw new \RuntimeException('Obj not found for ref_id=' . $ref_id);
        }

        return $obj;
    }

    /**
     * The header every object contributes before its own content.
     *
     * What used to be here also carried the creation date and the offline flag. Neither earns its
     * place in an embedding: the date is a number nobody asks a question about, and an offline
     * object is deleted from the index rather than indexed as "Offline: Yes". The repository path
     * took their place, because where something sits is what a user is actually asking when they
     * ask where to find it.
     *
     * @param string|null $title_override what to call the object, when its own title is not what a
     *                                    reader would recognise it by. A session may have no title
     *                                    at all and be known by its date instead; leaving the line
     *                                    empty would give every chunk of it a nameless header,
     *                                    which is the one thing this header exists to prevent.
     */
    protected function initObjectContent(ilObject $obj, ?string $title_override = null): string
    {
        [$path] = $this->getRepositoryPath($obj->getRefId());
        $location = $path === '' ? '' : "Location: {$path}\n";
        $title = $title_override ?? $obj->getTitle();

        return <<<TXT
            Title: {$title}
            Description: {$obj->getDescription()}
            Type: {$obj->getType()}
            TXT . "\n" . $location . "\n";
    }

    protected function normalizeText(string $text): string
    {
        // Replace common HTML block boundaries with line breaks before stripping tags.
        $text = preg_replace('~<\s*br\s*/?\s*>~i', "\n", $text) ?? $text;
        $text = preg_replace('~</\s*p\s*>~i', "\n\n", $text) ?? $text;
        $text = preg_replace('~</\s*div\s*>~i', "\n", $text) ?? $text;
        $text = preg_replace('~</\s*li\s*>~i', "\n", $text) ?? $text;

        $text = strip_tags($text);

        // Remove control characters, but keep line breaks and tabs.
        $text = preg_replace('/[^\P{C}\n\t]+/u', ' ', $text) ?? $text;

        // Normalize whitespace per line while preserving structure.
        $lines = preg_split("/\R/u", $text) ?: [];
        $normalized_lines = [];

        foreach ($lines as $line) {
            $line = preg_replace('/[ \t]+/u', ' ', $line) ?? $line;
            $line = trim($line);

            $normalized_lines[] = $line;
        }

        $text = implode("\n", $normalized_lines);

        // Collapse excessive empty lines.
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * Bump this whenever the *shape* of the indexed text changes, for any provider.
     *
     * Every source hash is built from cheap signals, and a change to our own extraction code is
     * not one of them - the database looks identical before and after a deployment. Without this
     * constant, changing the object header or the page extractor would leave every object looking
     * unchanged, and the improvement would only reach objects somebody happened to edit afterwards.
     *
     * It belongs to the base class rather than to each provider because the header and the page
     * extraction are shared: one bump has to reach files and SCORM packages too, whose providers
     * carry their own hash inputs but the same header.
     *
     * - `content-v1`: the original header (Title/Description/Type/Created At/Offline)
     * - `content-v2`: Created At and Offline replaced by Location, and paragraph text no longer
     *   loses everything inside an inline element
     * - `content-v3`: page extraction no longer stops at `<Paragraph>` - tab captions, figure and
     *   table captions, image alternative texts, file list names and media pool snippets are read
     *   too (plan A4)
     * - `content-v4`: a page component plugin's `<PluggedProperty>` values are indexed where they
     *   read as human text
     * - `content-v5`: `blog`, `frm` and `dcl` are no longer one document each - a posting, a
     *   thread and a record are documents of their own. Without this bump an installation would
     *   keep its single documents until somebody edited each object, because splitting changes
     *   what the provider returns and nothing in the database
     * - `content-v6`: Word and page XML are parsed without entity substitution, and a document
     *   with a DOCTYPE is refused. Before, a crafted `.docx` could put any file the cron user can
     *   read into the index. The bump makes every object re-read once so that text indexed that way
     *   is replaced; only the parts whose text changes are embedded again
     */
    protected const string CONTENT_VERSION = 'content-v6';

    /**
     * The COPage parent types whose pages this provider indexes.
     *
     * Empty means the provider has no pages, and then the generic source hash below does not apply
     * - such a provider either brings its own (`FileContentProvider`, `ScormContentProvider`) or
     * returns null and is fully loaded once per run.
     *
     * @return list<string>
     */
    protected function pageParentTypes(): array
    {
        return [];
    }

    /**
     * A hash of everything cheap that can change what this object contributes to the index.
     *
     * ## Why this exists
     *
     * Without it the harvester calls `load()` on every object, every run, only to compute the hash
     * that tells it nothing changed - so every wiki, every learning module and every container page
     * is read and parsed once an hour to discover that nobody touched it. That is tolerable at two
     * dozen objects and not at two thousand.
     *
     * ## What it can see, and what it cannot
     *
     * It sees: the object's own title/description/offline flag (through `object_data.last_update`,
     * which `ilObject::update()` writes), where the object sits, who may read it, and the pages it
     * indexes - their number, and when one of them was last changed.
     *
     * The page **count** is over the *visible* pages, not all of them, and that is deliberate: it
     * is what catches a page being added, deleted, deactivated, or a scheduled activation window
     * opening or closing. None of those move `last_change`.
     *
     * It does **not** see a change in content this provider pulls in from somewhere else - a media
     * pool snippet behind a `<ContentInclude>`, say. A provider that indexes such content has to
     * add its own signal or return null; see `LearningModuleContentProvider`, which hashes its page
     * titles because `ilLMObject::update()` writes them without touching any timestamp.
     */
    public function getSourceHash(int $ref_id): ?string
    {
        $object = $this->lookupObjectRow($ref_id);
        if ($object === null) {
            return null;
        }

        $content_signature = $this->contentSignature($ref_id, (int) $object['obj_id']);
        if ($content_signature === null) {
            return null;
        }

        [$path] = $this->getRepositoryPath($ref_id);

        return $this->hashValues(
            static::CONTENT_VERSION,
            (string) $ref_id,
            (string) $object['obj_id'],
            (string) $object['title'],
            (string) $object['last_update'],
            $this->offlineMarker($ref_id),
            $path,
            implode(', ', $this->getRolesWithReadAccess($ref_id)),
            $content_signature,
        );
    }

    /**
     * The part of the source hash that only this provider knows how to compute: a cheap summary of
     * everything the object contributes *besides* its own row in `object_data`.
     *
     * For a provider that indexes COPage pages this is the page signature, which is why the default
     * is exactly that. A provider whose content lives somewhere else entirely - a web link's items,
     * a session's appointments - overrides this instead of rewriting the whole hash, so the parts
     * that are the same for every object (title, path, roles, offline flag, content version) stay
     * in one place.
     *
     * Returning null means "I cannot summarise this cheaply", and the harvester then falls back to
     * loading the object in full on every run.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        $parent_types = $this->pageParentTypes();

        return $parent_types === []
            ? null
            : $this->pageSignature($obj_id, $parent_types);
    }

    /**
     * Whether ILIAS considers the object offline.
     *
     * Read straight from `object_data`, **not** through `ilObject::lookupOfflineStatus()`, which
     * goes via `ilObjDataCache` and therefore answers with whatever the current process saw first.
     * That distinction is not academic: the flag ends up in two places - the payload and the source
     * hash - and if those two read it differently they can disagree, at which point the hash says
     * "unchanged" while the payload is wrong, and it stays wrong for good. Measured exactly that
     * way: `object_data.offline` was 1 while the payload said false and the harvester skipped the
     * object. One reader, one answer.
     *
     * Memoised per object for the same reason as the path: a provider handles one object at a time
     * and this is asked once for the payload and once for the hash.
     */
    protected function isOffline(int $ref_id): bool
    {
        if ($this->offline_cache_ref_id === $ref_id) {
            return $this->offline_cache;
        }

        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT d.offline FROM object_data AS d'
            . ' JOIN object_reference AS r ON r.obj_id = d.obj_id WHERE r.ref_id = %s',
            ['integer'],
            [$ref_id],
        );

        $row = $db->fetchAssoc($set);

        $this->offline_cache_ref_id = $ref_id;

        return $this->offline_cache = (bool) ($row['offline'] ?? false);
    }

    /**
     * The offline flag as a hash input, for the providers that build their own source hash. The
     * generic one below reads the same value out of the row it has already fetched.
     */
    protected function offlineMarker(int $ref_id): string
    {
        return $this->isOffline($ref_id) ? 'offline' : 'online';
    }

    /**
     * The object's own row, read directly rather than through `ilObjectFactory`.
     *
     * Instantiating the object is precisely the cost the source hash exists to avoid - for a
     * learning module it reads the module, its settings and its tree.
     *
     * @return array{obj_id: int, title: string, last_update: string}|null
     */
    private function lookupObjectRow(int $ref_id): ?array
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            "SELECT d.obj_id, d.title, d.last_update"
            . " FROM object_data AS d JOIN object_reference AS r ON r.obj_id = d.obj_id"
            . " WHERE r.ref_id = %s",
            ['integer'],
            [$ref_id],
        );

        $row = $db->fetchAssoc($set);

        return $row === null || $row === false ? null : [
            'obj_id' => (int) $row['obj_id'],
            'title' => (string) $row['title'],
            'last_update' => (string) ($row['last_update'] ?? ''),
        ];
    }

    /**
     * How many visible pages the object has, and when the newest of them changed.
     *
     * @param list<string> $parent_types
     */
    protected function pageSignature(
        int $obj_id,
        array $parent_types,
        string $lang = self::PAGE_LANG_DEFAULT,
    ): string {
        $db = $this->dic->database();

        $set = $db->query(
            "SELECT COUNT(*) AS pages, MAX(last_change) AS newest FROM page_object"
            . " WHERE parent_id = " . $db->quote($obj_id, 'integer')
            . " AND " . $db->in('parent_type', $parent_types, false, 'text')
            . " AND lang = " . $db->quote($lang, 'text')
            . " AND " . $this->pageIsVisibleCondition(),
        );

        $row = $db->fetchAssoc($set) ?: [];

        return ((string) ($row['pages'] ?? '0')) . '@' . ((string) ($row['newest'] ?? ''));
    }

    protected function getMaxContentChars(): int
    {
        return (int) $this->settings->get('max_content_chars', (string) Config::MAX_CONTENT_CHARS_FALLBACK);
    }

    protected function hashText(string $normalized_text): string
    {
        // SHA-256 hex => 64 chars
        return hash('sha256', $normalized_text);
    }

    protected function hashValues(string ...$values): string
    {
        return hash('sha256', implode('|', $values));
    }

    /**
     * @param array<string, scalar|null> $metadata
     */
    protected function buildLoadedContent(
        int $ref_id,
        string $obj_type,
        string $url,
        string $title,
        string $description,
        string $raw_text,
        array $metadata = [],
        ?string $sub_id = null,
        ?string $sub_title = null,
        ?string $sub_url = null,
    ): LoadedContent {
        $roles_with_read_access = $this->getRolesWithReadAccess($ref_id);
        if (empty($roles_with_read_access)) {
            $roles = '';
        } else {
            $roles = implode(', ', $roles_with_read_access);
        }

        $max_chars = $this->getMaxContentChars();
        if ($max_chars > 0 && mb_strlen($raw_text) > $max_chars) {
            // Final safety net: even if a provider-specific cap was missed or misconfigured, we
            // never hand more than this many characters onward to normalization/hashing/chunking.
            $this->logger->warning(sprintf(
                'AiConnect: truncating content for ref_id=%d from %d to %d chars (max_content_chars)',
                $ref_id,
                mb_strlen($raw_text),
                $max_chars,
            ));
            $raw_text = mb_substr($raw_text, 0, $max_chars);
        }

        $normalized_text = $this->normalizeText($raw_text);
        [$path, $path_ref_ids] = $this->getRepositoryPath($ref_id);
        $offline = $this->isOffline($ref_id);

        return new LoadedContent(
            ref_id: $ref_id,
            obj_type: $obj_type,
            type_name: $this->getTypeName($obj_type),
            url: $url,
            title: $title,
            description: $description,
            roles: $roles_with_read_access,
            normalized_text: $normalized_text,
            // The path and the offline flag are part of the hash for the same reason: neither
            // changes a character of the object's text, and both change what the index says about
            // it. A provider without a cheap source hash would otherwise never notice either.
            content_hash: $this->hashText(
                $normalized_text
                . "\nRoles:" . $roles
                . "\nPath:" . $path
                . "\nOffline:" . ($offline ? '1' : '0')
                // The part's own identity belongs in its hash as well. Two wiki pages can hold the
                // same sentence, and a page renamed keeps its text - in both cases the text is
                // unchanged and what the payload says about it is not.
                . "\nSub:" . ($sub_id ?? '') . '|' . ($sub_title ?? '') . '|' . ($sub_url ?? ''),
            ),
            path: $path,
            path_ref_ids: $path_ref_ids,
            offline: $offline,
            metadata: $metadata,
            sub_id: $sub_id,
            sub_title: $sub_title,
            sub_url: $sub_url,
        );
    }

    /**
     * Where an object sits in the repository, as a readable chain and as reference ids.
     *
     * `ilTree::getNodePath()` is the fast variant of `getPathFull()` - one query for the whole
     * ancestor chain, ordered by depth. The only thing it gives up is the translation of a node's
     * title, which in practice affects the root node's name alone.
     *
     * @return array{0: string, 1: array<int>}
     */
    protected function getRepositoryPath(int $ref_id): array
    {
        // Resolved twice per object - once for the text header, once for the payload - and the
        // provider instance lives for the whole harvester run, so this is memoised per object
        // rather than per call. A provider handles one object at a time; the cache is one entry
        // deep on purpose, so a long run does not accumulate a path for every object it has seen.
        if ($this->path_cache_ref_id === $ref_id) {
            return $this->path_cache;
        }

        $this->path_cache_ref_id = $ref_id;

        try {
            $nodes = $this->dic->repositoryTree()->getNodePath($ref_id);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not resolve the repository path of ref_id=%d: %s',
                $ref_id,
                $e->getMessage(),
            ));

            return $this->path_cache = ['', []];
        }

        $titles = [];
        $ref_ids = [];
        foreach ($nodes as $node) {
            $title = trim((string) ($node['title'] ?? ''));
            if ($title !== '') {
                $titles[] = $title;
            }

            $ref_ids[] = (int) ($node['child'] ?? 0);
        }

        return $this->path_cache = [implode(' > ', $titles), $ref_ids];
    }

    /**
     * The direct children of a node, in tree order, read straight from the database.
     *
     * **Not** `ilTree::getChilds()`, and the difference is not academic. That method answers with
     * titles from `ilObjDataCache`, which in an installation with a shared cache backend survives
     * the process - so renaming an object and asking for its parent's children in a *fresh* request
     * still returns the old title. Measured here: `object_data` said "ZZZ Anderer Schritt" while
     * `getChilds()` in the same process, after the update, still said the previous title.
     *
     * A provider that lists its children would therefore write a stale title into the index and,
     * worse, fold that same stale title into its source hash - so the rename would look like "no
     * change" and the wrong title would stay in the index for good. This is the identical failure
     * the offline flag had. One uncached reader.
     *
     * Objects in the trash are left out: their subtree moves to a tree of its own, and a child that
     * a user cannot reach is not part of what the parent contains.
     *
     * @return list<array{ref_id: int, obj_id: int, type: string, title: string}>
     */
    protected function getChildObjects(int $ref_id): array
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT t.child, d.obj_id, d.type, d.title FROM tree AS t'
            . ' JOIN object_reference AS r ON r.ref_id = t.child'
            . ' JOIN object_data AS d ON d.obj_id = r.obj_id'
            . ' WHERE t.parent = %s AND t.tree = %s AND r.deleted IS NULL'
            . ' ORDER BY t.lft',
            ['integer', 'integer'],
            [$ref_id, $this->dic->repositoryTree()->getTreeId()],
        );

        $children = [];
        while ($row = $db->fetchAssoc($set)) {
            $children[] = [
                'ref_id' => (int) $row['child'],
                'obj_id' => (int) $row['obj_id'],
                'type' => (string) ($row['type'] ?? ''),
                'title' => trim((string) ($row['title'] ?? '')),
            ];
        }

        return $children;
    }

    /**
     * The human readable name of an object type, as it goes into the payload and therefore in
     * front of the chatbot.
     *
     * `obj_<type>` is ILIAS's canonical key and is the one to ask for: the bare type key is missing
     * for `root`, which was being indexed - and handed to the model - as the literal string
     * `-root-`. The bare key is kept as a fallback for a plugin type that only registers that one,
     * and the type id itself as a last resort, because a type id says more than a marker for a
     * missing translation.
     */
    protected function getTypeName(string $obj_type): string
    {
        $lng = $this->dic->language();

        foreach (['obj_' . $obj_type, $obj_type] as $key) {
            if ($lng->exists($key)) {
                return $lng->txt($key);
            }
        }

        return $obj_type;
    }

    protected function getRolesWithReadAccess(int $ref_id): array
    {
        $roles_in_object_context = array_map(
            fn($role) => $role['rol_id'],
            $this->dic->rbac()->review()->getParentRoleIds($ref_id),
        );

        $roles_with_read_access = [2];
        foreach ($roles_in_object_context as $role_id) {
            if ($this->dic->rbac()->system()->checkPermission($ref_id, $role_id, 'read')) {
                $roles_with_read_access[] = $role_id;
            }
        }

        return $roles_with_read_access;
    }

    protected function getUrl(int $ref_id, string $type): string
    {
        global $DIC;
        /** @var Services $static_url */
        $static_url = $DIC['static_url'];
        return $static_url->builder()->build($type, new ReferenceId($ref_id))->__toString();
    }

    /**
     * The readable text of an object's COPage pages, in document order.
     *
     * @param string $parent_type the COPage parent type, *not* the object type - `cont` for every
     *                            container (root, cat, crs, grp, fold), `copa` for a content page,
     *                            `lm` for a learning module. `copg_pobj_def` is the authoritative
     *                            list. It has to be passed because `page_object` is keyed by
     *                            (page_id, parent_type, lang) and an object can own pages of more
     *                            than one type - a learning sequence has `lsoi` and `lsoe`.
     * @param string $lang        which translation to index. One language only: the chatbot
     *                            translates on its own, so a second one buys nothing and costs
     *                            embeddings, index size, and a content hash that changes whenever
     *                            any translation does.
     */
    protected function getPageContent(
        int $ref_id,
        string $parent_type,
        string $lang = self::PAGE_LANG_DEFAULT,
    ): string {
        $obj_id = \ilObject::_lookupObjectId($ref_id);

        $query = $this->dic->database()->queryF(
            "SELECT page_id, content FROM page_object"
            . " WHERE parent_id = %s AND parent_type = %s AND lang = %s"
            . " AND " . $this->pageIsVisibleCondition(),
            ['integer', 'text', 'text'],
            [$obj_id, $parent_type, $lang],
        );

        $max_chars = $this->getMaxContentChars();
        $text_content = '';

        while ($row = $this->dic->database()->fetchAssoc($query)) {
            if ($max_chars > 0 && mb_strlen($text_content) >= $max_chars) {
                // Already have enough content - stop parsing further pages instead of letting the
                // XML parser (which can use a multiple of the document's own size in memory) keep
                // going.
                break;
            }

            $text = $this->extractPageText((string) $row['content'], (int) $row['page_id'], $parent_type);
            if ($text !== '') {
                $text_content .= $text . "\n\n";
            }
        }

        return $text_content;
    }

    /**
     * SQL condition for "a user may see this page".
     *
     * A page is visible when it is active, or when it is inactive but inside a scheduled activation
     * window - the same rule ILIAS applies in `ilPageObject::_lookupActive()`. Without it the
     * chatbot answers happily out of content that nobody is allowed to read in the interface, which
     * is the one thing indexing must never do.
     *
     * The NULL handling is deliberate: a page with no schedule has NULL bounds, the comparisons
     * yield NULL, and the OR branch is therefore false - so an inactive page without a window stays
     * out.
     *
     * @param string $alias the table alias `page_object` has in the caller's query, or '' when it
     *                      is the only table. Every provider that **joins** has to pass one:
     *                      `lm_data` carries an `active` column of its own, so the unqualified
     *                      condition is ambiguous there and MySQL refuses the query outright
     *                      (error 1052). It was ambiguous in the learning module provider from the
     *                      day it was written and nobody saw it, because this installation had no
     *                      learning module to run it against - which is what milestone SD10 was
     *                      open for. The other joined tables happen not to have the column today;
     *                      passing the alias anyway is what stops the next ILIAS release deciding
     *                      otherwise.
     */
    protected function pageIsVisibleCondition(string $alias = ''): string
    {
        $now = $this->dic->database()->quote(date('Y-m-d H:i:s'), 'timestamp');
        $prefix = $alias === '' ? '' : $alias . '.';

        return "({$prefix}active = 1"
            . " OR ({$prefix}activation_start <= {$now} AND {$prefix}activation_end >= {$now}))";
    }

    /**
     * Runs one page's XML through the extractor, turning "this page is broken" into a log line
     * about that page instead of a failure of the whole object.
     */
    protected function extractPageText(string $xml, int $page_id, string $parent_type): string
    {
        $text = $this->page_text_extractor->extract(
            $xml,
            fn(string $content_type, int $content_id): ?string
                => $this->contentIncludeXml($content_type, $content_id),
        );

        if ($text === null) {
            $this->logger->warning(sprintf(
                'AiConnect: could not parse the XML of page_id=%d (parent_type=%s); skipping that page.',
                $page_id,
                $parent_type,
            ));

            return '';
        }

        return $text;
    }

    /**
     * The raw XML of a media pool snippet a page includes, or null.
     *
     * `<ContentInclude ContentType="mep" ContentId="13"/>` names a row of `page_object` that
     * belongs to a *different* object - the media pool - so a page built from snippets has no text
     * of its own and used to index as empty. `PageXmlTextExtractor` must not touch the database,
     * so it asks for the XML through this and walks into whatever comes back.
     *
     * Only `mep` is answered. The DTD leaves `ContentType` open, and resolving a type this code
     * has not been shown would mean guessing which table it lives in.
     *
     * The page's visibility rules apply to the snippet as well: a deactivated snippet is not shown
     * to anybody and therefore is not indexed either.
     *
     * Memoised for the lifetime of the provider, because the point of a snippet is to be used on
     * many pages - without this, a snippet on every page of a three hundred page wiki is three
     * hundred identical queries.
     */
    protected function contentIncludeXml(string $content_type, int $content_id): ?string
    {
        if ($content_type !== self::CONTENT_INCLUDE_PARENT_TYPE || $content_id <= 0) {
            return null;
        }

        $key = $content_type . ':' . $content_id;

        if (\array_key_exists($key, $this->content_include_xml)) {
            return $this->content_include_xml[$key];
        }

        $row = $this->dic->database()->fetchAssoc(
            $this->dic->database()->queryF(
                'SELECT content FROM page_object'
                . ' WHERE page_id = %s AND parent_type = %s AND lang = %s'
                . ' AND ' . $this->pageIsVisibleCondition(),
                ['integer', 'text', 'text'],
                [$content_id, $content_type, self::PAGE_LANG_DEFAULT],
            ),
        );

        return $this->content_include_xml[$key] = $row === null ? null : (string) $row['content'];
    }
}
