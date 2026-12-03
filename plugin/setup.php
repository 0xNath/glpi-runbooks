<?php

/**
 * glpi-runbooks: interactive checklists & executable n8n runbooks for GLPI 11 and 12.
 *
 * Fail-open invariant: nothing may throw before the `try` wrapper in `plugin_init_runbooks()`.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

use Glpi\Plugin\Hooks;

define('PLUGIN_RUNBOOKS_VERSION', '0.1.0-dev');
define('PLUGIN_RUNBOOKS_MIN_GLPI', '11.0.0');
define('PLUGIN_RUNBOOKS_MAX_GLPI', '12.0.99');

spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Runbooks\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/**
 * @return array<string, mixed>
 */
function plugin_version_runbooks(): array
{
    return [
        'name'         => 'Runbooks',
        'version'      => PLUGIN_RUNBOOKS_VERSION,
        'author'       => 'glpi-runbooks contributors',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/0xNath/glpi-runbooks',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_RUNBOOKS_MIN_GLPI, 'max' => PLUGIN_RUNBOOKS_MAX_GLPI],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_runbooks_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, '8.2.0', '<')) {
        echo 'glpi-runbooks requires PHP 8.2 or newer.';
        return false;
    }
    return true;
}

/** @param bool $verbose */
function plugin_runbooks_check_config($verbose = false): bool
{
    return true;
}

function plugin_init_runbooks(): void
{
    global $PLUGIN_HOOKS;

    // Secrets encrypted at rest with GLPI's master key (rotated by glpi:security:changekey).
    // Declared before any class loading so nothing can throw before the try block below.
    $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['runbooks'] = [
        'n8n_bearer_token',
        'n8n_hmac_secret',
        'valkey_password',
    ];

    try {
        if (!class_exists(\GlpiPlugin\Runbooks\Config::class)) {
            return;
        }

        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['runbooks'] = 'front/config.php';

        $PLUGIN_HOOKS[Hooks::ITEM_ADD]['runbooks'] = [
            'Ticket'  => 'plugin_runbooks_item_add_itil',
            'Change'  => 'plugin_runbooks_item_add_itil',
            'Problem' => 'plugin_runbooks_item_add_itil',
        ];
    } catch (\Throwable $e) {
        error_log('[glpi-runbooks] plugin_init_runbooks failed open: ' . $e->getMessage());
    }
}
