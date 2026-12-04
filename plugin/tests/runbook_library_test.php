<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Runbooks\BranchEvaluator;
use GlpiPlugin\Runbooks\HiveBridge;
use GlpiPlugin\Runbooks\RunbookLibrary;
use GlpiPlugin\Runbooks\Template;

$tests = [
    'RunbookLibrary ships all 5 built-in production runbooks with valid steps and expressions' => static function (): void {
        $all = RunbookLibrary::all();
        assertSame(5, count($all));

        $expectedIds = [
            'db_failover_mariadb',
            'ad_account_lockout',
            'tls_cert_rotation',
            'ransomware_containment',
            'network_switch_flap',
        ];
        $actualIds = array_map(static fn (Template $t): string => $t->id, $all);
        assertSame($expectedIds, $actualIds);

        foreach ($all as $tpl) {
            assertTrue(count($tpl->steps) >= 5, $tpl->id . ' must have at least 5 steps');
            assertTrue(count($tpl->keywords) >= 4, $tpl->id . ' must have keywords');

            // Round-trip serialization preserves v0.2.0 metadata (when, on_failure, is_rollback, rollback_for, sensitive)
            $restored = Template::fromArray($tpl->toArray());
            assertSame($tpl->toArray(), $restored->toArray(), 'Round-trip mismatch for ' . $tpl->id);

            foreach ($tpl->steps as $step) {
                assertTrue(
                    BranchEvaluator::isValid($step->when),
                    'Invalid `when` expression in ' . $tpl->id . ':' . $step->id
                );
                if ($step->rollbackFor !== null) {
                    assertTrue(
                        $tpl->findStep($step->rollbackFor) !== null,
                        'rollback_for target missing in ' . $tpl->id . ':' . $step->id
                    );
                }
            }
        }
    },

    'RunbookLibrary::cloneTemplate clones with custom id, entity, and name without mutating source' => static function (): void {
        $cloned = RunbookLibrary::cloneTemplate(
            RunbookLibrary::ID_DB_FAILOVER_MARIADB,
            'prod-eu-mariadb-failover',
            42,
            'EU Prod MariaDB Failover'
        );
        assertSame('prod-eu-mariadb-failover', $cloned->id);
        assertSame(42, $cloned->entitiesId);
        assertSame('EU Prod MariaDB Failover', $cloned->name);
        assertSame(8, count($cloned->steps));

        $original = RunbookLibrary::get(RunbookLibrary::ID_DB_FAILOVER_MARIADB);
        assertTrue($original !== null);
        assertSame(0, $original->entitiesId);
        assertSame('db_failover_mariadb', $original->id);
    },

    'RunbookLibrary::catalog summarizes steps, rollbacks, conditionals, and actions' => static function (): void {
        $catalog = RunbookLibrary::catalog();
        assertSame(5, count($catalog));

        $byId = [];
        foreach ($catalog as $row) {
            $byId[$row['id']] = $row;
        }
        assertSame(2, $byId['db_failover_mariadb']['rollback_count']);
        assertSame(1, $byId['ad_account_lockout']['conditional_count']);
        assertSame(1, $byId['tls_cert_rotation']['rollback_count']);
        assertSame(1, $byId['ransomware_containment']['conditional_count']);
        assertSame(1, $byId['network_switch_flap']['rollback_count']);
    },

    'RunbookLibrary integrates with HiveBridge keyword suggestions' => static function (): void {
        $suggestions = HiveBridge::suggestTemplates(
            'Urgent ransomware alert on workstation, need EDR isolation and SEV1 warroom',
            'Ticket',
            1,
            0,
            RunbookLibrary::all(),
            3
        );
        assertTrue(count($suggestions) >= 1);
        assertSame('ransomware_containment', $suggestions[0]['template_id']);
    },
];

$passed = 0;
foreach ($tests as $name => $fn) {
    $fn();
    $passed++;
    echo "PASS: {$name}\n";
}
echo "\nAll {$passed} runbook library tests passed.\n";
