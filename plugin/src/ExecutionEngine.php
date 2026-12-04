<?php

/**
 * Conditional step branching & automatic reverse-order rollback engine for glpi-runbooks.
 *
 * Wraps `Template` + `Execution` + `BranchEvaluator` to track step statuses
 * (`pending`, `completed`, `failed`, `skipped`, `rolled_back`), evaluate deterministic
 * `when` preconditions, enforce `on_failure` policies (`continue` | `abort` | `rollback`),
 * and activate designated rollback steps in reverse execution order when a critical step fails.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class ExecutionEngine
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_ABORTED = 'aborted';
    public const STATUS_ROLLING_BACK = 'rolling_back';
    public const STATUS_ROLLED_BACK = 'rolled_back';

    public const STEP_PENDING = 'pending';
    public const STEP_COMPLETED = 'completed';
    public const STEP_FAILED = 'failed';
    public const STEP_SKIPPED = 'skipped';
    public const STEP_ROLLED_BACK = 'rolled_back';

    private string $status = self::STATUS_RUNNING;

    /** @var array<string, string> step_id => STEP_* */
    private array $stepStatuses = [];

    /** @var array<string, string> step_id => failure reason */
    private array $failureReasons = [];

    /** @var list<string> ordered list of non-rollback step IDs completed so far */
    private array $completedOrder = [];

    /** @var list<string> ordered list of rollback step IDs activated in reverse order */
    private array $activatedRollbacks = [];

    /** @var list<array{step_id: string, rollback_for: ?string, status: string, user_id: int, timestamp: string, detail: string}> */
    private array $rollbackTrace = [];

    /** @var array<string, string> step_id => when expression that caused skip */
    private array $skippedReasons = [];

    /**
     * Build the deterministic evaluation context for `BranchEvaluator`.
     *
     * @param array<string, mixed> $extraInputs
     * @return array<string, mixed>
     */
    public function buildContext(Template $template, Execution $execution, array $extraInputs = []): array
    {
        $inputs = array_merge($execution->collectedVariables($template), $extraInputs);
        $stepsState = $execution->stepsState();

        $stepsCtx = [];
        foreach ($template->steps as $step) {
            $state = $stepsState[$step->id] ?? null;
            $status = $this->stepStatuses[$step->id]
                ?? (!empty($state['completed']) ? self::STEP_COMPLETED : self::STEP_PENDING);
            $stepsCtx[$step->id] = [
                'status' => $status,
                'value'  => $state['value'] ?? null,
            ];
        }

        return [
            'inputs'    => $inputs,
            'steps'     => $stepsCtx,
            'execution' => [
                'id'       => $execution->id,
                'status'   => $this->status,
                'itemtype' => $execution->itemtype,
                'items_id' => $execution->itemsId,
            ],
        ];
    }

    /**
     * Evaluate preconditions for all template steps and return their eligibility & status.
     *
     * @param array<string, mixed> $extraInputs
     * @return array<string, array{step_id: string, eligible: bool, status: string, is_rollback: bool, when: ?string}>
     */
    public function evaluateBranches(Template $template, Execution $execution, array $extraInputs = []): array
    {
        $context = $this->buildContext($template, $execution, $extraInputs);
        $results = [];

        foreach ($template->steps as $step) {
            $current = $this->stepStatuses[$step->id]
                ?? (!empty($execution->stepsState()[$step->id]['completed']) ? self::STEP_COMPLETED : self::STEP_PENDING);

            if ($step->isRollback) {
                $activated = in_array($step->id, $this->activatedRollbacks, true);
                $results[$step->id] = [
                    'step_id'     => $step->id,
                    'eligible'    => $activated && $current === self::STEP_PENDING,
                    'status'      => $current,
                    'is_rollback' => true,
                    'when'        => $step->when,
                ];
                continue;
            }

            if ($current === self::STEP_COMPLETED || $current === self::STEP_FAILED) {
                $results[$step->id] = [
                    'step_id'     => $step->id,
                    'eligible'    => false,
                    'status'      => $current,
                    'is_rollback' => false,
                    'when'        => $step->when,
                ];
                continue;
            }

            $eligible = BranchEvaluator::evaluate($step->when, $context);
            if (!$eligible && $step->when !== null) {
                $this->stepStatuses[$step->id] = self::STEP_SKIPPED;
                $this->skippedReasons[$step->id] = $step->when;
                $status = self::STEP_SKIPPED;
            } else {
                if (($this->stepStatuses[$step->id] ?? null) === self::STEP_SKIPPED) {
                    $this->stepStatuses[$step->id] = self::STEP_PENDING;
                    unset($this->skippedReasons[$step->id]);
                }
                $status = $this->stepStatuses[$step->id] ?? self::STEP_PENDING;
            }

            $results[$step->id] = [
                'step_id'     => $step->id,
                'eligible'    => $eligible && $this->status === self::STATUS_RUNNING,
                'status'      => $status,
                'is_rollback' => false,
                'when'        => $step->when,
            ];
        }

        return $results;
    }

    /**
     * Complete a normal or rollback step, respecting preconditions and lifecycle state.
     *
     * @return array{status: string, execution_status: string, step_id: string, message: string}
     */
    public function completeStep(
        Template $template,
        Execution $execution,
        string $stepId,
        int $userId,
        ?string $value = null,
        ?string $timestamp = null
    ): array {
        $step = $template->findStep($stepId);
        if ($step === null) {
            throw new \InvalidArgumentException('Unknown step: ' . $stepId);
        }

        if ($step->isRollback) {
            return $this->completeRollbackStep($template, $execution, $stepId, $userId, $value, $timestamp);
        }

        if ($this->status !== self::STATUS_RUNNING) {
            return [
                'status'           => 'blocked',
                'execution_status' => $this->status,
                'step_id'          => $stepId,
                'message'          => 'Execution is not running (status: ' . $this->status . ').',
            ];
        }

        $context = $this->buildContext($template, $execution);
        if (!BranchEvaluator::evaluate($step->when, $context)) {
            $this->stepStatuses[$stepId] = self::STEP_SKIPPED;
            $this->skippedReasons[$stepId] = (string) $step->when;
            $execution->recordAudit($stepId, 'skipped', $userId, 'precondition false: ' . $step->when, $timestamp);
            return [
                'status'           => self::STEP_SKIPPED,
                'execution_status' => $this->status,
                'step_id'          => $stepId,
                'message'          => 'Step skipped because precondition evaluated to false.',
            ];
        }

        $execution->completeStep($template, $stepId, $userId, $value, $timestamp);
        $this->stepStatuses[$stepId] = self::STEP_COMPLETED;
        unset($this->skippedReasons[$stepId]);
        if (!in_array($stepId, $this->completedOrder, true)) {
            $this->completedOrder[] = $stepId;
        }

        $this->evaluateBranches($template, $execution);
        $this->refreshCompletionStatus($template, $execution);

        return [
            'status'           => self::STEP_COMPLETED,
            'execution_status' => $this->status,
            'step_id'          => $stepId,
            'message'          => 'Step completed.',
        ];
    }

    /**
     * Mark a step as failed and apply its `on_failure` policy (`continue` | `abort` | `rollback`).
     *
     * @return array{
     *     status: string,
     *     execution_status: string,
     *     action: string,
     *     step_id: string,
     *     activated_rollbacks: list<string>,
     *     message: string
     * }
     */
    public function failStep(
        Template $template,
        Execution $execution,
        string $stepId,
        int $userId,
        string $reason,
        ?string $timestamp = null
    ): array {
        $step = $template->findStep($stepId);
        if ($step === null) {
            throw new \InvalidArgumentException('Unknown step: ' . $stepId);
        }
        if ($userId <= 0) {
            throw new \InvalidArgumentException('userId must be positive');
        }

        $now = $timestamp ?? gmdate('Y-m-d\TH:i:s\Z');
        $cleanReason = trim($reason) !== '' ? trim($reason) : 'step failed';

        $this->stepStatuses[$stepId] = self::STEP_FAILED;
        $this->failureReasons[$stepId] = $cleanReason;
        $execution->recordAudit($stepId, 'failed', $userId, $cleanReason, $now);

        // Re-evaluate branches so steps conditioned on `steps.<id>.status == "failed"` become eligible.
        $this->evaluateBranches($template, $execution);

        if ($step->onFailure === Step::ON_FAILURE_ABORT) {
            $this->status = self::STATUS_ABORTED;
            $execution->recordAudit($stepId, 'execution_aborted', $userId, 'aborted due to step failure: ' . $cleanReason, $now);
            return [
                'status'              => self::STEP_FAILED,
                'execution_status'    => $this->status,
                'action'              => Step::ON_FAILURE_ABORT,
                'step_id'             => $stepId,
                'activated_rollbacks' => [],
                'message'             => 'Execution aborted after critical step failure.',
            ];
        }

        if ($step->onFailure === Step::ON_FAILURE_ROLLBACK) {
            $rollbacks = $this->computeRollbackPlan($template, $stepId);
            $this->activatedRollbacks = $rollbacks;

            if ($rollbacks === []) {
                $this->status = self::STATUS_ABORTED;
                $execution->recordAudit($stepId, 'execution_aborted', $userId, 'rollback requested but no rollback steps defined', $now);
                return [
                    'status'              => self::STEP_FAILED,
                    'execution_status'    => $this->status,
                    'action'              => Step::ON_FAILURE_ROLLBACK,
                    'step_id'             => $stepId,
                    'activated_rollbacks' => [],
                    'message'             => 'No rollback steps available; execution aborted.',
                ];
            }

            $this->status = self::STATUS_ROLLING_BACK;
            foreach ($rollbacks as $rbId) {
                $rbStep = $template->findStep($rbId);
                $this->stepStatuses[$rbId] = self::STEP_PENDING;
                $this->rollbackTrace[] = [
                    'step_id'      => $rbId,
                    'rollback_for' => $rbStep?->rollbackFor,
                    'status'       => 'activated',
                    'user_id'      => $userId,
                    'timestamp'    => $now,
                    'detail'       => 'activated by failure of ' . $stepId,
                ];
            }
            $execution->recordAudit(
                $stepId,
                'rollback_triggered',
                $userId,
                'activated rollback steps in reverse order: ' . implode(' -> ', $rollbacks),
                $now
            );

            return [
                'status'              => self::STEP_FAILED,
                'execution_status'    => $this->status,
                'action'              => Step::ON_FAILURE_ROLLBACK,
                'step_id'             => $stepId,
                'activated_rollbacks' => $rollbacks,
                'message'             => 'Rollback activated (' . count($rollbacks) . ' steps in reverse order).',
            ];
        }

        return [
            'status'              => self::STEP_FAILED,
            'execution_status'    => $this->status,
            'action'              => Step::ON_FAILURE_CONTINUE,
            'step_id'             => $stepId,
            'activated_rollbacks' => [],
            'message'             => 'Step failed; execution continues per on_failure=continue.',
        ];
    }

    /**
     * Complete an activated rollback step. Transitions execution to `rolled_back` once all
     * activated rollback steps have been executed.
     *
     * @return array{status: string, execution_status: string, step_id: string, message: string}
     */
    public function completeRollbackStep(
        Template $template,
        Execution $execution,
        string $stepId,
        int $userId,
        ?string $value = null,
        ?string $timestamp = null
    ): array {
        if (!in_array($stepId, $this->activatedRollbacks, true)) {
            return [
                'status'           => 'blocked',
                'execution_status' => $this->status,
                'step_id'          => $stepId,
                'message'          => 'Rollback step is not currently activated.',
            ];
        }

        $now = $timestamp ?? gmdate('Y-m-d\TH:i:s\Z');
        $execution->completeStep($template, $stepId, $userId, $value, $now);
        $this->stepStatuses[$stepId] = self::STEP_ROLLED_BACK;

        $rbStep = $template->findStep($stepId);
        $this->rollbackTrace[] = [
            'step_id'      => $stepId,
            'rollback_for' => $rbStep?->rollbackFor,
            'status'       => self::STEP_ROLLED_BACK,
            'user_id'      => $userId,
            'timestamp'    => $now,
            'detail'       => $value !== null && trim($value) !== '' ? trim($value) : ($rbStep?->title ?? 'rollback step completed'),
        ];
        $execution->recordAudit($stepId, 'rollback_step_completed', $userId, $rbStep?->title ?? $stepId, $now);

        $allDone = true;
        foreach ($this->activatedRollbacks as $rbId) {
            if (($this->stepStatuses[$rbId] ?? self::STEP_PENDING) !== self::STEP_ROLLED_BACK) {
                $allDone = false;
                break;
            }
        }
        if ($allDone) {
            $this->status = self::STATUS_ROLLED_BACK;
            $execution->recordAudit($stepId, 'rollback_completed', $userId, 'all rollback steps completed', $now);
        }

        return [
            'status'           => self::STEP_ROLLED_BACK,
            'execution_status' => $this->status,
            'step_id'          => $stepId,
            'message'          => $allDone ? 'Rollback complete.' : 'Rollback step completed.',
        ];
    }

    /**
     * Compute the ordered list of rollback step IDs to execute in reverse order.
     *
     * Rules:
     * - Only steps with `$step->isRollback === true` are eligible.
     * - A rollback step with `rollbackFor !== null` is included iff its target step is
     *   either the failed step itself or was previously completed.
     * - A rollback step with `rollbackFor === null` is treated as a general rollback step
     *   and is always included.
     * - Ordering: reverse order of target step execution (failed step first, then most
     *   recently completed step down to earliest completed step), with general rollback
     *   steps sorted by descending `position`.
     *
     * @return list<string>
     */
    private function computeRollbackPlan(Template $template, string $failedStepId): array
    {
        $executedSequence = $this->completedOrder;
        if (!in_array($failedStepId, $executedSequence, true)) {
            $executedSequence[] = $failedStepId;
        }
        $orderRank = array_flip($executedSequence);

        $candidates = [];
        foreach ($template->steps as $step) {
            if (!$step->isRollback) {
                continue;
            }
            if ($step->rollbackFor !== null) {
                if (!isset($orderRank[$step->rollbackFor])) {
                    continue;
                }
                $rank = (int) $orderRank[$step->rollbackFor];
            } else {
                // General rollback steps run after targeted ones or by descending position.
                $rank = -1;
            }
            $candidates[] = [
                'id'       => $step->id,
                'rank'     => $rank,
                'position' => $step->position,
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['rank'] !== $b['rank']) {
                return $b['rank'] <=> $a['rank'];
            }
            return $b['position'] <=> $a['position'];
        });

        return array_values(array_map(static fn (array $c): string => $c['id'], $candidates));
    }

    private function refreshCompletionStatus(Template $template, Execution $execution): void
    {
        if ($this->status !== self::STATUS_RUNNING) {
            return;
        }
        $states = $execution->stepsState();
        foreach ($template->steps as $step) {
            if ($step->isRollback || !$step->required) {
                continue;
            }
            $st = $this->stepStatuses[$step->id] ?? self::STEP_PENDING;
            if ($st === self::STEP_SKIPPED) {
                continue;
            }
            if ($st !== self::STEP_COMPLETED && empty($states[$step->id]['completed'])) {
                return;
            }
        }
        $this->status = self::STATUS_COMPLETED;
    }

    public function status(): string
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function stepStatuses(): array
    {
        return $this->stepStatuses;
    }

    /**
     * @return array<string, string>
     */
    public function failureReasons(): array
    {
        return $this->failureReasons;
    }

    /**
     * @return list<string>
     */
    public function activatedRollbacks(): array
    {
        return $this->activatedRollbacks;
    }

    /**
     * @return array<string, string> step_id => when expression
     */
    public function skippedSteps(): array
    {
        return $this->skippedReasons;
    }

    /**
     * @return list<array{step_id: string, rollback_for: ?string, status: string, user_id: int, timestamp: string, detail: string}>
     */
    public function rollbackTrace(): array
    {
        return $this->rollbackTrace;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status'              => $this->status,
            'step_statuses'       => $this->stepStatuses,
            'failure_reasons'     => $this->failureReasons,
            'activated_rollbacks' => $this->activatedRollbacks,
            'skipped_steps'       => $this->skippedReasons,
            'rollback_trace'      => $this->rollbackTrace,
        ];
    }
}
