<?php

namespace Platform\Recruiting\Services\Comms;

/** Eine Zeile der neuen Kommunikations-Liste. Reines DTO. */
final class InboxRow
{
    public function __construct(
        public readonly int $threadId,
        /** 'applicant' | 'employee' | 'unassigned' */
        public readonly string $subjectType,
        public readonly ?int $subjectId,
        public readonly ?string $url,
        /** Name, ersatzweise die Telefonnummer. */
        public readonly string $title,
        public readonly ?string $firstName,
        public readonly ?string $preview,
        public readonly ?string $phone,
        public readonly ?int $ownerUserId,
        public readonly bool $isUnread,
        /** Ampel der Liste — bei gelesenen Chats immer LEVEL_NONE. */
        public readonly ConversationEscalation $escalation,
        /** Rohe Fenster-Rechnung, auch fuer gelesene — fuer den Chat-Kopf. */
        public readonly ?ConversationEscalation $window = null,
        /** Etikett fuer fremde Kontexte, z.B. 'hcm_onboarding'. */
        public readonly ?string $contextLabel = null,
        /** Anzahl weiterer Threads derselben Person (0 = keiner). */
        public readonly int $siblingCount = 0,
        /** Unix-TS der letzten Nachricht (Eingang oder Ausgang, je spaeter). */
        public readonly ?int $lastMessageAt = null,
        /** Beschriftung fuer $url — 'Bewerberakte' oder 'MA-Akte'. */
        public readonly ?string $urlLabel = null,
        /**
         * Zweiter Link, wenn eine Person beide Akten hat: beim Mitarbeiter
         * fuehrt er auf die urspruengliche Bewerbung. Sonst null.
         */
        public readonly ?string $secondaryUrl = null,
        public readonly ?string $secondaryLabel = null,
        /** Thema der Themen-Auswahl: 'dispo' | 'lohn' | 'hr' | null (keins gewaehlt). */
        public readonly ?string $topic = null,
        /** Chip-Text: 'Lohn', 'HR', 'Dispo → Köln' (ohne bekannte Filiale nur 'Dispo'). */
        public readonly ?string $topicLabel = null,
        /** Vermerk zum Weg danach: 'Akte unvollständig · Hinweis gesendet' | 'Login-Hinweis gesendet' | null. */
        public readonly ?string $topicNote = null,
        /**
         * „Offen lassen“-Marker: ['by' => Name|null, 'at' => Unix-TS] oder null.
         * Geloest nur ueber „Erledigt“, nie durch eine Antwort.
         */
        public readonly ?array $followup = null,
        /**
         * Aktiver Mitarbeiter hinter dem Chat: beim Mitarbeiter-Chat er selbst,
         * beim Bewerber-Chat die aktive Anstellung zu dieser Bewerbung (die
         * juengste, wie bei der Akten-Ampel). null = (noch) kein Mitarbeiter.
         * Der Chat bleibt dabei an der Bewerbung haengen — das hier steuert nur
         * die Anzeige (Sebastian 21.12.2026).
         */
        public readonly ?int $employeeId = null,
    ) {}
}
