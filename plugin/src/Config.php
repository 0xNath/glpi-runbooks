<?php

/**
 * Configuration defaults, validation, and accessors for glpi-runbooks.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class Config
{
    public const CONTEXT = 'plugin:runbooks';

    /** @var list<string> */
    public const SECURED_KEYS = [
        'n8n_bearer_token',
        'n8n_hmac_secret',
        'valkey_password',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enable_n8n_actions'   => 0,
            'n8n_allowlist_json'   => '[]',
            'n8n_bearer_token'     => '',
            'n8n_hmac_secret'      => '',
            'n8n_timeout_ms'       => 5000,
            'enable_realtime_sync' => 0,
            'valkey_dsn'           => 'unix:///run/valkey/valkey.sock',
            'valkey_db'            => 6,
            'valkey_username'      => 'rt-runbooks',
            'valkey_password'      => '',
            'valkey_timeout_ms'    => 200,
            'enable_hive_suggest'  => 1,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $defaults = self::defaults();
        if (!class_exists(\Config::class)) {
            return $defaults;
        }
        try {
            $stored = \Config::getConfigurationValues(self::CONTEXT);
            if (!is_array($stored)) {
                return $defaults;
            }
            if (class_exists(\GLPIKey::class)) {
                $glpiKey = new \GLPIKey();
                if (method_exists($glpiKey, 'decrypt')) {
                    foreach (self::SECURED_KEYS as $securedKey) {
                        if (!isset($stored[$securedKey]) || !is_string($stored[$securedKey]) || $stored[$securedKey] === '') {
                            continue;
                        }
                        try {
                            $decrypted = @$glpiKey->decrypt($stored[$securedKey]);
                            if (is_string($decrypted) && $decrypted !== '') {
                                $stored[$securedKey] = $decrypted;
                            }
                        } catch (\Throwable) {
                            // Preserve stored value if not encrypted with GLPIKey (e.g. legacy/test value).
                        }
                    }
                }
            }
            return array_merge($defaults, $stored);
        } catch (\Throwable $e) {
            error_log('[glpi-runbooks] Config::all failed open: ' . $e->getMessage());
            return $defaults;
        }
    }

    /**
     * Parse the admin-configured allowlist of n8n webhook URLs.
     *
     * @param array<string, mixed>|null $cfg
     * @return list<string>
     */
    public static function allowedN8nEndpoints(?array $cfg = null): array
    {
        $config = $cfg ?? self::all();
        $raw = is_string($config['n8n_allowlist_json'] ?? null) ? $config['n8n_allowlist_json'] : '[]';
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                return [];
            }
            $endpoints = [];
            foreach ($decoded as $url) {
                if (is_string($url) && (str_starts_with($url, 'https://') || str_starts_with($url, 'http://'))) {
                    $endpoints[] = trim($url);
                }
            }
            return array_values(array_unique($endpoints));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Sanitize administrator configuration form input.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function sanitizeUpdate(array $input): array
    {
        $out = [];

        foreach (['enable_n8n_actions', 'enable_realtime_sync', 'enable_hive_suggest'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $out[$flag] = !empty($input[$flag]) ? 1 : 0;
            }
        }

        if (isset($input['n8n_timeout_ms'])) {
            $out['n8n_timeout_ms'] = max(500, min(30000, (int) $input['n8n_timeout_ms']));
        }

        if (isset($input['valkey_timeout_ms'])) {
            $out['valkey_timeout_ms'] = max(50, min(2000, (int) $input['valkey_timeout_ms']));
        }

        if (isset($input['valkey_db'])) {
            $out['valkey_db'] = max(0, min(15, (int) $input['valkey_db']));
        }

        if (isset($input['valkey_dsn']) && is_string($input['valkey_dsn']) && trim($input['valkey_dsn']) !== '') {
            $out['valkey_dsn'] = trim($input['valkey_dsn']);
        }

        if (isset($input['valkey_username']) && is_string($input['valkey_username']) && trim($input['valkey_username']) !== '') {
            $out['valkey_username'] = trim($input['valkey_username']);
        }

        if (isset($input['n8n_allowlist_lines']) && is_string($input['n8n_allowlist_lines'])) {
            $lines = preg_split('/\r?\n/', $input['n8n_allowlist_lines']) ?: [];
            $urls = [];
            foreach ($lines as $line) {
                $u = trim($line);
                if ($u !== '' && (str_starts_with($u, 'https://') || str_starts_with($u, 'http://'))) {
                    $urls[] = $u;
                }
            }
            $out['n8n_allowlist_json'] = json_encode(array_values(array_unique($urls)), JSON_UNESCAPED_SLASHES) ?: '[]';
        }

        foreach (self::SECURED_KEYS as $secretKey) {
            if (isset($input[$secretKey]) && is_string($input[$secretKey]) && $input[$secretKey] !== '') {
                $out[$secretKey] = $input[$secretKey];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input): bool
    {
        if (!class_exists(\Config::class)) {
            return false;
        }
        try {
            $clean = self::sanitizeUpdate($input);
            if ($clean !== []) {
                \Config::setConfigurationValues(self::CONTEXT, $clean);
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[glpi-runbooks] Config::save failed open: ' . $e->getMessage());
            return false;
        }
    }
}
