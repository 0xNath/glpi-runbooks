<?php

/**
 * GLPI lifecycle and ITIL event hooks for glpi-runbooks.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

function plugin_runbooks_install(): bool
{
    try {
        if (class_exists('Config')) {
            \Config::setConfigurationValues(
                \GlpiPlugin\Runbooks\Config::CONTEXT,
                \GlpiPlugin\Runbooks\Config::defaults()
            );
        }
        if (class_exists('ProfileRight')) {
            \ProfileRight::addProfileRights([
                \GlpiPlugin\Runbooks\Access::RIGHTNAME,
                \GlpiPlugin\Runbooks\Access::RIGHTNAME_EXEC,
            ]);
            global $DB;
            if (isset($DB) && is_object($DB) && method_exists($DB, 'request')) {
                $superAdmins = $DB->request([
                    'SELECT' => ['profiles_id'],
                    'FROM'   => 'glpi_profilerights',
                    'WHERE'  => [
                        'name'   => 'config',
                        'rights' => ['&', 2],
                    ],
                ]);
                foreach ($superAdmins as $row) {
                    $pid = (int) ($row['profiles_id'] ?? 0);
                    if ($pid > 0) {
                        \ProfileRight::updateProfileRights($pid, [
                            \GlpiPlugin\Runbooks\Access::RIGHTNAME      => \GlpiPlugin\Runbooks\Access::RIGHT_READ | \GlpiPlugin\Runbooks\Access::RIGHT_UPDATE,
                            \GlpiPlugin\Runbooks\Access::RIGHTNAME_EXEC => \GlpiPlugin\Runbooks\Access::RIGHT_EXEC,
                        ]);
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('[glpi-runbooks] install warning: ' . $e->getMessage());
        return false;
    }

    return true;
}

function plugin_runbooks_uninstall(): bool
{
    try {
        if (class_exists('Config')) {
            \Config::deleteConfigurationValues(
                \GlpiPlugin\Runbooks\Config::CONTEXT,
                array_keys(\GlpiPlugin\Runbooks\Config::defaults())
            );
        }
        if (class_exists('ProfileRight')) {
            \ProfileRight::deleteProfileRights([
                \GlpiPlugin\Runbooks\Access::RIGHTNAME,
                \GlpiPlugin\Runbooks\Access::RIGHTNAME_EXEC,
            ]);
        }
    } catch (\Throwable $e) {
        error_log('[glpi-runbooks] uninstall warning: ' . $e->getMessage());
        return false;
    }

    return true;
}

/**
 * Hook invoked when a Ticket, Change, or Problem is created.
 * Always fails open: never blocks GLPI item creation.
 *
 * @param mixed $item
 */
function plugin_runbooks_item_add_itil($item): void
{
    try {
        // Automatic category-based runbook attachment hook (fail-open).
        unset($item);
    } catch (\Throwable $e) {
        error_log('[glpi-runbooks] item_add hook failed open: ' . $e->getMessage());
    }
}
