<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\Access;
use GlpiPlugin\Runbooks\ActionExecutor;
use GlpiPlugin\Runbooks\Execution;
use GlpiPlugin\Runbooks\Step;
use GlpiPlugin\Runbooks\Template;

$endpoint = 'https://n8n.internal/webhook/restart-nginx';
$template = new Template(
    id: 'tpl-ops',
    name: 'Restart Nginx',
    steps: [
        new Step('act-1', 1, 'Restart nginx via n8n', '', Step::KIND_ACTION, true, null, $endpoint),
    ]
);

$cfg = [
    'enable_n8n_actions' => 1,
    'n8n_allowlist_json' => json_encode([$endpoint]),
    'n8n_bearer_token'   => 'n8n-bearer-secret',
    'n8n_hmac_secret'    => 'n8n-hmac-secret',
    'n8n_timeout_ms'     => 3000,
];

$execSession = [
    'glpiID'            => 7,
    'glpiactiveprofile' => [
        'interface'            => 'central',
        Access::RIGHTNAME      => Access::RIGHT_READ,
        Access::RIGHTNAME_EXEC => Access::RIGHT_EXEC,
    ],
];

$noExecSession = [
    'glpiID'            => 8,
    'glpiactiveprofile' => [
        'interface'       => 'central',
        Access::RIGHTNAME => Access::RIGHT_READ,
    ],
];

$tests = [
    'denies action without plugin_runbooks_exec right or allowlist entry' => static function () use ($template, $cfg, $noExecSession, $execSession): void {
        $executor = new ActionExecutor(static fn (): array => ['status' => 200, 'body' => '{"ok":true}']);
        $exec = new Execution('e1', $template->id, 'Ticket', 100, 1);

        $r1 = $executor->execute($template, $exec, 'act-1', ['host' => 'web-01'], true, 'dummy', $noExecSession, $cfg);
        assertSame('denied', $r1['status']);

        $cfgEmptyAllow = array_merge($cfg, ['n8n_allowlist_json' => '[]']);
        $r2 = $executor->execute($template, $exec, 'act-1', ['host' => 'web-01'], true, 'dummy', $execSession, $cfgEmptyAllow);
        assertSame('denied', $r2['status']);
    },

    'requires bound HITL confirmation hash and signs webhook payload with HMAC-SHA256' => static function () use ($template, $cfg, $execSession): void {
        $captured = null;
        $executor = new ActionExecutor(static function (string $url, string $body, array $headers, int $timeout) use (&$captured): array {
            $captured = ['url' => $url, 'body' => $body, 'headers' => $headers, 'timeout' => $timeout];
            return ['status' => 200, 'body' => '{"restarted":true}'];
        });
        $exec = new Execution('e2', $template->id, 'Ticket', 100, 1);

        // 1. Unconfirmed -> pending_confirmation with hash
        $pending = $executor->execute($template, $exec, 'act-1', ['host' => 'web-01'], false, null, $execSession, $cfg);
        assertSame('pending_confirmation', $pending['status']);
        assertTrue(isset($pending['confirmation_hash']));
        assertSame(null, $captured, 'HTTP webhook must not be called before HITL confirmation');

        // 2. Confirmed with exact hash -> executes, signs HMAC, marks step complete
        $done = $executor->execute($template, $exec, 'act-1', ['host' => 'web-01'], true, $pending['confirmation_hash'], $execSession, $cfg);
        assertSame('executed', $done['status']);
        assertSame(true, $exec->isComplete($template));
        assertTrue($captured !== null);
        assertSame('Bearer n8n-bearer-secret', $captured['headers']['Authorization']);
        assertSame(
            ActionExecutor::signPayload($captured['body'], 'n8n-hmac-secret'),
            $captured['headers']['X-Runbooks-Signature-256']
        );
    },

    'fails open when n8n webhook transport throws' => static function () use ($template, $cfg, $execSession): void {
        $executor = new ActionExecutor(static function (): array {
            throw new RuntimeException('n8n connection refused');
        });
        $exec = new Execution('e3', $template->id, 'Ticket', 101, 1);

        $pending = $executor->execute($template, $exec, 'act-1', ['host' => 'web-02'], false, null, $execSession, $cfg);
        $failed = $executor->execute($template, $exec, 'act-1', ['host' => 'web-02'], true, $pending['confirmation_hash'] ?? null, $execSession, $cfg);
        assertSame('failed', $failed['status']);
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} action executor tests passed.\n";
