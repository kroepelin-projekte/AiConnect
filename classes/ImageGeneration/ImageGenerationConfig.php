<?php

declare(strict_types=1);

namespace AiConnect\ImageGeneration;

use AiConnect\Platform\ModelId;
use AiConnect\PlatformModelCatalog;
use ilSetting;

/**
 * The one place that turns the administration's image settings into the answers the generator, the
 * configuration tab, the profile page and the usage statistics all need - the counterpart of
 * `AiConnect\Usage\BudgetConfig`, and a class of its own because an image is counted in pictures,
 * not in tokens, and none of BudgetConfig's arithmetic applies to it.
 *
 * Two defaults differ from everything else in this plugin, deliberately:
 *
 * - **Switched off** until an administrator switches it on. The built-in tools default to on
 *   because an installation that predates them is meant to get them; this costs money per picture
 *   and nobody is meant to get it by upgrading.
 * - **An empty role list means nobody**, where on an MCP server it means everybody. That rule exists
 *   so servers configured before the column keep working; nothing predates this list, and the
 *   first value it has is the administrator role (`SYSTEM_ROLE_ID`).
 */
final class ImageGenerationConfig
{
    public const string SETTING_ACTIVE = 'image_generation_active';
    public const string SETTING_MODEL = 'image_model';
    public const string SETTING_ROLES = 'image_generation_roles';
    public const string SETTING_MONTHLY_LIMIT = 'image_monthly_limit';
    public const string SETTING_GLOBAL_ACTIVE = 'image_global_monthly_limit_active';
    public const string SETTING_GLOBAL_LIMIT = 'image_global_monthly_limit';

    /**
     * About EUR 0.58 a month per person at the FLUX.1-schnell price of 2026 - enough to illustrate a
     * course, too little to be a line on the invoice anybody has to explain.
     */
    public const int DEFAULT_MONTHLY_LIMIT = 20;
    public const int DEFAULT_GLOBAL_LIMIT = 500;

    public function __construct(private readonly ilSetting $settings) {}

    public function isActive(): bool
    {
        return $this->settings->get(self::SETTING_ACTIVE, '0') === '1';
    }

    /**
     * The configured model id, or the catalogue default when none is saved or the saved one has
     * disappeared from the catalogue - or null when the platform offers no picture models.
     *
     * A value saved as `"<Platform>: <model id>"` by an earlier version is read as the id behind it.
     *
     * Not written back, unlike the completion model's fallback: nothing is spent while the switch is
     * off, and the configuration tab shows the fallback as its preselection anyway.
     */
    public function model(): ?string
    {
        $models = PlatformModelCatalog::getImageModels();
        $configured = ModelId::normalize($this->settings->get(self::SETTING_MODEL, ''));

        if (isset($models[$configured])) {
            return $configured;
        }

        return PlatformModelCatalog::getDefaultImageModel();
    }

    /**
     * The role ids allowed to generate, as strings - the form `ilRbacReview::assignedRoles()` is
     * compared against. Never saved means the administrator role; saved empty means nobody.
     *
     * @return list<string>
     */
    public function roles(): array
    {
        $stored = $this->settings->get(self::SETTING_ROLES);

        if ($stored === null) {
            return defined('SYSTEM_ROLE_ID') ? [(string) SYSTEM_ROLE_ID] : [];
        }

        $decoded = json_decode($stored, true);

        if (!is_array($decoded)) {
            return [];
        }

        $ids = [];
        foreach ($decoded as $id) {
            if ((int) $id > 0) {
                $ids[(string) (int) $id] = (string) (int) $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param list<string|int> $role_ids
     */
    public function storeRoles(array $role_ids): void
    {
        $ids = [];
        foreach ($role_ids as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        $this->settings->set(self::SETTING_ROLES, json_encode(array_values($ids)));
    }

    /**
     * @param list<string> $user_role_ids
     */
    public function isAllowedFor(array $user_role_ids): bool
    {
        return array_intersect($this->roles(), array_map('strval', $user_role_ids)) !== [];
    }

    /**
     * Pictures per user per calendar month. 0 means none, exactly as a token budget of 0 does.
     */
    public function monthlyLimit(): int
    {
        return max(0, (int) $this->settings->get(self::SETTING_MONTHLY_LIMIT, (string) self::DEFAULT_MONTHLY_LIMIT));
    }

    public function isGlobalLimitActive(): bool
    {
        return $this->settings->get(self::SETTING_GLOBAL_ACTIVE, '0') === '1';
    }

    /**
     * Pictures for the whole installation per calendar month, or null when that limit is off.
     */
    public function globalLimit(): ?int
    {
        if (!$this->isGlobalLimitActive()) {
            return null;
        }

        return max(0, (int) $this->settings->get(self::SETTING_GLOBAL_LIMIT, (string) self::DEFAULT_GLOBAL_LIMIT));
    }
}
