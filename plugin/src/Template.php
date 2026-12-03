<?php

/**
 * Reusable interactive runbook template attachable automatically by ITIL category
 * or manually on Ticket, Change, or Problem items.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class Template
{
    /** @var list<string> */
    public const SUPPORTED_ITEMTYPES = ['Ticket', 'Change', 'Problem'];

    /**
     * @param list<int> $itilCategories
     * @param list<string> $itemtypes
     * @param list<Step> $steps
     * @param list<string> $keywords
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $description = '',
        public readonly int $entitiesId = 0,
        public readonly array $itilCategories = [],
        public readonly array $itemtypes = ['Ticket'],
        public readonly array $steps = [],
        public readonly array $keywords = []
    ) {
        if (trim($id) === '' || trim($name) === '') {
            throw new \InvalidArgumentException('Template id and name must not be empty');
        }
        foreach ($itemtypes as $type) {
            if (!in_array($type, self::SUPPORTED_ITEMTYPES, true)) {
                throw new \InvalidArgumentException('Unsupported itemtype: ' . $type);
            }
        }
    }

    /**
     * Return true iff this template should auto-attach for the given ITIL category & itemtype.
     */
    public function matchesCategory(int $itilCategoryId, string $itemtype): bool
    {
        if (!in_array($itemtype, $this->itemtypes, true)) {
            return false;
        }
        return $itilCategoryId > 0 && in_array($itilCategoryId, $this->itilCategories, true);
    }

    public function findStep(string $stepId): ?Step
    {
        foreach ($this->steps as $step) {
            if ($step->id === $stepId) {
                return $step;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'description'     => $this->description,
            'entities_id'     => $this->entitiesId,
            'itil_categories' => $this->itilCategories,
            'itemtypes'       => $this->itemtypes,
            'keywords'        => $this->keywords,
            'steps'           => array_map(static fn (Step $s): array => $s->toArray(), $this->steps),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawSteps = is_array($data['steps'] ?? null) ? $data['steps'] : [];
        $steps = array_map(
            static fn (array $s): Step => Step::fromArray($s),
            array_values(array_filter($rawSteps, 'is_array'))
        );

        $categories = array_values(array_map(
            static fn ($id): int => (int) $id,
            is_array($data['itil_categories'] ?? null) ? $data['itil_categories'] : []
        ));

        $itemtypes = array_values(array_map(
            static fn ($t): string => (string) $t,
            is_array($data['itemtypes'] ?? null) ? $data['itemtypes'] : ['Ticket']
        ));

        $keywords = array_values(array_map(
            static fn ($k): string => (string) $k,
            is_array($data['keywords'] ?? null) ? $data['keywords'] : []
        ));

        return new self(
            id: (string) ($data['id'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            description: (string) ($data['description'] ?? ''),
            entitiesId: (int) ($data['entities_id'] ?? 0),
            itilCategories: $categories,
            itemtypes: $itemtypes,
            steps: $steps,
            keywords: $keywords
        );
    }
}
