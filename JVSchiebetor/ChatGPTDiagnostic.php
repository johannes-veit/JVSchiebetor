<?php
declare(strict_types=1);

/** Read-only report from the two existing, bounded diagnostic histories. */
final class JVSchiebetorReport
{
    private static function Date(int $ts): string
    {
        return (new DateTimeImmutable('@'.$ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i:s P');
    }

    private static function Rows(string $log, int $now): array
    {
        $rows = [];
        $ignored = 0;
        foreach (explode("\n", $log) as $index => $line) {
            if (trim($line) === '') continue;
            $row = json_decode($line, true);
            if (!is_array($row) || !is_int($row['ts']??null) ||
                !is_string($row['event']??null) || !is_array($row['daten']??null) ||
                $row['ts'] < $now-14*86400 || $row['ts'] > $now) {
                $ignored++;
                continue;
            }
            $rows[] = ['ts'=>$row['ts'],'event'=>$row['event'],'daten'=>$row['daten'],'index'=>$index,'line'=>$line];
        }
        usort($rows, static fn(array $a,array $b): int => ($a['ts'] <=> $b['ts']) ?: ($a['index'] <=> $b['index']));
        return [$rows,$ignored];
    }

    private static function Position(array $d): string
    {
        $p = $d['prozent']??-1;
        $percent = is_int($p) && $p >= 0 && $p <= 100 ? $p.' %' : 'unbekannt';
        return (string)($d['tor']??'UNBEKANNT').' / '.$percent.' / '.(string)($d['positionsart']??'UNBEKANNT');
    }

    private static function Duration(int $seconds): string
    {
        $seconds = max(0,$seconds);
        return sprintf('%d s (%d h %02d min %02d s)', $seconds, intdiv($seconds,3600), intdiv($seconds%3600,60), $seconds%60);
    }

    private static function Finish(array $episode, int $end, string $reason): string
    {
        $start = self::Date($episode['ts']);
        $line = $start.' | '.self::Position($episode['daten']);
        if (!$episode['confirmed']) $line .= ' | Beginn nicht erfasst';
        $line .= ' | bis '.self::Date($end).' | '.$reason.' | ';
        if ($reason === 'GRUEN' && $episode['confirmed']) {
            $line .= 'Dauer ca. '.self::Duration($end-$episode['ts']);
        } else {
            $line .= 'beobachteter Zeitabschnitt '.self::Duration($end-$episode['ts']).'; Gesamtdauer nicht gesichert';
        }
        return $line;
    }

    public static function Build(int $id, string $version, string $ligiLog, string $lampLog, array $current, int $now): string
    {
        [$ligi,$ignoredLigi] = self::Rows($ligiLog,$now);
        [$lamp,$ignoredLamp] = self::Rows($lampLog,$now);
        $out = ['=== JV SCHIEBETOR - LIGI-DIAGNOSE - SENDEN AN CHATGPT ===',
            'Modul: '.$version.' | Instanz #'.$id.' | Bericht: '.self::Date($now),
            'NUR LESEN: keine Torfahrt, keine Relais-, Netzwerk- oder Konfigurationsaenderung.',
            'Zeitraum: maximal 14 Tage, je Log max. 128 KiB; bei hoher Ereignisrate kann der Beginn fehlen.',
            'GRUEN/ROT = an Symcon gemeldetes SW3/SKS-Signal, nicht direkte LED-Messung oder Nachweis der Schutzfunktion.',
            'Position zwischen Endlagen ist eine Zeitschaetzung. SW3-Flanken und nachtraeglich gelesener Kontext koennen zeitlich abweichen.',
            'Auswertung der STATUSWECHSEL; SW3_FLANKE separat, keine Doppelzaehlung. Sekundenaufloesung.',
            'ROT kann ein normales Hindernis oder eine Stoerung sein; Ursache aus diesem Bericht allein nicht sicher ableitbar.',
            '', '=== AKTUELLER LESESTATUS ===',
            json_encode($current, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}',
            '', '=== DATENBASIS ===',
            'LIGI: '.count($ligi).' Eintraege | '.strlen($ligiLog).' Bytes | nicht ausgewertet: '.$ignoredLigi,
            'Notbetrieb: '.count($lamp).' Eintraege | '.strlen($lampLog).' Bytes | nicht ausgewertet: '.$ignoredLamp];
        if ($ligi) $out[] = 'LIGI-Verlauf: '.self::Date($ligi[0]['ts']).' bis '.self::Date($ligi[count($ligi)-1]['ts']);
        else $out[] = 'Noch kein auswertbarer LIGI-Verlauf vorhanden.';

        $previous = null;
        $episode = null;
        $episodes = [];
        $red = 0;
        $green = 0;
        $unknown = 0;
        $edgeRed = 0;
        $edgeGreen = 0;
        $lastRed = null;
        $states = [];
        $onlinePrevious = null;
        $offlineSince = null;
        $offlineIntervals = [];
        $offlineBoundaries = [];
        $redTimes = [];
        $lastStatus = null;
        foreach ($ligi as $row) {
            $d = $row['daten'];
            $ts = $row['ts'];
            if ($row['event']==='SW3_FLANKE') {
                if (($d['ereigniswert']??null)===false) $edgeRed++;
                elseif (($d['ereigniswert']??null)===true) $edgeGreen++;
                continue;
            }
            if ($row['event']!=='STATUSWECHSEL') continue;
            $color = $d['ligi']??'UNBEKANNT';
            if (!in_array($color,['GRUEN','ROT','UNBEKANNT'],true)) $color='UNBEKANNT';
            if (($d['shelly_status']??null)!==true) $color='UNBEKANNT';
            $online = $d['shelly_status']??null;
            if ($online===false && $onlinePrevious!==false) {
                $offlineSince = ['ts'=>$ts,'confirmed'=>$onlinePrevious===true];
                $offlineBoundaries[] = $ts;
            } elseif ($online===true && $onlinePrevious===false && $offlineSince!==null) {
                $offlineIntervals[] = self::Date($offlineSince['ts']).' bis '.self::Date($ts).' | '.
                    ($offlineSince['confirmed']?'Dauer ca. ':'Beginn nicht erfasst; beobachtet ').self::Duration($ts-$offlineSince['ts']);
                $offlineBoundaries[] = $ts;
                $offlineSince = null;
            } elseif ($online===null && $offlineSince!==null) {
                $offlineIntervals[] = self::Date($offlineSince['ts']).' | Ende nicht erfasst (Online-Status unbekannt)';
                $offlineSince = null;
            }
            $onlinePrevious = $online;
            $lastStatus = $ts;
            if ($color===$previous) continue;
            if ($episode!==null) {
                $episodes[] = self::Finish($episode,$ts,$color);
                $episode=null;
            }
            if ($color==='ROT') {
                $confirmed = $previous==='GRUEN';
                if ($confirmed) {
                    $red++;
                    $lastRed=$ts;
                    $redTimes[]=$ts;
                    $state=(string)($d['tor']??'UNBEKANNT');
                    if (!in_array($state,['AUF','ZU','LÄUFT AUF','LÄUFT ZU','GESTOPPT'],true)) $state='UNBEKANNT';
                    $states[$state]=($states[$state]??0)+1;
                }
                $episode=['ts'=>$ts,'confirmed'=>$confirmed,'daten'=>$d];
            } elseif ($color==='GRUEN' && $previous==='ROT') $green++;
            elseif ($color==='UNBEKANNT') $unknown++;
            $previous=$color;
        }
        if ($episode!==null) {
            $same = ($current['status_shelly_online']??null)===true && ($current['SW3']??null)===false;
            $episodes[] = self::Finish($episode,$lastStatus??$episode['ts'],
                $same?'noch ROT beim Abruf (Ende offen)':'Ende nicht im Verlauf erfasst');
        }
        if ($offlineSince!==null) $offlineIntervals[] = self::Date($offlineSince['ts']).' | Ende nicht im Verlauf erfasst';
        $near=0;
        foreach ($redTimes as $ts) {
            foreach ($offlineBoundaries as $boundary) {
                if (abs($ts-$boundary)<=10) {$near++;break;}
            }
        }
        $out[]='';
        $out[]='=== LIGI-AUSWERTUNG ===';
        $out[]='Beobachtete GRUEN -> ROT: '.$red.' | ROT -> GRUEN: '.$green.' | Abschnitte UNBEKANNT: '.$unknown;
        $out[]='Separate SW3-Flanken (nicht addieren): ROT '.$edgeRed.' / GRUEN '.$edgeGreen;
        $out[]='Letzter sicher beobachteter GRUEN -> ROT-Wechsel: '.($lastRed===null?'nicht im Verlauf':self::Date($lastRed));
        $out[]='ROT-Wechsel nach Torstatus (nur GRUEN -> ROT):';
        foreach (['ZU','AUF','LÄUFT AUF','LÄUFT ZU','GESTOPPT','UNBEKANNT'] as $state) $out[]='  '.$state.': '.($states[$state]??0);
        $out[]='Haeufigkeiten sind keine Stoerungsraten (Verweildauer je Torstatus nicht normiert).';
        $out[]='';
        $out[]='=== BEOBACHTETE ROT-ABSCHNITTE ===';
        foreach ($episodes ?: ['Keine ROT-Abschnitte in STATUSWECHSEL erfasst.'] as $line) $out[]=$line;
        $out[]='';
        $out[]='=== STATUS-SHELLY / KOMMUNIKATION ===';
        foreach ($offlineIntervals ?: ['Keine Offline-Abschnitte im erhaltenen LIGI-Verlauf erfasst.'] as $line) $out[]=$line;
        $out[]='GRUEN -> ROT innerhalb +/- 10 s einer beobachteten Offline-/Online-Flanke: '.$near.' / '.$red.' (zeitliche Naehe, kein Ursachennachweis).';
        $out[]='';
        $out[]='=== VOLLSTAENDIGER LIGI-VERLAUF (chronologisch, erhaltene gueltige Eintraege) ===';
        foreach ($ligi as $row) $out[]=$row['line'];
        $out[]='';
        $out[]='=== VOLLSTAENDIGER NOTBETRIEB-VERLAUF (chronologisch, erhaltene gueltige Eintraege) ===';
        foreach ($lamp as $row) $out[]=$row['line'];
        $out[]='';
        $out[]='=== ENDE DER DIAGNOSE ===';
        return implode("\n",$out)."\n";
    }
}
