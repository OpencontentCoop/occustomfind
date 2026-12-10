<?php
/**
 * Converte un campo di un dataset esistente in "amount" (importo) o "percentage" (percentuale).
 *
 * DRY-RUN DI DEFAULT: senza --apply non scrive nulla (ne' database, ne' indice, ne' file tranne l'eventuale --report).
 * Mostra quali righe verrebbero accettate nel nuovo formato, con quale valore, e quali verrebbero rifiutate (da
 * correggere prima). Con --apply, e solo se non ci sono righe rifiutate, cambia il tipo del campo nella definizione di
 * ogni lingua, riscrive le righe, salva un backup per il ripristino (--restore) e reindicizza il dataset.
 *
 * Esempi:
 *   php extension/occustomfind/bin/php/convert_dataset_field_type.php -sbackend --object=1573 --field=importo --type=amount
 *   php extension/occustomfind/bin/php/convert_dataset_field_type.php -sbackend --object=1573 --field=importo --type=amount --report=/tmp/importo.csv
 *   php extension/occustomfind/bin/php/convert_dataset_field_type.php -sbackend --object=1573 --field=importo --type=amount --accept-english-decimals --apply
 *   php extension/occustomfind/bin/php/convert_dataset_field_type.php -sbackend --restore=<file di backup>
 */
require 'autoload.php';

$script = eZScript::instance([
    'description' => "Converte un campo di un dataset esistente in importo o percentuale (dry-run di default)\n\n",
    'use-session' => false,
    'use-modules' => true,
    'use-extensions' => true,
]);

$script->startup();

$options = $script->getOptions(
    '[object:][attribute:][field:][type:][apply][restore:][backup-dir:][empty-values:][accept-english-decimals][report:][identify:]',
    '',
    [
        'object' => "ID dell'oggetto che contiene il dataset",
        'attribute' => "Identificatore dell'attributo di tipo dataset (default: l'unico presente nella classe)",
        'field' => 'Identificatore del campo da convertire (per esempio importo)',
        'type' => 'Nuovo tipo del campo: amount oppure percentage',
        'apply' => 'Esegue la conversione. Senza questa opzione e\' un dry-run che non scrive nulla',
        'restore' => 'Ripristina da un file di backup creato da un --apply precedente',
        'backup-dir' => 'Cartella dove salvare il backup (default: var/<vardir>/dataset_conversion_backup)',
        'empty-values' => 'Testi, separati da virgola, da trasformare in campo vuoto (per esempio "n.d.,nd,-")',
        'accept-english-decimals' => 'Solo per amount: legge anche il formato inglese non ambiguo (1000.00, 1550.33, 1,550.33)',
        'report' => 'Percorso di un file CSV con l\'esito di ogni riga',
        'identify' => 'Identificatori dei campi che descrivono la riga nel report, separati da virgola',
    ]
);
$script->initialize();
$script->setUseDebugAccumulators(false);

$cli = eZCLI::instance();

function dsc_fail(eZScript $script, $message, $code = 1)
{
    $script->shutdown($code, $message);
    exit($code);
}

function dsc_write_csv($path, array $analysis, $field)
{
    $handle = fopen($path, 'w');
    if ($handle === false) {
        throw new Exception("Impossibile scrivere il report in $path");
    }
    fputcsv($handle, ['esito', 'id_riga', 'riga', "valore_attuale_$field", 'nuovo_valore', 'motivo', 'cambia_significato', 'oggi_export_anac_pubblica']);
    foreach ($analysis['items'] as $item) {
        fputcsv($handle, [
            $item['status'],
            $item['guid'],
            $item['label'],
            $item['old'],
            $item['new'],
            $item['reason'],
            $item['meaning_changed'] ? 'si' : '',
            $item['legacy'],
        ]);
    }
    fclose($handle);
}

try {
    $user = eZUser::fetchByName('admin');
    if ($user instanceof eZUser) {
        eZUser::setCurrentlyLoggedInUser($user, $user->attribute('contentobject_id'));
    }

    // ------------------------------------------------------------------------------------------ RESTORE
    if ($options['restore']) {
        $file = $options['restore'];
        if (!is_readable($file)) {
            dsc_fail($script, "File di backup non leggibile: $file");
        }
        $backup = json_decode(file_get_contents($file), true);
        if (!is_array($backup) || !isset($backup['object_id'], $backup['repository'], $backup['field'], $backup['attributes'], $backup['rows'])) {
            dsc_fail($script, 'File di backup non valido');
        }

        $cli->warning("Ripristino del campo {$backup['field']} dell'oggetto {$backup['object_id']} da $file");
        $db = eZDB::instance();
        $db->begin();
        try {
            foreach ($backup['attributes'] as $saved) {
                $attribute = eZContentObjectAttribute::fetch((int)$saved['id'], (int)$saved['version']);
                if (!$attribute instanceof eZContentObjectAttribute) {
                    throw new Exception("Attributo {$saved['id']} non trovato");
                }
                $attribute->setAttribute('data_text', $saved['data_text']);
                $attribute->store();
            }
            $restored = 0;
            foreach ($backup['rows'] as $guid => $oldValue) {
                $row = OcOpendataDataset::fetchObject(
                    OcOpendataDataset::definition(),
                    null,
                    ['repository' => $backup['repository'], 'guid' => $guid]
                );
                if (!$row instanceof OcOpendataDataset) {
                    continue;
                }
                $data = (array)json_decode($row->attribute('data'), true);
                if ($oldValue === null) {
                    unset($data[$backup['field']]);
                } else {
                    $data[$backup['field']] = $oldValue;
                }
                $row->setAttribute('data', json_encode($data));
                $row->store();
                $restored++;
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            throw $e;
        }

        $object = eZContentObject::fetch((int)$backup['object_id']);
        OpendataDatasetFieldConversion::clearCaches((int)$backup['object_id']);
        $attributes = OpendataDatasetFieldConversion::findAttributes($object, null);
        $indexed = OpendataDatasetFieldConversion::reindex(reset($attributes));
        $cli->notice("Ripristino completato: $restored righe ripristinate, $indexed righe reindicizzate.");
        $script->shutdown();
        exit(0);
    }

    // ------------------------------------------------------------------------------------------ ANALISI / APPLY
    foreach (['object', 'field', 'type'] as $required) {
        if (!$options[$required]) {
            dsc_fail($script, "Manca l'opzione --$required (vedi --help)");
        }
    }
    $objectId = (int)$options['object'];
    $field = $options['field'];
    $newType = $options['type'];
    if (!OpendataDatasetNumberNormalizer::supports($newType)) {
        dsc_fail($script, "Tipo non valido: $newType (usare amount o percentage)");
    }

    $object = eZContentObject::fetch($objectId);
    if (!$object instanceof eZContentObject) {
        dsc_fail($script, "Oggetto $objectId non trovato");
    }
    $attributes = OpendataDatasetFieldConversion::findAttributes($object, $options['attribute'] ?: null);
    $firstAttribute = reset($attributes);
    $attributeIdentifier = $firstAttribute->attribute('contentclass_attribute_identifier');
    $repositoryIdentifier = OpendataDatasetFieldConversion::repositoryIdentifier($firstAttribute, $objectId);

    // controlli sulla definizione di ogni lingua
    $definitionError = OpendataDatasetFieldConversion::checkDefinitions($attributes, $field, $newType);
    if ($definitionError !== null) {
        dsc_fail($script, $definitionError);
    }

    $cli->output('');
    $cli->output(sprintf(
        "Dataset: oggetto %d \"%s\", attributo %s, campo %s -> %s",
        $objectId,
        $object->attribute('name'),
        $attributeIdentifier,
        $field,
        $newType
    ));
    $typesByLanguage = [];
    foreach ($attributes as $languageCode => $attribute) {
        $typesByLanguage[] = $languageCode . ': ' . OpendataDatasetFieldConversion::currentType($attribute->attribute('data_text'), $field);
    }
    $cli->output('Tipo attuale per lingua -> ' . implode(', ', $typesByLanguage));

    $drafts = $object->versions(true, ['conditions' => ['status' => eZContentObjectVersion::STATUS_DRAFT]]);
    if (is_array($drafts) && count($drafts) > 0) {
        $cli->warning('Attenzione: esistono ' . count($drafts) . ' versioni in bozza. La loro definizione non viene modificata.');
    }

    $rows = OpendataDatasetFieldConversion::loadRows($repositoryIdentifier);
    $analysis = OpendataDatasetFieldConverter::analyze($rows, $field, $newType, [
        'empty_values' => $options['empty-values'] ? explode(',', $options['empty-values']) : [],
        'identify_fields' => $options['identify'] ? array_map('trim', explode(',', $options['identify'])) : [],
        'accept_english_decimals' => (bool)$options['accept-english-decimals'],
    ]);
    $s = $analysis['summary'];

    $cli->output('');
    $cli->output("Righe totali:                        {$s['total']}");
    $cli->output("  gia' nel formato giusto:           {$s['already']}");
    $cli->output("  da convertire:                     {$s['convert']}");
    $cli->output("  vuote (nessuna modifica):          {$s['empty']}");
    $cli->output("  testo trasformato in vuoto:        {$s['emptied']}");
    if ($options['accept-english-decimals']) {
        $cli->output("  di cui lette come formato inglese: {$s['english']}");
    }
    $cli->output("  RIFIUTATE (da correggere):         {$s['rejected']}");
    if ($newType === OpendataDatasetNumberNormalizer::TYPE_AMOUNT) {
        $cli->output("  cambiano significato rispetto all'export ANAC storico: {$s['meaning_changed']}");
    }

    $shown = 0;
    foreach ($analysis['items'] as $item) {
        if ($item['status'] !== OpendataDatasetFieldConverter::STATUS_REJECTED) {
            continue;
        }
        if ($shown === 0) {
            $cli->output('');
            $cli->warning('Righe che NON verrebbero accettate:');
        }
        if ($shown < 50) {
            $cli->output(sprintf(
                "  - %s | %s = %s | %s%s",
                $item['guid'],
                $field,
                json_encode($item['old'], JSON_UNESCAPED_UNICODE),
                $item['label'],
                $item['legacy'] !== null ? " | oggi l'export ANAC pubblica {$item['legacy']}" : ''
            ));
            $cli->output('      ' . $item['reason']);
        }
        $shown++;
    }
    if ($shown > 50) {
        $cli->output('  ... e altre ' . ($shown - 50) . ' (vedi --report)');
    }

    $changed = 0;
    foreach ($analysis['items'] as $item) {
        if (!$item['meaning_changed']) {
            continue;
        }
        if ($changed === 0) {
            $cli->output('');
            $cli->warning("Righe che vengono accettate ma con un valore DIVERSO da quello che l'export ANAC storico pubblicava:");
        }
        if ($changed < 20) {
            $cli->output(sprintf(
                "  - %s | %s = %s -> nuovo %s (export storico: %s) | %s",
                $item['guid'],
                $field,
                json_encode($item['old'], JSON_UNESCAPED_UNICODE),
                $item['new'],
                $item['legacy'],
                $item['label']
            ));
        }
        $changed++;
    }
    if ($changed > 20) {
        $cli->output('  ... e altre ' . ($changed - 20) . ' (vedi --report)');
    }

    $examples = 0;
    foreach ($analysis['items'] as $item) {
        if ($item['status'] === OpendataDatasetFieldConverter::STATUS_CONVERT && !$item['meaning_changed']) {
            if ($examples === 0) {
                $cli->output('');
                $cli->output('Esempi di conversione:');
            }
            $cli->output(sprintf('  %s -> %s', json_encode($item['old'], JSON_UNESCAPED_UNICODE), $item['new']));
            if (++$examples >= 5) {
                break;
            }
        }
    }

    if ($options['report']) {
        dsc_write_csv($options['report'], $analysis, $field);
        $cli->output('');
        $cli->output('Report scritto in ' . $options['report']);
    }

    // ------------------------------------------------------------------------------------------ DRY RUN: finisce qui
    if (!$options['apply']) {
        $cli->output('');
        if ($analysis['can_apply']) {
            $cli->notice('DRY-RUN: nessuna modifica effettuata. Nessuna riga da correggere: aggiungere --apply per convertire.');
            $script->shutdown();
            exit(0);
        }
        $cli->warning("DRY-RUN: nessuna modifica effettuata. Correggere le {$s['rejected']} righe rifiutate (o usare --empty-values per i testi noti) e ripetere.");
        dsc_fail($script, '', 2);
    }

    // ------------------------------------------------------------------------------------------ APPLY
    if (!$analysis['can_apply']) {
        dsc_fail($script, "Conversione NON eseguita: ci sono {$s['rejected']} righe rifiutate. Nessuna modifica effettuata.", 2);
    }

    $updates = OpendataDatasetFieldConverter::updates($analysis);
    if (OpendataDatasetFieldConversion::isAlreadyTyped($attributes, $field, $newType) && empty($updates)) {
        $cli->notice("Niente da fare: il campo $field e' gia' di tipo $newType in tutte le lingue e nessuna riga va riscritta.");
        $script->shutdown();
        exit(0);
    }

    $result = OpendataDatasetFieldConversion::apply(
        $objectId,
        $attributes,
        $repositoryIdentifier,
        $field,
        $newType,
        $rows,
        $analysis,
        $options['backup-dir'] ?: null
    );
    $cli->output('');
    $cli->output("Backup salvato in {$result['backup_file']}");
    $cli->output(sprintf(
        'Definizione aggiornata in %d lingue (%s) e %d righe riscritte.',
        count($result['languages']),
        implode(', ', $result['languages']),
        $result['updated']
    ));
    $cli->output("Reindicizzate {$result['indexed']} righe.");

    if ($result['verified']) {
        $cli->notice("Verifica finale: OK ({$result['total']} righe, nessuna da riscrivere).");
        $cli->output("Per annullare: php extension/occustomfind/bin/php/convert_dataset_field_type.php -s<siteaccess> --restore={$result['backup_file']}");
    } else {
        $cli->error("Verifica finale NON superata: da riscrivere {$result['left']}, rifiutate {$result['rejected']}, indicizzate {$result['indexed']} su {$result['total']}.");
        $cli->output("Per annullare: --restore={$result['backup_file']}");
        dsc_fail($script, '', 1);
    }

    $script->shutdown();
} catch (Exception $e) {
    $errCode = $e->getCode();
    $errCode = $errCode != 0 ? $errCode : 1;
    $script->shutdown($errCode, $e->getMessage());
}
