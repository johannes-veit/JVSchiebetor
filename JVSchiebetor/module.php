<?php
declare(strict_types=1);

require_once __DIR__ . '/Diagnostics.php';

/**
 * JVSchiebetor: HTML-SDK-Kachel für vorhandene Schiebetorsteuerung.
 * Befehle ausschließlich über die bereits vorhandenen IP-Symcon-Skripte.
 * Keine automatischen Fahrbefehle, auch nicht bei Create/ApplyChanges/Refresh.
 */
class JVSchiebetor extends IPSModule
{
    use JVSchiebetorDiagnostics;
    private const VM_UPDATE_ID = 10603;
    private const WARNING_LAMP_SECONDS = 300;
    private const LAMP_STOP_MAX_ATTEMPTS = 3;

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
        $this->RegisterPropertyInteger('MotionOpenVariable', 56511);
        $this->RegisterPropertyInteger('MotionCloseVariable', 32243);
        $this->RegisterPropertyInteger('FeedbackOnlineVariable', 20465);
        $this->RegisterPropertyInteger('LigiVariable', 47901);
        $this->RegisterPropertyBoolean('EnableWarningLamp', false);
        $this->RegisterAttributeInteger('LampUntil', 0);
        $this->RegisterAttributeString('LampError', '');
        $this->RegisterAttributeBoolean('LampStopPending', false);
        $this->RegisterAttributeBoolean('LampStopConfirmed', false);
        $this->RegisterAttributeInteger('LampStopAttempts', 0);
        $this->RegisterAttributeInteger('LampStopRevision', 0);
        $this->RegisterAttributeInteger('LampStopRequestedAt', 0);
        $this->RegisterAttributeString('State', 'GESTOPPT');
        $this->RegisterAttributeInteger('MovementStarted', 0);
        $this->RegisterAttributeString('Observed', '[]');
        $this->RegisterAttributeString('RelayMemory', '{}');
        $this->RegisterAttributeString('LastSnapshot', '');
        $this->RegisterTimer('Watchdog', 0, 'JVS_Refresh($_IPS["TARGET"]);');
        $this->RegisterTimer('LampStopWorker', 0, 'JVS_ProcessWarningLampStop($_IPS["TARGET"]);');
        $this->DiagCreate();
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
                  'RelayOpenVariable', 'RelayCloseVariable', 'RelayStopVariable',
                  'MotionOpenVariable', 'MotionCloseVariable', 'FeedbackOnlineVariable',
                  'LigiVariable'] as $name) {
            $id = $this->ReadPropertyInteger($name);
            if ($id > 0 && IPS_VariableExists($id)) $observed[$id] = $id;
        }
        if ($this->BoolVarExists(17910)) $observed[17910] = 17910;
        foreach ($observed as $id) $this->RegisterMessage($id, self::VM_UPDATE_ID);
        $this->WriteAttributeString('Observed', json_encode(array_values($observed)));
        $relayMemory = [];
        foreach (['RelayOpenVariable', 'RelayCloseVariable', 'RelayStopVariable'] as $name) {
            $id = $this->ReadPropertyInteger($name);
            if ($this->BoolVarExists($id)) $relayMemory[$id] = (bool)GetValue($id);
        }
        $this->WriteAttributeString('RelayMemory', json_encode($relayMemory));
        $this->SetBuffer('PositionEstimate', '');
        $this->SetBuffer('LiveWatchdogInterval', '');
        // Resume only an explicit, previously accepted OFF request.
        $this->SetTimerInterval('LampStopWorker', $this->ReadAttributeBoolean('LampStopPending') ? 100 : 0);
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
        $this->Refresh();
        $this->DiagInputEvent($id, is_array($Data)?$Data:[], (int)$TimeStamp);
    }


    // Display-only estimate from actual direction and physical end switches.
    // Fixed nominal full-travel times; no position estimate controls the motor.
    protected function EstimateNow(): float
    {
        return microtime(true);
    }

    private function EstimateProfile(float $distance, float $total): array
    {
        $units = max(0.0, min(100.0, $distance)) / 100.0 * ($total - 3.5);
        // Full ramp lengths 2 s / 5 s; short trips use a triangular approximation.
        $factor = min(1.0, sqrt($units / 3.5));
        $accel = 2.0 * $factor;
        $decel = 5.0 * $factor;
        $cruise = max(0.0, $units - 3.5);
        return ['accel'=>$accel,'decel'=>$decel,'cruise'=>$cruise,
            'speed'=>$factor,'units'=>$units,'duration'=>$accel+$cruise+$decel];
    }

    private function EstimateDistance(float $elapsed, array $profile): float
    {
        $units = (float)$profile['units'];
        if ($units <= 0.0) return 0.0;
        $t = max(0.0, min((float)$profile['duration'], $elapsed));
        $a = (float)$profile['accel'];
        $c = (float)$profile['cruise'];
        $d = (float)$profile['decel'];
        $v = (float)$profile['speed'];
        if ($t < $a) return $v * $t * $t / (2.0 * $a) / $units;
        if ($t <= $a + $c) return $v * ($t - $a / 2.0) / $units;
        return max(0.0, min(1.0, 1.0 - $v * ($profile['duration'] - $t) ** 2 / (2.0 * $d * $units)));
    }

    private function Estimate(string $state, bool $valid, bool $open, bool $close,
        string $signature = '', bool $transientOverlap = false): array
    {
        $now = $this->EstimateNow();
        $e = json_decode($this->GetBuffer('PositionEstimate'), true);
        if (!is_array($e) || !isset($e['last'], $e['state'], $e['p'], $e['profile']) ||
            ($e['last'] > $now)) $e = [];
        // A delayed watchdog alone must not erase a valid reference. Continue
        // only if all six source values AND their change timestamps agree.
        if ($e && $now - (float)$e['last'] > 5.0 &&
            ($signature === '' || ($e['signature'] ?? '') !== $signature || $e['state'] !== $state)) $e = [];
        $resumePosition = -1.0;
        if (!$valid || ($open && $close)) {
            // Short overlap of the two independently reported motion relays:
            // freeze the estimate, never integrate while direction is ambiguous.
            // A real offline condition or contradictory end switches is not bridged.
            if ($transientOverlap && !$open && !$close && $e && (float)$e['p'] >= 0.0) {
                if (!isset($e['interruptedAt'])) $e['interruptedAt'] = $now;
                if ($now - (float)$e['interruptedAt'] <= 2.0) {
                    $this->SetBuffer('PositionEstimate', json_encode($e));
                } else {
                    $this->SetBuffer('PositionEstimate', '');
                }
            } else {
                $this->SetBuffer('PositionEstimate', '');
            }
            return ['positionPercent'=>-1,'positionRemaining'=>-1,'positionEstimateUntil'=>0];
        }
        if (isset($e['interruptedAt'])) {
            if ($now >= (float)$e['interruptedAt'] && $now - (float)$e['interruptedAt'] <= 2.0)
                $resumePosition = (float)$e['p'];
            $e = [];
        }
        $old = $e['state'] ?? '';
        $p = (float)($e['p'] ?? $resumePosition);
        $motionStates = ['LÄUFT AUF','LÄUFT ZU'];
        if ($p >= 0.0 && in_array($old, $motionStates, true)) {
            $fraction = $this->EstimateDistance($now - (float)$e['at'], $e['profile']);
            $p = max(0.0, min(100.0, (float)$e['anchor'] +
                ($old === 'LÄUFT AUF' ? -1.0 : 1.0) * (float)$e['distance'] * $fraction));
        }

        // Target end switch is the absolute calibration even if the drive relay
        // remains energized briefly. At departure, use the known end as anchor.
        if (($open && $state !== 'LÄUFT ZU') || ($close && $state !== 'LÄUFT AUF')) {
            $p = $open ? 0.0 : 100.0;
            $state = $open ? 'AUF' : 'ZU';
        }
        $moving = in_array($state, $motionStates, true);
        if ($moving && $old !== $state &&
            (($state === 'LÄUFT AUF' && $close) || ($state === 'LÄUFT ZU' && $open))) {
            $p = $close ? 100.0 : 0.0;
        }
        if ($old !== $state || !$e) {
            $distance = !$moving || $p < 0.0 ? 0.0 : ($state === 'LÄUFT AUF' ? $p : 100.0 - $p);
            $total = $state === 'LÄUFT AUF' ? 32.5 : 43.5;
            $e = ['at'=>$now,'anchor'=>$p,'distance'=>$distance,
                'profile'=>$this->EstimateProfile($distance, $total)];
        }
        $e['state'] = $state;
        $e['last'] = $now;
        $e['p'] = $p;
        $e['signature'] = $signature;
        $this->SetBuffer('PositionEstimate', json_encode($e));
        // Exact 0/100 only while the matching physical end is confirmed.
        $percent = $open ? 0 : ($close ? 100 : ($p < 0 ? -1 : max(1,min(99,(int)round($p)))));
        $remaining = $moving && $p >= 0.0 ?
            max(0,(int)ceil((float)$e['profile']['duration'] - ($now - (float)$e['at']))) : -1;
        $result = ['positionPercent'=>$percent,'positionRemaining'=>$remaining,
            'positionEstimateUntil'=>in_array($state, $motionStates, true) ? time()+4 : 0];
        // Optional presentation-only projection, derived from the exact server model.
        // Never project through an asserted physical end switch or unknown position.
        if ($moving && $p >= 0.0 && !$open && !$close && $e['distance'] > 0.0) {
            $result['positionProjection'] = [
                'direction'=>$state,
                'anchor'=>(float)$e['anchor'],
                'distance'=>(float)$e['distance'],
                'elapsed'=>max(0.0, $now-(float)$e['at']),
                'profile'=>$e['profile']
            ];
        }
        return $result;
    }

    private function PositionSourceSignature(): string
    {
        $parts = [];
        foreach (['OnlineVariable','FeedbackOnlineVariable','EndOpenVariable','EndCloseVariable',
                  'MotionOpenVariable','MotionCloseVariable'] as $name) {
            $id = $this->ReadPropertyInteger($name);
            if ($id <= 0 || !IPS_VariableExists($id)) return '';
            $v = IPS_GetVariable($id);
            if ((int)($v['VariableType'] ?? -1) !== 0 || !isset($v['VariableChanged'])) return '';
            $parts[] = [$id, (bool)GetValue($id), (string)$v['VariableChanged']];
        }
        return json_encode($parts) ?: '';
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
        $feedback = $this->FeedbackOnline();
        $upId = $this->ReadPropertyInteger('MotionOpenVariable');
        $downId = $this->ReadPropertyInteger('MotionCloseVariable');
        $motionValid = $feedback && $this->BoolVarExists($upId) && $this->BoolVarExists($downId);
        $up = $motionValid && (bool)GetValue($upId);
        $down = $motionValid && (bool)GetValue($downId);
        $online = $this->Online();
        $endKnown = $online && $validEnds && ($open !== $close);
        $motionConsistent = $motionValid && !($up && $down);
        $positionValid = $online && $validEnds && !($open && $close) && ($motionConsistent || $endKnown);
        if (!$positionValid) {
            $state = 'GESTOPPT';
            $warning = 'Fahrstatus unbekannt – Rückmeldungen prüfen';
        } elseif (!$motionConsistent) {
            // End switches belong to the independently reachable original Shelly.
            // A confirmed end remains known even if the feedback Shelly is offline.
            $state = $open ? 'AUF' : 'ZU';
            $warning = 'Fahrtrückmeldung gestört – Endlage bestätigt';
        } elseif ($up) {
            $state = 'LÄUFT AUF';
        } elseif ($down) {
            $state = 'LÄUFT ZU';
        } elseif ($open) {
            $state = 'AUF';
        } elseif ($close) {
            $state = 'ZU';
        } else {
            $state = 'GESTOPPT';
        }
        $moving = in_array($state, ['LÄUFT AUF','LÄUFT ZU'], true);
        if ($moving && ($state !== $this->ReadAttributeString('State') || $started === 0)) $started = $now;
        if (!$moving) $started = 0;
        $overdue = $moving && $now - $started > max(10, min(600, $this->ReadPropertyInteger('MovementTimeoutSeconds')));
        if ($overdue) {
            $warning = $endKnown ? 'Laufmeldung länger als erwartet – Endlage bestätigt' : 'Laufmeldung länger als erwartet – Position unbekannt';
            $positionValid = $endKnown;
        }
        if ($state !== $this->ReadAttributeString('State')) $this->WriteAttributeString('State', $state);
        if ($started !== $this->ReadAttributeInteger('MovementStarted')) $this->WriteAttributeInteger('MovementStarted', $started);
        $enabled = $this->ReadPropertyBoolean('EnableControl');
        $ready = $this->Ready();
        $displayState = $state;
        if ($endKnown && ($overdue || ($state === 'LÄUFT AUF' && $open) || ($state === 'LÄUFT ZU' && $close))) {
            $displayState = $open ? 'AUF' : 'ZU';
        }
        $signal = match ($displayState) {
            'AUF' => 2,
            'ZU' => 4,
            'LÄUFT AUF' => 1,
            'LÄUFT ZU' => 3,
            default => 0
        };
        $transientOverlap = $online && $validEnds && !$open && !$close && $motionValid && $up && $down;
        $estimate = $this->Estimate($displayState, $positionValid, $open, $close,
            $this->PositionSourceSignature(), $transientOverlap);
        if (in_array($displayState, ['LÄUFT AUF','LÄUFT ZU'], true) && $positionValid) $estimate['positionEstimateUntil'] = $now + 4;
        // Last estimate is explicitly historical, never a motor-control input.
        // Persist through normal snapshots and keep it available after restart.
        $previous = json_decode($this->ReadAttributeString('LastSnapshot'), true);
        $lastPercent = $estimate['positionPercent'] >= 0 ? $estimate['positionPercent'] :
            (is_array($previous) ? ($previous['positionLastPercent'] ?? $previous['positionPercent'] ?? -1) : -1);
        $estimate['positionLastPercent'] = is_int($lastPercent) && $lastPercent >= 0 && $lastPercent <= 100 ? $lastPercent : -1;
        return array_merge($estimate, $this->LampSnapshot(), [
            'enabled' => $enabled,
            'online' => $online,
            'ready' => $ready,
            'position' => $displayState,
            'signal' => $positionValid ? $signal : 0,
            'positionKnown' => $positionValid,
            // Display-only: confirmed physical ZU feedback, independent of motion estimate.
            'endCloseConfirmed' => $online && $validEnds && $close && !$open,
            'heartbeat' => ($moving || $this->ReadAttributeInteger('LampUntil') + 3 > $now || $this->ReadAttributeBoolean('LampStopPending')) ? $now : intdiv($now, 2) * 2,
            'blinkPeriodMs' => 1600,
            'warning' => $warning,
            'source' => 'JVSchiebetor'
        ]);
    }

    private function FeedbackOnline(): bool
    {
        $id = $this->ReadPropertyInteger('FeedbackOnlineVariable');
        return $this->BoolVarExists($id) && (bool)GetValue($id);
    }

    private function LampSnapshot(): array
    {
        $id = $this->ReadPropertyInteger('LigiVariable');
        $online = $this->FeedbackOnline() && $this->BoolVarExists($id);
        $raw = $online ? ((bool)GetValue($id) ? 'ok' : 'fault') : 'unknown';
        $lamp = $this->FeedbackOnline() && $this->BoolVarExists(17910) ? (bool)GetValue(17910) : null;
        $until = $this->ReadAttributeInteger('LampUntil');
        $now = time();
        $pending = $this->ReadAttributeBoolean('LampStopPending');
        $phase = ($pending || $until > $now) ? 'active' : ($until > 0 && $now < $until + 3 ? 'after' : 'idle');
        $canStop = $until > 0 && ($phase === 'active' ||
            (!$this->ReadAttributeBoolean('LampStopConfirmed') && $lamp === true));
        return [
            'lampStopPending' => $pending,
            'lampCanStop' => $canStop,
            'lampStopRevision' => $this->ReadAttributeInteger('LampStopRevision'),
            'ligiRaw' => $raw,
            'lampOn' => $lamp,
            'lampPhase' => $phase,
            'lampRemaining' => $phase === 'active' ? max(0, $until - $now) : 0,
            'lampEnabled' => $this->ReadPropertyBoolean('EnableWarningLamp') && $this->ReadPropertyBoolean('EnableControl'),
            'lampError' => $this->ReadAttributeString('LampError')
        ];
    }

    // Only the separately installed red warning lamp is supported.
    // No motor command, protection circuit or CS320 configuration is changed.
    // Fixed device identity; no configurable switching target.
    protected function LampRPC(string $method, array $params = []): array
    {
        $this->DiagLamp('RPC_SEND', ['methode'=>$method,'parameter'=>$params]);
        $rpcStarted = microtime(true);
        $ch = curl_init('http://192.168.103.94/rpc');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['id'=>1,'method'=>$method,'params'=>(object)$params]),
            CURLOPT_CONNECTTIMEOUT_MS => 700, CURLOPT_TIMEOUT_MS => 1500,
            CURLOPT_FOLLOWLOCATION => false
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);
        $data = json_decode((string)$body, true);
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];
        $fields = ['id','output','was_on','timer_started_at','timer_duration','source',
            'in_mode','initial_state','auto_on','auto_off','auto_off_delay','ver','fw_id'];
        $this->DiagLamp('RPC_ANTWORT', ['methode'=>$method,'http'=>$status,
            'dauer_ms'=>(int)round((microtime(true)-$rpcStarted)*1000),'curl_errno'=>$curlErrno,
            'curl_fehler'=>substr($curlError,0,300),
            'rpc_fehler'=>substr((string)($data['error']['message']??''),0,300),
            'rpc_code'=>$data['error']['code']??null,'resultat'=>array_intersect_key($result,array_flip($fields)),
            'antwort_gueltig'=>is_array($data),'resultat_gueltig'=>is_array($data['result']??null)]);
        if ($status !== 200 || !is_array($data) || isset($data['error']) || !is_array($data['result'] ?? null)) {
            $reason = $curlError !== '' ? $curlError : (string)($data['error']['message'] ?? 'Antwort fehlt/ungültig');
            throw new Exception('Warnleuchte: '.$method.' (HTTP '.$status.'): '.$reason);
        }
        return $data['result'];
    }

    private function WarningLamp(bool $start): void
    {
        $this->DiagLamp('TASTENDRUCK', ['aktion'=>$start?'start':'stop']);
        if (!$start) {
            $this->QueueWarningLampStop();
            return;
        }
        if (!IPS_SemaphoreEnter('JVSchiebetorLamp_'.$this->InstanceID, 100)) {
            $this->DiagLamp('START_BLOCKIERT', ['grund'=>'Semaphore']);
            return;
        }
        try {
            $s = $this->LampSnapshot();
            if (!$s['lampEnabled'] || !$this->FeedbackOnline() || $s['lampOn'] === null ||
                IPS_GetParent(17910) !== 46468) throw new Exception('Warnleuchte nicht freigegeben oder Statusgerät offline');
            $info = $this->LampRPC('Shelly.GetDeviceInfo');
            if (($info['id'] ?? '') !== 'shellypro3-10521c3f66dc') throw new Exception('Falsches Warnleuchtengerät');
            if ($start) {
                if ($s['lampPhase'] !== 'idle' || $s['lampStopPending'] || $s['ligiRaw'] !== 'fault' || $s['lampOn'] !== false) return;
                $config = $this->LampRPC('Switch.GetConfig', ['id'=>0]);
                if (($config['in_mode'] ?? '') !== 'detached' || ($config['initial_state'] ?? '') !== 'off' ||
                    ($config['auto_on'] ?? true) !== false || ($config['auto_off'] ?? true) !== false) {
                    throw new Exception('O1: Detached, Start AUS, Auto-ON AUS, Auto-OFF AUS erforderlich');
                }
                $status = $this->LampRPC('Switch.GetStatus', ['id'=>0]);
                if (($status['output'] ?? null) !== false) throw new Exception('Warnleuchte bereits aktiv oder Zustand unbekannt');
                // Reserve the entire window before the single request; no retry on timeout.
                $this->WriteAttributeBoolean('LampStopConfirmed', false);
                $this->WriteAttributeInteger('LampUntil', time()+self::WARNING_LAMP_SECONDS);
                $this->LampRPC('Switch.Set', ['id'=>0,'on'=>true,'toggle_after'=>self::WARNING_LAMP_SECONDS]);
                IPS_LogMessage('JVSchiebetor', 'Notbetrieb: rote Warnleuchte angefordert ('.self::WARNING_LAMP_SECONDS.' s)');
            }
            $this->WriteAttributeString('LampError', '');
        } catch (Throwable $e) {
            $this->WriteAttributeString('LampError', $e->getMessage());
            IPS_LogMessage('JVSchiebetor', $e->getMessage());
        } finally {
            IPS_SemaphoreLeave('JVSchiebetorLamp_'.$this->InstanceID);
            $this->Refresh();
        }
    }

    // Queue only OFF for the independently wired warning lamp.
    // Acknowledgement is published before any network request.
    private function QueueWarningLampStop(): void
    {
        $s = $this->LampSnapshot();
        if ($s['lampStopPending'] || !$s['lampCanStop']) {
            $this->DiagLamp('STOP_NICHT_ANGENOMMEN', ['pending'=>$s['lampStopPending'],'canStop'=>$s['lampCanStop'],
                'phase'=>$s['lampPhase'],'rest_s'=>$s['lampRemaining']]);
            return;
        }
        $this->WriteAttributeInteger('LampStopAttempts', 0);
        $this->WriteAttributeInteger('LampStopRequestedAt', time());
        $this->WriteAttributeString('LampError', '');
        $this->WriteAttributeBoolean('LampStopPending', true);
        $this->WriteAttributeInteger('LampStopRevision', $this->ReadAttributeInteger('LampStopRevision')+1);
        $this->SetTimerInterval('LampStopWorker', 100);
        $this->DiagLamp('STOP_ANGENOMMEN', ['rest_s'=>$s['lampRemaining']]);
        $this->Refresh();
    }

    // Only OFF is retried; never Toggle, ON, or a motor/safety command.
    public function ProcessWarningLampStop(): void
    {
        if (!$this->ReadAttributeBoolean('LampStopPending')) {
            $this->SetTimerInterval('LampStopWorker', 0);
            return;
        }
        $lock = 'JVSchiebetorLamp_'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 100)) {
            if (time()-$this->ReadAttributeInteger('LampStopRequestedAt') >= 25) {
                $this->DiagLamp('STOP_BLOCKIERT', ['grund'=>'Semaphore 25 s']);
                $this->WriteAttributeString('LampError', 'Warnleuchte AUS nicht bestätigt – Verarbeitung blockiert');
                $this->WriteAttributeBoolean('LampStopPending', false);
                $this->SetTimerInterval('LampStopWorker', 0);
                $this->Refresh();
            } else {
                $this->SetTimerInterval('LampStopWorker', 250);
            }
            return;
        }
        try {
            $this->SetTimerInterval('LampStopWorker', 0);
            if (!$this->ReadAttributeBoolean('LampStopPending')) return;
            $attempt = $this->ReadAttributeInteger('LampStopAttempts')+1;
            $this->WriteAttributeInteger('LampStopAttempts', $attempt);
            $this->DiagLamp('STOP_VERSUCH', ['wartezeit_s'=>time()-$this->ReadAttributeInteger('LampStopRequestedAt')]);
            if (time()-$this->ReadAttributeInteger('LampStopRequestedAt') >= 25 ||
                !$this->BoolVarExists(17910) || IPS_GetParent(17910) !== 46468) {
                throw new Exception('Abschaltauftrag abgelaufen oder falsche Zuordnung');
            }
            $info = $this->LampRPC('Shelly.GetDeviceInfo');
            if (($info['id'] ?? '') !== 'shellypro3-10521c3f66dc') throw new Exception('Falsches Warnleuchtengerät');
            // Do not infer success from was_on or from cached MQTT.
            $setError = '';
            try {
                $this->LampRPC('Switch.Set', ['id'=>0,'on'=>false]);
            } catch (Throwable $e) {
                $setError = $e->getMessage();
            }
            $status = $this->LampRPC('Switch.GetStatus', ['id'=>0]);
            if (($status['output'] ?? null) !== false ||
                isset($status['timer_started_at'], $status['timer_duration'])) {
                throw new Exception('O1 AUS / Timerende nicht bestätigt'.($setError !== '' ? ': '.$setError : ''));
            }
            $this->WriteAttributeInteger('LampUntil', time());
            $this->WriteAttributeBoolean('LampStopConfirmed', true);
            $this->WriteAttributeBoolean('LampStopPending', false);
            $this->WriteAttributeString('LampError', '');
            $this->DiagLamp('STOP_BESTAETIGT', ['output'=>$status['output']??null,
                'timer_started_at'=>$status['timer_started_at']??null,'timer_duration'=>$status['timer_duration']??null]);
            IPS_LogMessage('JVSchiebetor', 'Notbetrieb: Warnleuchte AUS bestätigt (Versuch '.$attempt.')');
        } catch (Throwable $e) {
            $this->DiagLamp('STOP_FEHLER', ['fehler'=>substr($e->getMessage(),0,500)]);
            IPS_LogMessage('JVSchiebetor', 'Warnleuchte AUS Versuch '.$this->ReadAttributeInteger('LampStopAttempts').': '.$e->getMessage());
            if ($this->ReadAttributeInteger('LampStopAttempts') < self::LAMP_STOP_MAX_ATTEMPTS &&
                time()-$this->ReadAttributeInteger('LampStopRequestedAt') < 25) {
                $this->SetTimerInterval('LampStopWorker', 500);
            } else {
                $this->WriteAttributeString('LampError', 'Warnleuchte AUS nicht bestätigt: '.$e->getMessage());
                $this->WriteAttributeBoolean('LampStopPending', false);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
            $this->Refresh();
        }
    }

    // On-demand report, no Refresh(), Snapshot(), RPC, timer or write calls.
    public function ChatGPTDiagnosticReport(): string
    {
        require_once __DIR__.'/ChatGPTDiagnostic.php';
        $logs = [];
        foreach (['DiagnosisLigi','DiagnosisLamp'] as $ident) {
            try {
                $var = $this->GetIDForIdent($ident);
                $logs[$ident] = $var > 0 && IPS_VariableExists($var) ? GetValueString($var) : '';
            } catch (Throwable $e) {
                $logs[$ident] = '';
            }
        }
        $last = json_decode($this->ReadAttributeString('LastSnapshot'),true);
        $current = [
            'SW3'=>$this->DiagBool($this->ReadPropertyInteger('LigiVariable')),
            'status_shelly_online'=>$this->FeedbackOnline(),
            'tor_shelly_online'=>$this->Online(),
            'endlage_auf'=>$this->DiagBool($this->ReadPropertyInteger('EndOpenVariable')),
            'endlage_zu'=>$this->DiagBool($this->ReadPropertyInteger('EndCloseVariable')),
            'fahrt_auf'=>$this->DiagBool($this->ReadPropertyInteger('MotionOpenVariable')),
            'fahrt_zu'=>$this->DiagBool($this->ReadPropertyInteger('MotionCloseVariable')),
            'O1'=>$this->DiagBool(17910),
            'letzter_modulstatus'=>$last['position']??null,
            'letzter_modul_prozentwert'=>$last['positionPercent']??null,
            'letzter_modul_heartbeat'=>$last['heartbeat']??null,
            'notbetrieb_letzter_modulstatus'=>$last['lampPhase']??null,
            'notbetrieb_fehler'=>$this->ReadAttributeString('LampError')
        ];
        return JVSchiebetorReport::Build($this->InstanceID,'0.2.11 / Build 14',
            $logs['DiagnosisLigi'],$logs['DiagnosisLamp'],$current,time());
    }

    public function Refresh(): void
    {
        $this->PublishSnapshot(false);
    }

    private function LiveFrame(array $snapshot, string $reply = ''): array
    {
        $previous = json_decode($this->ReadAttributeString('LastSnapshot'), true);
        $seq = max(floor(microtime(true)*1000000),
            (float)$this->GetBuffer('LiveSequence')+1,
            (float)($previous['liveSeq']??0)+1);
        $snapshot['liveSeq'] = sprintf('%.0f', $seq);
        $this->SetBuffer('LiveSequence', $snapshot['liveSeq']);
        if ($reply !== '') $snapshot['liveReply'] = $reply;
        return $snapshot;
    }

    private function PublishSnapshot(bool $force, string $reply = ''): void
    {
        $snapshot = $this->Snapshot();
        $interval = 1000;
        // Do not repeatedly restart the watchdog on every incoming variable update.
        if ((int)$this->GetBuffer('LiveWatchdogInterval') !== $interval) {
            $this->SetTimerInterval('Watchdog', $interval);
            $this->SetBuffer('LiveWatchdogInterval', (string)$interval);
        }
        $data = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($data === false) return;
        $last = json_decode($this->ReadAttributeString('LastSnapshot'), true);
        if (is_array($last)) unset($last['liveSeq'], $last['liveReply']);
        $changed = $data !== json_encode($last, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $retry = $this->GetBuffer('LivePublishRetry') === '1';
        if ($force || $retry || $changed) {
            $frame = $this->LiveFrame($snapshot, $reply);
            $wire = json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($wire !== false) {
                unset($frame['liveReply']);
                $this->WriteAttributeString('LastSnapshot', json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                $this->SetBuffer('LivePublishRetry', $this->UpdateVisualizationValue($wire) ? '0' : '1');
            }
        }
        $this->DiagObserve($snapshot);
    }

    public function RequestAction($Ident, $Value)
    {
        // Read-only refresh; no motor/relay requests or changes to configuration.
        if ($Ident === 'LiveStatus') {
            $reply = '';
            if ($Value !== 'refresh') {
                if (!is_string($Value) || !preg_match('/^refresh:([a-z0-9-]{1,64})$/D', $Value, $match))
                    throw new Exception('Unbekannte Statusaktion');
                $reply = $match[1];
            }
            $now = microtime(true);
            $last = (float)$this->GetBuffer('LiveStatusRequestAt');
            if ($last > 0 && $now >= $last && $now - $last < 0.25) return;
            $this->SetBuffer('LiveStatusRequestAt', (string)$now);
            $this->PublishSnapshot(true, $reply);
            return;
        }
        if ($Ident === 'WarningLamp') {
            if ($Value !== 'start' && $Value !== 'stop') throw new Exception('Unbekannte Warnleuchtenaktion');
            $this->WarningLamp($Value === 'start');
            return;
        }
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
        $data = json_encode($this->LiveFrame($this->Snapshot()), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG |
            JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        return str_replace('__JVS_INITIAL__', $data === false ? '{}' : $data, $html);
    }
}
