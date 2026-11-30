<?php

namespace Platform\Recruiting\Livewire\Einstellungen;

use Livewire\Attributes\Url;
use Livewire\Component;
use Platform\Recruiting\Services\Zas\Dispo\DispoAccess;

/**
 * Ein Ort für alle Einstellungen (Sebastian 30.11.2026: „allgemein einen punkt einstellungen und dort dann
 * unterteilt“): Bewerbung, Disposition, Mitarbeiter, Zugriffe. Die Reiter binden die bestehenden
 * Einstellungs-Komponenten ein — gespeichert wird unverändert unter denselben Schlüsseln.
 * Eventzugang und Schulungskonten: Routen-Sperre (nicht freigeschaltet) und 403 hier.
 */
class Index extends Component
{
    public const REITER = [
        'bewerbung'   => 'Bewerbung',
        'disposition' => 'Disposition',
        'mitarbeiter' => 'Mitarbeiter',
        'zugriffe'    => 'Zugriffe',
    ];

    #[Url]
    public string $tab = 'bewerbung';

    /** Der angemeldete Nutzer; eigene Methode, damit Tests ohne Auth-System einen Nutzer setzen können. */
    protected function nutzer(): mixed
    {
        return auth()->user();
    }

    public function mount(): void
    {
        $nutzer = $this->nutzer();
        if ($nutzer === null || DispoAccess::eventOnly($nutzer) || DispoAccess::trainingLeader($nutzer)) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
        }
        $this->tab = self::reiter($this->tab);
    }

    public static function reiter(mixed $roh): string
    {
        return is_string($roh) && array_key_exists($roh, self::REITER) ? $roh : 'bewerbung';
    }

    public function wechseln(string $tab): void
    {
        $this->tab = self::reiter($tab);
    }

    public function render()
    {
        return view('recruiting::livewire.einstellungen.index')->layout('platform::layouts.app');
    }
}
