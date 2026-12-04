<?php

declare(strict_types=1);

/**
 * GLPI 12 runtime compatibility regression test for glpi-runbooks.
 *
 * Simulates GLPI 12.0.2 where Glpi\Plugin\Hooks::CSRF_COMPLIANT was removed.
 */

namespace Glpi\Plugin {
    if (!class_exists(Hooks::class)) {
        class Hooks
        {
            public const SECURED_CONFIGS = 'secured_configs';
            public const CONFIG_PAGE     = 'config_page';
            public const ITEM_ADD        = 'item_add';
        }
    }
}

namespace {
    require_once __DIR__ . '/bootstrap.php';
    require_once dirname(__DIR__) . '/setup.php';

    assert(!defined(\Glpi\Plugin\Hooks::class . '::CSRF_COMPLIANT'), 'Test must simulate GLPI 12 without CSRF_COMPLIANT');

    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS = [];

    plugin_init_runbooks();

    if (($PLUGIN_HOOKS['secured_configs']['runbooks'] ?? null) !== ['n8n_bearer_token', 'n8n_hmac_secret', 'valkey_password']) {
        fwrite(STDERR, "FAIL: secured_configs not registered on GLPI 12\n");
        exit(1);
    }
    if (($PLUGIN_HOOKS['config_page']['runbooks'] ?? null) !== 'front/config.php') {
        fwrite(STDERR, "FAIL: config_page not registered on GLPI 12\n");
        exit(1);
    }
    if (!isset($PLUGIN_HOOKS['item_add']['runbooks']['Ticket'])) {
        fwrite(STDERR, "FAIL: item_add hook not registered on GLPI 12\n");
        exit(1);
    }

    $meta = plugin_version_runbooks();
    if (($meta['requirements']['glpi']['min'] ?? '') !== '11.0.0' || version_compare((string) ($meta['requirements']['glpi']['max'] ?? '0'), '12.0.99', '<')) {
        fwrite(STDERR, "FAIL: invalid GLPI version requirements\n");
        exit(1);
    }

    echo "OK: glpi12_compat_test (runbooks)\n";
}
