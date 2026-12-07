<?php

declare(strict_types=1);

namespace AiConnect\Tests\Unit;

use AiConnect\DataHarvester\IndexAction;
use AiConnect\DataHarvester\RepositoryEventInterpreter;
use PHPUnit\Framework\TestCase;

/**
 * Which ILIAS events mean something to the index.
 *
 * The two mistakes this guards against are not symmetrical. Acting on an event that means nothing
 * costs a queue row and a hash comparison; *not* acting on a deletion leaves an object in the
 * collection, and treating a change as a deletion takes one out that should have stayed. The cases
 * below are weighted accordingly.
 */
final class RepositoryEventInterpreterTest extends TestCase
{
    private const string OBJECT = 'components/ILIAS/ILIASObject';
    private const string TREE = 'components/ILIAS/Tree';
    private const string FORUM = 'components/ILIAS/Forum';

    public function testTrashingAnObjectRemovesIt(): void
    {
        $event = RepositoryEventInterpreter::interpret(
            self::OBJECT,
            'toTrash',
            ['obj_id' => 7, 'ref_id' => 42, 'old_parent_ref_id' => 1],
        );

        $this->assertNotNull($event);
        $this->assertSame(IndexAction::Remove, $event->action);
        $this->assertSame(42, $event->ref_id);
    }

    public function testPurgingAndRemovingAReferenceAlsoRemove(): void
    {
        foreach (['delete', 'deleteReference'] as $name) {
            $event = RepositoryEventInterpreter::interpret(self::OBJECT, $name, ['ref_id' => 9]);

            $this->assertNotNull($event, $name);
            $this->assertSame(IndexAction::Remove, $event->action, $name);
        }
    }

    public function testRestoringFromTheTrashReindexes(): void
    {
        // The counterpart of toTrash: its points and its index rows are gone, so the object has to
        // be indexed from scratch rather than removed again.
        $event = RepositoryEventInterpreter::interpret(self::OBJECT, 'undelete', ['obj_id' => 7, 'ref_id' => 42]);

        $this->assertNotNull($event);
        $this->assertSame(IndexAction::Reindex, $event->action);
    }

    public function testAnUpdateWithoutAReferenceIsIgnored(): void
    {
        // ilObject::update() raises its event for objects that have no repository reference at all -
        // a user, a role, a mail folder. Queueing ref_id 0 would mean a row the harvester can never
        // process and never take off the queue.
        $this->assertNull(RepositoryEventInterpreter::interpret(
            self::OBJECT,
            'update',
            ['obj_id' => 6, 'obj_type' => 'usr', 'ref_id' => 0],
        ));
    }

    public function testCreationIsIgnoredBecauseItHasNoReferenceYet(): void
    {
        // 'create' is raised before the object is in the tree and before it has any content;
        // 'putObjectInTree' follows and carries the reference.
        $this->assertNull(RepositoryEventInterpreter::interpret(
            self::OBJECT,
            'create',
            ['obj_id' => 11, 'obj_type' => 'wiki'],
        ));
    }

    public function testTheReferenceIsReadOffTheObjectWhenTheEventDoesNotCarryIt(): void
    {
        $object = new class {
            public function getRefId(): int
            {
                return 123;
            }
        };

        foreach (['putObjectInTree', 'cloneObject'] as $name) {
            $event = RepositoryEventInterpreter::interpret(self::OBJECT, $name, ['object' => $object]);

            $this->assertNotNull($event, $name);
            $this->assertSame(IndexAction::Reindex, $event->action, $name);
            $this->assertSame(123, $event->ref_id, $name);
        }
    }

    public function testMovingAnObjectReindexesItsWholeSubtree(): void
    {
        // The moved object's text does not change; its path does, and the path is part of every
        // descendant's source hash.
        $event = RepositoryEventInterpreter::interpret(
            self::TREE,
            'moveTree',
            ['tree' => 'tree', 'source_id' => 55, 'target_id' => 3, 'old_parent_id' => 2],
        );

        $this->assertNotNull($event);
        $this->assertSame(IndexAction::ReindexSubtree, $event->action);
        $this->assertSame(55, $event->ref_id);
    }

    public function testAMoveInATreeThatIsNotTheRepositoryIsIgnored(): void
    {
        // A learning module's page tree is a tree too, and its node ids are not reference ids.
        $this->assertNull(RepositoryEventInterpreter::interpret(
            self::TREE,
            'moveTree',
            ['tree' => 'lm_tree', 'source_id' => 55, 'target_id' => 3],
        ));
    }

    public function testTreeEventsOtherThanMovingAreIgnored(): void
    {
        foreach (['insertNode', 'deleteNode'] as $name) {
            $this->assertNull(
                RepositoryEventInterpreter::interpret(self::TREE, $name, ['tree' => 'tree', 'node_id' => 4]),
                $name,
            );
        }
    }

    public function testAnyForumEventWithAReferenceReindexesTheForum(): void
    {
        // Forum is the one content component that raises events, and the interpretation is
        // deliberately by shape rather than by a list of names: everything it raises about a post
        // changes what the forum's provider would read.
        $event = RepositoryEventInterpreter::interpret(self::FORUM, 'createdPost', ['ref_id' => 77]);

        $this->assertNotNull($event);
        $this->assertSame(IndexAction::Reindex, $event->action);
        $this->assertSame(77, $event->ref_id);
        $this->assertSame('frm:createdPost', $event->reason);
    }

    public function testAForumEventWithoutAReferenceIsIgnored(): void
    {
        $this->assertNull(RepositoryEventInterpreter::interpret(
            self::FORUM,
            'savedAsDraft',
            ['obj_id' => 12, 'draftObj' => null],
        ));
    }

    public function testEventsOfComponentsThisPluginDoesNotListenToAreIgnored(): void
    {
        $this->assertNull(RepositoryEventInterpreter::interpret(
            'components/ILIAS/User',
            'deleteUser',
            ['usr_id' => 6, 'ref_id' => 42],
        ));
    }
}
