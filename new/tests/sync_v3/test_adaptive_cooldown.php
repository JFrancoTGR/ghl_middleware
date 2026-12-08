<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/priority_coordinator.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/ghl_client.php';
use SyncV3\{PriorityCoordinator,ApiFailure,HttpClient,GhlClient};
function check(bool $ok,string $label):void {if (!$ok) throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL;}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-adaptive-cooldown-'.bin2hex(random_bytes(8));mkdir($root,0700);
$defaults=require dirname(__DIR__,2).'/lib/sync_v3/defaults.php';$policy=$defaults['coordination'];
$wall=2000000000;$tick=1000000000;$all=[];
function coord(string $loc,int $project=1,string $group='daily',array $over=[]):PriorityCoordinator {
    global $root,$policy,$wall,$tick,$all;
    $c=new PriorityCoordinator($root,$loc,$project,$group,array_replace($policy,$over),static function()use(&$wall):int{return $wall;},static function()use(&$tick):int{return $tick;},static function(int $us)use(&$tick):void{$tick+=$us*1000;});$all[]=$c;return $c;
}
function admit(PriorityCoordinator $c,string $lane='stage_daily'):void {if(!$c->start()||$c->enterLane($lane)['decision']!=='admitted')throw new RuntimeException('fixture_admission');}
function quota(string $loc):array {global $root;return json_decode(file_get_contents($root.'/location-'.hash('sha256',$loc).'/quota.json'),true,512,JSON_THROW_ON_ERROR);}
function reply(int $status,array $headers,?string $retry=null,string $body='{"contacts":[]}'):array {return ['status'=>$status,'body'=>$body,'errno'=>0,'retry_after'=>$retry,'rate_limit_headers'=>$headers];}
function client(PriorityCoordinator $c,string $loc,array $response,int &$calls):array {
    $b=$c->budget(20);$g=new GhlClient(new HttpClient(static function()use($response,&$calls){++$calls;return $response;}),$b,'mock',$loc);return [$b,static function()use($g){return $g->searchContacts('email','mock@example.invalid');}];
}
function rejected(callable $get):bool {try{$get();}catch(ApiFailure $e){return $e->reason==='rate_limit'&&$e->status===429;}return false;}
function blocked(callable $get):bool {try{$get();}catch(ApiFailure $e){return $e->reason==='cooldown_required'&&$e->status===0;}return false;}
function cleanup(string $p):void {if(!is_dir($p)){unlink($p);return;}foreach(new FilesystemIterator($p) as $f)cleanup($f->getPathname());rmdir($p);}
$burst=['X-RateLimit-Remaining'=>'0','X-RateLimit-Interval-Milliseconds'=>'10000'];
$daily=['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'3600000'];
try {
    check($policy['adaptive_cooldown_enabled']===true,'deployment adaptive cooldown enabled');
    foreach([null,0,'true'] as $v){try{coord('invalid',1,'daily',['adaptive_cooldown_enabled'=>$v]);throw new RuntimeException('FAIL invalid policy');}catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_coordinator_policy','invalid cooldown policy rejected');}}
    $cases=[
        ['burst',$burst,null,11],
        ['daily',$daily,null,3601],
        ['both',$burst+$daily,null,3601],
        ['both-burst-longer',$burst+['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'1000'],null,11],
        ['unknown',[],null,60],
        ['unknown-positive',['X-RateLimit-Remaining'=>'1','X-RateLimit-Daily-Remaining'=>'2','X-RateLimit-Daily-Reset'=>'86400000'],null,60],
        ['reset-alone',['X-RateLimit-Daily-Reset'=>'3600000'],null,60],
        ['daily-missing',['X-RateLimit-Daily-Remaining'=>'0'],null,61],
        ['daily-too-large',['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'86400001'],null,61],
        ['daily-overflow',['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>(string)PHP_INT_MAX],null,61],
        ['daily-negative',['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'-1'],null,61],
        ['daily-zero',['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'0'],null,1],
        ['daily-round-up',['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'1001'],null,3],
        ['daily-max',['X-RateLimit-Daily-Remaining'=>'0','X-RateLimit-Daily-Reset'=>'86400000'],null,86401],
        ['burst-missing',['X-RateLimit-Remaining'=>'0'],null,61],
        ['burst-invalid',['X-RateLimit-Remaining'=>'0','X-RateLimit-Interval-Milliseconds'=>'0'],null,61],
        ['retry-longer',$burst,'120',121],
        ['retry-shorter',$daily,'5',3601],
        ['retry-date',$burst,gmdate('D, d M Y H:i:s',$wall+120).' GMT',120],
        ['retry-invalid',$burst,'bad',11],
        ['unknown-short-retry',[],'5',60],
        ['retry-overflow',$burst,(string)PHP_INT_MAX.'0',PHP_INT_MAX-$wall],
    ];
    foreach($cases as [$loc,$headers,$retry,$seconds]){
        $c=coord($loc);admit($c);$calls=0;[$b,$get]=client($c,$loc,reply(429,$headers,$retry),$calls);
        $ok=rejected($get)&&$c->gate()['retry_after']===(string)$seconds&&quota($loc)['cooldown_until']===$wall+$seconds&&$b->used()===1&&$calls===1;
        check($ok,'429 cooldown '.$loc);$c->close();
    }
    $c=coord('success');admit($c);$calls=0;[$b,$get]=client($c,'success',reply(200,$burst+$daily),$calls);
    check($get()===['contacts'=>[]]&&$c->gate()['retry_after']==='3601','last successful read remains successful and daily wins');
    check(blocked($get)&&$b->used()===1&&$calls===1&&count(quota('success')['requests'])===1,'daily protection blocks without extra request');
    $c->close();$h=coord('success',2,'historical');check($h->start()&&$h->enterLane('stage_historical')['retry_after']==='3601','daily cooldown shared across projects and groups');$h->close();
    $h=coord('other');admit($h);check($h->gate()['decision']==='ready','daily cooldown isolated by location');$h->close();
    $wall+=3600;$h=coord('success',2,'historical');check($h->start()&&$h->enterLane('stage_historical')['retry_after']==='1','daily guard second retained');++$wall;check($h->enterLane('stage_historical')['decision']==='admitted','daily cooldown expires at boundary');$h->close();
    $c=coord('legacy',1,'daily',['adaptive_cooldown_enabled'=>false]);admit($c);$calls=0;[$b,$get]=client($c,'legacy',reply(429,$daily,'17'),$calls);check(rejected($get)&&$c->gate()['retry_after']==='17','explicit disable preserves legacy reactive policy');$c->close();
    $c=coord('no-burst',1,'daily',['adaptive_burst_enabled'=>false]);admit($c);$calls=0;[$b,$get]=client($c,'no-burst',reply(200,$daily),$calls);check($get()===['contacts'=>[]]&&$c->gate()['retry_after']==='3601','daily preventive protection independent of burst switch');$c->close();
    // A successful PUT is acknowledged despite exhausting the daily quota.
    $c=coord('write');admit($c);$b=$c->budget(20);$calls=0;
    $cfg=['project_id'=>1,'ghl_location_id'=>'write','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1'],'owner_map'=>[63=>'A']];
    $g=new GhlClient(new HttpClient(static function()use(&$calls,$daily){++$calls;return reply(200,$daily,null,'{"contact":{"id":"c","assignedTo":"A"}}');}),$b,'mock','write','productive',$cfg);
    $r=$g->updateContact('c',['assignedTo'=>'A']);check($r['decision']==='acknowledged'&&$r['attempted']&&$c->gate()['retry_after']==='3601','last mock PUT acknowledged before daily cooldown');
    $r=$g->updateContact('c',['assignedTo'=>'A']);check(!$r['attempted']&&$calls===1&&$b->used()===1,'subsequent mock PUT blocked by daily cooldown');$c->close();
    // Re-publishing a shorter wait must not reduce the persisted cooldown.
    $c=coord('extend');admit($c);$b=$c->budget(20);$b->reserve();$b->markRateLimited(null,['daily_remaining'=>0,'daily_reset_ms'=>3600000]);$b->markRateLimited(null,['burst_remaining'=>0,'burst_interval_ms'=>10000]);
    check($c->gate()['retry_after']==='3601','shorter cooldown never overwrites longer one');$c->close();
    $s=quota('extend');check($s['schema']===1&&count($s)===6&&count($s['requests'])===1,'daily cooldown retains quota schema and accounting');
    // Publication still occurs after deadline, when the response is in flight.
    $c=coord('deadline',1,'daily',['deadline_seconds'=>1]);admit($c);$b=$c->budget(20);$b->reserve();$tick+=2000000000;$b->markRateLimited(null,['daily_remaining'=>0,'daily_reset_ms'=>3600000]);check(quota('deadline')['cooldown_until']===$wall+3601,'daily cooldown published despite deadline');$c->close();
} finally {foreach($all as $c)$c->close();cleanup($root);}
echo "ALL ADAPTIVE COOLDOWN TESTS PASSED\n";
