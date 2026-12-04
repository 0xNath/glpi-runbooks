<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\BranchEvaluator;
use GlpiPlugin\Runbooks\Execution;
use GlpiPlugin\Runbooks\ExecutionEngine;
use GlpiPlugin\Runbooks\RunbookLibrary;
use GlpiPlugin\Runbooks\Step;
use GlpiPlugin\Runbooks\Template;

$tests = [
    'BranchEvaluator evaluates deterministic expressions with zero eval()' => static function (): void {
        $ctx = [
            'inputs' => [
                'severity'    => 'sev1',
                'hostname'    => 'db-prod-01.corp',
                'retry_count' => 3,
                'dry_run'     => 'false',
                'force'       => 'yes',
            ],
            'steps' => [
                'preflight' => ['status' => 'failed', 'value' => null],
                'backup'    => ['status' => 'completed', 'value' => 'ok'],
            ],
            'execution' => [
                'status'   => 'running',
                'itemtype' => 'Ticket',
            ],
        ];

        assertSame(true, BranchEvaluator::evaluate(null, $ctx));
        assertSame(true, BranchEvaluator::evaluate('inputs.severity == "sev1"', $ctx));
        assertSame(false, BranchEvaluator::evaluate('inputs.severity == "sev2"', $ctx));
        assertSame(true, BranchEvaluator::evaluate('steps.preflight.status == "failed"', $ctx));
        assertSame(true, BranchEvaluator::evaluate('inputs.severity in ["sev1", "sev2"]', $ctx));
        assertSame(true, BranchEvaluator::evaluate('inputs.hostname contains "db-prod"', $ctx));
        assertSame(true, BranchEvaluator::evaluate('inputs.retry_count >= 3 && steps.backup.status == "completed"', $ctx));
        assertSame(true, BranchEvaluator::evaluate('inputs.severity == "sev3" || steps.preflight.status == "failed"', $ctx));
        assertSame(true, BranchEvaluator::evaluate('!inputs.dry_run && inputs.force', $ctx));

        // Disallowed namespace or injection attempts fail closed
        assertSame(false, BranchEvaluator::isValid('system("id")'));
        assertSame(false, BranchEvaluator::evaluate('system("id")', $ctx));
        assertSame(false, BranchEvaluator::isValid('globals.secret == "x"'));
        assertSame(false, BranchEvaluator::evaluate('globals.secret == "x"', $ctx));
        assertSame(false, BranchEvaluator::isValid('inputs.a == "unterminated'));
    },

    'ExecutionEngine skips conditional branches when precondition is false and activates when true' => static function (): void {
        $tpl = RunbookLibrary::get(RunbookLibrary::ID_RANSOMWARE_CONTAINMENT);
        assertTrue($tpl !== null);

        // Case 1: SEV2 -> warroom_sev1 is skipped
        $execSev2 = new Execution('exec-sev2', $tpl->id, 'Ticket', 501, 1);
        $engineSev2 = new ExecutionEngine();
        $engineSev2->completeStep($tpl, $execSev2, 'severity', 7, 'sev2', '2026-12-04T01:00:00Z');
        $branches = $engineSev2->evaluateBranches($tpl, $execSev2);
        assertSame(ExecutionEngine::STEP_SKIPPED, $branches['warroom_sev1']['status']);
        assertSame(false, $branches['warroom_sev1']['eligible']);

        // Attempting to complete a skipped step returns skipped
        $skipRes = $engineSev2->completeStep($tpl, $execSev2, 'warroom_sev1', 7, null, '2026-12-04T01:01:00Z');
        assertSame(ExecutionEngine::STEP_SKIPPED, $skipRes['status']);

        // Case 2: SEV1 -> warroom_sev1 is eligible
        $execSev1 = new Execution('exec-sev1', $tpl->id, 'Ticket', 502, 1);
        $engineSev1 = new ExecutionEngine();
        $engineSev1->completeStep($tpl, $execSev1, 'severity', 7, 'sev1', '2026-12-04T01:00:00Z');
        $branches1 = $engineSev1->evaluateBranches($tpl, $execSev1);
        assertSame(ExecutionEngine::STEP_PENDING, $branches1['warroom_sev1']['status']);
        assertSame(true, $branches1['warroom_sev1']['eligible']);
    },

    'ExecutionEngine activates rollback steps in reverse order on critical failure and transitions to rolled_back' => static function (): void {
        $tpl = RunbookLibrary::get(RunbookLibrary::ID_DB_FAILOVER_MARIADB);
        assertTrue($tpl !== null);

        $exec = new Execution('exec-db-1', $tpl->id, 'Change', 88, 1);
        $engine = new ExecutionEngine();

        $engine->completeStep($tpl, $exec, 'preflight', 7, null, '2026-12-04T02:00:00Z');
        $engine->completeStep($tpl, $exec, 'target_replica', 7, 'db-02.internal', '2026-12-04T02:01:00Z');
        $engine->completeStep($tpl, $exec, 'maintenance_token', 7, 'chg-secret-999', '2026-12-04T02:02:00Z');
        $engine->completeStep($tpl, $exec, 'read_only_lock', 7, 'locked', '2026-12-04T02:03:00Z');
        $engine->completeStep($tpl, $exec, 'promote_replica', 7, 'promoted', '2026-12-04T02:04:00Z');

        // VIP/DNS check fails -> triggers rollback in reverse order: rb_demote_replica THEN rb_unlock_primary
        $failRes = $engine->failStep($tpl, $exec, 'vip_dns_check', 7, 'VIP probe returned HTTP 503', '2026-12-04T02:05:00Z');
        assertSame(Step::ON_FAILURE_ROLLBACK, $failRes['action']);
        assertSame(ExecutionEngine::STATUS_ROLLING_BACK, $failRes['execution_status']);
        assertSame(['rb_demote_replica', 'rb_unlock_primary'], $failRes['activated_rollbacks']);

        // Execute rollback steps in order
        $r1 = $engine->completeStep($tpl, $exec, 'rb_demote_replica', 7, 'demoted', '2026-12-04T02:06:00Z');
        assertSame(ExecutionEngine::STEP_ROLLED_BACK, $r1['status']);
        assertSame(ExecutionEngine::STATUS_ROLLING_BACK, $r1['execution_status']);

        $r2 = $engine->completeStep($tpl, $exec, 'rb_unlock_primary', 7, 'unlocked', '2026-12-04T02:07:00Z');
        assertSame(ExecutionEngine::STEP_ROLLED_BACK, $r2['status']);
        assertSame(ExecutionEngine::STATUS_ROLLED_BACK, $r2['execution_status']);
        assertSame(ExecutionEngine::STATUS_ROLLED_BACK, $engine->status());
    },

    'ExecutionEngine only activates rollbacks for steps that actually ran' => static function (): void {
        $tpl = RunbookLibrary::get(RunbookLibrary::ID_DB_FAILOVER_MARIADB);
        assertTrue($tpl !== null);

        $exec = new Execution('exec-db-2', $tpl->id, 'Change', 89, 1);
        $engine = new ExecutionEngine();

        $engine->completeStep($tpl, $exec, 'preflight', 7, null, '2026-12-04T02:00:00Z');
        $engine->completeStep($tpl, $exec, 'target_replica', 7, 'db-02.internal', '2026-12-04T02:01:00Z');
        $engine->completeStep($tpl, $exec, 'maintenance_token', 7, 'tok-123', '2026-12-04T02:02:00Z');

        // read_only_lock fails before promote_replica ever ran -> only rb_unlock_primary should activate
        $failRes = $engine->failStep($tpl, $exec, 'read_only_lock', 7, 'lock timeout', '2026-12-04T02:03:00Z');
        assertSame(['rb_unlock_primary'], $failRes['activated_rollbacks']);
    },

    'ExecutionEngine handles on_failure=abort and on_failure=continue policies' => static function (): void {
        $tpl = new Template(
            id: 'tpl-policies',
            name: 'Failure Policies Test',
            steps: [
                new Step('s1', 1, 'Soft check', '', Step::KIND_CHECK, true, null, null, [], null, Step::ON_FAILURE_CONTINUE),
                new Step('s2', 2, 'Fallback step', '', Step::KIND_CHECK, false, null, null, [], 'steps.s1.status == "failed"'),
                new Step('s3', 3, 'Hard gate', '', Step::KIND_CHECK, true, null, null, [], null, Step::ON_FAILURE_ABORT),
            ]
        );
        $exec = new Execution('exec-pol', $tpl->id, 'Ticket', 77, 1);
        $engine = new ExecutionEngine();

        $r1 = $engine->failStep($tpl, $exec, 's1', 5, 'non-fatal warning', '2026-12-04T02:10:00Z');
        assertSame(ExecutionEngine::STATUS_RUNNING, $r1['execution_status']);

        // Fallback step conditioned on s1 failure is now eligible!
        $branches = $engine->evaluateBranches($tpl, $exec);
        assertSame(true, $branches['s2']['eligible']);

        $r3 = $engine->failStep($tpl, $exec, 's3', 5, 'hard gate failed', '2026-12-04T02:11:00Z');
        assertSame(ExecutionEngine::STATUS_ABORTED, $r3['execution_status']);
        assertSame(Step::ON_FAILURE_ABORT, $r3['action']);
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} branch and rollback tests passed.\n";
