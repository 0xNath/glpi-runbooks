<?php

/**
 * Authoritative GLPI profile rights for glpi-runbooks.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class Access
{
    public const RIGHTNAME = 'plugin_runbooks';
    public const RIGHTNAME_EXEC = 'plugin_runbooks_exec';

    public const RIGHT_READ = 1;
    public const RIGHT_UPDATE = 2;
    public const RIGHT_EXEC = 1;

    /**
     * @param array<string, mixed>|null $session
     */
    public static function canUse(?array $session = null): bool
    {
        $sess = $session ?? ($_SESSION ?? []);
        if ((int) ($sess['glpiID'] ?? 0) <= 0) {
            return false;
        }
        $profile = is_array($sess['glpiactiveprofile'] ?? null) ? $sess['glpiactiveprofile'] : [];
        if (($profile['interface'] ?? '') !== 'central') {
            return false;
        }
        if (array_key_exists(self::RIGHTNAME, $profile)) {
            return (((int) $profile[self::RIGHTNAME]) & self::RIGHT_READ) === self::RIGHT_READ;
        }
        return (((int) ($profile['ticket'] ?? 0)) & 2) === 2;
    }

    /**
     * Return true iff the technician explicitly holds the `plugin_runbooks_exec` right
     * required to trigger n8n `action` steps.
     *
     * @param array<string, mixed>|null $session
     */
    public static function canExecuteActions(?array $session = null): bool
    {
        if (!self::canUse($session)) {
            return false;
        }
        $sess = $session ?? ($_SESSION ?? []);
        $profile = is_array($sess['glpiactiveprofile'] ?? null) ? $sess['glpiactiveprofile'] : [];
        return (((int) ($profile[self::RIGHTNAME_EXEC] ?? 0)) & self::RIGHT_EXEC) === self::RIGHT_EXEC;
    }

    /**
     * @param array<string, mixed>|null $session
     */
    public static function currentUserId(?array $session = null): int
    {
        $sess = $session ?? ($_SESSION ?? []);
        return max(0, (int) ($sess['glpiID'] ?? 0));
    }
}
