<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/priority_coordinator.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/ghl_client.php';
use SyncV3\{PriorityCoordinator,ApiFailure,HttpClient,GhlClient};
function check(bool $ok,string $name):void { if (!$ok) throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name.PHP_EOL; }
function expectFailure(callable $fn,string $reason):void {
    try {$fn();} catch (ApiFailure $e) {check($e->reason===$reason,$reason);return;}
    throw new RuntimeException('FAIL expected '.$reason);
}
function cleanup(string $p):void {if (!is_dir($p)){unlink($p);return;}foreach(new FilesystemIterator($p) as $f)cleanup($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-pacing-'.bin2hex(random_bytes(8));mkdir($root,0700);
$defaults=require dirname(__DIR__,2).'/lib/sync_v3/defaults.php';$policy=$defaults['coordination'];
$wall=2000000000;$tick=1000000000;$waits=[];$onSleep=null;$all=[];
function coord(string $loc,int $project=1,string $group='daily',array $override=[]):PriorityCoordinator {
    global $root,$policy,$wall,$tick,$waits,$onSleep,$all;
    $c=new PriorityCoordinator($root,$loc,$project,$group,array_replace($policy,$override),
        static function()use(&$wall):int{return $wall;},static function()use(&$tick):int{return $tick;},
        static function(int $us)use(&$tick,&$waits,&$onSleep):void {$waits[]=$us;$tick+=$us*1000;if($onSleep!==null)$onSleep();});
    $all[]=$c;return $c;
}
function admit(PriorityCoordinator $c,string $lane='stage_daily'):void {if(!$c->start()||$c->enterLane($lane)['decision']!=='admitted')throw new RuntimeException('fixture_admission');}
function quota(string $loc):array {global $root;return json_decode(file_get_contents($root.'/location-'.hash('sha256',$loc).'/quota.json'),true,512,JSON_THROW_ON_ERROR);}
try {
    check($policy['min_request_interval_ms']===250,'default pacing is 250ms');
    foreach ([-1,5001,'250',null] as $invalid) {
        try {coord('invalid',1,'daily',['min_request_interval_ms'=>$invalid]);throw new RuntimeException('FAIL invalid pacing');}
        catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_coordinator_policy','invalid pacing policy rejected');}
    }
    $a=coord('fast');admit($a);$b=$a->budget(20);$starts=[];$durations=[0,100000000,400000000,0];
    $client=new GhlClient(new HttpClient(static function()use(&$tick,&$starts,&$durations){$starts[]=$tick;$tick+=array_shift($durations);return ['status'=>200,'body'=>'{"contacts":[]}','errno'=>0];}),$b,'mock','fast');
    $client->searchContacts('email','mock@example.invalid');check($waits===[],'first request at new location has no sleep');
    $client->searchContacts('email','mock@example.invalid');check($starts[1]-$starts[0]===250000000&&array_sum($waits)===250000,'fast transport waits full interval');
    $waits=[];$client->searchContacts('email','mock@example.invalid');check($starts[2]-$starts[1]===250000000&&array_sum($waits)===150000,'elapsed HTTP time deducted');
    $waits=[];$client->searchContacts('email','mock@example.invalid');check($starts[3]-$starts[2]===400000000&&$waits===[],'slow transport adds no sleep');
    check($b->used()===4&&count(quota('fast')['requests'])===4,'one reservation per dispatch');
    $a->leaveLane();check($a->enterLane('terminal_daily')['decision']==='admitted','P2 admits normally');$b=$a->budget(20);$waits=[];$b->reserve();check(array_sum($waits)===250000,'conservative lane handoff pacing');$a->close();
    $a=coord('fast',2,'historical');admit($a,'stage_historical');$waits=[];$a->budget(17)->reserve();check(array_sum($waits)===250000&&count(quota('fast')['requests'])===6,'new project group shares pacing via admission guard');$a->close();
    $a=coord('isolated');admit($a);$waits=[];$a->budget(20)->reserve();check($waits===[],'different location does not inherit pacing');$a->close();
    $a=coord('disabled',1,'daily',['min_request_interval_ms'=>0]);admit($a);$b=$a->budget(20);$waits=[];$b->reserve();$b->reserve();check($waits===[]&&$b->used()===2,'explicit zero disables pacing');$a->close();
    $a=coord('priority',1,'historical');admit($a,'stage_historical');$b=$a->budget(17);$b->reserve();$d=coord('priority',2,'daily');$waits=[];$onSleep=static function()use($d){$d->start();};
    expectFailure(static function()use($b){$b->reserve();},'priority_yield');$onSleep=null;
    check(array_sum($waits)===50000&&$b->used()===1&&count(quota('priority')['requests'])===1,'yield during sleep consumes no reservation');$a->close();$d->close();
    $a=coord('midnight');admit($a);$dayChanged=false;$b=$a->budget(20,static function()use(&$dayChanged){if($dayChanged)throw new ApiFailure('day_changed');});$b->reserve();$onSleep=static function()use(&$dayChanged){$dayChanged=true;};
    expectFailure(static function()use($b){$b->reserve();},'day_changed');$onSleep=null;check($b->used()===1&&count(quota('midnight')['requests'])===1,'midnight during pacing blocks before reservation');$a->close();
    $a=coord('deadline',1,'daily',['deadline_seconds'=>1,'min_request_interval_ms'=>1500]);admit($a);$b=$a->budget(20);$b->reserve();$waits=[];expectFailure(static function()use($b){$b->reserve();},'deadline');check(array_sum($waits)===1000000&&$b->used()===1&&count(quota('deadline')['requests'])===1,'deadline bounds pacing wait');$a->close();
    $a=coord('local');admit($a);$b=$a->budget(1);$b->reserve();$waits=[];expectFailure(static function()use($b){$b->reserve();},'budget_exhausted');check($waits===[],'local budget checked before sleeping');$a->close();
    $a=coord('shared',1,'daily',['window_limit'=>1]);admit($a);$b=$a->budget(1);$b->reserve();$a->close();$d=coord('shared',2,'daily',['window_limit'=>1]);$d->start();$waits=[];check($d->enterLane('stage_daily')['decision']==='shared_budget_exhausted'&&$waits===[],'shared budget checked before sleeping');$d->close();
    $a=coord('cooldown');admit($a);$b=$a->budget(20);$b->reserve();$b->markRateLimited('60');$waits=[];expectFailure(static function()use($b){$b->reserve();},'cooldown_required');check($waits===[],'active cooldown checked before sleeping');$a->close();$a=coord('cooldown',2,'historical');$a->start();check($a->enterLane('stage_historical')['decision']==='cooldown_required','shared cooldown still prevents admission');$a->close();
    $a=coord('regression');admit($a);$b=$a->budget(20);$b->reserve();--$tick;expectFailure(static function()use($b){$b->reserve();},'coordination_error');check($b->used()===1&&count(quota('regression')['requests'])===1,'regressing monotonic clock fails closed');++$tick;$a->close();
    $s=quota('fast');check($s['schema']===1&&count($s)===6&&$s['window_limit']===60,'original quota schema unchanged');
    // Exercise real usleep and monotonic time (no network); tolerant only to
    // oversleep, not to an interval shorter than the requested duration.
    $real=new PriorityCoordinator($root,'real',1,'daily',array_replace($policy,['min_request_interval_ms'=>25]));$all[]=$real;admit($real);$b=$real->budget(20);$start=hrtime(true);$b->reserve();$b->reserve();check(hrtime(true)-$start>=25000000,'real clock and sleep integration');$real->close();
} finally {foreach($all as $c)$c->close();cleanup($root);}
echo "ALL PACING TESTS PASSED\n";
