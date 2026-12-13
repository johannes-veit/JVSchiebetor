<?php
declare(strict_types=1);
require __DIR__.'/../JVSchiebetor/ChatGPTDiagnostic.php';
$n=1797165000;
function row(int $t,string $color,string $tor='ZU',bool $online=true,string $event='STATUSWECHSEL',array $extra=[]):string {
    return json_encode(['ts'=>$t,'event'=>$event,'daten'=>array_merge(['ligi'=>$color,'tor'=>$tor,'prozent'=>$tor==='ZU'?100:0,'shelly_status'=>$online],$extra)],JSON_UNESCAPED_UNICODE);
}
function ok(bool $pass,string $name):void{if(!$pass)throw new RuntimeException($name);echo "OK $name\n";}
function build(array $rows,array $current=[],array $lamp=[]):string{global $n;return JVSchiebetorReport::Build(35908,'0.2.9 / Build 12',implode("\n",$rows),implode("\n",$lamp),$current,$n);}
$r=build([]);ok(str_contains($r,'Noch kein auswertbarer'),'empty');
$g=row($n-100,'GRUEN');$red=row($n-90,'ROT','AUF');$green=row($n-80,'GRUEN','AUF');
$r=build([$g,$red,row($n-85,'ROT','GESTOPPT'),$green,row($n-90,'ROT','AUF',true,'SW3_FLANKE',['ereigniswert'=>false]),row($n-80,'GRUEN','AUF',true,'SW3_FLANKE',['ereigniswert'=>true])]);
ok(str_contains($r,'GRUEN -> ROT: 1 | ROT -> GRUEN: 1'),'no duplicate color count');
ok(str_contains($r,'Dauer ca. 10 s'),'complete duration');
ok(str_contains($r,'  AUF: 1'),'position at onset');
ok(str_contains($r,'ROT 1 / GRUEN 1'),'edges separate');
$r=build([$red,$green]);ok(str_contains($r,'Beginn nicht erfasst')&&!str_contains($r,'Dauer ca. 10 s'),'left censored red');
$r=build([$g,$red,row($n-85,'UNBEKANNT','AUF',false),row($n-82,'ROT','AUF',true),$green]);ok(str_contains($r,'Gesamtdauer nicht gesichert')&&str_contains($r,'Dauer ca. 3 s'),'offline splits interval');
ok(str_contains($r,'Flanke: 1 / 1'),'temporal proximity');
$r=build([$g,$red],['status_shelly_online'=>true,'SW3'=>false]);ok(str_contains($r,'noch ROT beim Abruf (Ende offen)'),'ongoing red');
$r=build([$green,$g,$red,'invalid',row($n-15*86400,'ROT'),row($n+2,'ROT')]);ok(str_contains($r,'nicht ausgewertet: 3'),'invalid expired future excluded');
ok(strpos($r,$g)<strpos($r,$red)&&strpos($r,$red)<strpos($r,$green),'chronological sort');
$lamp=json_encode(['ts'=>$n-10,'event'=>'STOP_FEHLER','daten'=>['fehler'=>'HTTP 0']]);$r=build([$g],[],[$lamp]);ok(str_contains($r,$lamp),'lamp raw report');
ok(str_ends_with($r,"=== ENDE DER DIAGNOSE ===\n"),'complete footer');
