<?php

/**
 * Optional `glpi-hive` integration bridge for recommending runbook templates on tickets.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GlpiPlugin\Runbooks;

final class HiveBridge
{
    /**
     * Rank candidate runbook templates for a ticket by category match + keyword overlap.
     * Returns only templates matching the caller's entity (or global entity 0).
     *
     * @param list<Template> $templates
     * @return list<array{template_id: string, name: string, score: int, reason: string}>
     */
    public static function suggestTemplates(
        string $ticketText,
        string $itemtype,
        int $entitiesId,
        int $itilCategoryId,
        array $templates,
        int $limit = 3
    ): array {
        $lower = strtolower($ticketText);
        $words = array_unique(array_filter(
            preg_split('/[^a-z0-9]+/', $lower) ?: [],
            static fn (string $w): bool => strlen($w) >= 3
        ));

        $scored = [];
        foreach ($templates as $tpl) {
            if (!in_array($itemtype, $tpl->itemtypes, true)) {
                continue;
            }
            if ($tpl->entitiesId !== 0 && $tpl->entitiesId !== $entitiesId) {
                continue;
            }

            $score = 0;
            $reasons = [];

            if ($tpl->matchesCategory($itilCategoryId, $itemtype)) {
                $score += 10;
                $reasons[] = 'ITIL category match';
            }

            $matchedKw = [];
            foreach ($tpl->keywords as $kw) {
                $k = strtolower(trim($kw));
                if ($k !== '' && in_array($k, $words, true)) {
                    $score += 3;
                    $matchedKw[] = $k;
                }
            }
            if ($matchedKw !== []) {
                $reasons[] = 'keywords: ' . implode(', ', $matchedKw);
            }

            if ($score > 0) {
                $scored[] = [
                    'template_id' => $tpl->id,
                    'name'        => $tpl->name,
                    'score'       => $score,
                    'reason'      => implode('; ', $reasons),
                ];
            }
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_slice($scored, 0, max(1, $limit));
    }
}
