<?php

/**
 * Conversione di un campo di un dataset esistente in "amount" (importo) o "percentage" (percentuale): accesso a eZ e
 * al database (definizione per lingua, righe, backup, indice Solr).
 *
 * L'analisi dei valori sta in OpendataDatasetFieldConverter (logica pura). Questa classe la usa lo script
 * bin/php/convert_dataset_field_type.php (a mano, con output) e lo step dell'installer (senza output).
 */
class OpendataDatasetFieldConversion
{
    /**
     * Attributi dataset (uno per lingua) della versione corrente dell'oggetto.
     *
     * @param string|null $attributeIdentifier se null, l'unico attributo dataset presente
     * @return eZContentObjectAttribute[] indicizzati per codice lingua
     * @throws Exception
     */
    public static function findAttributes(eZContentObject $object, $attributeIdentifier = null)
    {
        $version = (int)$object->attribute('current_version');
        $found = [];
        foreach ($object->availableLanguages() as $languageCode) {
            foreach ($object->contentObjectAttributes(true, $version, $languageCode) as $attribute) {
                if ($attribute->attribute('data_type_string') !== OpendataDatasetType::DATA_TYPE_STRING) {
                    continue;
                }
                $identifier = $attribute->attribute('contentclass_attribute_identifier');
                if ($attributeIdentifier === null || $attributeIdentifier === $identifier) {
                    $found[$identifier][$languageCode] = $attribute;
                }
            }
        }

        if (empty($found)) {
            $message = $attributeIdentifier === null
                ? "L'oggetto non ha attributi dataset"
                : "L'attributo $attributeIdentifier non esiste o non e' di tipo dataset";
            throw new Exception($message);
        }
        if (count($found) > 1) {
            throw new Exception(
                "L'oggetto ha piu' attributi dataset (" . implode(', ', array_keys($found)) . "): indicare --attribute"
            );
        }

        return array_shift($found);
    }

    public static function repositoryIdentifier(eZContentObjectAttribute $attribute, $objectId)
    {
        return 'dataset-' . $attribute->attribute('contentclass_attribute_identifier') . '-' . (int)$objectId;
    }

    public static function loadRows($repositoryIdentifier)
    {
        $rows = [];
        $offset = 0;
        $limit = 500;
        do {
            $list = OcOpendataDataset::fetchObjectList(
                OcOpendataDataset::definition(),
                null,
                ['repository' => $repositoryIdentifier],
                ['created_at' => 'asc', 'guid' => 'asc'],
                ['offset' => $offset, 'length' => $limit]
            );
            foreach ($list as $row) {
                $rows[$row->attribute('guid')] = (array)json_decode($row->attribute('data'), true);
            }
            $offset += $limit;
        } while (count($list) == $limit);

        return $rows;
    }

    public static function clearCaches($objectId)
    {
        eZContentCacheManager::clearContentCacheIfNeeded($objectId);
        eZCache::clearByTag('content');
        eZCache::clearByID(['rest']);
        if (class_exists('\Opencontent\OpenApi\Loader')) {
            \Opencontent\OpenApi\Loader::instance()->getSchemaBuilder()->clearCache();
        }
    }

    /**
     * Ricrea l'indice Solr del dataset, leggendo la definizione appena salvata.
     *
     * @return int numero di righe indicizzate
     */
    public static function reindex(eZContentObjectAttribute $anyAttribute)
    {
        eZContentObject::clearCache($anyAttribute->attribute('contentobject_id'));
        $fresh = eZContentObjectAttribute::fetch($anyAttribute->attribute('id'), $anyAttribute->attribute('version'));
        $repository = new OpendataDatasetSearchableRepository($fresh);
        $repository->truncate();
        $indexed = 0;
        $offset = 0;
        $length = 50;
        do {
            $items = $repository->fetchSearchableObjectList($length, $offset);
            foreach ($items as $item) {
                // un solo commit alla fine: con un commit per riga un dataset da migliaia di righe impiega minuti
                if (!$repository->index($item, false)) {
                    throw new Exception('Indicizzazione fallita per la riga ' . $item->getGuid());
                }
                $indexed++;
            }
            $offset += $length;
        } while (count($items) == $length);
        OCCustomSearchableSolrResolver::solr()->commit();

        return $indexed;
    }

    /**
     * Cambia il tipo di un campo nella definizione salvata in data_text (resto del JSON invariato).
     */
    public static function changeDefinitionType($dataText, $field, $newType)
    {
        $definition = json_decode($dataText, true);
        if (!is_array($definition) || !isset($definition['fields']) || !is_array($definition['fields'])) {
            throw new Exception('Definizione del dataset non leggibile');
        }
        $changed = false;
        foreach ($definition['fields'] as $index => $definitionField) {
            if (isset($definitionField['identifier']) && $definitionField['identifier'] === $field) {
                $definition['fields'][$index]['type'] = $newType;
                $changed = true;
            }
        }
        if (!$changed) {
            throw new Exception("Il campo $field non esiste nella definizione");
        }

        return json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function currentType($dataText, $field)
    {
        $definition = json_decode($dataText, true);
        if (is_array($definition) && isset($definition['fields']) && is_array($definition['fields'])) {
            foreach ($definition['fields'] as $definitionField) {
                if (isset($definitionField['identifier']) && $definitionField['identifier'] === $field) {
                    return isset($definitionField['type']) ? $definitionField['type'] : null;
                }
            }
        }

        return null;
    }

    /**
     * Controlla che il campo esista in ogni lingua e sia convertibile.
     *
     * @param eZContentObjectAttribute[] $attributes
     * @return string|null il motivo per cui non e' convertibile, null se lo e'
     */
    public static function checkDefinitions(array $attributes, $field, $newType)
    {
        $allowedFrom = ['string', 'textarea', 'identifier', 'number', 'integer', $newType];
        foreach ($attributes as $languageCode => $attribute) {
            $currentType = self::currentType($attribute->attribute('data_text'), $field);
            if ($currentType === null) {
                return "Il campo $field non esiste nella definizione ($languageCode)";
            }
            if (!in_array($currentType, $allowedFrom, true)) {
                return "Il campo $field e' di tipo $currentType ($languageCode): si convertono solo campi di testo o numerici";
            }
        }

        return null;
    }

    /**
     * @param eZContentObjectAttribute[] $attributes
     */
    public static function isAlreadyTyped(array $attributes, $field, $newType)
    {
        foreach ($attributes as $attribute) {
            if (self::currentType($attribute->attribute('data_text'), $field) !== $newType) {
                return false;
            }
        }

        return true;
    }

    /**
     * Esegue la conversione: backup, definizione di ogni lingua, righe (in transazione), cache, indice Solr, verifica.
     * L'analisi deve avere can_apply = true (altrimenti eccezione, nessuna modifica).
     *
     * @param eZContentObjectAttribute[] $attributes
     * @param array $rows righe lette prima dell'analisi (guid => dati)
     * @param array $analysis risultato di OpendataDatasetFieldConverter::analyze()
     * @return array backup_file, languages, updated, indexed, verified, left, rejected, total
     * @throws Exception
     */
    public static function apply(
        $objectId,
        array $attributes,
        $repositoryIdentifier,
        $field,
        $newType,
        array $rows,
        array $analysis,
        $backupDir = null
    ) {
        if (!$analysis['can_apply']) {
            throw new Exception("Conversione NON eseguita: ci sono {$analysis['summary']['rejected']} righe rifiutate. Nessuna modifica effettuata.", 2);
        }

        $updates = OpendataDatasetFieldConverter::updates($analysis);
        $firstAttribute = reset($attributes);

        $backupDir = $backupDir ?: eZSys::varDirectory() . '/dataset_conversion_backup';
        eZDir::mkdir($backupDir, false, true);
        $backupFile = rtrim($backupDir, '/') . '/' . $repositoryIdentifier . '-' . $field . '-' . date('Ymd-His') . '.json';
        $backup = [
            'created_at' => date('c'),
            'object_id' => (int)$objectId,
            'repository' => $repositoryIdentifier,
            'field' => $field,
            'new_type' => $newType,
            'attributes' => [],
            'rows' => [],
        ];
        foreach ($attributes as $languageCode => $attribute) {
            $backup['attributes'][] = [
                'id' => (int)$attribute->attribute('id'),
                'version' => (int)$attribute->attribute('version'),
                'language' => $languageCode,
                'data_text' => $attribute->attribute('data_text'),
            ];
        }
        foreach ($updates as $guid => $newValue) {
            $backup['rows'][$guid] = array_key_exists($field, $rows[$guid]) ? $rows[$guid][$field] : null;
        }
        if (file_put_contents($backupFile, json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            throw new Exception("Impossibile scrivere il backup in $backupFile: conversione NON eseguita");
        }

        $db = eZDB::instance();
        $db->begin();
        try {
            foreach ($attributes as $attribute) {
                $attribute->setAttribute(
                    'data_text',
                    self::changeDefinitionType($attribute->attribute('data_text'), $field, $newType)
                );
                $attribute->store();
            }
            foreach ($updates as $guid => $newValue) {
                $row = OcOpendataDataset::fetchObject(
                    OcOpendataDataset::definition(),
                    null,
                    ['repository' => $repositoryIdentifier, 'guid' => $guid]
                );
                if (!$row instanceof OcOpendataDataset) {
                    throw new Exception("Riga $guid non trovata");
                }
                $data = (array)json_decode($row->attribute('data'), true);
                $data[$field] = $newValue;
                $row->setAttribute('data', json_encode($data));
                $row->store();
            }
            $db->commit();
        } catch (Exception $e) {
            $db->rollback();
            throw new Exception('Conversione annullata, nessuna modifica salvata: ' . $e->getMessage());
        }

        self::clearCaches($objectId);
        $indexed = self::reindex($firstAttribute);

        // verifica finale: rileggo tutto e riclassifico
        $after = OpendataDatasetFieldConverter::analyze(self::loadRows($repositoryIdentifier), $field, $newType);
        $left = count(OpendataDatasetFieldConverter::updates($after));

        return [
            'backup_file' => $backupFile,
            'languages' => array_keys($attributes),
            'updated' => count($updates),
            'indexed' => $indexed,
            'left' => $left,
            'rejected' => $after['summary']['rejected'],
            'total' => $after['summary']['total'],
            'verified' => $after['summary']['rejected'] === 0 && $left === 0 && $indexed === $after['summary']['total'],
        ];
    }
}
