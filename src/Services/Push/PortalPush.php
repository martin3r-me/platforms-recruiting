<?php

namespace Platform\Recruiting\Services\Push;

/**
 * Push ans Mitarbeiter-Portal (Spec Jobs anbieten 6.7, Markus 13.11.2026).
 * Ausloeser: Portal-Wellen und (seit 10.12.2026) die Hinweise, zu denen auch eine WhatsApp rausgeht
 * (PortalPushHinweis). Ein Fehler hier darf nie den Aufrufer abbrechen — der faengt ab.
 */
interface PortalPush
{
    /** Gibt es einen Push-Dienst (Schluessel vorhanden)? Sonst kein Einschalt-Knopf im Portal. */
    public function aktiv(): bool;

    /**
     * „Neue Einsätze für dich“ an alle Abos dieser Personen.
     *
     * @param list<int> $employeeIds
     */
    public function neueAngebote(array $employeeIds): void;

    /**
     * Allgemeiner Hinweis „im Portal gibt es etwas für dich“ (Sebastian 10.12.2026) — zusätzlich zur WhatsApp
     * des jeweiligen Anlasses. $art ist eine der SendPortalPush::HINWEIS_ARTEN; eine unbekannte Art sendet nichts.
     *
     * @param list<int> $employeeIds
     */
    public function hinweis(array $employeeIds, string $art): void;

    /** Probe-Benachrichtigung direkt nach dem Einschalten. */
    public function probe(int $employeeId): void;
}
