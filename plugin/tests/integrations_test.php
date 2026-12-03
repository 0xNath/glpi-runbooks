<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\Config;
use GlpiPlugin\Runbooks\Execution;
use GlpiPlugin\Runbooks\HiveBridge;
use GlpiPlugin\Runbooks\RealtimeSync;
use GlpiPlugin\Runbooks\Template;

$tests = [
    'RealtimeSync publishes step update to rb:state and rb:ev and fails open on error' => static function (): void {
        $events = [];
        $sync = new RealtimeSync(static function (string $key, string $channel, string $json) use (&$events): void {
            $events[] = [$key, $channel, $json];
        });
        $exec = new Execution('e1', 'tpl-1', 'Ticket', 55, 1);

        // Disabled -> noop
        assertSame(false, $sync->publishStepUpdate($exec, 's1', true, 7, ['enable_realtime_sync' => 0]));
        assertSame(0, count($events));

        // Enabled -> publishes
        assertSame(true, $sync->publishStepUpdate($exec, 's1', true, 7, ['enable_realtime_sync' => 1]));
        assertSame(1, count($events));
        assertSame('rb:state:ticket:55', $events[0][0]);
        assertSame('rb:ev', $events[0][1]);

        // Transport throws -> fails open
        $broken = new RealtimeSync(static function (): void {
            throw new RuntimeException('Valkey unreachable');
        });
        assertSame(false, $broken->publishStepUpdate($exec, 's1', true, 7, ['enable_realtime_sync' => 1]));
    },

    'HiveBridge suggests entity-authorized templates ranked by category and keywords' => static function (): void {
        $templates = [
            new Template('tpl-vpn', 'VPN Triage', '', 1, [10], ['Ticket'], [], ['vpn', 'wireguard']),
            new Template('tpl-dns', 'DNS Check', '', 0, [20], ['Ticket'], [], ['dns', 'resolver']),
            new Template('tpl-other', 'Other Entity VPN', '', 99, [10], ['Ticket'], [], ['vpn', 'wireguard']),
        ];

        $suggestions = HiveBridge::suggestTemplates(
            'User cannot connect to WireGuard VPN',
            'Ticket',
            1,
            10,
            $templates
        );

        assertSame(1, count($suggestions));
        assertSame('tpl-vpn', $suggestions[0]['template_id']);
        assertTrue($suggestions[0]['score'] >= 13);
    },

    'Config::sanitizeUpdate preserves secrets when omitted and filters allowlist URLs' => static function (): void {
        $clean = Config::sanitizeUpdate([
            'enable_n8n_actions'  => '1',
            'n8n_allowlist_lines' => "https://n8n.internal/a\njavascript:alert(1)\nhttps://n8n.internal/b",
            'n8n_bearer_token'    => '',
            'n8n_hmac_secret'     => 'new-hmac',
            'n8n_timeout_ms'      => 99999,
        ]);

        assertSame(1, $clean['enable_n8n_actions']);
        assertSame(30000, $clean['n8n_timeout_ms']);
        assertTrue(!array_key_exists('n8n_bearer_token', $clean));
        assertSame('new-hmac', $clean['n8n_hmac_secret']);
        assertSame(
            ['https://n8n.internal/a', 'https://n8n.internal/b'],
            Config::allowedN8nEndpoints($clean)
        );
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} integration tests passed.\n";
