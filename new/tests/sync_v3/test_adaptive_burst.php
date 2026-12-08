<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/priority_coordinator.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/ghl_client.php';
use SyncV3\{PriorityCoordinator,ApiFailure,HttpClient,GhlClient};
function check(bool $ok,string $label):void {if (!$ok) throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;}
function expectFailure(callable $fn,string $reason):void {try {$fn();} catch(ApiFailure $e){check($e->reason===$reason&&$e->status===0,$reason.' before transport');return;}throw new RuntimeException('FAIL expected '.$reason);}
function cleanup(string $p):void {if(!is_dir($p)){unlink($p);return;}foreach(new FilesystemIterator($p) as $f)cleanup($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-adaptive-burst-'.bin2hex(random_bytes(8));mkdir($root,0700);
$defaults=require dirname(__DIR__,2).'/lib/sync_v3/defaults.php';$policy=$defaults['coordination'];
$wall=2000000000;$tick=1000000000;$waits=[];$all=[];
function coord(string $loc,int $project=1,string $group='daily',array $over=[]):PriorityCoordinator {
    global $root,$policy,$wall,$tick,$waits,$all;
    $c=new PriorityCoordinator($root,$loc,$project,$group,array_replace($policy,$over),static function()use(&$wall):int{return $wall;},static function()use(&$tick):int{return $tick;},static function(int $us)use(&$tick,&$waits):void{$waits[]=$us;$tick+=$us*1000;});$all[]=$c;return $c;
}
function admit(PriorityCoordinator $c,string $lane='stage_daily'):void {if(!$c->start()||$c->enterLane($lane)['decision']!=='admitted')throw new RuntimeException('fixture_admission');}
function quota(string $loc):array {global $root;return json_decode(file_get_contents($root.'/location-'.hash('sha256',$loc).'/quota.json'),true,512,JSON_THROW_ON_ERROR);}
function raw(?int $remaining,?int $limit=100,?int $interval=10000):array {
    $h=[];if($remaining!==null)$h['X-RateLimit-Remaining']=(string)$remaining;if($limit!==null)$h['X-RateLimit-Max']=(string)$limit;if($interval!==null)$h['X-RateLimit-Interval-Milliseconds']=(string)$interval;return $h;
}
function client(PriorityCoordinator $c,string $loc,array &$queue,int &$calls):array {
    $b=$c->budget(20);$g=new GhlClient(new HttpClient(static function()use(&$queue,&$calls){++$calls;if(!$queue)throw new RuntimeException('fixture_exhausted');return array_shift($queue);}),$b,'mock',$loc);return [$b,static function()use($g){return $g->searchContacts('email','mock@example.invalid');}];
}
function reply(array $headers,int $status=200,?string $retry=null):array {return ['status'=>$status,'body'=>'{"contacts":[]}','errno'=>0,'retry_after'=>$retry,'rate_limit_headers'=>$headers];}
try {
    check($policy['adaptive_burst_enabled']===true&&$policy['burst_slow_threshold_pct']===50&&$policy['burst_pause_threshold_pct']===20&&$policy['burst_slow_interval_ms']===500,'deployment adaptive defaults');
    foreach([['adaptive_burst_enabled'=>1],['burst_pause_threshold_pct'=>-1],['burst_slow_threshold_pct'=>20],['burst_slow_threshold_pct'=>101],['burst_slow_interval_ms'=>0],['burst_slow_interval_ms'=>5001],['burst_slow_interval_ms'=>null]] as $over){
        try {coord('invalid',1,'daily',$over);throw new RuntimeException('FAIL invalid policy');}catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_coordinator_policy','invalid adaptive policy rejected');}
    }
    $c=coord('moderate');admit($c);$calls=0;$queue=[reply(raw(51)),reply(raw(50)),reply(raw(21)),reply(raw(null,null,null)),reply(raw(90)),reply(raw(90))];[$b,$get]=client($c,'moderate',$queue,$calls);
    $get();$waits=[];$get();check(array_sum($waits)===250000,'above 50 percent uses base pacing');
    $waits=[];$get();check(array_sum($waits)===500000,'50 percent inclusive uses slow pacing');
    $waits=[];$get();check(array_sum($waits)===500000,'21 percent uses slow pacing');
    $waits=[];$get();check(array_sum($waits)===500000,'missing headers retain still-valid caution');
    $waits=[];$get();check(array_sum($waits)===250000,'fresh high quota restores base pacing');
    check($b->used()===6&&$calls===6&&count(quota('moderate')['requests'])===6,'adaptive pacing adds no API requests');$c->close();
    $c=coord('expiry');admit($c);$calls=0;$queue=[reply(raw(50)),reply([]),reply([])];[$b,$get]=client($c,'expiry',$queue,$calls);$get();$tick+=10000000000;$wall+=10;$get();$waits=[];$get();check(array_sum($waits)===250000,'expired observation returns to base pacing');$c->close();
    $c=coord('low');admit($c);$calls=0;$queue=[reply(raw(20))];[$b,$get]=client($c,'low',$queue,$calls);check($get()===['contacts'=>[]],'low quota does not invalidate successful response');
    $s=quota('low');check($c->gate()['decision']==='cooldown_required'&&$s['cooldown_until']===$wall+11,'20 percent publishes full burst window plus guard');
    $waits=[];expectFailure($get,'cooldown_required');check($b->used()===1&&$calls===1&&$waits===[]&&count(quota('low')['requests'])===1,'preventive pause consumes neither sleep nor extra reservation');
    $c->close();$h=coord('low',2,'historical');check($h->start()&&$h->enterLane('stage_historical')['decision']==='cooldown_required','preventive pause shared across groups and projects');$h->close();
    $h=coord('other');admit($h);check($h->gate()['decision']==='ready','other location remains independent');$h->close();
    $wall+=10;$h=coord('low',2,'historical');check($h->start()&&$h->enterLane('stage_historical')['decision']==='cooldown_required','guard second prevents premature reopening');$h->close();
    ++$wall;$h=coord('low',2,'historical');admit($h,'stage_historical');check($h->gate()['decision']==='ready','preventive cooldown expires without stale reblock');$h->close();
    foreach([['zero',raw(0,null),11],['missing-interval',raw(20,100,null),61],['invalid-interval',raw(20,100,0),61],['custom-limit',raw(2,10),11]] as [$loc,$headers,$delay]){
        $c=coord($loc);admit($c);$calls=0;$queue=[reply($headers)];[$b,$get]=client($c,$loc,$queue,$calls);$get();check(quota($loc)['cooldown_until']===$wall+$delay,'correct preventive wait '.$loc);$c->close();
    }
    foreach([['inconsistent',raw(101,100)],['missing-limit',raw(20,null)],['invalid-limit',raw(20,0)]] as [$loc,$headers]){
        $c=coord($loc);admit($c);$calls=0;$queue=[reply($headers),reply([])];[$b,$get]=client($c,$loc,$queue,$calls);$get();$waits=[];$get();check(array_sum($waits)===250000&&$c->gate()['decision']==='ready','unusable ratio ignored '.$loc);$c->close();
    }
    $c=coord('disabled',1,'daily',['adaptive_burst_enabled'=>false]);admit($c);$calls=0;$queue=[reply(raw(0)),reply(raw(50))];[$b,$get]=client($c,'disabled',$queue,$calls);$get();$waits=[];$get();check(array_sum($waits)===250000&&$c->gate()['decision']==='ready','explicit disable preserves original policy');$c->close();
    $c=coord('custom-pacing',1,'daily',['min_request_interval_ms'=>1000]);admit($c);$calls=0;$queue=[reply(raw(50)),reply(raw(50))];[$b,$get]=client($c,'custom-pacing',$queue,$calls);$get();$waits=[];$get();check(array_sum($waits)===1000000,'adaptive pacing never reduces configured base');$c->close();
    $c=coord('reactive');admit($c);$calls=0;$queue=[reply(raw(0),429)];[$b,$get]=client($c,'reactive',$queue,$calls);try{$get();throw new RuntimeException('FAIL expected 429');}catch(ApiFailure $e){check($e->status===429&&$e->reason==='rate_limit','actual 429 preserved');}check(quota('reactive')['cooldown_until']===$wall+11,'429 uses reported burst window');$c->close();
    $s=quota('low');check($s['schema']===1&&count($s)===6,'preventive cooldown uses original quota schema');
} finally {foreach($all as $c)$c->close();cleanup($root);}
echo "ALL ADAPTIVE BURST TESTS PASSED\n";
