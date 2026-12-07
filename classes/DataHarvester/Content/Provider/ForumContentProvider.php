<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A forum: one document for the forum itself, and one for each of its threads.
 *
 * ## The shape of the data
 *
 * ```
 * object_data (type 'frm', obj_id)
 *   └─ frm_data     top_pk, top_frm_fk = obj_id, top_name, top_description
 *       └─ frm_threads thr_pk, thr_top_fk = top_pk, thr_subject
 *           └─ frm_posts pos_pk, pos_thr_fk = thr_pk, pos_subject, pos_message, …
 * ```
 *
 * ILIAS has **no per-thread or per-post permission**: forum access is `read` on the forum's
 * `ref_id`, like any other repository object, so the existing machinery already covers who may see
 * the forum at all. What it does not cover is content inside the forum that only some readers see,
 * and that is what `visiblePostCondition()` is for - three conditions, all of which a post must
 * clear:
 *
 * | Column | Indexed when | Why |
 * |---|---|---|
 * | `pos_status` | `= 1` | With post activation on, a 0 post is waiting for a moderator and only moderators and its author see it. `ilForum` appends the same condition to every listing query. |
 * | `pos_cens` | `= 0` | A censored post's text is replaced by `pos_cens_com` in the interface. The original stays in `pos_message` and must never reach a chatbot. |
 * | `pos_activation_date` | empty or past | A scheduled post is not visible yet. |
 *
 * Drafts need no handling: they live in `frm_posts_drafts` and never in `frm_posts`.
 *
 * ## The thread is the unit, and the author is not indexed
 *
 * A single reply is usually too short to embed well and meaningless without the question above it,
 * so a thread is written as its subject followed by its visible posts in order.
 *
 * `pos_usr_alias` and `pos_display_user_id` are never read. Forum posts are user-generated text
 * about identifiable people; indexing what was said in which thread is useful, and turning the
 * index into a searchable record of *who said it* is a different thing that nobody asked for.
 * An installation that wants even less than that can switch the post bodies off entirely with
 * `forum_index_posts`, which drops this to the forum description and the thread subjects - still
 * enough to find the discussion, with none of its text.
 *
 * ## One document per thread
 *
 * A thread has no `ref_id`, so a forum used to be one document: one hit however many discussions
 * matched, a link to the forum rather than to the thread, and everything past `max_content_chars`
 * not indexed. Each thread is now its own document with its own `sub_id`, `sub_title` and deep
 * link, and the forum itself is one more, carrying its title, description and its own page. The
 * thread stays the unit - a single reply is too short to embed well and meaningless without the
 * question above it.
 */
final class ForumContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'frm';

    /** The COPage parent type a forum's own page is stored under. */
    private const string PAGE_PARENT_TYPE = 'frm';

    /** Setting keyword; '0' drops the post bodies and keeps the thread subjects. */
    public const string SETTING_INDEX_POSTS = 'forum_index_posts';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    /**
     * The forum itself: its title, its description and its own COPage page.
     *
     * Its threads are documents of their own. Without this one a search for the forum's name
     * would have nothing to match but a thread that happens to mention it.
     */
    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $type = $obj->getType();
        $obj_id = $obj->getId();

        $raw_content = $this->initObjectContent($obj);

        $forum_description = $this->getForumDescription($obj_id);
        if ($forum_description !== '') {
            $raw_content .= "Einleitung: {$forum_description}\n\n";
        }

        $page = $this->getPageContent($ref_id, self::PAGE_PARENT_TYPE);
        if (trim($page) !== '') {
            $raw_content .= "Content: {$page}\n";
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
     * The forum, then one document per thread, newest first.
     *
     * A thread with a subject but no visible post still becomes a document: the subject is the
     * question somebody asked, and it is findable whether or not anybody answered it yet - the
     * same reasoning the wiki uses for a page that exists but is empty.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        $obj = $this->getObject($ref_id);
        $type = $obj->getType();
        $forum_title = $obj->getTitle();
        $url = $this->getUrl($ref_id, $type);
        $index_posts = $this->indexPosts();

        foreach ($this->threadRows($obj->getId()) as $row) {
            $thread_id = (int) $row['thr_pk'];
            $subject = trim((string) ($row['thr_subject'] ?? ''));

            if ($subject === '') {
                continue;
            }

            $posts = $index_posts ? $this->getPosts($thread_id) : '';

            yield $this->buildLoadedContent(
                ref_id: $ref_id,
                obj_type: $type,
                url: $url,
                title: $forum_title,
                description: $obj->getDescription(),
                raw_text: $this->initObjectContent($obj, $subject)
                    . 'Content: ## ' . $subject . "\n" . $posts . "\n",
                metadata: [
                    'ref_id' => $ref_id,
                    'type' => $type,
                ],
                sub_id: (string) $thread_id,
                sub_title: $subject,
                sub_url: $this->threadUrl($ref_id, $thread_id),
            );
        }
    }

    /**
     * Every thread of the forum, newest first, one row at a time.
     *
     * Newest first is no longer about truncation - each thread is its own document and nothing is
     * cut - but it is still the order a forum is read in and a stable order between two runs.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function threadRows(int $obj_id): \Generator
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT t.thr_pk, t.thr_subject FROM frm_threads AS t'
            . ' JOIN frm_data AS d ON d.top_pk = t.thr_top_fk'
            . ' WHERE d.top_frm_fk = %s'
            . ' ORDER BY t.thr_date DESC, t.thr_pk DESC',
            ['integer'],
            [$obj_id],
        );

        while ($row = $db->fetchAssoc($set)) {
            yield $row;
        }
    }

    /**
     * The deep link to one thread.
     *
     * `frm_<ref_id>_<thread_id>_<posting_id>` is the target `ilObjForumGUI::_goto()` parses, and
     * the format the ILIAS core itself assembles when it links to a discussion - in
     * `ilForumMailNotification` and in `_goto()`'s own redirect. The posting is left off, so the
     * link opens the thread at its beginning rather than at a post nobody asked for.
     */
    private function threadUrl(int $ref_id, int $thread_id): ?string
    {
        if ($thread_id <= 0) {
            return null;
        }

        try {
            return \ilLink::_getLink($ref_id, self::TYPE, ['thr_pk' => $thread_id]);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not build the deep link for forum thread %d of ref_id=%d: %s',
                $thread_id,
                $ref_id,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * The visible posts of one thread, in the order they were written.
     *
     * The subject of a post is written only when it says something the thread subject does not -
     * ILIAS prefills a reply's subject with "Re: <thread>", and repeating that above every post
     * would fill the document with noise.
     */
    private function getPosts(int $thread_id): string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT pos_subject, pos_message FROM frm_posts'
            . ' WHERE pos_thr_fk = %s AND ' . $this->visiblePostCondition()
            . ' ORDER BY pos_date, pos_pk',
            ['integer'],
            [$thread_id],
        );

        $text = '';
        while ($row = $db->fetchAssoc($set)) {
            // The message is HTML from the forum editor; buildLoadedContent() normalizes the whole
            // document, and that is where the tags come off.
            $message = trim((string) ($row['pos_message'] ?? ''));
            if ($message === '') {
                continue;
            }

            $text .= $message . "\n\n";
        }

        return $text;
    }

    /**
     * SQL condition for "everyone who may read the forum may read this post".
     *
     * @see the table in the class comment for what each part is protecting against
     */
    private function visiblePostCondition(): string
    {
        $now = $this->dic->database()->quote(date('Y-m-d H:i:s'), 'timestamp');

        return "(pos_status = 1 AND pos_cens = 0"
            . " AND (pos_activation_date IS NULL OR pos_activation_date <= {$now}))";
    }

    private function getForumDescription(int $obj_id): string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT top_description FROM frm_data WHERE top_frm_fk = %s',
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        return trim((string) ($row['top_description'] ?? ''));
    }

    private function indexPosts(): bool
    {
        return $this->settings->get(self::SETTING_INDEX_POSTS, '1') === '1';
    }

    protected function pageParentTypes(): array
    {
        return [self::PAGE_PARENT_TYPE];
    }

    /**
     * The generic signature, plus a count and a high-water mark over the **visible** posts.
     *
     * Counting only the visible ones is what makes moderation reach the index: approving a post,
     * censoring one, or a scheduled post becoming due all change the count without touching any
     * timestamp that the generic signature can see. `pos_update` covers an edit to a post that was
     * already visible, and the thread count and subjects cover a thread being added or renamed.
     */
    protected function contentSignature(int $ref_id, int $obj_id): ?string
    {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT COUNT(*) AS posts, MAX(p.pos_update) AS newest_post, MAX(p.pos_date) AS newest_date'
            . ' FROM frm_posts AS p JOIN frm_data AS d ON d.top_pk = p.pos_top_fk'
            . ' WHERE d.top_frm_fk = %s AND ' . $this->visiblePostCondition(),
            ['integer'],
            [$obj_id],
        );

        $row = $db->fetchAssoc($set) ?: [];

        $set = $db->queryF(
            'SELECT t.thr_pk, t.thr_subject FROM frm_threads AS t'
            . ' JOIN frm_data AS d ON d.top_pk = t.thr_top_fk'
            . ' WHERE d.top_frm_fk = %s ORDER BY t.thr_pk',
            ['integer'],
            [$obj_id],
        );

        $threads = [];
        while ($thread = $db->fetchAssoc($set)) {
            $threads[] = ((string) $thread['thr_pk']) . '/' . ((string) ($thread['thr_subject'] ?? ''));
        }

        return parent::contentSignature($ref_id, $obj_id)
            . '#' . ((string) ($row['posts'] ?? '0'))
            . '@' . ((string) ($row['newest_post'] ?? ''))
            . '@' . ((string) ($row['newest_date'] ?? ''))
            . '#' . $this->hashText(implode("\n", $threads))
            . '#' . $this->getForumDescription($obj_id)
            // The switch changes what is indexed without changing anything in the database, so it
            // has to be part of the hash or flipping it would only reach forums somebody edits.
            . '#' . ($this->indexPosts() ? 'posts' : 'subjects');
    }
}
