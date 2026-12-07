<?php

declare(strict_types=1);

class arIndexState extends ActiveRecord
{
    public const string TABLE_NAME = "kpg_aico_index_state";

    /**
     * @var int
     *
     * @con_is_primary true
     * @con_sequence   true
     * @con_is_unique  true
     *
     * @con_has_field  true
     * @con_is_notnull true
     * @con_fieldtype  integer
     * @con_length     4
     */
    protected $id;

    /**
     * The object this row belongs to.
     *
     * No longer unique on its own: since sub-documents an object can have many rows, one per part.
     * What is unique is (`ref_id`, `sub_id`), which ActiveRecord cannot express in an annotation -
     * the index is created in `DatabaseUpdateSteps::step_6()`.
     *
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  integer
     * @con_length     4
     */
    protected int $ref_id;

    /**
     * Which part of the object this row records, or the empty string when the row **is** the whole
     * object.
     *
     * The empty string rather than null so the unique index over (`ref_id`, `sub_id`) works on
     * every database ILIAS supports - a NULL is not equal to itself in an index, which would let a
     * whole-object row be written twice.
     *
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  text
     * @con_length     255
     */
    protected string $sub_id = '';

    /**
     * The object's cheap source hash, as `getSourceHash()` computed it, or the empty string when
     * the provider has none.
     *
     * Written identically on every row of one object. It is what lets a run skip the object without
     * loading it at all, and it has to be separate from `content_hash`, which since sub-documents
     * describes one **part**: an object whose page count changed has a different source hash while
     * 299 of its 300 parts still have the same content hash, and both facts have to be recorded.
     *
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  text
     * @con_length     255
     */
    protected string $source_hash = '';

    /**
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  integer
     * @con_length     4
     */
    protected int $obj_id;

    /**
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  text
     * @con_length     255
     */
    protected string $type;

    /**
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  text
     * @con_length     255
     */
    protected string $content_hash;

    /**
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  text
     * @con_length     255
     */
    protected string $external_document_id;

    /**
     * @con_is_notnull true
     * @con_has_field  true
     * @con_fieldtype  date
     */
    protected string $last_indexed_at;

    public static function returnDbTableName(): string
    {
        return self::TABLE_NAME;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): arIndexState
    {
        $this->id = $id;
        return $this;
    }

    public function getRefId(): int
    {
        return $this->ref_id;
    }

    public function setRefId(int $ref_id): arIndexState
    {
        $this->ref_id = $ref_id;
        return $this;
    }

    public function getSubId(): string
    {
        return $this->sub_id;
    }

    public function setSubId(string $sub_id): arIndexState
    {
        $this->sub_id = $sub_id;
        return $this;
    }

    public function getSourceHash(): string
    {
        return $this->source_hash;
    }

    public function setSourceHash(string $source_hash): arIndexState
    {
        $this->source_hash = $source_hash;
        return $this;
    }

    public function getObjId(): int
    {
        return $this->obj_id;
    }

    public function setObjId(int $obj_id): arIndexState
    {
        $this->obj_id = $obj_id;
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): arIndexState
    {
        $this->type = $type;
        return $this;
    }

    public function getContentHash(): string
    {
        return $this->content_hash;
    }

    public function setContentHash(string $content_hash): arIndexState
    {
        $this->content_hash = $content_hash;
        return $this;
    }

    public function getExternalDocumentId(): string
    {
        return $this->external_document_id;
    }

    public function setExternalDocumentId(string $external_document_id): arIndexState
    {
        $this->external_document_id = $external_document_id;
        return $this;
    }

    public function getLastIndexedAt(): string
    {
        return $this->last_indexed_at;
    }

    public function setLastIndexedAt(string $last_indexed_at): arIndexState
    {
        $this->last_indexed_at = $last_indexed_at;
        return $this;
    }
}
