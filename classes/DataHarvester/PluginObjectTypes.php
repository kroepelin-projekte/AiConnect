<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * The active repository object plugins, and which repository types they add.
 *
 * ## Why plugin types cannot be enum cases
 *
 * `ObjectType` is a fixed list, written down when this plugin was built. A repository object plugin
 * adds a repository type at runtime, on an installation this code has never seen. So the harvested
 * type catalogue is the enum **plus** whatever is installed and active, and both halves have to
 * reach `fetchObjects()` and `sweepOrphans()` - the second one especially, because a type missing
 * from the catalogue is a type whose indexed objects get swept.
 *
 * ## Deactivating a plugin removes its objects from the index
 *
 * That follows from the above and is the right answer: a deactivated plugin's objects cannot be
 * opened, so they should not be findable. Reactivating it indexes them again on the next run. It is
 * the same behaviour unticking a type in the configuration has, and worth knowing before
 * deactivating a plugin on a large installation - the re-index is not free.
 *
 * ## A plugin is never asked for anything
 *
 * This class reads the slot and nothing else. There was once a published interface a plugin could
 * implement to say how its own content should be read; it is gone, because a plugin must never
 * have to implement anything for AiConnect. A
 * plugin object is indexed by what can be read without asking: its object row and, if the plugin
 * registered a COPage parent type, its page.
 */
final class PluginObjectTypes
{
    /** The ILIAS plugin slot that repository object plugins live in. */
    private const string SLOT_ID = 'robj';

    /** @var list<string>|null */
    private ?array $types = null;

    public function __construct(
        private readonly \ILIAS\DI\Container $dic,
        private readonly \ilLogger $logger,
    ) {}

    /**
     * The type ids of every active repository object plugin.
     *
     * @return list<string>
     */
    public function types(): array
    {
        if ($this->types !== null) {
            return $this->types;
        }

        $types = [];

        foreach ($this->activePlugins() as $plugin_info) {
            $type = $plugin_info->getId();
            if ($type !== '') {
                $types[] = $type;
            }
        }

        sort($types);

        return $this->types = $types;
    }

    /**
     * @return iterable<\ilPluginInfo>
     */
    private function activePlugins(): iterable
    {
        try {
            return $this->dic['component.repository']->getPluginSlotById(self::SLOT_ID)->getActivePlugins();
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not read the list of active repository object plugins: %s',
                $e->getMessage(),
            ));

            return [];
        }
    }
}
