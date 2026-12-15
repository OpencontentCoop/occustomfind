<?php
/**
 * Test di OpendataDatasetDateValidator (tipi di campo "date" e "datetime").
 * Logica pura, nessun kernel eZ. Run: php tests/test_date_validator.php
 */

require __DIR__ . '/../datatypes/opendatadataset/OpendataDatasetDateValidator.php';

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
function ok($value, $format)
{
    try {
        OpendataDatasetDateValidator::validate($value, $format);
        return true;
    } catch (InvalidArgumentException $e) {
        return false;
    }
}

// date, formato d/m/Y (DD/MM/YYYY)
check('data valida', true, ok('15/03/2025', 'd/m/Y'));
check('fine mese valida', true, ok('31/01/2025', 'd/m/Y'));
check('29 febbraio bisestile', true, ok('29/02/2024', 'd/m/Y'));
check('29 febbraio non bisestile', false, ok('29/02/2025', 'd/m/Y'));
check('31 febbraio', false, ok('31/02/2025', 'd/m/Y'));
check('31 aprile', false, ok('31/04/2025', 'd/m/Y'));
check('mese 13', false, ok('10/13/2025', 'd/m/Y'));
check('giorno e mese impossibili', false, ok('99/99/2025', 'd/m/Y'));
check('testo', false, ok('abc', 'd/m/Y'));
check('formato diverso (ISO)', false, ok('2025-03-15', 'd/m/Y'));
check('dati in coda', false, ok('15/03/2025 10:00', 'd/m/Y'));
check('anno a due cifre', false, ok('05/03/25', 'd/m/Y'));
check('giorno e mese a una cifra', true, ok('5/3/2025', 'd/m/Y'));
check('gruppi con spazi attorno', true, ok(' 15/03/2025 ', 'd/m/Y'));

// datetime, formato d/m/Y H:i (DD/MM/YYYY HH:mm)
check('data e ora valide', true, ok('15/03/2025 09:30', 'd/m/Y H:i'));
check('ora 25', false, ok('15/03/2025 25:00', 'd/m/Y H:i'));
check('minuti 61', false, ok('15/03/2025 10:61', 'd/m/Y H:i'));
check('data impossibile con ora', false, ok('31/02/2025 10:00', 'd/m/Y H:i'));
check('manca l\'ora', false, ok('15/03/2025', 'd/m/Y H:i'));

// messaggi: dato inesistente e formato sbagliato si distinguono
function message($value, $format, $display = null)
{
    try {
        OpendataDatasetDateValidator::validate($value, $format, $display);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
}
check('31 febbraio: non esiste', '"31/02/2025" non esiste nel calendario: controlla giorno, mese e ora',
    message('31/02/2025', 'd/m/Y', 'DD/MM/YYYY'));
check('mese 13: non esiste', '"10/13/2025" non esiste nel calendario: controlla giorno, mese e ora',
    message('10/13/2025', 'd/m/Y', 'DD/MM/YYYY'));
check('testo: formato', '"abc" non è nel formato richiesto (DD/MM/YYYY), per esempio 15/03/2025',
    message('abc', 'd/m/Y', 'DD/MM/YYYY'));
check('data e ora: formato con esempio', '"15/03/2025" non è nel formato richiesto (DD/MM/YYYY HH:mm), per esempio 15/03/2025 09:30',
    message('15/03/2025', 'd/m/Y H:i', 'DD/MM/YYYY HH:mm'));
check('anno a due cifre: formato', '"05/03/25" non è nel formato richiesto, per esempio 15/03/2025',
    message('05/03/25', 'd/m/Y'));

echo "\n$passed passati, $failed falliti\n";
exit($failed ? 1 : 0);
