<?php
declare(strict_types=1);

/** Passive, bounded local diagnostic history; no actuator or network calls. */
trait JVSchiebetorDiagnostics
{
    private const DIAG_RETENTION = 14 * 86400;
    private const DIAG_LIMIT = 131072;
    private const DIAG_IDENTIFIERS = ['DiagnosisLigi', 'DiagnosisLamp'];

    private function DiagCreate(): void
    {
        $this->RegisterVariableString('DiagnosisLigi', 'Diagnose LIGI – 14 Tage', [], 90);
        $this->RegisterVariableString('DiagnosisLamp', 'Diagnose Notbetrieb – 14 Tage', [], 91);
    }

    private function DiagTrim(string $old, string $append, int $now): string
    {
        $lines = explode("\n", $old.($old !== '' && $append !== '' ? "\n" : '').$append);
        $keep = [];
        $bytes = 0;
        for ($i=count($lines)-1; $i>=0; $i--) {
            $line = $lines[$i];
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['ts']) || !is_int($row['ts']) ||
                $row['ts'] < $now-self::DIAG_RETENTION) continue;
            $size = strlen($line) + ($keep ? 1 : 0);
            if ($bytes+$size > self::DIAG_LIMIT) break;
            $keep[] = $line;
            $bytes += $size;
        }
        return implode("\n", array_reverse($keep));
    }

    private function DiagStore(string $ident, string $append = ''): bool
    {
        $locked = false;
        $lock = 'JVSchiebetorDiag_'.$this->InstanceID;
        try {
            if (!in_array($ident, self::DIAG_IDENTIFIERS, true)) return false;
            $id = $this->GetIDForIdent($ident);
            if (!IPS_VariableExists($id)) return false;
            $locked = IPS_SemaphoreEnter($lock, 20);
            if (!$locked) return false; // diagnostics must never block gate processing
            $old = (string)GetValue($id);
            $new = $this->DiagTrim($old, $append, time());
            return $new === $old || SetValueString($id, $new);
        } catch (Throwable $e) {
            // Diagnostics must not change the behavior of the control path.
            return false;
        } finally {
            if ($locked) {
                try { IPS_SemaphoreLeave($lock); } catch (Throwable $e) {}
            }
        }
    }

    private function DiagAppend(string $ident, string $event, array $data = [], ?int $ts = null): bool
    {
        try {
            $now = $ts ?? time();
            $local = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Berlin'));
            $row = ['ts'=>$now,'zeit'=>$local->format('Y-m-d H:i:s P'),'event'=>$event,'daten'=>$data];
            $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return is_string($line) && $this->DiagStore($ident, $line);
        } catch (Throwable $e) { return false; }
    }

    private function DiagBool(int $id): ?bool
    {
        return $this->BoolVarExists($id) ? (bool)GetValue($id) : null;
    }

    private function DiagContext(array $s): array
    {
        $raw = $s['ligiRaw'] ?? 'unknown';
        $context = [
            'ligi'=>$raw==='ok'?'GRUEN':($raw==='fault'?'ROT':'UNBEKANNT'),
            'SW3'=>$this->DiagBool($this->ReadPropertyInteger('LigiVariable')),
            'tor'=>$s['position']??'UNBEKANNT',
            'prozent'=>$s['positionPercent']??-1,
            'fahrstatus_gueltig'=>$s['positionKnown']??false,
            'positionsart'=>($s['positionPercent']??-1)<0?'UNBEKANNT':
                (in_array($s['positionPercent'],[0,100],true)?'ENDLAGE':'ZEITSCHAETZUNG'),
            'letzter_prozentwert'=>$s['positionLastPercent']??-1,
            'endlage_auf'=>$this->DiagBool($this->ReadPropertyInteger('EndOpenVariable')),
            'endlage_zu'=>$this->DiagBool($this->ReadPropertyInteger('EndCloseVariable')),
            'fahrt_auf'=>$this->DiagBool($this->ReadPropertyInteger('MotionOpenVariable')),
            'fahrt_zu'=>$this->DiagBool($this->ReadPropertyInteger('MotionCloseVariable')),
            'shelly_tor'=>$this->Online(),
            'shelly_status'=>$this->FeedbackOnline(),
            'O1'=>$this->DiagBool(17910),
            'notbetrieb'=>$s['lampPhase']??'unknown'
        ];
        return $context;
    }

    private function DiagObserve(array $s): void
    {
        try {
            $c = $this->DiagContext($s);
            // Do not log every percentage step or heartbeat.
            $key = $c;
            unset($key['prozent'], $key['letzter_prozentwert']);
            unset($key['positionsart']);
            $sig = json_encode($key);
            if ($sig !== $this->GetBuffer('DiagLigiSignature') &&
                $this->DiagAppend('DiagnosisLigi', 'STATUSWECHSEL', $c)) {
                $this->SetBuffer('DiagLigiSignature', $sig ?: '');
            }
            $error = (string)($s['lampError']??'');
            $lamp = ['phase'=>$s['lampPhase']??'unknown','O1'=>$c['O1'],
                'online'=>$c['shelly_status'],'pending'=>$s['lampStopPending']??false,
                'error'=>substr($error,0,500),'revision'=>$s['lampStopRevision']??0];
            $ls = json_encode($lamp, JSON_INVALID_UTF8_SUBSTITUTE);
            if ($ls !== $this->GetBuffer('DiagLampSignature') &&
                $this->DiagAppend('DiagnosisLamp', 'STATUSWECHSEL', $lamp)) {
                $this->SetBuffer('DiagLampSignature', $ls ?: '');
            }
            // Existing watchdog also removes expired history during quiet periods.
            $hour = (string)intdiv(time(),3600);
            if ($hour !== $this->GetBuffer('DiagPruneHour')) {
                $ok = true;
                foreach (self::DIAG_IDENTIFIERS as $ident) $ok = $this->DiagStore($ident) && $ok;
                if ($ok) $this->SetBuffer('DiagPruneHour', $hour);
            }
        } catch (Throwable $e) {}
    }

    private function DiagInputEvent(int $id, array $data, int $ts): void
    {
        try {
            $isLigi = $id === $this->ReadPropertyInteger('LigiVariable');
            if (!$isLigi && $id !== 17910) return;
            if (!isset($data[0],$data[1]) || !$data[1] || !is_bool($data[0])) return;
            $s = json_decode($this->ReadAttributeString('LastSnapshot'),true);
            $c = $this->DiagContext(is_array($s)?$s:[]);
            // The event payload is the value of this update, not a later read.
            $c['ereigniswert'] = $data[0];
            $c['variablen_id'] = $id;
            $c['status_beim_auslesen'] = true;
            if ($isLigi) {
                $c['ereignisfarbe'] = $data[0]?'GRUEN':'ROT';
                $this->DiagAppend('DiagnosisLigi','SW3_FLANKE',$c,$ts);
            } else {
                $this->DiagAppend('DiagnosisLamp','O1_FLANKE',$c,$ts);
            }
        } catch (Throwable $e) {}
    }

    private function DiagLamp(string $event, array $data = []): void
    {
        try {
            $data['revision'] = $this->ReadAttributeInteger('LampStopRevision');
            $data['versuch'] = $this->ReadAttributeInteger('LampStopAttempts');
            $data['O1_mqtt'] = $this->DiagBool(17910);
            $data['status_online'] = $this->FeedbackOnline();
            $data['pending'] = $this->ReadAttributeBoolean('LampStopPending');
            $this->DiagAppend('DiagnosisLamp',$event,$data);
        } catch (Throwable $e) {}
    }
}
