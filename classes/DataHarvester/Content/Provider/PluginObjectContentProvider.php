<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * The fallback for every **repository object plugin** type, so that a plugin object is at least
 * findable without anyone writing a line of plugin code.
 *
 * ## What it indexes
 *
 * The object header - title, description, type, location - plus the plugin's page content, if the
 * plugin registered a COPage parent type. That is the "kleiner Eintrag mit den wichtigsten
 * Metadaten" every object in the repository should have.
 *
 * ## Why it can do this at all
 *
 * A repository object plugin is a first-class repository type: `ilObjectPlugin` extends
 * `ilObject2`, so `ilObjectFactory::getInstanceByRefId()` returns it unchanged, it has a `ref_id`,
 * a place in the tree and ordinary RBAC. Everything `AbstractContentProvider` does works on it
 * already. Only two things need the plugin itself: its human-readable type name, which lives in the
 * plugin's own language file rather than in ILIAS's, and the page parent type.
 *
 * ## Where it stops, and why that is the end of it
 *
 * It cannot know what a plugin's content *means* - which tables hold it, which of it is visible to
 * whom - and nothing is going to tell it. A plugin must never have to implement anything for
 * AiConnect (milestone P, decision 8), so a plugin whose content lives in its own tables is
 * indexed by its metadata and found by its name, its description and its location, and its content
 * is left alone. This is the floor and the ceiling both.
 *
 * What *is* read without asking anybody: the object row, the plugin's own type name from its
 * language file, and the plugin's COPage page when it registered a parent type in `copg_pobj_def` -
 * including the `<PluggedProperty>` values of any page component element on that page, which
 * `PageXmlTextExtractor` picks up on its own.
 */
final class PluginObjectContentProvider extends AbstractContentProvider
{
    /** @var array<string, bool> */
    private array $is_plugin_type = [];

    /** @var array<string, string|null> */
    private array $page_parent_type = [];

    public function supports(string $obj_type): bool
    {
        if (!isset($this->is_plugin_type[$obj_type])) {
            try {
                $this->is_plugin_type[$obj_type] = \ilRepositoryObjectPluginSlot::isTypePlugin($obj_type);
            } catch (\Throwable) {
                // A type that cannot be resolved is not a plugin type as far as we are concerned;
                // the resolver then finds no provider and the harvester reports it as failed for
                // that object rather than aborting the run.
                $this->is_plugin_type[$obj_type] = false;
            }
        }

        return $this->is_plugin_type[$obj_type];
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);
        $type = $obj->getType();

        $raw_content = $this->initObjectContent($obj);

        $parent_type = $this->pageParentTypeOf($type);
        if ($parent_type !== null) {
            $page = $this->getPageContent($ref_id, $parent_type);
            if (trim($page) !== '') {
                $raw_content .= "Content: {$page}\n";
            }
        }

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

    /**
     * The plugin's own name for its object type.
     *
     * `$lng->txt('obj_<type>')` is wrong here: a plugin's language variables live in the plugin's
     * language file, and asking ILIAS's global language for them renders the raw key surrounded by
     * dashes - which is what would end up in the payload and in front of the chatbot. The plugin
     * object's `txt()` reads the right file. The base implementation is the fallback, for a type
     * whose plugin cannot be instantiated.
     */
    protected function getTypeName(string $obj_type): string
    {
        try {
            $plugin = \ilObjectPlugin::getPluginObjectByType($obj_type);
        } catch (\Throwable) {
            $plugin = null;
        }

        if ($plugin !== null) {
            $name = $plugin->txt('obj_' . $obj_type);

            // ilPlugin::txt() answers a missing variable with the key in dashes, the same marker
            // ILIAS uses elsewhere. Anything of that shape is not a name.
            if ($name !== '' && !str_starts_with($name, '-')) {
                return $name;
            }

            $name = $plugin->getPluginName();
            if ($name !== '') {
                return $name;
            }
        }

        return parent::getTypeName($obj_type);
    }

    /**
     * The COPage parent type this plugin type keeps its pages under, or null if it has none.
     *
     * `copg_pobj_def` is the authoritative registry and is keyed by the parent type, so this looks
     * the object type up there directly. That relies on the convention that a repository object
     * plugin registers its page type under its own four-letter type id, which is what the ILIAS
     * plugin templates do. A plugin that names it something else gets no page content here, and
     * is indexed by its metadata like any plugin object whose content cannot be reached.
     */
    private function pageParentTypeOf(string $obj_type): ?string
    {
        if (array_key_exists($obj_type, $this->page_parent_type)) {
            return $this->page_parent_type[$obj_type];
        }

        $db = $this->dic->database();
        $set = $db->queryF(
            'SELECT parent_type FROM copg_pobj_def WHERE parent_type = %s',
            ['text'],
            [$obj_type],
        );

        $row = $db->fetchAssoc($set);

        return $this->page_parent_type[$obj_type] = $row === null || $row === false
            ? null
            : (string) $row['parent_type'];
    }

    protected function pageParentTypes(): array
    {
        // Not usable here: this is asked without knowing which object is being hashed, and this
        // provider serves every plugin type at once. contentSignature() below does the work instead.
        return [];
    }

    /**
     * The page signature for a plugin type that has pages, and a constant for one that does not.
     *
     * The constant rather than null is deliberate, for the same reason as in
     * `MetadataOnlyContentProvider`: a plugin object without pages contributes only its header, and
     * the generic part of the hash already covers every word of that. Returning null would make the
     * harvester instantiate every plugin object on every run to find nothing changed.
     *
     * What it cannot see is content a plugin keeps in its own tables. That is the honest limit of a
     * fallback that knows nothing about the plugin, and it is deliberately where this stops.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        $type = \ilObject::_lookupType($obj_id);
        $parent_type = $this->pageParentTypeOf($type);

        return $parent_type === null
            ? 'plugin-metadata-only'
            : $this->pageSignature($obj_id, [$parent_type]);
    }
}
