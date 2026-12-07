<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

/**
 * A blog: one document for the blog itself, and one for each published posting.
 *
 * ## The shape of the data
 *
 * `il_blog_posting` holds the postings (id, blog_id, title, created, author, approved,
 * last_withdrawn); the text of each is a COPage page under the parent type `blp` whose page id is
 * the posting id. `il_blog.approval` says whether this blog requires a posting to be approved
 * before anyone but its author can read it.
 *
 * ## What "published" means, and why it takes two conditions
 *
 * A posting is a draft until its page is activated, which the shared `pageIsVisibleCondition()`
 * already covers. On top of that, a blog with approval switched on hides every posting whose
 * `approved` flag is 0 from everyone except its author and the blog's owner. Both conditions have
 * to hold, and they are independent: an activated posting awaiting approval is still not public.
 *
 * ## The author is not indexed
 *
 * `il_blog_posting.author` is a user id and stays out, as does anything derived from it. A blog
 * posting is text somebody wrote about a subject; making the index able to answer "what has this
 * person written" is a different product from making it able to answer "what does this blog say
 * about the subject", and only the second one was asked for.
 *
 * ## One document per posting
 *
 * A posting has no `ref_id`, so a blog used to be one document: one hit however many postings
 * matched, a link to the blog rather than to the posting, and everything past `max_content_chars`
 * not indexed at all. Since this milestone each posting is its own document with its own `sub_id`,
 * `sub_title` and deep link, and the blog itself is one more so that a search for its name still
 * has something to match. The cap now applies per posting, and editing one posting re-embeds one
 * posting.
 */
final class BlogContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'blog';

    /** The COPage parent type a blog posting's text is stored under. */
    private const string PAGE_PARENT_TYPE = 'blp';

    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    /**
     * The blog itself: what it is called and what it is for.
     *
     * Its postings are documents of their own. Without this one a search for the blog's own name
     * would have nothing to match but a posting that happens to mention it.
     */
    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $type = $obj->getType();

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $obj->getTitle(),
            description: $obj->getDescription(),
            raw_text: $this->initObjectContent($obj),
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    /**
     * The blog, then one document per published posting, newest first.
     *
     * Newest first is no longer about truncation - each posting is its own document and nothing is
     * cut - but it is still the order a blog is read in, and a stable order is what keeps two runs
     * from disagreeing about anything.
     *
     * @return iterable<LoadedContent>
     */
    public function loadParts(int $ref_id): iterable
    {
        yield $this->load($ref_id);

        $obj = $this->getObject($ref_id);
        $type = $obj->getType();
        $blog_title = $obj->getTitle();
        $url = $this->getUrl($ref_id, $type);

        foreach ($this->postingRows($ref_id) as $row) {
            $posting_id = (int) $row['id'];
            $posting_title = trim((string) ($row['title'] ?? ''));
            $text = $this->extractPageText((string) $row['content'], $posting_id, self::PAGE_PARENT_TYPE);

            if ($posting_title === '' && $text === '') {
                continue;
            }

            $heading = $posting_title === '' ? '' : '## ' . $posting_title . "\n";

            yield $this->buildLoadedContent(
                ref_id: $ref_id,
                obj_type: $type,
                url: $url,
                title: $blog_title,
                description: $obj->getDescription(),
                raw_text: $this->initObjectContent($obj, $posting_title === '' ? null : $posting_title)
                    . 'Content: ' . $heading . $text . "\n",
                metadata: [
                    'ref_id' => $ref_id,
                    'type' => $type,
                ],
                sub_id: (string) $posting_id,
                sub_title: $posting_title,
                sub_url: $this->postingUrl($ref_id, $posting_id),
            );
        }
    }

    /**
     * Every published posting of the blog, one row at a time.
     *
     * There is no `max_content_chars` check in this loop any more. It used to stop it, and
     * stopping it is what silently left the oldest postings out of the index; the cap applies to
     * each posting now.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function postingRows(int $ref_id): \Generator
    {
        $db = $this->dic->database();
        $obj_id = \ilObject::_lookupObjectId($ref_id);

        $set = $db->queryF(
            'SELECT b.title, b.id, p.content FROM il_blog_posting AS b'
            . ' JOIN page_object AS p ON p.page_id = b.id AND p.parent_type = %s AND p.lang = %s'
            . ' WHERE b.blog_id = %s'
            . ' AND ' . $this->pageIsVisibleCondition('p')
            . ' AND ' . $this->approvalCondition($obj_id)
            . ' ORDER BY b.created DESC, b.id DESC',
            ['text', 'text', 'integer'],
            [self::PAGE_PARENT_TYPE, self::PAGE_LANG_DEFAULT, $obj_id],
        );

        while ($row = $db->fetchAssoc($set)) {
            yield $row;
        }
    }

    /**
     * The deep link to one posting.
     *
     * The Blog component has no `_goto()` of its own - unlike the wiki, the glossary and the
     * learning module, all of which do. What it has instead is a StaticURL handler
     * (`ILIAS\PermanentLink\StaticURLHandler` in the Blog component) that reads the **first
     * additional path segment** as a posting id and opens it with `previewFullscreen`. So
     * `.../goto.php/blog/<ref_id>/<posting_id>` is a first-class ILIAS permalink, not a string
     * invented here, and `ilLink::_getLink()` is what builds it: the value of the parameter
     * becomes that segment.
     *
     * The parameter's *name* never reaches the URL - the handler reads the segment by position -
     * so `blpg` is chosen only because that is what `ilObjBlogGUI` calls the same thing
     * internally, and it keeps the intent readable here.
     */
    private function postingUrl(int $ref_id, int $posting_id): ?string
    {
        if ($posting_id <= 0) {
            return null;
        }

        try {
            return \ilLink::_getLink($ref_id, self::TYPE, ['blpg' => $posting_id]);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'AiConnect: could not build the deep link for blog posting %d of ref_id=%d: %s',
                $posting_id,
                $ref_id,
                $e->getMessage(),
            ));

            return null;
        }
    }

    /**
     * SQL condition for "approval does not hide this posting".
     *
     * A blog without approval imposes no condition at all, which is the common case and why this
     * is a condition rather than a join: `1=1` costs nothing and keeps the query in one shape.
     */
    private function approvalCondition(int $obj_id): string
    {
        return $this->requiresApproval($obj_id) ? 'b.approved = 1' : '1 = 1';
    }

    private function requiresApproval(int $obj_id): bool
    {
        $db = $this->dic->database();

        $set = $db->queryF('SELECT approval FROM il_blog WHERE id = %s', ['integer'], [$obj_id]);
        $row = $db->fetchAssoc($set) ?: [];

        return (bool) ($row['approval'] ?? false);
    }

    protected function pageParentTypes(): array
    {
        return [self::PAGE_PARENT_TYPE];
    }

    /**
     * The generic signature, plus the postings' own row.
     *
     * The generic one watches `page_object` and so sees a posting's text being edited or its page
     * being activated. It cannot see the posting's **title**, which lives in `il_blog_posting` and
     * is indexed as a heading, nor the `approved` flag, which decides whether the posting may be
     * indexed at all and moves no timestamp anywhere.
     *
     * @param list<string> $parent_types
     */
    protected function pageSignature(
        int $obj_id,
        array $parent_types,
        string $lang = self::PAGE_LANG_DEFAULT,
    ): string {
        $db = $this->dic->database();

        $set = $db->queryF(
            'SELECT id, title, approved FROM il_blog_posting WHERE blog_id = %s ORDER BY id',
            ['integer'],
            [$obj_id],
        );

        $postings = [];
        while ($row = $db->fetchAssoc($set)) {
            $postings[] = ((string) $row['id'])
                . '/' . ((string) ($row['title'] ?? ''))
                . '/' . ((string) ($row['approved'] ?? '0'));
        }

        return parent::pageSignature($obj_id, $parent_types, $lang)
            . '#' . $this->hashText(implode("\n", $postings))
            . '#' . ($this->requiresApproval($obj_id) ? 'approval' : 'open');
    }
}
