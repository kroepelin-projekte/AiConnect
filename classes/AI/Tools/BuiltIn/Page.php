<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

/**
 * One page of this ILIAS that a user can be sent to.
 *
 * Deliberately not an ILIAS object: a menu entry is not one, and the administration pages that are
 * objects are interesting for their *label*, which lives in a language file, rather than for
 * anything in `object_data`. What the three fields have in common is all a reader needs - what it
 * is called, what it is for, and the link that opens it.
 */
final readonly class Page
{
    public const string AREA_MENU = 'menu';
    public const string AREA_ADMINISTRATION = 'administration';

    public function __construct(
        public string $area,
        public string $title,
        public string $description,
        public string $url,
        public string $keywords = '',
    ) {}

    /**
     * The words this page is found by, besides its title: its description, plus the keywords that
     * exist only to be searched and are never printed.
     */
    public function searchableText(): string
    {
        return trim($this->description . ' ' . $this->keywords);
    }
}
