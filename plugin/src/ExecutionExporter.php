<?php

/**
 * Execution audit report exporter (Markdown & JSON) for glpi-runbooks.
 *
 * Exports completed, aborted, rolled-back, or in-progress runbook executions with:
 *  - Step-by-step execution table (who ran each step, timestamps, status)
 *  - Structured inputs with automatic secret-field masking (`[REDACTED]`)
 *  - HITL n8n approval & action trace
 *  - Skipped conditional branches
 *  - Reverse-order rollback trace
 *  - Full chronological audit log
 *
 * Ready to attach to GLPI Tickets/Changes or `glpi-warroom` post-mortems.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class ExecutionExporter
{
    public const REDACTED = '[REDACTED]';

    /** @var list<string> */
    private const HITL_ACTIONS = [
        'pending_confirmation',
        'action_executed',
        'action_denied',
        'action_failed',
    ];

    /**
     * Return true iff a variable key looks like a secret/credential field.
     */
    public static function isSensitiveKey(string $key): bool
    {
        return preg_match('/(secret|token|password|passwd|apikey|api_key|private_key|credential|auth_key)/i', $key) === 1;
    }

    /**
     * Build a structured, secret-masked export payload ready for JSON or Markdown rendering.
     *
     * @param array<string, mixed> $metadata Optional extra metadata (e.g. `generated_at`, `exported_by`)
     * @return array<string, mixed>
     */
    public static function toArray(
        Template $template,
        Execution $execution,
        ?ExecutionEngine $engine = null,
        array $metadata = []
    ): array {
        $generatedAt = is_string($metadata['generated_at'] ?? null)
            ? $metadata['generated_at']
            : gmdate('Y-m-d\TH:i:s\Z');

        $stepsState = $execution->stepsState();
        $engineStatuses = $engine !== null ? $engine->stepStatuses() : [];
        $failureReasons = $engine !== null ? $engine->failureReasons() : [];
        $skippedMap = $engine !== null ? $engine->skippedSteps() : [];
        $rollbackTrace = $engine !== null ? $engine->rollbackTrace() : [];
        $activatedRollbacks = $engine !== null ? $engine->activatedRollbacks() : [];

        // Collect sensitive values so we can also scrub accidental leaks from audit details.
        $secretValues = [];
        $maskedInputs = [];
        foreach ($template->steps as $step) {
            if ($step->kind !== Step::KIND_INPUT || $step->variableKey === null) {
                continue;
            }
            $state = $stepsState[$step->id] ?? null;
            if ($state === null || !$state['completed'] || !is_string($state['value'])) {
                continue;
            }
            $isSecret = $step->sensitive || self::isSensitiveKey($step->variableKey);
            if ($isSecret) {
                if ($state['value'] !== '') {
                    $secretValues[] = $state['value'];
                }
                $maskedInputs[$step->variableKey] = self::REDACTED;
            } else {
                $maskedInputs[$step->variableKey] = $state['value'];
            }
        }

        $stepsReport = [];
        $skippedBranches = [];
        foreach ($template->steps as $step) {
            $state = $stepsState[$step->id] ?? null;
            $status = $engineStatuses[$step->id]
                ?? (!empty($state['completed']) ? ExecutionEngine::STEP_COMPLETED : ExecutionEngine::STEP_PENDING);

            $value = $state['value'] ?? null;
            if ($value !== null && ($step->sensitive || ($step->variableKey !== null && self::isSensitiveKey($step->variableKey)))) {
                $value = self::REDACTED;
            }

            $stepsReport[] = [
                'id'           => $step->id,
                'position'     => $step->position,
                'title'        => $step->title,
                'kind'         => $step->kind,
                'required'     => $step->required,
                'is_rollback'  => $step->isRollback,
                'rollback_for' => $step->rollbackFor,
                'when'         => $step->when,
                'on_failure'   => $step->onFailure,
                'status'       => $status,
                'value'        => $value,
                'completed_by' => $state['completed_by'] ?? null,
                'completed_at' => $state['completed_at'] ?? null,
                'failure_note' => isset($failureReasons[$step->id])
                    ? self::scrubSecrets($failureReasons[$step->id], $secretValues)
                    : null,
            ];

            if ($status === ExecutionEngine::STEP_SKIPPED || isset($skippedMap[$step->id])) {
                $skippedBranches[] = [
                    'step_id' => $step->id,
                    'title'   => $step->title,
                    'when'    => $skippedMap[$step->id] ?? ($step->when ?? ''),
                ];
            }
        }

        $hitlApprovals = [];
        $auditLog = [];
        foreach ($execution->auditLog() as $entry) {
            $cleanEntry = [
                'step_id'   => $entry['step_id'],
                'action'    => $entry['action'],
                'user_id'   => $entry['user_id'],
                'timestamp' => $entry['timestamp'],
                'detail'    => self::scrubSecrets($entry['detail'], $secretValues),
            ];
            $auditLog[] = $cleanEntry;
            if (in_array($entry['action'], self::HITL_ACTIONS, true)) {
                $hitlApprovals[] = $cleanEntry;
            }
        }

        $cleanRollbackTrace = [];
        foreach ($rollbackTrace as $rb) {
            $cleanRollbackTrace[] = [
                'step_id'      => $rb['step_id'],
                'rollback_for' => $rb['rollback_for'],
                'status'       => $rb['status'],
                'user_id'      => $rb['user_id'],
                'timestamp'    => $rb['timestamp'],
                'detail'       => self::scrubSecrets($rb['detail'], $secretValues),
            ];
        }

        $overallStatus = $engine !== null
            ? $engine->status()
            : ($execution->isComplete($template) ? ExecutionEngine::STATUS_COMPLETED : ExecutionEngine::STATUS_RUNNING);

        return [
            'schema_version'      => '0.2.0',
            'generated_at'        => $generatedAt,
            'execution_id'        => $execution->id,
            'template_id'         => $template->id,
            'template_name'       => $template->name,
            'itemtype'            => $execution->itemtype,
            'items_id'            => $execution->itemsId,
            'entities_id'         => $execution->entitiesId,
            'status'              => $overallStatus,
            'completion_percent'  => $execution->completionPercent($template),
            'inputs'              => $maskedInputs,
            'steps'               => $stepsReport,
            'hitl_approvals'      => $hitlApprovals,
            'skipped_branches'    => $skippedBranches,
            'activated_rollbacks' => $activatedRollbacks,
            'rollback_trace'      => $cleanRollbackTrace,
            'audit_log'           => $auditLog,
        ];
    }

    /**
     * Export execution report as pretty-printed JSON with secret fields masked.
     *
     * @param array<string, mixed> $metadata
     */
    public static function toJson(
        Template $template,
        Execution $execution,
        ?ExecutionEngine $engine = null,
        array $metadata = []
    ): string {
        $data = self::toArray($template, $execution, $engine, $metadata);
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Export execution report as GitHub-Flavored Markdown suitable for GLPI followups
     * or `glpi-warroom` post-mortems.
     *
     * @param array<string, mixed> $metadata
     */
    public static function toMarkdown(
        Template $template,
        Execution $execution,
        ?ExecutionEngine $engine = null,
        array $metadata = []
    ): string {
        $data = self::toArray($template, $execution, $engine, $metadata);

        $lines = [];
        $lines[] = '# Runbook Execution Audit Report';
        $lines[] = '';
        $lines[] = '- **Runbook:** ' . self::mdEscape((string) $data['template_name']) . ' (`' . $data['template_id'] . '`)';
        $lines[] = '- **Execution ID:** `' . $data['execution_id'] . '`';
        $lines[] = '- **GLPI Item:** ' . $data['itemtype'] . ' #' . $data['items_id'] . ' (Entity ' . $data['entities_id'] . ')';
        $lines[] = '- **Status:** `' . $data['status'] . '` (' . $data['completion_percent'] . '%)';
        $lines[] = '- **Generated At:** `' . $data['generated_at'] . '`';
        $lines[] = '';

        // Structured Inputs
        $lines[] = '## Structured Inputs';
        $lines[] = '';
        /** @var array<string, string> $inputs */
        $inputs = $data['inputs'];
        if ($inputs === []) {
            $lines[] = '_No structured inputs collected._';
        } else {
            $lines[] = '| Variable | Value |';
            $lines[] = '| --- | --- |';
            foreach ($inputs as $k => $v) {
                $lines[] = '| `' . self::mdEscape($k) . '` | `' . self::mdEscape($v) . '` |';
            }
        }
        $lines[] = '';

        // Steps Summary
        $lines[] = '## Step Execution Summary';
        $lines[] = '';
        $lines[] = '| Step | Kind | Status | User ID | Timestamp | Condition / Notes |';
        $lines[] = '| --- | --- | --- | --- | --- | --- |';
        /** @var list<array<string, mixed>> $steps */
        $steps = $data['steps'];
        foreach ($steps as $s) {
            $notes = [];
            if (!empty($s['is_rollback'])) {
                $notes[] = 'rollback' . (!empty($s['rollback_for']) ? ' for `' . $s['rollback_for'] . '`' : '');
            }
            if (!empty($s['when'])) {
                $notes[] = 'when: `' . $s['when'] . '`';
            }
            if (!empty($s['failure_note'])) {
                $notes[] = 'failure: ' . self::mdEscape((string) $s['failure_note']);
            }
            $userStr = $s['completed_by'] !== null ? (string) $s['completed_by'] : '-';
            $tsStr = $s['completed_at'] !== null ? ('`' . $s['completed_at'] . '`') : '-';
            $lines[] = sprintf(
                '| `%s` %s | `%s` | `%s` | %s | %s | %s |',
                self::mdEscape((string) $s['id']),
                self::mdEscape((string) $s['title']),
                (string) $s['kind'],
                (string) $s['status'],
                $userStr,
                $tsStr,
                $notes !== [] ? implode('; ', $notes) : '-'
            );
        }
        $lines[] = '';

        // HITL Approvals
        $lines[] = '## HITL Approvals & Actions';
        $lines[] = '';
        /** @var list<array<string, mixed>> $hitl */
        $hitl = $data['hitl_approvals'];
        if ($hitl === []) {
            $lines[] = '_No HITL n8n action events recorded._';
        } else {
            $lines[] = '| Timestamp | Step | Action | User ID | Detail |';
            $lines[] = '| --- | --- | --- | --- | --- |';
            foreach ($hitl as $h) {
                $lines[] = sprintf(
                    '| `%s` | `%s` | `%s` | %d | %s |',
                    (string) $h['timestamp'],
                    self::mdEscape((string) $h['step_id']),
                    (string) $h['action'],
                    (int) $h['user_id'],
                    self::mdEscape((string) $h['detail'])
                );
            }
        }
        $lines[] = '';

        // Skipped Branches
        $lines[] = '## Skipped Branches';
        $lines[] = '';
        /** @var list<array<string, mixed>> $skipped */
        $skipped = $data['skipped_branches'];
        if ($skipped === []) {
            $lines[] = '_No steps skipped._';
        } else {
            foreach ($skipped as $sk) {
                $lines[] = sprintf(
                    '- `%s` (%s) — precondition false: `%s`',
                    self::mdEscape((string) $sk['step_id']),
                    self::mdEscape((string) $sk['title']),
                    self::mdEscape((string) $sk['when'])
                );
            }
        }
        $lines[] = '';

        // Rollback Trace
        $lines[] = '## Rollback Trace';
        $lines[] = '';
        /** @var list<array<string, mixed>> $rbTrace */
        $rbTrace = $data['rollback_trace'];
        if ($rbTrace === []) {
            $lines[] = '_No rollback triggered._';
        } else {
            $lines[] = '| Timestamp | Rollback Step | Rollback For | Status | User ID | Detail |';
            $lines[] = '| --- | --- | --- | --- | --- | --- |';
            foreach ($rbTrace as $rb) {
                $lines[] = sprintf(
                    '| `%s` | `%s` | `%s` | `%s` | %d | %s |',
                    (string) $rb['timestamp'],
                    self::mdEscape((string) $rb['step_id']),
                    self::mdEscape((string) ($rb['rollback_for'] ?? '*')),
                    (string) $rb['status'],
                    (int) $rb['user_id'],
                    self::mdEscape((string) $rb['detail'])
                );
            }
        }
        $lines[] = '';

        // Chronological Audit Log
        $lines[] = '## Audit Log';
        $lines[] = '';
        /** @var list<array<string, mixed>> $audit */
        $audit = $data['audit_log'];
        if ($audit === []) {
            $lines[] = '_No audit events recorded._';
        } else {
            foreach ($audit as $ev) {
                $lines[] = sprintf(
                    '- `%s` [`%s`] `%s` by user #%d — %s',
                    (string) $ev['timestamp'],
                    (string) $ev['action'],
                    self::mdEscape((string) $ev['step_id']),
                    (int) $ev['user_id'],
                    self::mdEscape((string) $ev['detail'])
                );
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $secrets
     */
    private static function scrubSecrets(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== '' && str_contains($text, $secret)) {
                $text = str_replace($secret, self::REDACTED, $text);
            }
        }
        return $text;
    }

    private static function mdEscape(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
