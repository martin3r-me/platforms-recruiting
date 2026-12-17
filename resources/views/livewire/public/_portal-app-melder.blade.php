{{--
    Portal als App (Check-in-Nachbesserungen 12/2026, Baustein D): meldet dem Server einmal je Laden,
    dass das Portal als App laeuft, und wie es um die Benachrichtigungen steht. Aus dem Browser wird
    NICHTS gemeldet — sonst stuende nach jedem WhatsApp-Link ein falscher Stand da.
    Immer im angemeldeten Portal eingebunden (auch bei Schalter aus): so kennt die Uebersicht in den
    Einstellungen den Stand, bevor die Pflicht eingeschaltet wird. Objekt im x-data selbst, weil das
    Markup per Livewire-Morph kommt (wie bei der App-Karte).
--}}
<div x-cloak style="display:none" x-data="{
        init() {
            var alsApp = false;
            try { alsApp = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true; } catch (e) {}
            if (!alsApp) { return; }
            var push = '';
            try {
                if ('Notification' in window) {
                    push = Notification.permission === 'granted' ? 'an' : (Notification.permission === 'denied' ? 'abgelehnt' : 'offen');
                }
            } catch (e) {}
            try { this.$wire.appStand(true, push); } catch (e) {}
            try {
                window.addEventListener('rg-push-stand', (e) => {
                    var s = e && e.detail;
                    if (s === 'an' || s === 'abgelehnt') { try { this.$wire.appStand(true, s); } catch (x) {} }
                });
            } catch (e) {}
        }
     }"></div>
