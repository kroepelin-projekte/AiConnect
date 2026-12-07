<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

/**
 * One thing with a date on it that concerns the asking user.
 *
 * Three unrelated parts of ILIAS produce these - its own to-do list, the availability period of any
 * repository object, and a test's examination period - and a reader does not care which. What they
 * all have is a moment and a reason for it, which is exactly the two fields that decide how a line
 * reads: *"endet heute um 23:59"* is a different sentence from *"beginnt heute um 09:00"*.
 */
final readonly class DueItem
{
    /** From ILIAS's own to-do list: an exercise submission, a survey, an unfinished draft. */
    public const string KIND_TASK = 'task';

    /** The object becomes available on this date (`ilObjectActivation`). */
    public const string KIND_AVAILABLE_FROM = 'available_from';

    /** The object stops being available on this date. */
    public const string KIND_AVAILABLE_UNTIL = 'available_until';

    /** A test's examination period opens. */
    public const string KIND_TEST_FROM = 'test_from';

    /** A test's examination period closes - the one a "which test do I have to sit today?" means. */
    public const string KIND_TEST_UNTIL = 'test_until';

    public function __construct(
        public string $kind,
        public string $title,
        public string $type_name,
        public int $moment,
        public int $ref_id,
        public string $url,
        public string $path = '',
    ) {}

    /**
     * What the date means, in words the model can put in a sentence. English like the rest of the
     * tool output: this is data for the model, not text for a reader.
     */
    public function reason(): string
    {
        return match ($this->kind) {
            self::KIND_TASK => 'to do, deadline',
            self::KIND_AVAILABLE_FROM => 'becomes available',
            self::KIND_AVAILABLE_UNTIL => 'availability ends',
            self::KIND_TEST_FROM => 'examination period starts',
            self::KIND_TEST_UNTIL => 'examination period ends',
            default => 'due',
        };
    }
}
