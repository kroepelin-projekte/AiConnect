<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * The types that are indexed so they can be **found**, and for no other reason: tests, question
 * pools and chat rooms.
 *
 * Each contributes its title, its description, its type and its place in the repository - the
 * header `initObjectContent()` builds - and nothing else at all. A user searching for "der Test zur
 * Hygieneschulung" finds it and follows the link; the chatbot can say that the object exists and
 * where it is. What is inside it stays inside it.
 *
 * ## Why they are one provider
 *
 * For the same reason the five container types are: they are one thing here. The difference between
 * a test and a chat room is entirely in content this provider does not read, so three files would
 * be three copies of the same twenty lines.
 *
 * ## Why nothing more, for each of them
 *
 * **`tst` - Test.** A test's questions come with their correct answers. Putting those into a corpus
 * whose entire purpose is to answer questions about its contents would hand out the answer key, and
 * no access check can help: the person asking the chatbot is exactly the person who is supposed to
 * be working the answer out. This is also why the test's **introduction page is not read** although
 * `tst` is a COPage parent type and `getPageContent()` would fetch it happily - nothing stops an
 * author putting the material, or a worked example, on that page. The rule that is safe without
 * anyone having to think about it is *nothing but `object_data`*.
 *
 * **`qpl` - Fragenpool.** The same decision and a shorter argument: a question pool is questions and
 * their solutions and nothing else.
 *
 * **`chtr` - Chatraum.** Messages are personal, written in the moment, and rarely worth retrieving
 * a year later. `chatroom_history` is never read.
 *
 * ## This is not configurable, and that is deliberate
 *
 * There is no setting to switch test content on, the way `forum_index_posts` switches forum posts
 * off. A switch would make the safe behaviour a default rather than a property, and the failure it
 * guards against - an answer key reachable by asking - is not one an administrator should be able
 * to enable by misreading a checkbox. Decided with the user.
 */
final class MetadataOnlyContentProvider extends AbstractContentProvider
{
    /**
     * The object types this handles.
     *
     * Adding a type here is a decision that its content must never be indexed, not a shortcut for
     * one whose provider has not been written yet - an unlisted type is simply not harvested, which
     * is the right state for "not done".
     */
    private const array TYPES = [
        'tst',
        'qpl',
        'chtr',
    ];

    public function supports(string $obj_type): bool
    {
        return in_array($obj_type, self::TYPES, true);
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);
        $type = $obj->getType();

        // The header is the whole document. Nothing is appended here, and nothing should be.
        $raw_content = $this->initObjectContent($obj);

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
     * There is nothing beyond the object's own row, so this returns a constant rather than null.
     *
     * The distinction matters. Null means "I cannot summarise this cheaply" and makes the harvester
     * load the object in full on every run - which for these types would be a wasted instantiation
     * every hour, since the generic part of the hash (title, `last_update`, path, roles, offline
     * flag) already covers every word this provider can produce.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        return 'metadata-only';
    }
}
