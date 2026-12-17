<?php
/**
 * Test di OpendataDatasetGuid (scelta del guid delle righe identiche di un dataset).
 * Logica pura, nessun kernel eZ. Run: php tests/test_dataset_guid.php
 */

require __DIR__ . '/../datatypes/opendatadataset/OpendataDatasetGuid.php';

$passed = 0;
$failed = 0;
function check($label, $expected, $actual)
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL $label\n  atteso:   " . var_export($expected, true) . "\n  ottenuto: " . var_export($actual, true) . "\n";
}

$p = '12_34_';
$h = 'aaaa';

// nextFree
check('nextFree: dataset vuoto, guid senza numero', '12_34_aaaa', OpendataDatasetGuid::nextFree($p, $h, []));
check('nextFree: prima occorrenza presente, si passa a _2', '12_34_aaaa_2', OpendataDatasetGuid::nextFree($p, $h, ['12_34_aaaa']));
check(
    'nextFree: forma _1 (import) e forma senza numero sono righe distinte, nessuna sovrascrittura',
    '12_34_aaaa',
    OpendataDatasetGuid::nextFree($p, $h, ['12_34_aaaa_1', '12_34_aaaa_2'])
);
check('nextFree: buco nella numerazione', '12_34_aaaa_2', OpendataDatasetGuid::nextFree($p, $h, ['12_34_aaaa', '12_34_aaaa_3']));
check(
    'nextFree: altri hash e altri dataset non contano',
    '12_34_aaaa',
    OpendataDatasetGuid::nextFree($p, $h, ['12_34_bbbb', '99_34_aaaa', '12_34_aaaab'])
);

// countRows
check(
    'countRows: conta tutta la famiglia, non gli hash simili',
    3,
    OpendataDatasetGuid::countRows($p, $h, ['12_34_aaaa', '12_34_aaaa_2', '12_34_aaaa_1', '12_34_bbbb', '12_34_aaaab'])
);
check('countRows: nessuna riga', 0, OpendataDatasetGuid::countRows($p, $h, ['12_34_bbbb']));
check('countRows: il suffisso non numerico non e della famiglia', 0, OpendataDatasetGuid::countRows($p, $h, ['12_34_aaaa_x']));

// selectNewRows
check('selectNewRows: dataset vuoto, tutte nuove', [0, 1, 2], OpendataDatasetGuid::selectNewRows($p, [0 => 'x', 1 => 'x', 2 => 'y'], []));
check(
    'selectNewRows: una x e una y esistono, resta la seconda x',
    [1],
    OpendataDatasetGuid::selectNewRows($p, [0 => 'x', 1 => 'x', 2 => 'y'], ['12_34_x', '12_34_y'])
);
check(
    'selectNewRows: stesso file ricaricato, niente da creare',
    [],
    OpendataDatasetGuid::selectNewRows($p, [0 => 'x', 1 => 'x'], ['12_34_x', '12_34_x_2'])
);
check(
    'selectNewRows: file con 3 identiche su 2 esistenti, ne crea 1 (l ultima)',
    [2],
    OpendataDatasetGuid::selectNewRows($p, [0 => 'x', 1 => 'x', 2 => 'x'], ['12_34_x_1', '12_34_x_2'])
);
check('selectNewRows: file vuoto', [], OpendataDatasetGuid::selectNewRows($p, [], ['12_34_x']));

// hashOf
check('hashOf', md5('{"a":"1"}'), OpendataDatasetGuid::hashOf(['a' => '1']));

echo "\nPassed: $passed, Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
