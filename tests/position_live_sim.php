<?php
declare(strict_types=1);
// No hardware or network. Actual module methods with simulated Symcon state.
class IPSModule {
    public int $InstanceID=35908;
    public array $buffers=[],$attrs=[],$props=[],$timers=[],$sent=[];
    public bool $sendOK=true;
    public function GetBuffer($k){return $this->buffers[$k]??'';}
    public function SetBuffer($k,$v){$this->buffers[$k]=$v;}
    public function ReadPropertyInteger($k){return (int)($this->props[$k]??0);}
    public function ReadPropertyBoolean($k){return (bool)($this->props[$k]??false);}
    public function ReadAttributeString($k){return (string)($this->attrs[$k]??'');}
    public function ReadAttributeInteger($k){return (int)($this->attrs[$k]??0);}
    public function ReadAttributeBoolean($k){return (bool)($this->attrs[$k]??false);}
    public function WriteAttributeString($k,$v){$this->attrs[$k]=$v;}
    public function WriteAttributeInteger($k,$v){$this->attrs[$k]=$v;}
    public function SetTimerInterval($k,$v){$this->timers[]=[$k,$v];}
    public function UpdateVisualizationValue($data){$this->sent[]=$data;return $this->sendOK;}
}
$GLOBALS['vars']=[];
function IPS_VariableExists($id){return isset($GLOBALS['vars'][$id]);}
function IPS_GetVariable($id){return ['VariableType'=>0,'VariableChanged'=>$GLOBALS['vars'][$id][1]];}
function GetValue($id){return $GLOBALS['vars'][$id][0];}
function IPS_ScriptExists($id){return in_array($id,[12119,29055,26612],true);}
function IPS_RunScript($id){throw new RuntimeException('Unexpected motor command');}
require __DIR__.'/../JVSchiebetor/module.php';
class SimGate extends JVSchiebetor {
    public float $clock=1000.0;
    protected function EstimateNow():float{return $this->clock;}
}
function setup():SimGate{
    $g=new SimGate();
    $g->props=['OnlineVariable'=>56731,'FeedbackOnlineVariable'=>20465,'EndOpenVariable'=>44652,'EndCloseVariable'=>56808,
      'MotionOpenVariable'=>56511,'MotionCloseVariable'=>32243,'LigiVariable'=>47901,'RelayOpenVariable'=>27549,
      'RelayCloseVariable'=>30180,'RelayStopVariable'=>49383,'ScriptOpen'=>12119,'ScriptStop'=>29055,'ScriptClose'=>26612,
      'MovementTimeoutSeconds'=>90,'EnableControl'=>true,'EnableWarningLamp'=>true];
    foreach([56731,20465,44652,56808,56511,32243,47901,27549,30180,49383,17910] as $id)$GLOBALS['vars'][$id]=[false,1000];
    foreach([56731,20465,56808,47901,49383] as $id)$GLOBALS['vars'][$id]=[true,1000];
    $g->attrs['State']='GESTOPPT';
    return $g;
}
function setv($id,$v,$t){$GLOBALS['vars'][$id]=[$v,$t];}
function snap(SimGate $g,float $dt=0):array{
    $g->clock+=$dt;
    $m=new ReflectionMethod(JVSchiebetor::class,'Snapshot');
    $s=$m->invoke($g);
    $g->attrs['LastSnapshot']=json_encode($s);
    return $s;
}
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException($name);echo "OK ".$name.PHP_EOL;}
$g=setup();$s=snap($g);
check($s['position']==='ZU'&&$s['positionPercent']===100&&$s['endCloseConfirmed']===true,'closed calibration');
setv(47901,false,1000);$s=snap($g);
check($s['endCloseConfirmed']===true&&$s['ligiRaw']==='fault','closed feedback and raw fault remain independent');
setv(47901,true,1000);
setv(20465,false,1001);$s=snap($g,1);
check($s['position']==='ZU'&&$s['positionPercent']===100&&$s['positionKnown']&&$s['warning']!=='','independent closed end survives feedback outage');
setv(20465,true,1002);setv(56511,true,1002);$s=snap($g,1);
setv(56808,false,1003);$s=snap($g,1);
check($s['endCloseConfirmed']===false,'leaving physical closed end restores status visibility');
$s=snap($g,3);$before=$s['positionPercent'];
check($before>0&&$before<100,'actual direction updates estimate');
$s=snap($g,7);
check($s['positionPercent']>0&&$s['positionPercent']<$before,'late watchdog same direction and timestamps retains estimate');
setv(56511,false,1014);$s=snap($g,1);$stopped=$s['positionPercent'];
$s=snap($g,8);
check($s['position']==='GESTOPPT'&&$s['positionPercent']===$stopped,'stationary estimate retained through delayed watchdog');
setv(32243,true,1023);$s=snap($g,1);$s=snap($g,2);$before=$s['positionPercent'];
setv(56511,true,1026);$s=snap($g,0.2);
check($s['positionPercent']===-1&&$s['positionLastPercent']===$before&&!$s['positionKnown'],'overlap retains historical estimate only');
setv(32243,false,1027);$s=snap($g,0.7);
check($s['position']==='LÄUFT AUF'&&$s['positionPercent']===$before,'brief overlap resumes estimate without inventing motion');
$s=snap($g,2);$before=$s['positionPercent'];
setv(20465,false,1030);$s=snap($g,1);
check($s['positionPercent']===-1&&$s['positionLastPercent']===$before,'real feedback outage marks history');
setv(20465,true,1031);$s=snap($g,1);
check($s['positionPercent']===-1&&$s['positionLastPercent']===$before,'no fabricated live estimate after offline gap');
setv(44652,true,1032);$s=snap($g,1);
check($s['position']==='AUF'&&$s['positionPercent']===0,'target end wins over lingering motion');
setv(56808,true,1033);$s=snap($g,1);
check(!$s['positionKnown']&&$s['positionPercent']===-1&&$s['endCloseConfirmed']===false,'contradictory ends rejected');
$g=setup();snap($g);setv(56511,true,1001);snap($g,1);setv(56808,false,1002);snap($g,1);
$s=snap($g,3);$before=$s['positionPercent'];
// Same current direction, changed timestamp proves intervening transition.
setv(56511,true,1008);$s=snap($g,7);
check($s['positionPercent']===-1&&$s['positionLastPercent']===$before,'changed source timestamp invalidates unsupervised gap');
$g=setup();$g->sendOK=false;$g->Refresh();$sent=count($g->sent);
check($g->buffers['LivePublishRetry']==='1','failed publication marked for retry');
$g->sendOK=true;$g->Refresh();
check(count($g->sent)===$sent+1&&$g->buffers['LivePublishRetry']==='0','failed publication retried');
check(count($g->timers)===1,'same watchdog interval not restarted');
$before=count($g->sent);$g->RequestAction('LiveStatus','refresh');
check(count($g->sent)===$before+1,'read-only refresh forces current snapshot');
echo "Position/live simulation passed.".PHP_EOL;
