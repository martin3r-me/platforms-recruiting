<?php

namespace Platform\Recruiting\Support;

/**
 * Die Felder, die dem MENSCHEN gehoeren und deshalb auf allen Akten (RG, MA)
 * gleich sein muessen (Spec 2026-10-09 §2.1). EINE Liste — Spiegel und
 * Pruefkommando lesen nur hier.
 *
 * Kundenentscheidung Markus 12.10.2026: Steuerklasse, Haupt-/Nebenarbeitgeber
 * und Krankenkasse sind keine Personenfelder mehr (siehe JE_GESELLSCHAFT).
 *
 * Abgleich mit ZAS (Clara 03.12.2026): dort NICHT zwischen den Akten
 * verknuepft sind Gesellschaft/Filiale/Kostenstelle, Personalnummer,
 * Eintritt/Austritt/Befristet bis, Vertragsdatum/Vertrag zurueck, Auswahl
 * Zeit (Anstellungsart), Status, Haupt-/Nebenarbeitgeber, Steuerklasse,
 * Personengruppe/Vertrag/ANUe/Beitragsgruppenschluessel, Krankenkasse,
 * Soll-/Maximalstunden, Tage erlaubt, Lohn/Lohnzuschlag/Faktor
 * Urlaubsabgeltung. Keines davon darf in SPIEGELN stehen. "Krankenkasse"
 * ist in ZAS die Meldestelle der Anstellung (Minijob = Knappschaft), die
 * persoenliche Kasse heisst dort "Krankenkasse real" — dafuer haben wir
 * noch kein eigenes Feld.
 */
final class PersonenFelder
{
    public const SPIEGELN = [
        'first_name', 'last_name', 'birth_name', 'birth_date', 'birth_place', 'gender',
        'email',
        'street', 'house_number', 'zip', 'city', 'country_code', 'birth_country', 'nationality', 'is_eu_citizen',
        'identity_card_number', 'identity_card_valid_until', 'drivers_license_class',
        'marital_status', 'number_of_children', 'religion', 'employment_type',
        'iban', 'bic', 'bank_institute', 'account_holder',
        'steuer_id', 'sozialversicherungsnummer',
        // Spec 2026-10-22 §4 (Sebastian 21.10.): Ersthelfer gehoert dem
        // Menschen, nicht der Gesellschaft. Der Schein laeuft als Nachweis
        // (ProofWriter spiegelt die Altspalte schon selbst).
        'is_first_aider', 'first_aider_valid_until',
        // Clara 03.12.2026 (Fall Konde): in ZAS ist zwischen den Akten alles
        // verknuepft, was nicht ausdruecklich je Gesellschaft gilt. Die
        // Erstbescheinigung nach Infektionsschutzgesetz gehoert dem Menschen.
        // (Die Datei dazu spiegelt der Nachweis-Weg, nicht diese Liste.)
        //
        // BEWUSST NICHT hier: infection_protection_instructed_at und
        // infection_protection_valid_until (IfSG-Belehrung). Eine leere
        // Spalte heisst dort nicht "kein Wert": der ZAS-Export rechnet dann
        // aus dem unterschriebenen IfSG-Vertrag DIESER Akte
        // (ZasEmployeeFieldResolver). Ein gespiegeltes aelteres Datum wuerde
        // diesen Rueckfall dauerhaft verdecken (Review 03.12.2026).
        'has_infection_protection_certificate', 'infection_protection_first_issued_at',
        // "Krankenkasse real" (Clara 03.12., Olaf 04.12.2026: Spalte KKreal):
        // die Kasse des Menschen. health_insurance ("Krankenkasse", die
        // Meldestelle der Anstellung) bleibt in JE_GESELLSCHAFT.
        'health_insurance_real',
    ];

    public const DATUM = [
        'birth_date', 'identity_card_valid_until', 'first_aider_valid_until',
        'infection_protection_first_issued_at',
    ];
    public const BOOL  = ['is_main_employer', 'is_eu_citizen', 'is_first_aider', 'has_infection_protection_certificate'];

    /**
     * Gespiegelte Felder, die selbst in keiner Export-Spalte stehen: ZAS
     * bekommt "InfekBeschVorhanden" aus dem Datum der Erstbescheinigung
     * abgeleitet, nicht aus dem Haken. Aendert sich an der Schwester NUR so
     * ein Feld, bekommt sie keinen Export-Marker — die Zeile truege nichts
     * Neues, koennte aber ein von ZAS geliefertes "Ja" ohne Datum als "Nein"
     * zurueckschicken (Review 03.12.2026).
     */
    public const OHNE_EIGENE_EXPORTSPALTE = ['has_infection_protection_certificate'];

    /**
     * Gespiegelte Felder, deren Aenderung der Schwester-Akte KEINEN
     * Export-Marker gibt. Neben OHNE_EIGENE_EXPORTSPALTE auch "Krankenkasse
     * real": ZAS verknuepft das Feld selbst, die geaenderte bzw. gelieferte
     * Akte reicht. Ein Marker schickte die ganze Schwester-Zeile zurueck —
     * bei der ersten Lieferung mit KKreal waeren das rund 350 Zeilen gewesen,
     * und die noch folgende Zeile der Schwester in derselben Datei waere
     * durch den offenen Marker gesperrt worden (Review 04.12.2026).
     */
    public const SPIEGEL_OHNE_MARKER = [...self::OHNE_EIGENE_EXPORTSPALTE, 'health_insurance_real'];

    /**
     * Felder, die an der ANSTELLUNG haengen, nicht am Menschen: sie werden
     * nie gespiegelt und im Personendaten-Abgleich nie als Abweichung
     * gemeldet.
     *
     * Historie: bis 12.10.2026 standen tax_class, is_main_employer und
     * other_employer in SPIEGELN und liessen sich nur ueber den Team-Schalter
     * tax_class_per_company herausnehmen (Review I1, Ruling 09.10.).
     *
     * Kundenentscheidung Markus 12.10.2026 (E7/E8): Steuerklasse und
     * Haupt-/Nebenarbeitgeber sind je Gesellschaft verschieden — „wenn 1
     * vergeben, dann die zweite Karte 6", „nicht den gleichen Status 2 x
     * vergeben". Die Krankenkasse ebenso (Generalprobe 13.10.: der
     * MA-Minijob laeuft ueber die Knappschaft/Minijob-Zentrale). Der Schalter
     * ist damit entfallen; was zwischen den Anstellungen gilt, regelt
     * AnstellungsRegeln (eine Stelle), nicht der Spiegel.
     */
    public const JE_GESELLSCHAFT = ['tax_class', 'is_main_employer', 'other_employer', 'health_insurance'];

    /**
     * Felder, die bei offenem Export-Marker eine ZAS-Lieferung nicht
     * ueberschreiben darf (ZasInboundEmployeeImporter, Review C1). Die
     * Gesellschaftsfelder gehoeren weiter dazu: eine eigene Aenderung (auch
     * die Folgeaenderung aus AnstellungsRegeln) ist auf dem Weg zu ZAS, die
     * Lieferung traegt den alten Stand. Seit 12.10.2026 als eigene Liste,
     * damit das Herausnehmen aus SPIEGELN diesen Schutz nicht still abbaut.
     */
    public const MARKER_GESCHUETZT = [
        ...self::SPIEGELN,
        ...self::JE_GESELLSCHAFT,
        // Gueltig-bis der Nachweise (Fall Konde, 02.12.2026): HR traegt die
        // Verlaengerung ein, der Marker steht — kommt vor dem Abruf noch eine
        // ZAS-Lieferung mit dem alten Datum, darf sie die Verlaengerung nicht
        // zuruecksetzen. (Ausweis und Ersthelfer stehen schon in SPIEGELN.)
        'residence_permit_valid_until', 'work_permit_valid_until', 'school_certificate_valid_until',
    ];

    /**
     * Personenfelder fuer ein Team. Seit 12.10.2026 (Kundenentscheidung
     * Markus, E7/E8) ohne Team-Abhaengigkeit: der Schalter
     * tax_class_per_company ist entfallen, die Gesellschaftsfelder stehen gar
     * nicht mehr in SPIEGELN. Signatur bleibt, damit die Aufrufer (Spiegel,
     * Abgleich) unveraendert lesen; es wird keine Einstellung mehr gelesen.
     *
     * @param  list<string>|null $nurFuer
     * @return list<string>
     */
    public static function fuerTeam(?int $teamId, ?array $nurFuer = null): array
    {
        return $nurFuer === null ? self::SPIEGELN : array_values(array_intersect(self::SPIEGELN, $nurFuer));
    }

    /** Vergleichsform: leer = null, Datum ohne Uhrzeit, Bool als '1'/'0'. */
    public static function normalisiere(string $feld, mixed $wert): ?string
    {
        if ($wert === null) {
            return null;
        }
        if ($wert instanceof \DateTimeInterface) {
            return $wert->format('Y-m-d');
        }
        if (in_array($feld, self::BOOL, true)) {
            return ((bool) (is_string($wert) ? trim($wert) : $wert)) ? '1' : '0';
        }
        $text = trim((string) $wert);
        if ($text === '') {
            return null;
        }

        return in_array($feld, self::DATUM, true) ? substr($text, 0, 10) : $text;
    }
}
