<?php
declare(strict_types=1);

/**
 * JVSchiebetor: HTML-SDK-Kachel für vorhandene Schiebetorsteuerung.
 * Befehle ausschließlich über die bereits vorhandenen IP-Symcon-Skripte.
 * Keine automatischen Fahrbefehle, auch nicht bei Create/ApplyChanges/Refresh.
 */
class JVSchiebetor extends IPSModule
{
    private const VM_UPDATE_ID = 10603;

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyBoolean('EnableControl', false);
        $this->RegisterPropertyInteger('OnlineVariable', 56731);
        $this->RegisterPropertyInteger('EndOpenVariable', 44652);
        $this->RegisterPropertyInteger('EndCloseVariable', 56808);
        $this->RegisterPropertyInteger('RelayOpenVariable', 27549);
        $this->RegisterPropertyInteger('RelayCloseVariable', 30180);
        $this->RegisterPropertyInteger('RelayStopVariable', 49383);
        $this->RegisterPropertyInteger('ScriptOpen', 12119);
        $this->RegisterPropertyInteger('ScriptStop', 29055);
        $this->RegisterPropertyInteger('ScriptClose', 26612);
        $this->RegisterPropertyInteger('MovementTimeoutSeconds', 90);
        $this->RegisterAttributeString('State', 'GESTOPPT');
        $this->RegisterAttributeInteger('MovementStarted', 0);
        $this->RegisterAttributeString('Observed', '[]');
        $this->RegisterAttributeString('RelayMemory', '{}');
        $this->RegisterAttributeString('LastSnapshot', '');
        $this->RegisterTimer('Watchdog', 0, 'JVS_Refresh($_IPS["TARGET"]);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $previous = json_decode($this->ReadAttributeString('Observed'), true);
        if (!is_array($previous)) $previous = [];
        foreach ($previous as $id) {
            if ((int)$id > 0) $this->UnregisterMessage((int)$id, self::VM_UPDATE_ID);
        }
        $observed = [];
        foreach (['OnlineVariable', 'EndOpenVariable', 'EndCloseVariable',
                  'RelayOpenVariable', 'RelayCloseVariable', 'RelayStopVariable'] as $name) {
            $id = $this->ReadPropertyInteger($name);
            if ($id > 0 && IPS_VariableExists($id)) $observed[$id] = $id;
        }
        foreach ($observed as $id) $this->RegisterMessage($id, self::VM_UPDATE_ID);
        $this->WriteAttributeString('Observed', json_encode(array_values($observed)));
        $relayMemory = [];
        foreach (['RelayOpenVariable', 'RelayCloseVariable', 'RelayStopVariable'] as $name) {
            $id = $this->ReadPropertyInteger($name);
            if ($this->BoolVarExists($id)) $relayMemory[$id] = (bool)GetValue($id);
        }
        $this->WriteAttributeString('RelayMemory', json_encode($relayMemory));
        $this->SetBuffer('PositionEstimate', '');
        $this->Refresh();
    }

    private function BoolVarExists(int $id): bool
    {
        return $id > 0 && IPS_VariableExists($id) && (int)IPS_GetVariable($id)['VariableType'] === 0;
    }

    private function Online(): bool
    {
        $id = $this->ReadPropertyInteger('OnlineVariable');
        return $this->BoolVarExists($id) && (bool)GetValue($id);
    }

    private function Ready(): bool
    {
        foreach (['OnlineVariable', 'EndOpenVariable', 'EndCloseVariable',
                  'RelayOpenVariable', 'RelayCloseVariable', 'RelayStopVariable'] as $name) {
            if (!$this->BoolVarExists($this->ReadPropertyInteger($name))) return false;
        }
        foreach (['ScriptOpen', 'ScriptStop', 'ScriptClose'] as $name) {
            if (!IPS_ScriptExists($this->ReadPropertyInteger($name))) return false;
        }
        $open = (bool)GetValue($this->ReadPropertyInteger('EndOpenVariable'));
        $close = (bool)GetValue($this->ReadPropertyInteger('EndCloseVariable'));
        return !$open || !$close;
    }

    private function MarkMovement(string $state): void
    {
        if ($state === 'LÄUFT AUF' || $state === 'LÄUFT ZU') {
            $this->WriteAttributeInteger('MovementStarted', time());
        } else {
            $this->WriteAttributeInteger('MovementStarted', 0);
        }
        $this->WriteAttributeString('State', $state);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ((int)$Message !== self::VM_UPDATE_ID) return;
        $id = (int)$SenderID;
        $seen = json_decode($this->ReadAttributeString('RelayMemory'), true);
        if (!is_array($seen)) $seen = [];
        $map = [
            $this->ReadPropertyInteger('RelayOpenVariable') => 'LÄUFT AUF',
            $this->ReadPropertyInteger('RelayCloseVariable') => 'LÄUFT ZU',
            $this->ReadPropertyInteger('RelayStopVariable') => 'GESTOPPT'
        ];
        if (isset($map[$id]) && $this->BoolVarExists($id)) {
            $now = (bool)GetValue($id);
            $key = (string)$id;
            $before = array_key_exists($key, $seen) ? (bool)$seen[$key] : $now;
            $seen[$key] = $now;
            $this->WriteAttributeString('RelayMemory', json_encode($seen));
            // Relaisflanken sind Statushinweise, keine sichere Bewegungsrückmeldung.
            if ($map[$id] === 'GESTOPPT' && $before && !$now) {
                $this->MarkMovement('GESTOPPT');
            } elseif ($map[$id] === 'LÄUFT AUF' && !$before && $now) {
                $this->MarkMovement('LÄUFT AUF');
            } elseif ($map[$id] === 'LÄUFT ZU' && !$before && $now) {
                $this->MarkMovement('LÄUFT ZU');
            }
        }
        $this->Refresh();
    }


    // Display-only estimate. No motor control. Fixed soft-run model:
    // linear ramps from/to zero speed; actual controller speed is not measured.
    private function EstimateDistance(float $t, float $total): float
    {
        $t = max(0.0, min($total, $t));
        $area = $total - 3.5;
        if ($t < 2.0) return $t * $t / 4.0 / $area;
        if ($t <= $total - 5.0) return ($t - 1.0) / $area;
        return 1.0 - ($total - $t) ** 2 / 10.0 / $area;
    }

    private function Estimate(string $state, bool $online): array
    {
        $now = microtime(true);
        $e = json_decode($this->GetBuffer('PositionEstimate'), true);
        if (!is_array($e)) $e = [];
        $old = $e['state'] ?? '';
        $p = (float)($e['p'] ?? -1);
        $moving = in_array($state, ['LÄUFT AUF', 'LÄUFT ZU'], true);
        if (!$online || ($e && ($now < $e['last'] || ($now - $e['last'] > 5 && in_array($old, ['LÄUFT AUF','LÄUFT ZU'], true))))) {
            $p = -1;
            $e = [];
            $old = '';
        }
        // Integrate previous direction up to the observation instant.
        if ($online && $p >= 0 && in_array($old, ['LÄUFT AUF','LÄUFT ZU'], true)) {
            $total = $old === 'LÄUFT AUF' ? 32.5 : 43.5;
            $elapsed = max(0.0, $now - (float)$e['at']);
            $duration = (float)$e['duration'];
            $fraction = $this->EstimateDistance($elapsed * $total / $duration, $total);
            $p = (float)$e['anchor'] + ($old === 'LÄUFT AUF' ? -1 : 1) * (float)$e['distance'] * $fraction;
            $p = max(0.0, min(100.0, $p));
        }
        if ($online && ($state === 'AUF' || $state === 'ZU')) $p = $state === 'AUF' ? 0.0 : 100.0;
        if (!$online) $p = -1;
        if ($old !== $state || !$e) {
            $distance = $p < 0 ? 0.0 : ($state === 'LÄUFT AUF' ? $p : 100.0 - $p);
            $total = $state === 'LÄUFT AUF' ? 32.5 : 43.5;
            // Partial trips have a fresh acceleration and deceleration; scaled approximation.
            $duration = max(0.1, 7.0 + ($total - 7.0) * $distance / 100.0);
            $e = ['at'=>$now,'anchor'=>$p,'distance'=>$distance,'duration'=>$duration];
        }
        $e['state'] = $state;
        $e['last'] = $now;
        $e['p'] = $p;
        $this->SetBuffer('PositionEstimate', json_encode($e));
        $percent = $p < 0 ? -1 : ($state === 'AUF' ? 0 : ($state === 'ZU' ? 100 : max(1,min(99,(int)round($p)))));
        $remaining = $moving && $p >= 0 ? max(0,(int)ceil($e['duration'] - ($now - $e['at']))) : -1;
        return ['positionPercent'=>$percent,'positionRemaining'=>$remaining,'positionEstimateUntil'=>$moving ? time()+4 : 0];
    }

    private function Snapshot(): array
    {
        $openId = $this->ReadPropertyInteger('EndOpenVariable');
        $closeId = $this->ReadPropertyInteger('EndCloseVariable');
        $validEnds = $this->BoolVarExists($openId) && $this->BoolVarExists($closeId);
        $open = $validEnds && (bool)GetValue($openId);
        $close = $validEnds && (bool)GetValue($closeId);
        $now = time();
        $state = $this->ReadAttributeString('State');
        $started = $this->ReadAttributeInteger('MovementStarted');
        $warning = '';
        if (!$validEnds) {
            $state = 'GESTOPPT';
            $warning = 'Endlagensignale fehlen oder sind ungültig';
        } elseif ($open && $close) {
            $state = 'GESTOPPT';
            $warning = 'Fehler: beide Endlagen aktiv';
        } elseif ($open) {
            $state = 'AUF';
        } elseif ($close) {
            $state = 'ZU';
        } elseif ($state === 'ZU') {
            // Endlage ZU verlassen – mögliche Öffnungsfahrt (auch über Funk).
            $state = 'LÄUFT AUF';
            $started = $now;
        } elseif ($state === 'AUF') {
            // Endlage AUF verlassen – mögliche Schließfahrt (auch über Funk).
            $state = 'LÄUFT ZU';
            $started = $now;
        } elseif ($state !== 'LÄUFT AUF' && $state !== 'LÄUFT ZU') {
            $state = 'GESTOPPT';
        }
        $timeout = max(10, min(600, $this->ReadPropertyInteger('MovementTimeoutSeconds')));
        if (($state === 'LÄUFT AUF' || $state === 'LÄUFT ZU') && $started > 0 && $now - $started > $timeout) {
            $state = 'GESTOPPT';
            $warning = 'Keine Endlage erkannt – Fahrtstatus unbekannt';
        }
        if (($state === 'LÄUFT AUF' || $state === 'LÄUFT ZU') && $started === 0) $started = $now;
        if ($state === 'GESTOPPT' || $state === 'AUF' || $state === 'ZU') $started = 0;
        if ($state !== $this->ReadAttributeString('State')) $this->WriteAttributeString('State', $state);
        if ($started !== $this->ReadAttributeInteger('MovementStarted')) $this->WriteAttributeInteger('MovementStarted', $started);
        if (($state === 'LÄUFT AUF' || $state === 'LÄUFT ZU') && !$warning) {
            $warning = 'Fahrtrichtung abgeleitet – ohne separate Laufmeldung';
        }
        $enabled = $this->ReadPropertyBoolean('EnableControl');
        $ready = $this->Ready();
        $online = $this->Online();
        $signal = match ($state) {
            'AUF' => 2,
            'ZU' => 4,
            'LÄUFT AUF' => 1,
            'LÄUFT ZU' => 3,
            default => 0
        };
        $estimate = $this->Estimate($state, $online && $validEnds && !($open && $close) && $warning !== 'Keine Endlage erkannt – Fahrtstatus unbekannt');
        return array_merge($estimate, [
            'enabled' => $enabled,
            'online' => $online,
            'ready' => $ready,
            'position' => $state,
            'signal' => $validEnds && !($open && $close) ? $signal : 0,
            'blinkPeriodMs' => 1600,
            'warning' => $warning,
            'source' => 'JVSchiebetor'
        ]);
    }

    public function Refresh(): void
    {
        $snapshot = $this->Snapshot();
        $data = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($data !== $this->ReadAttributeString('LastSnapshot')) {
            $this->WriteAttributeString('LastSnapshot', $data);
            $this->UpdateVisualizationValue($data);
        }
        $moving = in_array($snapshot['position'], ['LÄUFT AUF', 'LÄUFT ZU'], true);
        $this->SetTimerInterval('Watchdog', $moving ? 1000 : 15000);
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident !== 'Command') throw new Exception('Unbekannte Aktion');
        $command = (string)$Value;
        $scripts = [
            'AUF' => $this->ReadPropertyInteger('ScriptOpen'),
            'STOP' => $this->ReadPropertyInteger('ScriptStop'),
            'ZU' => $this->ReadPropertyInteger('ScriptClose')
        ];
        if (!array_key_exists($command, $scripts)) throw new Exception('Unbekannter Torbefehl');
        if (!$this->ReadPropertyBoolean('EnableControl') || !$this->Online()) {
            throw new Exception('Schiebetor-Bedienung gesperrt oder Shelly offline');
        }
        if ($command !== 'STOP' && !$this->Ready()) {
            throw new Exception('Schiebetor-Steuerung nicht betriebsbereit');
        }
        $script = $scripts[$command];
        if (!IPS_ScriptExists($script)) throw new Exception('Befehlsskript fehlt');
        // Vorhandene Steuerung wiederverwenden. Kein zusätzlicher Relaisaufruf.
        IPS_RunScript($script);
        // Keine Fahrtrichtung allein aus dem Skriptaufruf behaupten.
        $this->Refresh();
    }

    public function GetVisualizationTile(): string
    {
        $html = @file_get_contents(__DIR__ . '/module.html');
        if ($html === false) return '<p>JVSchiebetor: module.html fehlt.</p>';
        $data = json_encode($this->Snapshot(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG |
            JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        return str_replace('__JVS_INITIAL__', $data === false ? '{}' : $data, $html);
    }
}
