<?php
/**
 * Wiring delle righe identiche di un dataset (ticket Freshdesk #32697): createDataset non sovrascrive,
 * l'import aggiunge solo le righe mancanti, i dataset con campo identifier restano upsert.
 * Crea due dataset temporanei (uno senza campo identifier, uno con) e li rimuove alla fine.
 *
 * Run:
 *   docker exec sito-comunale-dev-app-1 sh -c \
 *     'OUT=$(php /var/www/html/extension/occustomfind/tests/test_dataset_identical_rows_wiring.php -s backend 2>&1); echo "$OUT"'
 */
$ezRoot = '/var/www/html';
chdir($ezRoot);
require_once $ezRoot . '/autoload.php';
$script = eZScript::instance(['use-session' => false, 'use-modules' => true, 'use-extensions' => true]);
$script->startup();
$script->initialize();

$adminUser = eZUser::fetchByName('admin');
eZUser::setCurrentlyLoggedInUser($adminUser, $adminUser->attribute('contentobject_id'), eZUser::NO_SESSION_REGENERATE);

$PASSED = 0;
$FAILED = 0;
function check($label, $expected, $actual)
{
    global $PASSED, $FAILED;
    if ($expected === $actual) {
        $PASSED++;
        return;
    }
    $FAILED++;
    echo "FAIL $label\n  atteso:   " . var_export($expected, true) . "\n  ottenuto: " . var_export($actual, true) . "\n";
}

/** Importer con righe in memoria: prova import() senza passare dal file. */
class InMemoryDatasetImporter extends OpendataDatasetAbstractImporter
{
    public function __construct(array $rows)
    {
        $this->values = $rows;
        $this->headers = $rows ? array_keys($rows[0]) : [];
        $this->isParsed = true;
    }

    public function cleanup()
    {
    }

    public function delayImport(eZContentObjectAttribute $attribute)
    {
    }

    protected function parse()
    {
    }
}

/** Storage che scrive su DB e poi fallisce, come Solr che non risponde. */
class FailingAfterDbStorage implements OpendataDatasetStorageInterface
{
    public function createDataset(OpendataDataset $dataset)
    {
        (new OpendataDatasetDBStorage())->createDataset($dataset);
        throw new Exception('Solr non risponde');
    }

    public function updateDataset(OpendataDataset $dataset)
    {
        return $dataset;
    }

    public function deleteDataset(OpendataDataset $dataset)
    {
        return true;
    }

    public function truncate(eZContentObjectAttribute $context)
    {
        return true;
    }

    public function getDataset($guid, eZContentObjectAttribute $context)
    {
        throw new Exception('not found');
    }

    public function deleteByCreator($creatorId, eZContentObjectAttribute $context)
    {
        return true;
    }
}

$db = new OpendataDatasetDBStorage();
$rowsCount = function ($attribute) use ($db) {
    return $db->count($attribute);
};
$guids = function ($attribute) use ($db) {
    $list = $db->listGuids($attribute);
    sort($list);

    return $list;
};

// ---------------------------------------------------------------- processo figlio (prova di concorrenza)
if (getenv('IDENTICAL_ROWS_CHILD_ATTRIBUTE')) {
    $attribute = eZContentObjectAttribute::fetch((int)getenv('IDENTICAL_ROWS_CHILD_ATTRIBUTE'), (int)getenv('IDENTICAL_ROWS_CHILD_VERSION'));
    $definition = $attribute->content();
    for ($i = 0; $i < 5; $i++) {
        $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '10'], $attribute));
    }
    $script->shutdown();
    exit(0);
}

$parent = eZContentObject::fetchByRemoteID('dataset');
$parentNodeId = $parent ? (int)$parent->attribute('main_node_id') : 2;
$temporanei = [];

$ripristina = function () use (&$temporanei) {
    foreach ($temporanei as $temp) {
        $dataMap = $temp->dataMap();
        if (isset($dataMap['csv_resource'])) {
            try {
                $dataMap['csv_resource']->content()->truncate($dataMap['csv_resource']);
            } catch (Throwable $e) {
            }
        }
        eZContentObjectOperations::remove((int)$temp->attribute('id'), false);
    }
    $temporanei = [];
};
register_shutdown_function($ripristina);

$creaDataset = function ($titolo, array $fields) use (&$temporanei, $parentNodeId) {
    $object = eZContentFunctions::createAndPublishObject([
        'class_identifier' => 'dataset',
        'parent_node_id' => $parentNodeId,
        'remote_id' => 'test_identical_rows_' . uniqid(),
        'attributes' => [
            'title' => $titolo,
            'csv_resource' => json_encode(['itemName' => 'riga', 'fields' => $fields]),
        ],
    ]);
    $temporanei[] = $object;

    return $object->dataMap()['csv_resource'];
};

$campiPagamenti = [
    ['identifier' => 'anno', 'label' => 'Anno', 'type' => 'string', 'required' => 'false', 'enum' => null],
    ['identifier' => 'importo', 'label' => 'Importo', 'type' => 'string', 'required' => 'false', 'enum' => null],
];
$riga = function ($anno, $importo) {
    return ['Anno' => $anno, 'Importo' => $importo];
};

try {
    // ------------------------------------------------------------ dataset senza campo identifier
    $attribute = $creaDataset('Test righe identiche', $campiPagamenti);
    $definition = $attribute->content();
    $prefix = $definition->guidPrefix($attribute);
    $hash = OpendataDatasetGuid::hashOf($definition->create(['anno' => '2025', 'importo' => '10'], $attribute)->getData());

    check('senza identifier: hasIdentifierField false', false, $definition->hasIdentifierField());
    check('dataset appena creato e vuoto', 0, $rowsCount($attribute));

    // 1) tre creazioni identiche: tre righe, tre guid diversi
    $creati = [];
    for ($i = 0; $i < 3; $i++) {
        $creati[] = $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '10'], $attribute))->getGuid();
    }
    check('3 create identiche: 3 righe', 3, $rowsCount($attribute));
    check('3 create identiche: guid attesi', [$prefix . $hash, $prefix . $hash . '_2', $prefix . $hash . '_3'], $creati);

    // 2) cancello la seconda, ne creo un'altra: riempie il buco, non sovrascrive
    $definition->deleteDataset($definition->getDataset($prefix . $hash . '_2', $attribute));
    check('dopo delete: 2 righe', 2, $rowsCount($attribute));
    $nuovo = $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '10'], $attribute))->getGuid();
    check('create dopo un buco: riusa il guid libero', $prefix . $hash . '_2', $nuovo);
    check('dopo la create: 3 righe', 3, $rowsCount($attribute));

    // 3) righe diverse non si toccano
    $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '99'], $attribute));
    check('riga diversa: 4 righe', 4, $rowsCount($attribute));

    // 4) la riga e leggibile via API di lettura (stesso storage chain usato da API e tabella)
    $letta = $definition->getDataset($prefix . $hash . '_3', $attribute);
    check('getDataset del terzo guid', '10', $letta->getData('importo'));

    // 5) forme legacy: righe salvate dall'import di settembre con suffisso _1
    $definition->truncate($attribute);
    foreach ([1, 2] as $n) {
        $legacy = $definition->create(['anno' => '2025', 'importo' => '10'], $attribute);
        $legacy->setGuid($prefix . $hash . '_' . $n);
        $legacy->setCreatedAt(time());
        $legacy->setModifiedAt(time());
        $legacy->setCreator(eZUser::currentUserID());
        $db->createDataset($legacy);
    }
    check('legacy: 2 righe _1 e _2', 2, $rowsCount($attribute));
    $dopoLegacy = $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '10'], $attribute))->getGuid();
    check('legacy: la nuova non sovrascrive ne _1 ne _2', $prefix . $hash, $dopoLegacy);
    check('legacy: 3 righe', 3, $rowsCount($attribute));

    // 6) import: dataset vuoto, 3 identiche + 1 diversa => 4 righe
    $definition->truncate($attribute);
    $file = [$riga('2025', '10'), $riga('2025', '10'), $riga('2025', '10'), $riga('2025', '50')];
    (new InMemoryDatasetImporter($file))->import($definition, $attribute);
    check('import su dataset vuoto: 4 righe', 4, $rowsCount($attribute));
    // stesso file di nuovo, senza svuotare: non cambia nulla
    (new InMemoryDatasetImporter($file))->import($definition, $attribute);
    check('stesso file ricaricato: sempre 4 righe', 4, $rowsCount($attribute));
    // file con una riga identica in piu: ne aggiunge una sola
    $fileConPiu = [$riga('2025', '10'), $riga('2025', '10'), $riga('2025', '10'), $riga('2025', '10'), $riga('2025', '50')];
    (new InMemoryDatasetImporter($fileConPiu))->import($definition, $attribute);
    check('file con una identica in piu: 5 righe', 5, $rowsCount($attribute));
    // file con righe nuove (altro trimestre) su dataset popolato
    (new InMemoryDatasetImporter([$riga('2026', '10'), $riga('2026', '10')]))->import($definition, $attribute);
    check('aggiunta di righe identiche tra loro a dataset popolato: 7 righe', 7, $rowsCount($attribute));
    // righe vuote scartate come prima
    (new InMemoryDatasetImporter([$riga('', ''), $riga('2027', '1')]))->import($definition, $attribute);
    check('riga vuota scartata, una nuova: 8 righe', 8, $rowsCount($attribute));

    // 7) righe di un altro utente + "elimina i tuoi dati": nessun doppione
    $definition->truncate($attribute);
    (new InMemoryDatasetImporter($file))->import($definition, $attribute);
    eZDB::instance()->query("UPDATE ocopendatadataset SET creator = 999999 WHERE repository = '"
        . 'dataset-' . $attribute->attribute('contentclass_attribute_identifier') . '-' . $attribute->attribute('contentobject_id') . "'");
    $definition->truncateByCreator(eZUser::currentUserID(), $attribute);
    check('truncateByCreator non tocca le righe di altri', 4, $rowsCount($attribute));
    (new InMemoryDatasetImporter($file))->import($definition, $attribute);
    check('reimport completo con righe di un altro utente: nessun doppione', 4, $rowsCount($attribute));
    // un file con una riga in piu ne aggiunge una sola, anche se le altre sono di un altro utente
    (new InMemoryDatasetImporter($fileConPiu))->import($definition, $attribute);
    check('reimport con una identica in piu: 5 righe', 5, $rowsCount($attribute));

    // 8) Solr (o altro storage) in errore: nessuna riga resta solo nel DB
    $definition->truncate($attribute);
    $storage = new ReflectionProperty('OpendataDatasetDefinition', 'storage');
    $storage->setAccessible(true);
    $originale = $storage->getValue($definition);
    $storage->setValue($definition, new FailingAfterDbStorage());
    $errore = null;
    try {
        $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '10'], $attribute));
    } catch (Exception $e) {
        $errore = $e->getMessage();
    }
    $storage->setValue($definition, $originale);
    check('storage in errore: eccezione propagata', 'Solr non risponde', $errore);
    check('storage in errore: rollback, nessuna riga nel DB', 0, $rowsCount($attribute));
    $definition->createDataset($definition->create(['anno' => '2025', 'importo' => '10'], $attribute));
    check('dopo il rollback si puo creare normalmente', 1, $rowsCount($attribute));

    // 9) concorrenza: 4 processi PHP separati creano 5 righe identiche ciascuno
    $definition->truncate($attribute);
    $processi = [];
    for ($p = 0; $p < 4; $p++) {
        $env = array_merge(getenv(), [
            'IDENTICAL_ROWS_CHILD_ATTRIBUTE' => (string)$attribute->attribute('id'),
            'IDENTICAL_ROWS_CHILD_VERSION' => (string)$attribute->attribute('version'),
        ]);
        $processi[] = proc_open(
            [PHP_BINARY, __FILE__, '-s', 'backend'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $ezRoot,
            $env
        );
        $pipesList[] = $pipes;
    }
    foreach ($processi as $i => $proc) {
        $out = stream_get_contents($pipesList[$i][1]) . stream_get_contents($pipesList[$i][2]);
        $exit = proc_close($proc);
        if ($exit !== 0 || trim($out) !== '') {
            echo "processo figlio $i: uscita $exit\n" . substr($out, 0, 600) . "\n";
        }
    }
    check('4 processi x 5 create identiche in parallelo: 20 righe, nessuna persa', 20, $rowsCount($attribute));
    check('guid tutti distinti', 20, count(array_unique($guids($attribute))));

    // ------------------------------------------------------------ dataset con campo identifier: upsert invariato
    $campiConId = [
        ['identifier' => 'codice', 'label' => 'Codice', 'type' => 'identifier', 'required' => 'false', 'enum' => null],
        ['identifier' => 'importo', 'label' => 'Importo', 'type' => 'string', 'required' => 'false', 'enum' => null],
    ];
    $attributeId = $creaDataset('Test righe con identificativo', $campiConId);
    $definitionId = $attributeId->content();
    check('con identifier: hasIdentifierField true', true, $definitionId->hasIdentifierField());
    $definitionId->createDataset($definitionId->create(['codice' => 'A1', 'importo' => '10'], $attributeId));
    $definitionId->createDataset($definitionId->create(['codice' => 'A1', 'importo' => '20'], $attributeId));
    check('con identifier: stessa chiave = stessa riga (upsert)', 1, $rowsCount($attributeId));
    $guidA1 = $definitionId->generateDatasetGuid($definitionId->create(['codice' => 'A1', 'importo' => 'x'], $attributeId));
    check('con identifier: vince l ultima scrittura', '20', $definitionId->getDataset($guidA1, $attributeId)->getData('importo'));
    $fileId = [['Codice' => 'A1', 'Importo' => '30'], ['Codice' => 'B2', 'Importo' => '40']];
    (new InMemoryDatasetImporter($fileId))->import($definitionId, $attributeId);
    (new InMemoryDatasetImporter($fileId))->import($definitionId, $attributeId);
    check('con identifier: import ripetuto, 2 righe', 2, $rowsCount($attributeId));
    check('con identifier: guid senza suffisso numerico', 0, count(array_filter($guids($attributeId), function ($g) {
        return (bool)preg_match('/_\d+_\d+_[0-9a-f]{32}_\d+$/', $g);
    })));
} finally {
    $ripristina();
}

echo "\n$PASSED controlli ok, $FAILED falliti\n";
$script->shutdown();
exit($FAILED > 0 ? 1 : 0);
