<?php
declare(strict_types=1);
// No hardware, no network, no motor or lamp commands.
class IPSModule {
    private array $buffers=[];
    public function GetBuffer($key){return $this->buffers[$key]??'';}
    public function SetBuffer($key,$value){$this->buffers[$key]=$value;}
}
require __DIR__.'/../JVSchiebetor/module.php';
class SimGate extends JVSchiebetor {
    public float $clock=1000.0;
    protected function EstimateNow(): float {return $this->clock;}
}
function sample(SimGate $g,string $state,bool $valid=true,bool $open=false,bool $close=false,float $dt=0.0): array {
    $g->clock += $dt;
    $m=new ReflectionMethod(JVSchiebetor::class,'Estimate');
    return $m->invoke($g,$state,$valid,$open,$close);
}
function ok(bool $pass,string $label): void {
    if (!$pass) throw new RuntimeException($label);
    echo "OK ".$label.PHP_EOL;
}
$g=new SimGate();
ok(sample($g,'ZU',true,false,true)['positionPercent']===100,'closed calibration');
$x=sample($g,'LÄUFT AUF',true,false,true);
ok($x['positionPercent']===100 && $x['positionRemaining']===33,'departure calibration/full opening');
$x=sample($g,'LÄUFT AUF',true,false,false,2);
ok($x['positionPercent']<100 && $x['positionPercent']>90,'soft start');
$last=$x['positionPercent'];
for($i=0;$i<3;$i++) $x=sample($g,'LÄUFT AUF',true,false,false,4);
ok($x['positionPercent']<$last && $x['positionPercent']>0,'moving without command');
$x=sample($g,'GESTOPPT',true,false,false,0.2);
$stop=$x['positionPercent'];
ok($stop>0 && $stop<100 && $x['positionRemaining']===-1,'stop freezes position');
ok(sample($g,'GESTOPPT',true,false,false,2)['positionPercent']===$stop,'stationary position retained');
sample($g,'LÄUFT ZU');
$x=sample($g,'LÄUFT ZU',true,false,false,4);
ok($x['positionPercent']>$stop,'reversal moves towards closed');
ok(sample($g,'LÄUFT ZU',true,false,true,1)['positionPercent']===100,'physical target wins over motion relay');
ok(sample($g,'ZU',true,false,true,1)['positionPercent']===100,'closed target stable');
sample($g,'LÄUFT AUF',true,false,true);
ok(sample($g,'LÄUFT AUF',true,false,false,6)['positionPercent']===-1,'unobserved gap invalidates estimate');
ok(sample($g,'GESTOPPT',false)['positionPercent']===-1,'offline invalidates estimate');
ok(sample($g,'LÄUFT AUF',true,true,false,1)['positionPercent']===0,'new physical open reference during drive');
ok(sample($g,'GESTOPPT',true,true,true)['positionPercent']===-1,'contradictory ends invalid');
$g=new SimGate();
ok(sample($g,'LÄUFT ZU',true,true,false)['positionRemaining']===44,'startup from open departure');
for($i=0;$i<11;$i++) $x=sample($g,'LÄUFT ZU',true,false,false,4);
ok($x['positionPercent']===99,'no 100 without actual end');
ok(sample($g,'ZU',true,false,true)['positionPercent']===100,'end reanchors');
echo "Position simulation passed.".PHP_EOL;
