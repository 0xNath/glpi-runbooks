<?php

/**
 * Immutable runbook step definition (`check`, `input`, or `action`), with optional
 * conditional branching (`when`), failure policy (`on_failure`), rollback linkage,
 * and secret-field masking metadata.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class Step
{
    public const KIND_CHECK = 'check';
    public const KIND_INPUT = 'input';
    public const KIND_ACTION = 'action';

    /** @var list<string> */
    public const VALID_KINDS = [self::KIND_CHECK, self::KIND_INPUT, self::KIND_ACTION];

    public const ON_FAILURE_CONTINUE = 'continue';
    public const ON_FAILURE_ABORT = 'abort';
    public const ON_FAILURE_ROLLBACK = 'rollback';

    /** @var list<string> */
    public const VALID_ON_FAILURE = [
        self::ON_FAILURE_CONTINUE,
        self::ON_FAILURE_ABORT,
        self::ON_FAILURE_ROLLBACK,
    ];

    /**
     * @param array<string, mixed> $actionSchema
     */
    public function __construct(
        public readonly string $id,
        public readonly int $position,
        public readonly string $title,
        public readonly string $description = '',
        public readonly string $kind = self::KIND_CHECK,
        public readonly bool $required = true,
        public readonly ?string $variableKey = null,
        public readonly ?string $n8nEndpoint = null,
        public readonly array $actionSchema = [],
        public readonly ?string $when = null,
        public readonly string $onFailure = self::ON_FAILURE_CONTINUE,
        public readonly bool $isRollback = false,
        public readonly ?string $rollbackFor = null,
        public readonly bool $sensitive = false
    ) {
        if (trim($id) === '') {
            throw new \InvalidArgumentException('Step id must not be empty');
        }
        if (trim($title) === '') {
            throw new \InvalidArgumentException('Step title must not be empty');
        }
        if (!in_array($kind, self::VALID_KINDS, true)) {
            throw new \InvalidArgumentException('Unsupported step kind: ' . $kind);
        }
        if ($kind === self::KIND_INPUT && ($variableKey === null || trim($variableKey) === '')) {
            throw new \InvalidArgumentException('Input step requires a non-empty variableKey');
        }
        if ($kind === self::KIND_ACTION && ($n8nEndpoint === null || trim($n8nEndpoint) === '')) {
            throw new \InvalidArgumentException('Action step requires a non-empty n8nEndpoint');
        }
        if (!in_array($onFailure, self::VALID_ON_FAILURE, true)) {
            throw new \InvalidArgumentException('Unsupported on_failure policy: ' . $onFailure);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'position'      => $this->position,
            'title'         => $this->title,
            'description'   => $this->description,
            'kind'          => $this->kind,
            'required'      => $this->required,
            'variable_key'  => $this->variableKey,
            'n8n_endpoint'  => $this->n8nEndpoint,
            'action_schema' => $this->actionSchema,
            'when'          => $this->when,
            'on_failure'    => $this->onFailure,
            'is_rollback'   => $this->isRollback,
            'rollback_for'  => $this->rollbackFor,
            'sensitive'     => $this->sensitive,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            position: (int) ($data['position'] ?? 0),
            title: (string) ($data['title'] ?? ''),
            description: (string) ($data['description'] ?? ''),
            kind: (string) ($data['kind'] ?? self::KIND_CHECK),
            required: (bool) ($data['required'] ?? true),
            variableKey: isset($data['variable_key']) ? (string) $data['variable_key'] : null,
            n8nEndpoint: isset($data['n8n_endpoint']) ? (string) $data['n8n_endpoint'] : null,
            actionSchema: is_array($data['action_schema'] ?? null) ? $data['action_schema'] : [],
            when: isset($data['when']) && is_string($data['when']) && trim($data['when']) !== ''
                ? trim($data['when'])
                : null,
            onFailure: isset($data['on_failure']) && is_string($data['on_failure'])
                ? $data['on_failure']
                : self::ON_FAILURE_CONTINUE,
            isRollback: (bool) ($data['is_rollback'] ?? false),
            rollbackFor: isset($data['rollback_for']) && is_string($data['rollback_for']) && trim($data['rollback_for']) !== ''
                ? trim($data['rollback_for'])
                : null,
            sensitive: (bool) ($data['sensitive'] ?? false)
        );
    }
}
