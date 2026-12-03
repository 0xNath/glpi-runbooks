<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\Step;
use GlpiPlugin\Runbooks\Template;

$tests = [
    'Step validates kinds and required fields' => static function (): void {
        $check = new Step('s1', 1, 'Verify backups');
        assertSame(Step::KIND_CHECK, $check->kind);

        $input = new Step('s2', 2, 'Enter hostname', '', Step::KIND_INPUT, true, 'hostname');
        assertSame('hostname', $input->variableKey);

        $action = new Step('s3', 3, 'Restart nginx', '', Step::KIND_ACTION, true, null, 'https://n8n.internal/webhook/restart');
        assertSame('https://n8n.internal/webhook/restart', $action->n8nEndpoint);

        $threw = false;
        try {
            new Step('bad', 4, 'Missing var', '', Step::KIND_INPUT);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        assertTrue($threw, 'input step without variableKey must throw');
    },

    'Template matches ITIL categories and round-trips via array' => static function (): void {
        $tpl = new Template(
            id: 'tpl-vpn',
            name: 'VPN Incident Checklist',
            description: 'Standard VPN triage',
            entitiesId: 1,
            itilCategories: [12, 15],
            itemtypes: ['Ticket', 'Problem'],
            steps: [
                new Step('s1', 1, 'Check gateway status'),
                new Step('s2', 2, 'Collect user IP', '', Step::KIND_INPUT, true, 'client_ip'),
            ],
            keywords: ['vpn', 'wireguard', 'tunnel']
        );

        assertSame(true, $tpl->matchesCategory(12, 'Ticket'));
        assertSame(false, $tpl->matchesCategory(12, 'Change'));
        assertSame(false, $tpl->matchesCategory(99, 'Ticket'));

        $restored = Template::fromArray($tpl->toArray());
        assertSame('tpl-vpn', $restored->id);
        assertSame(2, count($restored->steps));
        assertSame('client_ip', $restored->findStep('s2')?->variableKey);
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} template/step tests passed.\n";
