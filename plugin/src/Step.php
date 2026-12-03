<?php

/**
 * Immutable runbook step definition (`check`, `input`, or `action`).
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
        public readonly array $actionSchema = []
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
            actionSchema: is_array($data['action_schema'] ?? null) ? $data['action_schema'] : []
        );
    }
}
