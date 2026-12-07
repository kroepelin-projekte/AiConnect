<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * Which ILIAS events mean something to the index, and what.
 *
 * A pure function over the three arguments `ilAppEventHandler::raise()` hands a listener, so the
 * whole mapping can be tested without ILIAS, a database or a vector store - which matters more here
 * than usual, because getting it wrong either deletes points that should have stayed or leaves an
 * object findable after it was thrown away.
 *
 * ## What ILIAS does and does not tell us
 *
 * The events below describe an object's **shell**: it was created, its title changed, it moved, it
 * went into the trash. Almost nothing in ILIAS raises an event when its *content* changes - COPage,
 * Wiki, LearningModule, File, Blog and ContentPage raise none at all, so a saved wiki page, a new
 * file version and an edited learning module page are all invisible here. Forum is the exception
 * and is listened to for that reason.
 *
 * This is why the events are a latency improvement and never the authority. The source-hash
 * comparison in `DataHarvesterService` is what actually notices a change; the queue only lets it
 * notice sooner, for the objects ILIAS happened to mention.
 *
 * ## Events deliberately not acted on
 *
 * | Event | Why not |
 * |---|---|
 * | `ILIASObject/create` | Raised before the object is in the tree, so it has no `ref_id` yet - and before it has any content. `putObjectInTree` follows for every repository object and carries the reference. |
 * | `ILIASObject/beforeDeletion` | `deleteReference` and `delete` cover the same deletion and carry a plain `ref_id`; acting on all three would only mean doing the same removal three times. |
 * | `Tree/insertNode`, `Tree/deleteNode` | Raised for trees that are not the repository (a learning module's page tree is a tree too), and for internal steps of moving an object to the trash. The `ILIASObject` events describe the same transitions unambiguously. |
 */
final class RepositoryEventInterpreter
{
    private const string COMPONENT_OBJECT = 'components/ILIAS/ILIASObject';
    private const string COMPONENT_TREE = 'components/ILIAS/Tree';
    private const string COMPONENT_FORUM = 'components/ILIAS/Forum';

    /** The name of the repository tree's table; every other tree is somebody else's business. */
    private const string MAIN_TREE = 'tree';

    /**
     * @param array<string, mixed> $parameters the event's parameter array, verbatim
     *
     * @return IndexEvent|null null for every event this plugin has no opinion about, which is the
     *                         overwhelming majority of them
     */
    public static function interpret(string $component, string $event, array $parameters): ?IndexEvent
    {
        return match ($component) {
            self::COMPONENT_OBJECT => self::interpretObjectEvent($event, $parameters),
            self::COMPONENT_TREE => self::interpretTreeEvent($event, $parameters),
            self::COMPONENT_FORUM => self::interpretForumEvent($event, $parameters),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function interpretObjectEvent(string $event, array $parameters): ?IndexEvent
    {
        $action = match ($event) {
            // A repository object reaching the tree, coming back from the trash, or being copied:
            // all three are "there is something here now that may belong in the index".
            'putObjectInTree', 'undelete', 'cloneObject' => IndexAction::Reindex,

            // ilObject::update(), which is the title, the description and the online flag - and the
            // last of those decides whether a hit may be shown to an ordinary user, so it is worth
            // not waiting an hour for.
            'update' => IndexAction::Reindex,

            // Into the trash, purged from the trash, or a reference removed. Each is raised once
            // per affected reference, so a course with five hundred objects raises five hundred of
            // them in one request - see RepositoryEventHandler for what that means for the flush.
            'toTrash', 'delete', 'deleteReference' => IndexAction::Remove,

            default => null,
        };

        if ($action === null) {
            return null;
        }

        $ref_id = self::refIdOf($parameters);

        return $ref_id === null ? null : new IndexEvent($action, $ref_id, $event);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private static function interpretTreeEvent(string $event, array $parameters): ?IndexEvent
    {
        if ($event !== 'moveTree') {
            return null;
        }

        // ilTree raises this for the main tree only, but a listener that depends on a core guard
        // staying in place is one refactoring away from re-indexing a learning module's page tree.
        if (($parameters['tree'] ?? self::MAIN_TREE) !== self::MAIN_TREE) {
            return null;
        }

        $ref_id = self::positiveInt($parameters['source_id'] ?? null);

        // The whole subtree, not just the moved node: since C6 the repository path is an input to
        // every object's source hash, so moving a course changes the hash of everything inside it.
        return $ref_id === null ? null : new IndexEvent(IndexAction::ReindexSubtree, $ref_id, $event);
    }

    /**
     * The one content component that says anything at all.
     *
     * Every Forum event that names a reference is taken to mean "this forum may have changed",
     * rather than a list of the event names that happen to exist today. A post created, edited,
     * censored, activated, deleted, published from a draft, moved or merged all change what the
     * forum's provider would read, and an event that turns out not to change anything costs one
     * queue row and a source-hash comparison that finds nothing.
     *
     * @param array<string, mixed> $parameters
     */
    private static function interpretForumEvent(string $event, array $parameters): ?IndexEvent
    {
        $ref_id = self::positiveInt($parameters['ref_id'] ?? null);

        return $ref_id === null ? null : new IndexEvent(IndexAction::Reindex, $ref_id, 'frm:' . $event);
    }

    /**
     * The reference an event is about, however it chose to say it.
     *
     * Some events carry `ref_id`, some carry the object itself and nothing else - `putObjectInTree`
     * and `cloneObject` are the two that matter. The object is read by duck typing rather than
     * against `ilObject`, so that this class stays free of ILIAS.
     *
     * @param array<string, mixed> $parameters
     */
    private static function refIdOf(array $parameters): ?int
    {
        $ref_id = self::positiveInt($parameters['ref_id'] ?? null);
        if ($ref_id !== null) {
            return $ref_id;
        }

        $object = $parameters['object'] ?? null;
        if (\is_object($object) && method_exists($object, 'getRefId')) {
            return self::positiveInt($object->getRefId());
        }

        return null;
    }

    /**
     * Null for everything that is not a usable reference id.
     *
     * Zero is one of those, and it is not a corner case: `ilObject::update()` raises its event for
     * objects that have no reference at all - a user, a role, a mail folder - and those report 0.
     */
    private static function positiveInt(mixed $value): ?int
    {
        if (!\is_int($value) && !(\is_string($value) && ctype_digit($value))) {
            return null;
        }

        $int = (int) $value;

        return $int > 0 ? $int : null;
    }
}
