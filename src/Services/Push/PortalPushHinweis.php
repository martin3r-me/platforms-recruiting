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
 * Wirft NIE: die WhatsApp ist an dieser Stelle schon raus; ein Fehler hier duerfte den Versand nicht
 * nachtraeglich als gescheitert melden (sonst wuerde er wiederholt und kaeme doppelt an).
 */
final class PortalPushHinweis
{
    public static function fuer(int $employeeId, string $art): void
    {
        if ($employeeId <= 0) {
            return;
        }
        try {
            $c = Container::getInstance();
            // Ohne Bindung (handgebauter Container im Test) gibt es keinen Push-Dienst.
            if (!$c->bound(PortalPush::class)) {
                return;
            }
            $c->make(PortalPush::class)->hinweis([$employeeId], $art);
        } catch (\Throwable $e) {
            try {
                Log::warning('recruiting.portal_push.hinweis_fehlgeschlagen', ['employee_id' => $employeeId, 'art' => $art, 'fehler' => $e->getMessage()]);
            } catch (\Throwable) {
            }
        }
    }
}
