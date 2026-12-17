<?php

namespace Platform\Recruiting\Support;

/**
 * Pflichtangabe „EU-Bürger ja/nein“ im MA-Portal (Sebastian 17.12.2026: „bauen wir es so das es
 * pflicht ist und der mitarbeiter es selbst einstellen kann, hr muss es dann nicht nochmal extra
 * absegnen, und daraus ergeben sich dann die folgeaufgaben“).
 *
 * An der Antwort hängen die Folgeaufgaben: bei „nein“ verlangt ProofTypes::requiredFor() Nationalpass,
 * Aufenthaltstitel und Arbeitsgenehmigung, bei „ja“ nichts. Unbeantwortet verlangte bisher NICHTS —
 * wer „Tunesien“ als Staatsangehörigkeit hatte und hier leer war, galt als vollständig.
 *
 * Gefragt wird nur, solange die Antwort fehlt (siehe RecEmployee::editableFieldGroups): eine gesetzte
 * Antwort — von HR, aus ZAS, aus der Bewerbung oder vom Mitarbeiter selbst — steht nicht mehr im
 * Portal-Formular und ändert dort niemand mehr; sonst ließen sich die Folgeaufgaben mit einem Klick
 * auf „ja“ wieder loswerden. Korrigieren kann HR in der Akte.
 *
 * Dreiwertig wie MainEmployerRequiredGuard: '1'/'0' sind Antworten, null und '' nicht.
 *
 * Pure Funktion auf dem rohen Formularwert (String aus wire:model).
 */
final class EuStatusRequiredGuard
{
    /** Fehlertext oder null, wenn ja oder nein gewählt ist. */
    public static function error(mixed $istEuBuerger): ?string
    {
        if (PortalBoolValue::parse($istEuBuerger) !== null) {
            return null;
        }

        return 'EU-Bürger: bitte Ja oder Nein auswählen — die Angabe ist Pflicht. Es wurde nichts gespeichert.';
    }
}
