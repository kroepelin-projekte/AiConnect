<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * Which object types the harvester walks: the catalogue of what it *can* index, and the
 * administrator's choice of what it *should*.
 *
 * ## Why the choice is not just a list in a setting
 *
 * The selection drives two things that pull in opposite directions. `fetchObjects()` reads it to
 * decide what to index, and `sweepOrphans()` reads it to decide what to **remove** - an indexed
 * object whose type is no longer selected is deleted from the collection on the next run. That is
 * the feature (unticking a type clears it out), and it is also why the two questions below have to
 * be answered deliberately rather than falling out of `explode(',', $value)`.
 *
 * ## "Never configured" is not "nothing selected"
 *
 * An installation that has been harvesting happily for months has no such setting until somebody
 * opens the configuration and saves it. If an absent setting meant "no types", the first cron run
 * after an upgrade would sweep the entire index. So an absent setting means *everything in the
 * catalogue*, which is exactly how the harvester behaved before the setting existed.
 *
 * Once the setting exists, an empty value means the administrator unticked everything, and that is
 * honoured: nothing is harvested. It still does not wipe the index - see the guard in
 * `sweepOrphans()`, which refuses to treat an empty type list as "every indexed object is an
 * orphan". Emptying the index deliberately is what the administration actions are for.
 *
 * ## A stored type that no longer exists
 *
 * A selection is stored as type ids, and an id can leave the catalogue two ways: a release drops it
 * from `ObjectType`, or a repository object plugin is deactivated. Such an id is filtered out here
 * rather than carried along, so the harvester never looks for a provider that is gone. The objects
 * already indexed under it then fall outside the selection and the sweep removes them, which is the
 * right outcome in both cases - a deactivated plugin's objects cannot be opened either.
 */
final class HarvestableTypes
{
    /**
     * The `ilSetting` keyword the selection is stored under, as a comma-separated list of type ids.
     */
    public const string SETTING = 'harvested_types';

    private readonly PluginObjectTypes $plugin_types;

    public function __construct(
        private readonly \ilSetting $settings,
        ?PluginObjectTypes $plugin_types = null,
    ) {
        global $DIC;
        $this->plugin_types = $plugin_types
            ?? new PluginObjectTypes($DIC, \ilAiConnectPlugin::getLogger());
    }

    /**
     * Every type the harvester has a provider for - the choices an administrator is offered.
     *
     * The fixed list plus the types of the **active repository object plugins**, which are not
     * knowable in advance and so cannot be enum cases. Both halves have to be here: a type missing
     * from the catalogue is a type whose already-indexed objects the sweep removes, so leaving the
     * plugin types out would mean plugin objects were indexed and then deleted on the same run.
     *
     * @return list<string>
     */
    public function catalogue(): array
    {
        return array_values(array_unique([...ObjectType::values(), ...$this->plugin_types->types()]));
    }

    /**
     * The types the harvester walks, and the types the sweep measures against.
     *
     * @return list<string>
     */
    public function selected(): array
    {
        // Deliberately no default: `ilSetting::get()` answers an absent keyword with null and a
        // keyword stored as an empty string with '', and this class needs to tell those two apart.
        return self::resolve($this->settings->get(self::SETTING), $this->catalogue());
    }

    /**
     * Whether an administrator has ever saved a selection. False means the harvester is running on
     * the catalogue, which is what a fresh installation and an upgraded one both do.
     */
    public function isConfigured(): bool
    {
        return $this->settings->get(self::SETTING) !== null;
    }

    /**
     * @param list<string> $types
     */
    public function store(array $types): void
    {
        $this->settings->set(self::SETTING, implode(',', self::resolve(implode(',', $types), $this->catalogue())));
    }

    /**
     * The whole decision, as a pure function, so it can be tested without ILIAS.
     *
     * @param string|null  $stored    the raw setting value; null when it was never saved
     * @param list<string> $catalogue the types that have a provider
     *
     * @return list<string> in catalogue order, so the harvester's work is ordered the same way
     *                      whatever order the form happened to submit
     */
    public static function resolve(?string $stored, array $catalogue): array
    {
        if ($stored === null) {
            return $catalogue;
        }

        $selected = array_filter(array_map(trim(...), explode(',', $stored)), static fn(string $type): bool => $type !== '');

        return array_values(array_filter(
            $catalogue,
            static fn(string $type): bool => in_array($type, $selected, true),
        ));
    }
}
