<?php
declare(strict_types=1);
require __DIR__.'/../JVSchiebetor/Diagnostics.php';
class SimDiag {
    use JVSchiebetorDiagnostics;
    public function trim(string $old,string $append,int $now):string {return $this->DiagTrim($old,$append,$now);}
}
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo "OK ".$label.PHP_EOL;}
$g=new SimDiag();$now=1800000000;
$row=fn($ts,$data)=>json_encode(['ts'=>$ts,'daten'=>$data],JSON_UNESCAPED_UNICODE);
$old=$row($now-14*86400-1,'expired');
$edge=$row($now-14*86400,'edge');
$new=$row($now,'new');
check($g->trim($old."\n".$edge,$new,$now)===$edge."\n".$new,'14 day retention');
check($g->trim($old,'',$now)==='','purge with no new event');
check($g->trim("bad\n".$edge,$new,$now)===$edge."\n".$new,'malformed line rejected');
$lines=[];for($i=0;$i<900;$i++)$lines[]=$row($now-900+$i,str_repeat('ä',200));
$out=$g->trim(implode("\n",$lines),$new,$now);
check(strlen($out)<=131072,'byte cap');
check(str_ends_with($out,$new),'latest entry retained');
check(!str_contains($out,$lines[0]),'oldest discarded');
check(count(array_filter(explode("\n",$out),fn($s)=>!is_array(json_decode($s,true))))===0,'complete valid JSON records');
echo "Diagnostics retention simulation passed.".PHP_EOL;
