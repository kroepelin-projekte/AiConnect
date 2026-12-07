<?php

declare(strict_types=1);

namespace AiConnect\Config;

use ILIAS\DI\Container;

/**
 * The global roles an administrator can tick - for an MCP server and for image generation.
 *
 * Global roles only. `ilRbacReview::assignedRoles()` returns local ones too, so a local role put
 * into such a list by hand would work - but offering every local role of an installation would be a
 * list with thousands of entries in it, most of them called "Member". "Only administrators may use
 * this" is what these fields are for, and that is a global role.
 */
final class GlobalRoles
{
    /**
     * @return array<string, string> role id => title, sorted by title
     */
    public static function options(Container $dic): array
    {
        $options = [];

        foreach ($dic->rbac()->review()->getRolesByFilter(\ilRbacReview::FILTER_ALL_GLOBAL) as $role) {
            $id = (string) ($role['obj_id'] ?? $role['rol_id'] ?? '');

            if ($id === '' || $id === '0') {
                continue;
            }

            $options[$id] = (string) ($role['title'] ?? $id);
        }

        asort($options);

        return $options;
    }
}
