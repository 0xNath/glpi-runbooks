<?php

/**
 * Optional `glpi-realtime` Valkey synchronization for live runbook step updates.
 *
 * Publishes step checkoff events to Valkey (`rb:ev` + `rb:state:{itemtype}:{items_id}`)
 * so two technicians viewing the same ticket see checked steps live. Always fails open
 * when disabled or when Valkey is unreachable.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class RealtimeSync
{
    public const EVENT_CHANNEL = 'rb:ev';

    /** @var (callable(string, string, string): void)|null */
    private $publishFn;

    /**
     * @param (callable(string, string, string): void)|null $publishFn Receives ($stateKey, $channel, $jsonEvent)
     */
    public function __construct(?callable $publishFn = null)
    {
        $this->publishFn = $publishFn;
    }

    public static function stateKey(string $itemtype, int $itemsId): string
    {
        return sprintf('rb:state:%s:%d', strtolower($itemtype), max(0, $itemsId));
    }

    /**
     * Publish a step-state change event (fail-open).
     *
     * @param array<string, mixed>|null $configOverride
     */
    public function publishStepUpdate(
        Execution $execution,
        string $stepId,
        bool $completed,
        int $userId,
        ?array $configOverride = null
    ): bool {
        try {
            $cfg = $configOverride ?? Config::all();
            if (empty($cfg['enable_realtime_sync'])) {
                return false;
            }

            $key = self::stateKey($execution->itemtype, $execution->itemsId);
            $event = json_encode([
                'type'         => 'runbook_step',
                'execution_id' => $execution->id,
                'itemtype'     => $execution->itemtype,
                'items_id'     => $execution->itemsId,
                'step_id'      => $stepId,
                'completed'    => $completed,
                'user_id'      => $userId,
                'timestamp'    => gmdate('Y-m-d\TH:i:s\Z'),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            if ($this->publishFn !== null) {
                ($this->publishFn)($key, self::EVENT_CHANNEL, $event);
                return true;
            }

            if (!class_exists(\Redis::class)) {
                return false;
            }

            $timeoutSec = max(0.05, ((int) ($cfg['valkey_timeout_ms'] ?? 200)) / 1000.0);
            $dsn = is_string($cfg['valkey_dsn'] ?? null) ? $cfg['valkey_dsn'] : 'unix:///run/valkey/valkey.sock';
            $db = (int) ($cfg['valkey_db'] ?? 6);
            $username = is_string($cfg['valkey_username'] ?? null) ? $cfg['valkey_username'] : 'rt-runbooks';
            $password = is_string($cfg['valkey_password'] ?? null) ? $cfg['valkey_password'] : '';

            $redis = new \Redis();
            if (str_starts_with($dsn, 'unix://')) {
                $ok = $redis->connect(substr($dsn, 7), 0, $timeoutSec);
            } else {
                $parts = parse_url($dsn);
                $host = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1';
                $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port'] : 6379;
                $ok = $redis->connect($host, $port, $timeoutSec);
            }
            if (!$ok) {
                return false;
            }
            if ($username !== '' && $password !== '') {
                $redis->auth([$username, $password]);
            } elseif ($password !== '') {
                $redis->auth($password);
            }
            if ($db > 0) {
                $redis->select($db);
            }

            $redis->setEx($key, 3600, $event);
            $redis->publish(self::EVENT_CHANNEL, $event);
            $redis->close();
            return true;
        } catch (\Throwable $e) {
            error_log('[glpi-runbooks] RealtimeSync::publishStepUpdate failed open: ' . $e->getMessage());
            return false;
        }
    }
}
