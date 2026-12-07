<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use DateTimeImmutable;

/**
 * What was spent in one period, with the two kinds of usage kept apart.
 *
 * They are kept apart because they answer different questions and are charged to different people.
 * LLM tokens are what a user spends by asking; embedding tokens are what the harvester spends
 * while indexing, booked against whoever happened to trigger it and deliberately excluded from
 * every budget (see TokenUsageHandler::sumUserTokens()). Adding them up into one figure - which is
 * what the monthly table does, correctly, for the total spend - hides the fact that one indexing
 * run can be larger than a month of conversations.
 *
 * Generated pictures are the third kind, and are counted in pictures rather than tokens: platforms
 * bill them per picture, and many report no tokens at all. A platform that does report tokens for them
 * has those in `$image_tokens`, which is part of the total spend and of no budget.
 *
 * Anything whose usage_type is neither 'Embedding' nor 'Image' counts as LLM: a type nobody has
 * written yet should turn up somewhere rather than disappear from every column.
 */
final readonly class PeriodUsage
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public int $llm_input,
        public int $llm_output,
        public int $llm_total,
        public int $llm_requests,
        public int $llm_users,
        public int $embedding_total,
        public int $embedding_requests,
        public int $image_count = 0,
        public int $image_requests = 0,
        public int $image_users = 0,
        public int $image_tokens = 0,
    ) {}

    /**
     * Every token of the period, whatever it was spent on - the figure that matches the bill.
     */
    public function total(): int
    {
        return $this->llm_total + $this->embedding_total + $this->image_tokens;
    }

    public function isEmpty(): bool
    {
        return $this->total() === 0 && $this->image_count === 0;
    }

    /**
     * Average LLM tokens per user who asked anything at all in this period.
     *
     * Users who spent nothing are not in the denominator: this is meant to say what asking costs,
     * not how eagerly the installation as a whole uses the chatbot.
     */
    public function tokensPerUser(): int
    {
        return $this->llm_users > 0 ? (int) round($this->llm_total / $this->llm_users) : 0;
    }

    public function tokensPerRequest(): int
    {
        return $this->llm_requests > 0 ? (int) round($this->llm_total / $this->llm_requests) : 0;
    }

    /**
     * The change against an earlier period in percent, or null when there is nothing to compare
     * against - a growth figure computed from 0 is infinite, not impressive.
     */
    public static function change(int $now, int $before): ?float
    {
        if ($before <= 0) {
            return null;
        }

        return ($now - $before) * 100 / $before;
    }
}
