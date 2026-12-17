<?php

/**
 * Logica pura (senza kernel eZ) per scegliere il guid delle righe di un dataset senza campo identificativo.
 *
 * Il guid e' "{prefisso}{md5 dei dati}" per la prima riga con quei valori, poi "{...}_2", "{...}_3" per le righe
 * identiche successive. Gli import fatti fino ad ora numerano anche la prima ("_1"): quei guid restano validi
 * e vengono contati come righe della stessa famiglia.
 */
class OpendataDatasetGuid
{
    /**
     * @param array $data
     * @return string
     */
    public static function hashOf(array $data)
    {
        return md5(json_encode($data));
    }

    /**
     * Primo guid libero della famiglia: non sovrascrive mai una riga esistente.
     *
     * @param string $prefix "{contentclassattribute_id}_{contentobject_id}_"
     * @param string $hash
     * @param string[] $existingGuids
     * @return string
     */
    public static function nextFree($prefix, $hash, array $existingGuids)
    {
        $taken = array_flip($existingGuids);
        $guid = $prefix . $hash;
        $n = 2;
        while (isset($taken[$guid])) {
            $guid = $prefix . $hash . '_' . $n;
            $n++;
        }

        return $guid;
    }

    /**
     * Numero di righe gia' presenti con questi valori: guid uguale a "{prefisso}{hash}" o "{prefisso}{hash}_{numero}".
     *
     * @param string $prefix
     * @param string $hash
     * @param string[] $existingGuids
     * @return int
     */
    public static function countRows($prefix, $hash, array $existingGuids)
    {
        $base = $prefix . $hash;
        $pattern = '/^' . preg_quote($base, '/') . '(_\d+)?$/';
        $count = 0;
        foreach ($existingGuids as $guid) {
            if (preg_match($pattern, $guid)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Quali righe di un file vanno create: per ogni hash con n righe nel file ed e righe gia' presenti, le ultime
     * max(0, n - e) occorrenze nell'ordine del file. Ricaricare lo stesso file non crea nulla.
     *
     * @param string $prefix
     * @param array $rowHashes hash di ogni riga del file, nell'ordine del file (le chiavi sono gli indici restituiti)
     * @param string[] $existingGuids
     * @return array indici (chiavi di $rowHashes) delle righe da creare, in ordine crescente
     */
    public static function selectNewRows($prefix, array $rowHashes, array $existingGuids)
    {
        $indexesByHash = [];
        foreach ($rowHashes as $index => $hash) {
            $indexesByHash[$hash][] = $index;
        }

        $selected = [];
        foreach ($indexesByHash as $hash => $indexes) {
            $missing = count($indexes) - self::countRows($prefix, (string)$hash, $existingGuids);
            if ($missing > 0) {
                $selected = array_merge($selected, array_slice($indexes, -$missing));
            }
        }
        sort($selected);

        return $selected;
    }
}
