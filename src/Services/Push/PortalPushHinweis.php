<?php

namespace Platform\Recruiting\Services\Push;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * Benachrichtigung ZUSAETZLICH zur WhatsApp (Sebastian 10.12.2026: bei Aenderungen am Einsatz, neuen
 * Dokumenten, fehlenden oder ablaufenden Angaben).
 *
 * Aufgerufen von den Sendern genau an der Stelle, an der die WhatsApp erfolgreich rausging — so gelten
 * fuer die Benachrichtigung dieselben Regeln wie fuer die WhatsApp (wer, wann, wie oft), und sie ersetzt
 * sie nie. Wer Benachrichtigungen nicht eingeschaltet hat, bekommt nichts (SendPortalPush sucht die Abos).
 *
 * Ausnahme Dokumente/Infos (Sebastian 10.12.2026): nimmt HR beim Bereitstellen den Haken „WhatsApp-Hinweis
 * senden“ heraus (oder braucht das Dokument keine WhatsApp), kommt NUR die Benachrichtigung — DokumentService.
 *
 * Wirft NIE: die WhatsApp ist an dieser Stelle schon raus; ein Fehler hier duerfte den Versand nicht
 * nachtraeglich als gescheitert melden (sonst wuerde er wiederholt und kaeme doppelt an).
 */
final class PortalPushHinweis
{
    public static function fuer(int $employeeId, string $art): void
    {
        self::fuerViele([$employeeId], $art);
    }

    /**
     * Mehrere Empfaenger in EINEM Auftrag (z. B. ein Dokument an alle Eingebuchten).
     *
     * @param list<int> $employeeIds
     */
    public static function fuerViele(array $employeeIds, string $art): void
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds), fn (int $id) => $id > 0)));
        if ($employeeIds === []) {
            return;
        }
        $employeeId = $employeeIds[0];
        try {
            $c = Container::getInstance();
            // Ohne Bindung (handgebauter Container im Test) gibt es keinen Push-Dienst.
            if (!$c->bound(PortalPush::class)) {
                return;
            }
            $c->make(PortalPush::class)->hinweis($employeeIds, $art);
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal_push.hinweis_fehlgeschlagen', ['employee_id' => $employeeId, 'anzahl' => count($employeeIds), 'art' => $art, 'fehler' => $e->getMessage()]);
            } catch (\Throwable) {
            }
        }
    }
}
