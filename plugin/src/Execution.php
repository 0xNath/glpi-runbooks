<?php

/**
 * Per-item runbook execution state: step checkoffs, structured variable collection,
 * completion percentage, and full chronological audit trail.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class Execution
{
    /** @var array<string, array{completed: bool, value: ?string, completed_by: int, completed_at: string}> */
    private array $stepsState = [];

    /** @var list<array{step_id: string, action: string, user_id: int, timestamp: string, detail: string}> */
    private array $auditLog = [];

    public function __construct(
        public readonly string $id,
        public readonly string $templateId,
        public readonly string $itemtype,
        public readonly int $itemsId,
        public readonly int $entitiesId = 0
    ) {
        if (!in_array($itemtype, Template::SUPPORTED_ITEMTYPES, true)) {
            throw new \InvalidArgumentException('Unsupported itemtype: ' . $itemtype);
        }
        if ($itemsId <= 0) {
            throw new \InvalidArgumentException('itemsId must be positive');
        }
    }

    /**
     * Mark a step complete (collecting its structured variable when `kind === 'input'`).
     */
    public function completeStep(
        Template $template,
        string $stepId,
        int $userId,
        ?string $value = null,
        ?string $timestamp = null
    ): void {
        $step = $template->findStep($stepId);
        if ($step === null) {
            throw new \InvalidArgumentException('Unknown step: ' . $stepId);
        }
        if ($userId <= 0) {
            throw new \InvalidArgumentException('userId must be positive');
        }
        if ($step->kind === Step::KIND_INPUT && $step->required && ($value === null || trim($value) === '')) {
            throw new \InvalidArgumentException('Required input step value must not be empty');
        }

        $now = $timestamp ?? gmdate('Y-m-d\TH:i:s\Z');
        $cleanValue = $value !== null ? trim($value) : null;

        $this->stepsState[$stepId] = [
            'completed'    => true,
            'value'        => $cleanValue,
            'completed_by' => $userId,
            'completed_at' => $now,
        ];

        $this->auditLog[] = [
            'step_id'   => $stepId,
            'action'    => 'completed',
            'user_id'   => $userId,
            'timestamp' => $now,
            'detail'    => $step->kind === Step::KIND_INPUT ? ('collected ' . ($step->variableKey ?? 'value')) : $step->title,
        ];
    }

    /**
     * Uncheck a previously completed step and record it in the audit trail.
     */
    public function uncheckStep(string $stepId, int $userId, ?string $timestamp = null): void
    {
        $now = $timestamp ?? gmdate('Y-m-d\TH:i:s\Z');
        $prevValue = $this->stepsState[$stepId]['value'] ?? null;

        $this->stepsState[$stepId] = [
            'completed'    => false,
            'value'        => $prevValue,
            'completed_by' => $userId,
            'completed_at' => $now,
        ];

        $this->auditLog[] = [
            'step_id'   => $stepId,
            'action'    => 'unchecked',
            'user_id'   => $userId,
            'timestamp' => $now,
            'detail'    => 'step unchecked',
        ];
    }

    /**
     * Record a custom audit event (e.g. n8n action executed, pending confirmation, or denied).
     */
    public function recordAudit(string $stepId, string $action, int $userId, string $detail, ?string $timestamp = null): void
    {
        $this->auditLog[] = [
            'step_id'   => $stepId,
            'action'    => $action,
            'user_id'   => $userId,
            'timestamp' => $timestamp ?? gmdate('Y-m-d\TH:i:s\Z'),
            'detail'    => $detail,
        ];
    }

    /**
     * Compute overall completion percentage across all template steps (0.0 .. 100.0).
     */
    public function completionPercent(Template $template): float
    {
        $total = count($template->steps);
        if ($total === 0) {
            return 100.0;
        }
        $done = 0;
        foreach ($template->steps as $step) {
            if (!empty($this->stepsState[$step->id]['completed'])) {
                $done++;
            }
        }
        return round(($done / $total) * 100.0, 1);
    }

    /**
     * Return true iff every required step in `$template` is completed.
     */
    public function isComplete(Template $template): bool
    {
        foreach ($template->steps as $step) {
            if ($step->required && empty($this->stepsState[$step->id]['completed'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Collect all structured variables captured by `input` steps.
     *
     * @return array<string, string>
     */
    public function collectedVariables(Template $template): array
    {
        $vars = [];
        foreach ($template->steps as $step) {
            if ($step->kind !== Step::KIND_INPUT || $step->variableKey === null) {
                continue;
            }
            $state = $this->stepsState[$step->id] ?? null;
            if ($state !== null && $state['completed'] && is_string($state['value'])) {
                $vars[$step->variableKey] = $state['value'];
            }
        }
        return $vars;
    }

    /**
     * @return array<string, array{completed: bool, value: ?string, completed_by: int, completed_at: string}>
     */
    public function stepsState(): array
    {
        return $this->stepsState;
    }

    /**
     * @return list<array{step_id: string, action: string, user_id: int, timestamp: string, detail: string}>
     */
    public function auditLog(): array
    {
        return $this->auditLog;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'template_id' => $this->templateId,
            'itemtype'    => $this->itemtype,
            'items_id'    => $this->itemsId,
            'entities_id' => $this->entitiesId,
            'steps_state' => $this->stepsState,
            'audit_log'   => $this->auditLog,
        ];
    }
}
