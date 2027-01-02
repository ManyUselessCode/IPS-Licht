<?php

declare(strict_types=1);

/**
 * Dimmt mehrere Licht-Instanzen gemeinsam: Eine Wippe macht jede Lampe, die an ist, von ihrer eigenen
 * Helligkeit aus heller oder dunkler. "Helligkeit" ist die der hellsten Lampe, eine später eingeschaltete
 * übernimmt sie. Waren alle Lampen aus, starten sie wieder mit ihren Startwerten. Eine Taste stellt die Lichtstimmung ein: dunkelste Stufe, an bleiben nur die Lampen mit "Stimmung".
 */
class Dimmgruppe extends IPSModule
{
    private const DARSTELLUNG_REGLER = '{6B9CAEEC-5958-C223-30F7-BD36569FC57A}';
    private const STATUS_FEHLER = 201;
    private const RUECKSETZEN_MS = 3000; // erst dann gilt "alle aus", vorher kann noch eine Lampe angehen
    private const START_WARTEN_MS = 375000; // nach dem Start: Anstoß von außen abwarten, sonst nach den Instanzen der Gruppe
    private const REIHENFOLGE_MS = 20;   // DPT 3: Richtung und Schritt kommen als zwei Variablen an

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Lichter', '[]');
        $this->RegisterPropertyString('WippenKurz', '[]');
        $this->RegisterPropertyString('WippenDimmen', '[]');
        $this->RegisterPropertyString('TastenStimmung', '[]');
        $this->RegisterPropertyString('LedsAn', '[]');
        $this->RegisterPropertyString('LedsStimmung', '[]');
        $this->RegisterPropertyInteger('SchrittKurz', 10);
        $this->RegisterPropertyInteger('SchrittDimmen', 6);

        $this->RegisterTimer('Ruecksetzen', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Ruecksetzen\', 0);');
        $this->RegisterTimer('Start', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'NachStart\', 0);');

        $this->RegisterVariableInteger('Helligkeit', 'Helligkeit', [
            'PRESENTATION' => self::DARSTELLUNG_REGLER,
            'MIN'          => 1,
            'MAX'          => 100,
            'STEP_SIZE'    => 1,
            'SUFFIX'       => ' %',
            'ICON'         => 'sun-bright'
        ], 1);
        $this->RegisterVariableBoolean('Stimmung', 'Stimmung', '', 2);
        $this->RegisterVariableString('Grund', 'Grund', '', 3);
        $this->RegisterVariableBoolean('Gedimmt', 'Gedimmt', '', 4); // aus: Lampen gehen mit ihrem Startwert an
        $this->EnableAction('Helligkeit');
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
                $this->SetBuffer('StartOffen', '1');
                $this->SetTimerInterval('Start', self::START_WARTEN_MS);
            }
            return;
        }
        if ($Message != VM_UPDATE) {
            return;
        }
        foreach ($this->Liste('WippenKurz') as $wippe) {
            if ($wippe['VariableID'] == $SenderID) {
                $this->Dimmen((bool) $Data[0] != (bool) $wippe['Invertiert'], $this->ReadPropertyInteger('SchrittKurz'), $wippe['Name']);
                return;
            }
        }
        foreach ($this->Liste('WippenDimmen') as $wippe) {
            if ($this->Kind($wippe['InstanceID'], 'Value1') == $SenderID) {
                if ((int) $Data[0] == 0) {
                    return; // Schritt 0 heißt Stopp
                }
                IPS_Sleep(self::REIHENFOLGE_MS);
                $heller = GetValueBoolean($this->Kind($wippe['InstanceID'], 'Value0')) != (bool) $wippe['Invertiert'];
                $this->Dimmen($heller, $this->ReadPropertyInteger('SchrittDimmen'), $wippe['Name']);
                return;
            }
        }
        foreach ($this->Liste('TastenStimmung') as $taste) {
            if ($taste['VariableID'] == $SenderID) {
                $this->StimmungEinstellen($taste['Name']);
                return;
            }
        }
        if ($Data[1]) {
            $this->LampeGeaendert(); // Status einer Lampe
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Helligkeit':
                $this->Setzen((int) $Value, 'App');
                break;
            case 'Stimmung': // aus Skripten, einschalten wie mit der Taste
                if ($Value) {
                    $this->StimmungEinstellen('Skript');
                }
                break;
            case 'Ruecksetzen':
                $this->Ruecksetzen();
                break;
            case 'Startzustand': // Anstoß von außen, wirkt einmal je Start
                if ($this->GetBuffer('StartOffen') != '1') {
                    break;
                }
                // kein break
            case 'NachStart':
                $this->SetTimerInterval('Start', 0);
                $this->SetBuffer('StartOffen', '');
                if ($this->GetStatus() == IS_ACTIVE) {
                    $this->SetBuffer('Leds', '');
                    $this->LampeGeaendert();
                }
                break;
            default:
                throw new Exception('Unbekannter Ident: ' . $Ident);
        }
    }

    private function Einrichten(): void
    {
        $this->SetTimerInterval('Ruecksetzen', 0);
        if ($this->GetValue('Helligkeit') < 1) {
            $this->SetValue('Helligkeit', 100); // neu angelegt
        }
        if (count($this->Liste('Lichter')) == 0) {
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        $falsch = $this->Pruefen();
        if (count($falsch) > 0) {
            $this->LogMessage('Ungültige IDs: ' . implode(', ', $falsch), KL_ERROR);
            $this->SetStatus(self::STATUS_FEHLER);
            return;
        }
        foreach ($this->Liste('Lichter') as $licht) {
            $this->RegisterReference($licht['InstanceID']);
        }
        foreach ($this->Lampen() as $lampe) {
            $this->RegisterMessage($lampe['StatusID'], VM_UPDATE);
        }
        foreach (['WippenKurz', 'TastenStimmung'] as $name) {
            foreach ($this->Liste($name) as $taste) {
                $this->RegisterMessage($taste['VariableID'], VM_UPDATE);
                $this->RegisterReference($taste['VariableID']);
            }
        }
        foreach ($this->Liste('WippenDimmen') as $wippe) {
            $this->RegisterMessage($this->Kind($wippe['InstanceID'], 'Value1'), VM_UPDATE);
            $this->RegisterReference($wippe['InstanceID']);
        }
        foreach (['LedsAn', 'LedsStimmung'] as $name) {
            foreach ($this->Liste($name) as $led) {
                $this->RegisterReference($led['InstanceID']);
            }
        }
        $this->SetStatus(IS_ACTIVE);
        $this->SetBuffer('Leds', '');
        $this->LampeGeaendert();
    }

    private function Pruefen(): array
    {
        $falsch = [];
        foreach (['Lichter', 'LedsAn', 'LedsStimmung'] as $name) {
            foreach ($this->Liste($name) as $zeile) {
                if (!IPS_InstanceExists($zeile['InstanceID'])) {
                    $falsch[] = $name . ' ' . $zeile['InstanceID'];
                }
            }
        }
        foreach (['WippenKurz', 'TastenStimmung'] as $name) {
            foreach ($this->Liste($name) as $zeile) {
                if (!IPS_VariableExists($zeile['VariableID'])) {
                    $falsch[] = $name . ' ' . $zeile['VariableID'];
                }
            }
        }
        foreach ($this->Liste('WippenDimmen') as $wippe) {
            if ($this->Kind($wippe['InstanceID'], 'Value0') == 0 || $this->Kind($wippe['InstanceID'], 'Value1') == 0) {
                $falsch[] = 'WippenDimmen ' . $wippe['InstanceID'];
            }
        }
        if (count($falsch) == 0) {
            foreach ($this->Lampen() as $lampe) {
                if (!IPS_VariableExists($lampe['StatusID'])) {
                    $falsch[] = 'Lampe Status ' . $lampe['StatusID'];
                }
            }
        }
        return $falsch;
    }

    private function Dimmen(bool $heller, int $schritt, string $name): void
    {
        if (!$this->IstAn()) {
            return; // gedimmt werden nur Lampen, die an sind
        }
        foreach ($this->Liste('Lichter') as $licht) {
            LICHT_Dimmen($licht['InstanceID'], $heller ? $schritt : -$schritt);
        }
        $this->Merken($this->Hellste() ?: $this->GetValue('Helligkeit'), true, $name);
    }

    private function Setzen(int $helligkeit, string $name): void
    {
        $helligkeit = max(1, min(100, $helligkeit));
        foreach ($this->Liste('Lichter') as $licht) {
            LICHT_HelligkeitSetzen($licht['InstanceID'], $helligkeit);
        }
        $this->Merken($helligkeit, true, $name);
    }

    private function Merken(int $helligkeit, bool $gedimmt, string $name): void
    {
        if ($helligkeit != $this->GetValue('Helligkeit') || $gedimmt != $this->GetValue('Gedimmt')) {
            $this->SetValue('Grund', ($gedimmt ? $helligkeit . ' %: ' : '') . $name);
            $this->SetValue('Helligkeit', $helligkeit);
            $this->SetValue('Gedimmt', $gedimmt);
        }
        foreach ($this->Liste('Lichter') as $licht) {
            LICHT_Vorbereiten($licht['InstanceID']);
        }
        $this->StimmungZeigen();
    }

    private function Hellste(): int
    {
        return max([0, ...array_map(fn (array $licht): int => LICHT_Hellste($licht['InstanceID']), $this->Liste('Lichter'))]);
    }

    private function StimmungEinstellen(string $name): void
    {
        $this->SetTimerInterval('Ruecksetzen', 0);
        $this->Setzen(1, $name);
        $this->SetValue('Grund', 'Stimmung: ' . $name);
        foreach ($this->Liste('Lichter') as $licht) {
            LICHT_Stimmung($licht['InstanceID'], 'Stimmung: ' . $name);
        }
    }

    private function LampeGeaendert(): void
    {
        $this->SetTimerInterval('Ruecksetzen', $this->IstAn() ? 0 : self::RUECKSETZEN_MS);
        $hellste = $this->Hellste();
        if ($hellste > 0 && $hellste != $this->GetValue('Helligkeit')) {
            $this->SetValue('Helligkeit', $hellste);
        }
        $this->StimmungZeigen();
    }

    private function Ruecksetzen(): void
    {
        $this->SetTimerInterval('Ruecksetzen', 0);
        if (!$this->IstAn()) {
            $this->Merken(100, false, 'Startwerte, alle Lampen waren aus');
        }
    }

    /**
     * Die Stimmung ist aktiv, solange die Lampen genau so stehen und die Helligkeit auf der dunkelsten Stufe ist.
     */
    private function StimmungZeigen(): void
    {
        $lampen = $this->Lampen();
        $an = false;
        $stimmung = $this->GetValue('Gedimmt') && $this->GetValue('Helligkeit') == 1;
        foreach ($lampen as $lampe) {
            $status = GetValueBoolean($lampe['StatusID']);
            $an = $an || $status;
            $stimmung = $stimmung && $status == (bool) ($lampe['Stimmung'] ?? false);
        }
        $stimmung = $stimmung && $an;
        if ($this->GetValue('Stimmung') != $stimmung) {
            $this->SetValue('Stimmung', $stimmung);
        }

        $leds = json_encode([$an, $stimmung]);
        if ($this->GetBuffer('Leds') == $leds) {
            return;
        }
        $this->SetBuffer('Leds', $leds);
        foreach ($this->Liste('LedsAn') as $led) {
            @KNX_WriteDPT1($led['InstanceID'], $an);
        }
        foreach ($this->Liste('LedsStimmung') as $led) {
            @KNX_WriteDPT1($led['InstanceID'], $stimmung);
        }
    }

    private function IstAn(): bool
    {
        foreach ($this->Lampen() as $lampe) {
            if (GetValueBoolean($lampe['StatusID'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Alle Lampen aller Licht-Instanzen. Ändert sich dort die Liste, muss diese Instanz neu übernommen werden.
     */
    private function Lampen(): array
    {
        $lampen = [];
        foreach ($this->Liste('Lichter') as $licht) {
            $lampen = array_merge($lampen, json_decode(IPS_GetProperty($licht['InstanceID'], 'Lampen'), true) ?: []);
        }
        return $lampen;
    }

    private function Kind(int $instanz, string $ident): int
    {
        return IPS_InstanceExists($instanz) ? (int) @IPS_GetObjectIDByIdent($ident, $instanz) : 0;
    }

    private function Liste(string $name): array
    {
        return json_decode($this->ReadPropertyString($name), true) ?: [];
    }
}
