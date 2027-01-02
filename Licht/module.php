<?php

declare(strict_types=1);

/**
 * Eine Instanz steuert eine Lampengruppe: Tasten schalten sie um, LEDs zeigen
 * ihren Zustand, Präsenzmelder oder Nachlauf schalten sie aus.
 * Der Zustand kommt immer aus den Status-Variablen, nie aus den Befehlsinstanzen.
 *
 * Lampen mit "Dimmen" gehen mit ihrem Startwert an, bis die Dimmgruppe gedimmt hat, danach mit deren
 * Helligkeit. Jede Lampe hat eine eigene Helligkeit von 1 bis 100 %, umgerechnet auf den Bereich von der
 * dunkelsten zur hellsten Stufe, auch wenn sie umgekehrt läuft.
 */
class Licht extends IPSModule
{
    private const LED_GRUEN = 3;
    private const LED_ROT = 2;
    private const STATUS_FEHLER = 201;
    private const BEFEHL_SPERRE_S = 5;      // so lange zählt eine Statusänderung als eigene
    private const START_WARTEN_MS = 300000; // so lange wartet das Modul nach dem Start auf den Anstoß von außen
    private const START_STREUUNG_MS = 60000; // ohne Anstoß: zufällig verteilt, damit nicht alle Instanzen zugleich starten
    private const ANTWORT_WARTEN_MS = 5000; // Zeit für die Antworten auf die Leseanfragen
    private const HELLSTART_MS = 2000;      // so lange bleibt eine Lampe mit "Hell starten" auf der hellsten Stufe

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Lampen', '[]');
        $this->RegisterPropertyString('Tasten', '[]');
        $this->RegisterPropertyString('LedsMdt', '[]');
        $this->RegisterPropertyString('LedsJung', '[]');
        $this->RegisterPropertyString('Melder', '[]');
        $this->RegisterPropertyInteger('Nachlauf', 0);
        $this->RegisterPropertyInteger('HelligkeitID', 0);

        $this->RegisterTimer('Nachlauf', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'NachlaufAbgelaufen\', 0);');
        $this->RegisterTimer('Start', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'StartSchritt\', 0);');

        $this->RegisterTimer('Hellstart', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'HellstartVorbei\', 0);');

        $this->RegisterVariableBoolean('Licht', 'Licht', [
            'PRESENTATION'   => VARIABLE_PRESENTATION_SWITCH,
            'USE_ICON_FALSE' => true,
            'ICON_TRUE'      => 'lightbulb-on',
            'ICON_FALSE'     => 'lightbulb',
            'GLOW_COLOR'     => 0xFFC766,
            'GLOW_INTENSITY' => 50,
            'USAGE_TYPE'     => 0
        ], 1);
        $this->RegisterVariableString('Grund', 'Grund', '', 2);
        $this->EnableAction('Licht');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $sender => $nachrichten) {
            foreach ($nachrichten as $nachricht) {
                $this->UnregisterMessage($sender, $nachricht);
            }
        }
        foreach ($this->GetReferenceList() as $referenz) {
            $this->UnregisterReference($referenz);
        }
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->Einrichten();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELMESSAGE) {
            if ($Data[0] == KR_READY) {
                $this->Einrichten();
                $this->SetBuffer('StartSchritt', 'Lesen');
                $this->SetTimerInterval('Start', self::START_WARTEN_MS + random_int(0, self::START_STREUUNG_MS));
            }
            return;
        }
        if ($Message != VM_UPDATE) {
            return;
        }

        foreach ($this->Liste('Tasten') as $taste) {
            if ($taste['VariableID'] == $SenderID) {
                $this->Umschalten($taste['Name']);
                return;
            }
        }
        if (!$Data[1]) {
            return; // Status und Melder zählen nur, wenn sich der Wert geändert hat
        }
        foreach ($this->Liste('Lampen') as $lampe) {
            if ($lampe['StatusID'] == $SenderID) {
                $this->StatusGeaendert((bool) $Data[0]);
                return;
            }
        }
        foreach ($this->Liste('Melder') as $melder) {
            if ($melder['VariableID'] == $SenderID) {
                $this->MelderGeaendert();
                return;
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Licht':
                $this->Schalten((bool) $Value, ($Value ? 'An' : 'Aus') . ': App');
                break;
            case 'NachlaufAbgelaufen':
                $this->SetTimerInterval('Nachlauf', 0);
                if ($this->IstAn()) {
                    $this->Schalten(false, 'Aus: Nachlauf ' . $this->ReadPropertyInteger('Nachlauf') . ' s');
                }
                break;
            case 'HellstartVorbei':
                $this->HellstartVorbei();
                break;
            case 'Startzustand':
                $this->Startzustand();
                break;
            case 'StartSchritt':
                $this->StartSchritt();
                break;
            default:
                throw new Exception('Unbekannter Ident: ' . $Ident);
        }
    }

    /**
     * Lichtstimmung: schaltet die Lampen mit "Stimmung" ein und die anderen aus.
     * Erst ein, dann aus, damit die Gruppe dazwischen nicht als aus gilt.
     */
    public function Stimmung(string $Grund): void
    {
        if ($this->GetStatus() != IS_ACTIVE) {
            return;
        }
        $this->SetBuffer('Befehl', (string) time());
        $this->SetValue('Grund', $Grund);
        $lampen = $this->Liste('Lampen');
        foreach ($lampen as $lampe) {
            if (($lampe['Stimmung'] ?? false) && !GetValueBoolean($lampe['StatusID'])) {
                $this->Einschalten($lampe);
            }
        }
        foreach ($lampen as $lampe) {
            if (!($lampe['Stimmung'] ?? false)) {
                $this->SchreibeSchalten($lampe, false);
            }
        }
    }

    /**
     * Für die Dimmgruppe: macht jede Lampe, die an ist, von ihrer eigenen Helligkeit aus heller oder dunkler.
     */
    public function Dimmen(int $Schritt): void
    {
        foreach ($this->Dimmbare(true) as $lampe) {
            $this->Stellen($lampe, $this->Helligkeit($lampe) + $Schritt);
        }
    }

    /**
     * Für die Dimmgruppe: stellt alle Lampen, die an sind, auf dieselbe Helligkeit.
     */
    public function HelligkeitSetzen(int $Helligkeit): void
    {
        foreach ($this->Dimmbare(true) as $lampe) {
            $this->Stellen($lampe, $Helligkeit);
        }
    }

    /**
     * Für die Dimmgruppe: Helligkeit der hellsten Lampe, die an ist, sonst 0.
     */
    public function Hellste(): int
    {
        return max([0, ...array_map(fn (array $lampe): int => $this->Helligkeit($lampe), $this->Dimmbare(true))]);
    }

    /**
     * Für die Dimmgruppe: Ein getrennter Dimmer bekommt seinen Wert schon bei ausgeschalteter Lampe,
     * dann geht sie gleich richtig an. Bei den anderen würde der Dimmwert die Lampe einschalten.
     */
    public function Vorbereiten(): void
    {
        foreach ($this->Dimmbare(false) as $lampe) {
            $wert = $this->Dimmwert($lampe, $this->Einschaltwert($lampe));
            if (($lampe['Getrennt'] ?? false) && GetValue($this->WertVariable($lampe['DimmenID'])) != $wert) {
                $this->SchreibeDimmen($lampe, $wert);
            }
        }
    }

    private function Einrichten(): void
    {
        $lampen = $this->Liste('Lampen');
        if (count($lampen) == 0) {
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        $fehler = $this->Pruefen();
        if ($fehler != '') {
            $this->LogMessage($fehler, KL_ERROR);
            $this->SetStatus(self::STATUS_FEHLER);
            return;
        }

        foreach ($lampen as $lampe) {
            $this->RegisterMessage($lampe['StatusID'], VM_UPDATE);
            $this->RegisterReference($lampe['StatusID']);
            $this->RegisterReference($lampe['SchaltenID']);
            if ($this->Dimmbar($lampe)) {
                $this->RegisterReference($lampe['DimmenID']);
            }
        }
        $helligkeit = $this->ReadPropertyInteger('HelligkeitID');
        if ($helligkeit > 0) {
            $this->RegisterReference($helligkeit);
        }
        foreach ($this->Liste('Tasten') as $taste) {
            $this->RegisterMessage($taste['VariableID'], VM_UPDATE);
            $this->RegisterReference($taste['VariableID']);
        }
        foreach ($this->Liste('Melder') as $melder) {
            $this->RegisterMessage($melder['VariableID'], VM_UPDATE);
            $this->RegisterReference($melder['VariableID']);
        }
        foreach ($this->Liste('LedsMdt') as $led) {
            $this->RegisterReference($led['InstanceID']);
        }
        foreach ($this->Liste('LedsJung') as $led) {
            if (($led['RotID'] ?? 0) > 0) {
                $this->RegisterReference($led['RotID']);
            }
            $this->RegisterReference($led['GruenID']);
        }

        $this->SetStatus(IS_ACTIVE);
        $this->ZustandZeigen();
        $this->NachlaufStarten();
    }

    private function Pruefen(): string
    {
        $falsch = [];
        foreach ($this->Liste('Lampen') as $lampe) {
            if (!IPS_InstanceExists($lampe['SchaltenID'])) {
                $falsch[] = 'Lampe Schalten ' . $lampe['SchaltenID'];
            }
            if (!IPS_VariableExists($lampe['StatusID'])) {
                $falsch[] = 'Lampe Status ' . $lampe['StatusID'];
            }
            if ($this->Dimmbar($lampe) && $this->WertVariable($lampe['DimmenID']) == 0) {
                $falsch[] = 'Lampe Dimmen ' . $lampe['DimmenID'];
            }
        }
        $helligkeit = $this->ReadPropertyInteger('HelligkeitID');
        if ($helligkeit > 0 && !IPS_VariableExists($helligkeit)) {
            $falsch[] = 'Helligkeit ' . $helligkeit;
        }
        foreach ($this->Liste('Tasten') as $taste) {
            if (!IPS_VariableExists($taste['VariableID'])) {
                $falsch[] = 'Taste ' . $taste['VariableID'];
            }
        }
        foreach ($this->Liste('Melder') as $melder) {
            if (!IPS_VariableExists($melder['VariableID'])) {
                $falsch[] = 'Melder ' . $melder['VariableID'];
            }
        }
        foreach ($this->Liste('LedsMdt') as $led) {
            if (!IPS_InstanceExists($led['InstanceID'])) {
                $falsch[] = 'MDT-LED ' . $led['InstanceID'];
            }
        }
        foreach ($this->Liste('LedsJung') as $led) {
            // LED Rot darf fehlen: dann leuchtet nur Grün, solange das Licht an ist
            $rot = (int) ($led['RotID'] ?? 0);
            if (($rot > 0 && !IPS_InstanceExists($rot)) || !IPS_InstanceExists($led['GruenID'])) {
                $falsch[] = 'Jung-LED ' . $rot . '/' . $led['GruenID'];
            }
        }
        return count($falsch) ? 'Ungültige IDs: ' . implode(', ', $falsch) : '';
    }

    private function Umschalten(string $name): void
    {
        $an = $this->IstAn();
        $this->Schalten(!$an, ($an ? 'Aus: ' : 'An: ') . $name);
    }

    private function Schalten(bool $wert, string $grund): void
    {
        $this->SetBuffer('Befehl', (string) time());
        $this->SetValue('Grund', $grund);
        foreach ($this->Liste('Lampen') as $lampe) {
            if ($wert) {
                $this->Einschalten($lampe);
            } else {
                $this->SchreibeSchalten($lampe, false);
            }
        }
    }

    private function Einschalten(array $lampe): void
    {
        if (!$this->Dimmbar($lampe)) {
            $this->SchreibeSchalten($lampe, true);
            return;
        }
        $helligkeit = $this->Einschaltwert($lampe);
        $this->Merken($lampe, $helligkeit);
        $ziel = $this->Dimmwert($lampe, $helligkeit);
        $hell = (int) $lampe['Hell'];
        if (($lampe['Hellstart'] ?? false) && $ziel != $hell) {
            $this->HellstartMerken($lampe['DimmenID']);
            $this->SchreibeDimmen($lampe, $hell);
        } else {
            $this->SchreibeDimmen($lampe, $ziel);
        }
        if ($lampe['Getrennt'] ?? false) {
            $this->SchreibeSchalten($lampe, true); // der Dimmwert allein macht hier kein Licht
        }
    }

    private function SchreibeSchalten(array $lampe, bool $wert): void
    {
        if (!@KNX_WriteDPT1($lampe['SchaltenID'], $wert)) {
            $this->LogMessage('Schalten fehlgeschlagen: ' . $lampe['SchaltenID'], KL_ERROR);
        }
    }

    private function SchreibeDimmen(array $lampe, int $wert): void
    {
        if (!@RequestAction($this->WertVariable($lampe['DimmenID']), $wert)) {
            $this->LogMessage('Dimmen fehlgeschlagen: ' . $lampe['DimmenID'], KL_ERROR);
        }
    }

    private function Stellen(array $lampe, int $helligkeit): void
    {
        $helligkeit = max(1, min(100, $helligkeit));
        if ($helligkeit == $this->Helligkeit($lampe)) {
            return;
        }
        $this->Merken($lampe, $helligkeit);
        if (!in_array($lampe['DimmenID'], $this->Hellstarts(), true)) { // sonst folgt der Wert nach dem hellen Start
            $this->SetBuffer('Befehl', (string) time());
            $this->SchreibeDimmen($lampe, $this->Dimmwert($lampe, $helligkeit));
        }
    }

    private function Merken(array $lampe, int $helligkeit): void
    {
        $this->SetBuffer('Helligkeit', json_encode([$lampe['DimmenID'] => $helligkeit] + $this->Gemerkt()));
    }

    private function Gemerkt(): array
    {
        return json_decode($this->GetBuffer('Helligkeit'), true) ?: [];
    }

    private function HellstartMerken(int $dimmer): void
    {
        $this->SetBuffer('Hellstart', json_encode(array_values(array_unique([...$this->Hellstarts(), $dimmer]))));
        $this->SetTimerInterval('Hellstart', self::HELLSTART_MS);
    }

    private function Hellstarts(): array
    {
        return json_decode($this->GetBuffer('Hellstart'), true) ?: [];
    }

    private function HellstartVorbei(): void
    {
        $this->SetTimerInterval('Hellstart', 0);
        $hellstart = $this->Hellstarts();
        $this->SetBuffer('Hellstart', '');
        foreach ($this->Liste('Lampen') as $lampe) {
            if (in_array($lampe['DimmenID'] ?? 0, $hellstart, true) && GetValueBoolean($lampe['StatusID'])) {
                $this->SchreibeDimmen($lampe, $this->Dimmwert($lampe, $this->Helligkeit($lampe)));
            }
        }
    }

    private function Dimmbar(array $lampe): bool
    {
        return ($lampe['DimmenID'] ?? 0) > 0;
    }

    private function Dimmbare(bool $an): array
    {
        if ($this->GetStatus() != IS_ACTIVE) {
            return [];
        }
        return array_filter($this->Liste('Lampen'), fn (array $lampe): bool => $this->Dimmbar($lampe) && GetValueBoolean($lampe['StatusID']) == $an);
    }

    /**
     * Eigene Helligkeit einer Lampe. Nach einem Neustart ist sie nicht gemerkt, dann folgt sie aus dem letzten Dimmwert.
     */
    private function Helligkeit(array $lampe): int
    {
        $gemerkt = $this->Gemerkt()[$lampe['DimmenID']] ?? 0;
        if ($gemerkt > 0) {
            return $gemerkt;
        }
        $dunkel = (int) $lampe['Dunkel'];
        $bereich = (int) $lampe['Hell'] - $dunkel;
        $wert = (int) GetValue($this->WertVariable($lampe['DimmenID']));
        return $bereich == 0 ? 100 : max(1, min(100, (int) round(1 + 99 * ($wert - $dunkel) / $bereich)));
    }

    /**
     * Mit dieser Helligkeit geht die Lampe an: ihr Startwert, nach dem Dimmen die Helligkeit der Dimmgruppe.
     */
    private function Einschaltwert(array $lampe): int
    {
        $id = $this->ReadPropertyInteger('HelligkeitID');
        $gedimmt = $id > 0 ? (int) @IPS_GetObjectIDByIdent('Gedimmt', IPS_GetParent($id)) : 0;
        $wert = $gedimmt > 0 && GetValueBoolean($gedimmt) ? (int) GetValue($id) : (int) ($lampe['Start'] ?? 100);
        return max(1, min(100, $wert));
    }

    private function Dimmwert(array $lampe, int $helligkeit): int
    {
        $dunkel = (int) $lampe['Dunkel'];
        return (int) round($dunkel + ((int) $lampe['Hell'] - $dunkel) * ($helligkeit - 1) / 99);
    }

    private function WertVariable(int $instanz): int
    {
        return IPS_InstanceExists($instanz) ? (int) @IPS_GetObjectIDByIdent('Value', $instanz) : 0;
    }

    private function StatusGeaendert(bool $lampeAn): void
    {
        $war = $this->GetValue('Licht');
        $an = $this->IstAn();
        if ($an != $war) {
            $this->ZustandZeigen();
            if (time() - (int) $this->GetBuffer('Befehl') > self::BEFEHL_SPERRE_S) {
                $this->SetValue('Grund', ($an ? 'An' : 'Aus') . ': von Extern');
            }
        }
        if ($lampeAn || !$an) {
            $this->NachlaufStarten();
        }
    }

    private function MelderGeaendert(): void
    {
        if ($this->ReadPropertyInteger('Nachlauf') == 0 && $this->KeinePraesenz() && $this->IstAn()) {
            $this->Schalten(false, 'Aus: keine Präsenz');
        }
    }

    /**
     * Anstoß von außen nach dem Start, wenn die Zustände schon vom Bus gelesen sind: gleich prüfen,
     * ohne selbst zu lesen. Wirkt einmal je Start, sonst bleibt er ohne Folgen.
     */
    private function Startzustand(): void
    {
        if ($this->GetBuffer('StartSchritt') != '') {
            $this->SetBuffer('StartSchritt', 'Pruefen');
            $this->StartSchritt();
        }
    }

    private function StartSchritt(): void
    {
        if ($this->GetBuffer('StartSchritt') == 'Lesen') {
            $this->SetBuffer('StartSchritt', 'Pruefen');
            $this->SetTimerInterval('Start', self::ANTWORT_WARTEN_MS);
            foreach ($this->Liste('Lampen') as $lampe) {
                $this->StatusAnfragen($lampe['StatusID']);
            }
            foreach ($this->Liste('Melder') as $melder) {
                $this->StatusAnfragen($melder['VariableID']);
            }
            return;
        }

        $this->SetTimerInterval('Start', 0);
        $this->SetBuffer('StartSchritt', '');
        if ($this->GetStatus() != IS_ACTIVE) {
            return;
        }
        $this->ZustandZeigen();
        $this->NachlaufStarten();
        if ($this->ReadPropertyInteger('Nachlauf') == 0 && count($this->Liste('Melder')) > 0
            && $this->KeinePraesenz() && $this->IstAn()) {
            $this->Schalten(false, 'Aus: keine Präsenz beim Start');
        }
    }

    private function StatusAnfragen(int $variable): void
    {
        $instanz = IPS_GetParent($variable);
        if (IPS_InstanceExists($instanz) && function_exists('KNX_RequestStatus')) {
            @KNX_RequestStatus($instanz);
            IPS_Sleep(200);
        }
    }

    private function NachlaufStarten(): void
    {
        $nachlauf = $this->ReadPropertyInteger('Nachlauf');
        $this->SetTimerInterval('Nachlauf', ($nachlauf > 0 && $this->IstAn()) ? $nachlauf * 1000 : 0);
    }

    private function ZustandZeigen(): void
    {
        $an = $this->IstAn();
        $this->SetValue('Licht', $an);
        foreach ($this->Liste('LedsMdt') as $led) {
            @KNX_WriteDPT5($led['InstanceID'], $an ? self::LED_GRUEN : self::LED_ROT);
        }
        foreach ($this->Liste('LedsJung') as $led) {
            if (($led['RotID'] ?? 0) > 0) {
                @KNX_WriteDPT1($led['RotID'], !$an);
            }
            @KNX_WriteDPT1($led['GruenID'], $an);
        }
    }

    private function IstAn(): bool
    {
        foreach ($this->Liste('Lampen') as $lampe) {
            if (IPS_VariableExists($lampe['StatusID']) && GetValueBoolean($lampe['StatusID'])) {
                return true;
            }
        }
        return false;
    }

    private function KeinePraesenz(): bool
    {
        foreach ($this->Liste('Melder') as $melder) {
            if (GetValueBoolean($melder['VariableID'])) {
                return false;
            }
        }
        return true;
    }

    private function Liste(string $name): array
    {
        return json_decode($this->ReadPropertyString($name), true) ?: [];
    }
}
