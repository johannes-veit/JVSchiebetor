<?php
declare(strict_types=1);
// Isolated stop path: all RPC replies mocked, never contacts hardware.
class IPSModule {
    public int $InstanceID=35908;
    public array $attrs=['LampUntil'=>0,'LampStopPending'=>false,'LampStopConfirmed'=>false,'LampStopAttempts'=>0,'LampStopRevision'=>0,'LampStopRequestedAt'=>0,'LampError'=>''];
    public array $timers=[];
    public function ReadAttributeBoolean($k){return (bool)$this->attrs[$k];}
    public function ReadAttributeInteger($k){return (int)$this->attrs[$k];}
    public function WriteAttributeBoolean($k,$v){$this->attrs[$k]=$v;}
    public function WriteAttributeInteger($k,$v){$this->attrs[$k]=$v;}
    public function WriteAttributeString($k,$v){$this->attrs[$k]=$v;}
    public function SetTimerInterval($k,$v){$this->timers[$k]=$v;}
}
function IPS_VariableExists($id){return $id===17910;}
function IPS_GetVariable($id){return ['VariableType'=>0];}
function IPS_GetParent($id){return 46468;}
function IPS_SemaphoreEnter($n,$ms){return true;}
function IPS_SemaphoreLeave($n){}
function IPS_LogMessage($a,$b){}
require __DIR__.'/../JVSchiebetor/module.php';
class SimStop extends JVSchiebetor {
    public array $calls=[];
    public array $replies=[];
    public function Refresh(): void {}
    protected function LampRPC(string $method,array $params=[]): array {
        $this->calls[]=[$method,$params];
        if ($method==='Shelly.GetDeviceInfo') return ['id'=>'shellypro3-10521c3f66dc'];
        if ($method==='Switch.Set' && $params!==['id'=>0,'on'=>false]) throw new RuntimeException('Unexpected non-OFF');
        $reply=array_shift($this->replies);
        if ($reply instanceof Throwable) throw $reply;
        return $reply;
    }
}
function check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "OK ".$label.PHP_EOL;}
function begin(SimStop $s): void {
    $s->attrs['LampUntil']=time()+300;
    $s->attrs['LampStopRequestedAt']=time();
    $s->attrs['LampStopPending']=true;
}
$s=new SimStop();begin($s);
$s->replies=[['was_on'=>true],['output'=>false]];
$s->ProcessWarningLampStop();
check(!$s->attrs['LampStopPending'] && $s->attrs['LampStopConfirmed'],'first OFF confirmed');
check(abs($s->attrs['LampUntil']-time())<=1,'start after-delay on confirmed OFF');
check($s->timers['LampStopWorker']===0,'stop timer disabled');
$s=new SimStop();begin($s);
$s->replies=[new Exception('timeout'),['output'=>false]];
$s->ProcessWarningLampStop();
check($s->attrs['LampStopConfirmed'],'lost response but actual OFF confirmed');
$s=new SimStop();begin($s);$deadline=$s->attrs['LampUntil'];
$s->replies=[['was_on'=>true],['output'=>true],['was_on'=>true],['output'=>false]];
$s->ProcessWarningLampStop();
check($s->attrs['LampStopPending'] && $s->attrs['LampUntil']===$deadline && $s->timers['LampStopWorker']===500,'OFF still on: bounded retry, retain deadline');
$s->ProcessWarningLampStop();
check($s->attrs['LampStopConfirmed'] && !$s->attrs['LampStopPending'],'retry confirmed');
$s=new SimStop();begin($s);$deadline=$s->attrs['LampUntil'];
$s->replies=[['was_on'=>true],['output'=>false,'timer_started_at'=>123,'timer_duration'=>300],['was_on'=>false],['output'=>true],new Exception('timeout'),['output'=>true]];
for($i=0;$i<3;$i++)$s->ProcessWarningLampStop();
check(!$s->attrs['LampStopPending'] && !$s->attrs['LampStopConfirmed'] && $s->attrs['LampError']!=='' && $s->attrs['LampUntil']===$deadline,'three failures: honest error, no fake confirmation');
check($s->timers['LampStopWorker']===0,'no unbounded retry');
$count=count($s->calls);$s->ProcessWarningLampStop();check(count($s->calls)===$count,'no stale retry after completion');
echo "Stop simulation passed.".PHP_EOL;
