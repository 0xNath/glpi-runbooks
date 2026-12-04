<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\Execution;
use GlpiPlugin\Runbooks\ExecutionEngine;
use GlpiPlugin\Runbooks\ExecutionExporter;
use GlpiPlugin\Runbooks\RunbookLibrary;

$tests = [
    'ExecutionExporter masks sensitive fields in both JSON and Markdown and includes rollback + HITL trace' => static function (): void {
        $tpl = RunbookLibrary::get(RunbookLibrary::ID_DB_FAILOVER_MARIADB);
        assertTrue($tpl !== null);

        $exec = new Execution('exec-exp-1', $tpl->id, 'Change', 301, 2);
        $engine = new ExecutionEngine();

        $secretToken = 'SUPER-SECRET-MAINT-TOKEN-98765';
        $engine->completeStep($tpl, $exec, 'preflight', 7, null, '2026-12-04T03:00:00Z');
        $engine->completeStep($tpl, $exec, 'target_replica', 7, 'db-replica-02.prod', '2026-12-04T03:01:00Z');
        $engine->completeStep($tpl, $exec, 'maintenance_token', 7, $secretToken, '2026-12-04T03:02:00Z');
        $exec->recordAudit('read_only_lock', 'pending_confirmation', 7, 'HITL confirmation required', '2026-12-04T03:02:30Z');
        $exec->recordAudit('read_only_lock', 'action_executed', 7, 'n8n HTTP 200', '2026-12-04T03:03:00Z');
        $engine->completeStep($tpl, $exec, 'read_only_lock', 7, 'n8n HTTP 200', '2026-12-04T03:03:00Z');
        $engine->failStep($tpl, $exec, 'promote_replica', 7, 'promotion failed with token ' . $secretToken, '2026-12-04T03:04:00Z');
        $engine->completeStep($tpl, $exec, 'rb_demote_replica', 9, 'demoted', '2026-12-04T03:05:00Z');
        $engine->completeStep($tpl, $exec, 'rb_unlock_primary', 9, 'unlocked', '2026-12-04T03:06:00Z');

        $json = ExecutionExporter::toJson($tpl, $exec, $engine, ['generated_at' => '2026-12-04T03:07:00Z']);
        $md = ExecutionExporter::toMarkdown($tpl, $exec, $engine, ['generated_at' => '2026-12-04T03:07:00Z']);

        // Secret value MUST NOT appear anywhere in JSON or Markdown
        assertSame(false, str_contains($json, $secretToken), 'JSON must redact secret token');
        assertSame(false, str_contains($md, $secretToken), 'Markdown must redact secret token');
        assertTrue(str_contains($json, ExecutionExporter::REDACTED), 'JSON must contain [REDACTED]');
        assertTrue(str_contains($md, ExecutionExporter::REDACTED), 'Markdown must contain [REDACTED]');

        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        assertSame('0.2.0', $decoded['schema_version']);
        assertSame('rolled_back', $decoded['status']);
        assertSame('db-replica-02.prod', $decoded['inputs']['target_replica']);
        assertSame(ExecutionExporter::REDACTED, $decoded['inputs']['maintenance_token']);
        assertSame(2, count($decoded['hitl_approvals']));
        assertSame(['rb_demote_replica', 'rb_unlock_primary'], $decoded['activated_rollbacks']);
        assertTrue(count($decoded['rollback_trace']) >= 4);

        // Markdown sections present
        assertTrue(str_contains($md, '# Runbook Execution Audit Report'));
        assertTrue(str_contains($md, '## Structured Inputs'));
        assertTrue(str_contains($md, '## HITL Approvals & Actions'));
        assertTrue(str_contains($md, '## Rollback Trace'));
        assertTrue(str_contains($md, '`rb_demote_replica`'));
        assertTrue(str_contains($md, '`rb_unlock_primary`'));
    },

    'ExecutionExporter includes skipped conditional branches' => static function (): void {
        $tpl = RunbookLibrary::get(RunbookLibrary::ID_RANSOMWARE_CONTAINMENT);
        assertTrue($tpl !== null);

        $exec = new Execution('exec-exp-2', $tpl->id, 'Ticket', 404, 1);
        $engine = new ExecutionEngine();
        $engine->completeStep($tpl, $exec, 'severity', 11, 'sev2', '2026-12-04T03:10:00Z');
        $engine->evaluateBranches($tpl, $exec);

        $data = ExecutionExporter::toArray($tpl, $exec, $engine);
        assertSame(1, count($data['skipped_branches']));
        assertSame('warroom_sev1', $data['skipped_branches'][0]['step_id']);

        $md = ExecutionExporter::toMarkdown($tpl, $exec, $engine);
        assertTrue(str_contains($md, '## Skipped Branches'));
        assertTrue(str_contains($md, '`warroom_sev1`'));
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} execution exporter tests passed.\n";
