<?php

/**
 * Controllo dei valori dei campi dataset di tipo "date" e "datetime".
 *
 * Il dato resta salvato cosi' come arriva (stringa nel formato del campo): qui si verifica solo che sia una data che
 * esiste davvero. Senza questo controllo l'import (CSV, Google Sheet) e l'API accettavano "31/02/2025", che
 * l'indicizzazione poi leggeva come 3 marzo; nel form il controllo lo fa solo il calendario del browser.
 *
 * Il formato e' quello PHP (l'utente lo scrive in sintassi MomentJS, la conversione la fa il chiamante con
 * OCCustomSearchableField::convertMomentFormatToPhp()). Si rifiuta tutto cio' che PHP segnala come errore o come
 * avviso: testo, dati in coda, mese 13, ora 25, e le date normalizzate in silenzio (31 febbraio, 31 aprile).
 *
 * Logica pura, senza kernel eZ.
 */
class OpendataDatasetDateValidator
{
    /**
     * @param string $value valore da controllare
     * @param string $phpFormat formato PHP (es. "d/m/Y")
     * @param string|null $displayFormat formato come lo conosce il redattore (es. "DD/MM/YYYY"), solo per il messaggio
     * @throws InvalidArgumentException se la data non esiste o non rispetta il formato
     */
    public static function validate($value, $phpFormat, $displayFormat = null)
    {
        $value = trim((string)$value);
        $date = \DateTime::createFromFormat($phpFormat, $value);
        $errors = \DateTime::getLastErrors();
        $errorCount = !empty($errors) ? (int)$errors['error_count'] : 0;
        $warningCount = !empty($errors) ? (int)$errors['warning_count'] : 0;

        // "Y" accetta anche un anno a due cifre ("05/03/25" sarebbe l'anno 25): troppo facile da sbagliare
        $yearTooShort = $date instanceof \DateTime && strpos($phpFormat, 'Y') !== false && (int)$date->format('Y') < 1000;

        if ($date instanceof \DateTime && $errorCount === 0 && $warningCount === 0 && !$yearTooShort) {
            return;
        }

        // Il testo ha la forma giusta ma il giorno, il mese o l'ora non esistono (31/02, mese 13, ora 25):
        // PHP lo segnala come avviso, non come errore. Il redattore deve sapere che e' il dato a essere sbagliato.
        if ($date instanceof \DateTime && $errorCount === 0 && $warningCount > 0) {
            throw new InvalidArgumentException(
                "\"$value\" non esiste nel calendario: controlla giorno, mese e ora"
            );
        }

        $example = (new \DateTime('2025-03-15 09:30'))->format($phpFormat);
        throw new InvalidArgumentException(
            "\"$value\" non è nel formato richiesto" . ($displayFormat ? " ($displayFormat)" : '')
            . ", per esempio $example"
        );
    }
}
