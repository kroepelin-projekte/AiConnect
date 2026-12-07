<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

final readonly class LoadedContent
{
    /**
     * @param array<int>                 $roles         role ids that may read the object
     * @param string                     $path          where the object sits in the repository, as
     *                                                  a readable chain of ancestor titles ending
     *                                                  in the object itself
     * @param array<int>                 $path_ref_ids  the same chain as reference ids, root first.
     *                                                  It is what makes "search only inside this
     *                                                  course" a plain payload filter later on,
     *                                                  with no new retrieval path
     * @param bool                       $offline       whether ILIAS considers the object offline.
     *                                                  Offline objects *are* indexed - an author
     *                                                  may open one and wants to find it, and
     *                                                  `ilAccess::checkAccess('read')` blocks
     *                                                  everyone else centrally - so this is a
     *                                                  payload field rather than a reason to leave
     *                                                  the object out
     * @param string|null                $sub_id        identifies one part *within* the object - a
     *                                                  wiki page, a glossary term, a learning
     *                                                  module page. Null means the part **is** the
     *                                                  object, which is what every provider that
     *                                                  does not split produces. It has to be stable
     *                                                  across runs and unique within the object,
     *                                                  which in practice means an ILIAS id rather
     *                                                  than a position: a title would change when
     *                                                  the page is renamed and an index would shift
     *                                                  when a page is inserted, and either would
     *                                                  re-embed parts that did not change
     * @param string|null                $sub_title     what a reader would call this part. Shown
     *                                                  next to the object title in a result list
     * @param string|null                $sub_url       deep link to this part. Built from ILIAS's
     *                                                  own goto targets, never assembled by hand -
     *                                                  see the providers
     * @param array<string, scalar|null> $metadata
     */
    public function __construct(
        public int    $ref_id,
        public string $obj_type,
        public string $type_name,
        public string $url,
        public string $title,
        public string $description,
        public array $roles,
        public string $normalized_text,
        public string $content_hash,
        public string $path = '',
        public array  $path_ref_ids = [],
        public bool   $offline = false,
        public array  $metadata = [],
        public ?string $sub_id = null,
        public ?string $sub_title = null,
        public ?string $sub_url = null,
    ) {}

    /**
     * What identifies this document in the collection, and therefore what a search groups by and
     * what a delete addresses.
     *
     * The whole-object form is **exactly** what it was before sub-documents existed, which is not
     * cosmetic: points written by an older version carry that string in their payload, so they stay
     * addressable and the upgrade needs no collection to be recreated and no index table to be
     * emptied. A sub-document simply appends its own id.
     */
    public function documentId(int $obj_id): string
    {
        $base = $this->ref_id . '_' . $obj_id . '_' . $this->obj_type;

        return $this->sub_id === null ? $base : $base . '_' . $this->sub_id;
    }
}
