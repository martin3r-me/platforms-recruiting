<?php

namespace Platform\Recruiting\Services\Vorschuss;

/**
 * SEPA-Sammelüberweisung (pain.001.001.03, Standard der deutschen Banken für den Upload im
 * Online-Banking). Reine Erzeugung ohne Datenbank.
 *
 * Zeichensatz nach SEPA-Regeln: nur lateinische Grundzeichen; Umlaute werden umschrieben
 * (ä → ae, ß → ss), alles andere wird zu Leerzeichen. Namen höchstens 70 Zeichen,
 * Verwendungszweck 140, Kennungen 35.
 */
final class SepaUeberweisung
{
    /**
     * @param array{inhaber:string, iban:string, bic:string} $konto zahlendes Konto
     * @param list<array{id:string, name:string, iban:string, cent:int, zweck:string}> $posten
     */
    public static function xml(string $nachrichtId, \DateTimeInterface $erstellt, \DateTimeInterface $ausfuehrung, array $konto, array $posten): string
    {
        if ($posten === []) {
            throw new \InvalidArgumentException('SEPA-Datei ohne Posten.');
        }
        $summe = array_sum(array_map(fn ($p) => (int) $p['cent'], $posten));
        $anzahl = count($posten);
        $e = fn (string $t) => htmlspecialchars($t, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $x .= '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' . "\n";
        $x .= '<CstmrCdtTrfInitn>' . "\n";
        $x .= '<GrpHdr><MsgId>' . $e(self::kennung($nachrichtId)) . '</MsgId>'
            . '<CreDtTm>' . $erstellt->format('Y-m-d\TH:i:s') . '</CreDtTm>'
            . '<NbOfTxs>' . $anzahl . '</NbOfTxs><CtrlSum>' . self::betrag($summe) . '</CtrlSum>'
            . '<InitgPty><Nm>' . $e(self::text($konto['inhaber'], 70)) . '</Nm></InitgPty></GrpHdr>' . "\n";
        $x .= '<PmtInf><PmtInfId>' . $e(self::kennung($nachrichtId . '-1')) . '</PmtInfId><PmtMtd>TRF</PmtMtd><BtchBookg>true</BtchBookg>'
            . '<NbOfTxs>' . $anzahl . '</NbOfTxs><CtrlSum>' . self::betrag($summe) . '</CtrlSum>'
            . '<PmtTpInf><SvcLvl><Cd>SEPA</Cd></SvcLvl></PmtTpInf>'
            . '<ReqdExctnDt>' . $ausfuehrung->format('Y-m-d') . '</ReqdExctnDt>'
            . '<Dbtr><Nm>' . $e(self::text($konto['inhaber'], 70)) . '</Nm></Dbtr>'
            . '<DbtrAcct><Id><IBAN>' . $e(Iban::normal($konto['iban'])) . '</IBAN></Id></DbtrAcct>'
            . '<DbtrAgt><FinInstnId>' . (($konto['bic'] ?? '') !== '' ? '<BIC>' . $e($konto['bic']) . '</BIC>' : '<Othr><Id>NOTPROVIDED</Id></Othr>') . '</FinInstnId></DbtrAgt>'
            . '<ChrgBr>SLEV</ChrgBr>' . "\n";
        foreach ($posten as $p) {
            $x .= '<CdtTrfTxInf><PmtId><EndToEndId>' . $e(self::kennung($p['id'])) . '</EndToEndId></PmtId>'
                . '<Amt><InstdAmt Ccy="EUR">' . self::betrag((int) $p['cent']) . '</InstdAmt></Amt>'
                . '<Cdtr><Nm>' . $e(self::text($p['name'], 70)) . '</Nm></Cdtr>'
                . '<CdtrAcct><Id><IBAN>' . $e(Iban::normal($p['iban'])) . '</IBAN></Id></CdtrAcct>'
                . '<RmtInf><Ustrd>' . $e(self::text($p['zweck'], 140)) . '</Ustrd></RmtInf></CdtTrfTxInf>' . "\n";
        }
        $x .= '</PmtInf>' . "\n" . '</CstmrCdtTrfInitn>' . "\n" . '</Document>' . "\n";

        return $x;
    }

    /** 1234 → "12.34" */
    public static function betrag(int $cent): string
    {
        return intdiv($cent, 100) . '.' . str_pad((string) ($cent % 100), 2, '0', STR_PAD_LEFT);
    }

    /** SEPA-Zeichensatz: a–z A–Z 0–9 / - ? : ( ) . , ' + Leerzeichen; Umlaute umschrieben. */
    public static function text(string $t, int $max): string
    {
        $t = strtr($t, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', '&' => '+']);
        // Übrige Schriftzeichen in lateinische Grundbuchstaben (Ș → S, é → e, kyrillisch umschrieben),
        // sonst würden Namen von Aushilfen zerstückelt oder leer.
        $t = \Illuminate\Support\Str::ascii($t);
        $t = (string) preg_replace("~[^A-Za-z0-9/\\-?:().,'+ ]~", ' ', $t);
        $t = trim((string) preg_replace('/\s+/', ' ', $t));

        return mb_substr($t, 0, $max);
    }

    /** Kennungen: nur erlaubte Zeichen ohne Leerzeichen, höchstens 35. */
    public static function kennung(string $t): string
    {
        return substr((string) preg_replace("~[^A-Za-z0-9/\\-?:().,'+]~", '', $t), 0, 35);
    }
}
