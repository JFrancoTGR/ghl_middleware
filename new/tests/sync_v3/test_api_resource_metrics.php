<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/sync_runner.php';
use SyncV3\{ApiResourceMetrics,PriorityCoordinator,ApiFailure,RunMetrics,SyncRunner,CapisoftClient,HttpClient,GhlClient};
function check(bool $ok,string $label):void { if (!$ok) throw new RuntimeException('FAIL '.$label);echo 'PASS '.$label.PHP_EOL; }
function cleanup(string $p):void {if(!is_dir($p)){unlink($p);return;}foreach(new FilesystemIterator($p) as $f)cleanup($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-resource-'.bin2hex(random_bytes(8));mkdir($root,0700);
$policy=(require dirname(__DIR__,2).'/lib/sync_v3/defaults.php')['coordination'];
$wall=2000000000;$tick=1000000000;$all=[];$onSleep=null;
function coord(string $loc,int $project=1,string $group='daily'):PriorityCoordinator {
    global $root,$policy,$wall,$tick,$all,$onSleep;
    $c=new PriorityCoordinator($root,$loc,$project,$group,$policy,static function()use(&$wall):int{return $wall;},static function()use(&$tick):int{return $tick;},static function(int $us)use(&$tick,&$onSleep):void{$tick+=$us*1000;if($onSleep!==null)$onSleep();});$all[]=$c;return $c;
}
function admit(PriorityCoordinator $c,string $lane='stage_daily'):void {if(!$c->start()||$c->enterLane($lane)['decision']!=='admitted')throw new RuntimeException('fixture_admission');}
function stop(callable $fn,string $reason):bool {try{$fn();}catch(ApiFailure $e){return $e->reason===$reason;}return false;}
function reply(int $status,array $body,array $headers=[],int $errno=0):array {return ['status'=>$status,'body'=>json_encode($body,JSON_THROW_ON_ERROR),'errno'=>$errno,'rate_limit_headers'=>$headers];}
function totals(PriorityCoordinator $c):array {return $c->resourceMetrics()->summary();}
try {
    $m=new ApiResourceMetrics();$s=$m->summary();
    check($s['rate_limit_observations']===0&&$s['burst_min_remaining']===null&&$s['daily_min_remaining']===null&&$s['cooldown_published_until']===null,'empty measurements remain unknown');
    $m->observe(200,['burst_limit'=>100,'burst_remaining'=>30,'daily_limit'=>200000,'daily_remaining'=>199000]);
    $m->observe(200,['burst_limit'=>50,'burst_remaining'=>25,'daily_remaining'=>0]);
    $m->observe(503,[]);$m->observe(0,[]);$s=$m->summary();
    check($s['ghl_http_responses']===3&&$s['ghl_no_http_observations']===1&&$s['rate_limit_observations']===2&&$s['rate_limit_unknown']===1,'response and unknown counters separated from transport failure');
    check($s['burst_limit']===50&&$s['burst_min_remaining']===25&&abs($s['burst_min_remaining_pct']-30)<0.001,'latest limit and minimum paired percentage independent');
    check($s['daily_min_remaining']===0&&abs($s['daily_min_remaining_pct']-99.5)<0.001,'zero retained and no stale daily denominator');
    $m->observe(200,['burst_limit'=>1,'burst_remaining'=>99,'daily_remaining'=>'0','secret'=>'mock-secret']);$s=$m->summary();
    check($s['burst_min_remaining']===25&&$s['daily_min_remaining']===0&&!isset($s['secret'])&&strpos(json_encode($s),'mock-secret')===false,'invalid pair and arbitrary headers excluded');
    $c=coord('normal');admit($c);$b=$c->budget(20);$calls=0;
    $headers=[['X-RateLimit-Max'=>'100','X-RateLimit-Remaining'=>'40'],[],['X-RateLimit-Max'=>'100','X-RateLimit-Remaining'=>'80'],[]];
    $g=new GhlClient(new HttpClient(static function()use(&$calls,&$headers,&$tick){++$calls;$tick+=100000000;return reply(200,['contacts'=>[]],array_shift($headers));}),$b,'mock','normal');
    for($i=0;$i<4;++$i)$g->searchContacts('email','mock@example.invalid');$s=totals($c);
    check($s['rate_limit_observations']===2&&$s['rate_limit_unknown']===2&&$s['ghl_http_responses']===$calls&&$b->used()===$calls,'one observation per real mock transport');
    check($s['pacing_wait_events']===3&&$s['pacing_wait_total_ms']===950.0&&$s['adaptive_slow_requests']===2,'measured sleep excludes HTTP duration and counts adaptive reservations');
    $snap=$c->resourceMetrics();$c->leaveLane();check($c->enterLane('terminal_daily')['decision']==='admitted','second lane admitted');$b=$c->budget(20);
    check(totals($c)['ghl_http_responses']===0&&totals($c)['pacing_wait_events']===0&&$snap->summary()['pacing_wait_events']===3,'per lane isolation and immutable snapshot by copy');$c->close();
    $c=coord('yield',1,'historical');admit($c,'stage_historical');$b=$c->budget(17);$b->reserve();$d=coord('yield',2);$onSleep=static function()use($d){$d->start();};
    check(stop(static function()use($b){$b->reserve();},'priority_yield'),'cooperative yield during sleep');$onSleep=null;$s=totals($c);
    check($b->used()===1&&$s['pacing_wait_events']===1&&$s['pacing_wait_total_ms']===50.0&&$s['adaptive_slow_requests']===0,'cancelled wait measured without phantom reservation');$c->close();$d->close();
    $c=coord('prevent');admit($c);$b=$c->budget(20);$b->reserve();$b->observeResponse(200,['burst_limit'=>100,'burst_remaining'=>20,'burst_interval_ms'=>10000,'daily_remaining'=>0,'daily_reset_ms'=>3600000]);$s=totals($c);
    check($s['preventive_burst_pauses']===1&&$s['preventive_daily_pauses']===1&&$s['reactive_cooldowns']===0&&$s['cooldown_published_until']===$wall+3601,'two preventive reasons and longest persisted cooldown');
    check(stop(static function()use($b){$b->reserve();},'cooldown_required')&&totals($c)===$s,'blocked request is not another pause publication');$c->close();
    $c=coord('reactive');admit($c);$b=$c->budget(20);$g=new GhlClient(new HttpClient(static function(){return reply(429,[],['X-RateLimit-Remaining'=>'0','X-RateLimit-Interval-Milliseconds'=>'10000']);}),$b,'mock','reactive');
    check(stop(static function()use($g){$g->searchContacts('email','mock@example.invalid');},'rate_limit'),'actual 429 preserved');$s=totals($c);
    check($s['reactive_cooldowns']===1&&$s['preventive_burst_pauses']===0&&$s['burst_min_remaining']===0&&$s['cooldown_published_until']===$wall+11,'reactive cooldown distinct from preventive');$c->close();
    // Real runner, mock API and private storage. RUN_END persists the exact
    // aggregates exported by CLI, with no new files or raw response headers.
    $private=$root.'/runner';mkdir($private,0700);
    $cfg=array_replace(require dirname(__DIR__,2).'/lib/sync_v3/defaults.php',['project_id'=>1,'ghl_location_id'=>'runner','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[2=>'s2'],'owner_map'=>[63=>'A'],'terminal_map'=>[4=>'won']]);
    $now=new DateTimeImmutable('2026-12-04T12:00:00-06:00');
    $row=['id'=>1,'clave'=>'1','prospecto_id'=>1,'proyecto_id'=>1,'created_at'=>'2026-12-04 10:00:00','etapa_id'=>2,'etapa'=>'Seguimiento','responsable_id'=>63,'emails'=>'mock@example.invalid','telefonos'=>''];
    $capi=new CapisoftClient(new HttpClient(static function()use($row){return reply(200,['error'=>false,'data'=>[$row],'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>1,'total_paginas'=>1]]); }),'mock-token');$calls=0;
    $http=new HttpClient(static function()use(&$calls){++$calls;return reply(200,['contacts'=>[['id'=>'c']]],['X-RateLimit-Max'=>'100','X-RateLimit-Remaining'=>'20','X-RateLimit-Interval-Milliseconds'=>'10000']);});
    $runner=new SyncRunner($cfg,$private,$capi,$http,'mock-token',static function()use(&$now){return $now;});$r=$runner->run('daily','dry_run','debug');$lane=$r['lanes']['stage_daily'];
    check($r['stop_reason']==='cooldown_required'&&$calls===1&&$lane['preventive_burst_pauses']===1&&$lane['rate_limit_events']===0&&$lane['ghl_http_responses']===1,'runner exports preventive metrics without inventing HTTP 429');
    $log=glob($private.'/logs/dry_run/project-1/stage_daily-*.jsonl')[0];$raw=file_get_contents($log);$lines=explode("\n",trim($raw));$end=json_decode(end($lines),true,512,JSON_THROW_ON_ERROR);
    check($end['event']==='RUN_END'&&$end['run_id']===$lane['run_id']&&$end['preventive_burst_pauses']===$lane['preventive_burst_pauses']&&$end['burst_min_remaining']===$lane['burst_min_remaining']&&$end['cooldown_published_until']===$lane['cooldown_published_until'],'RUN_END persists same resource measurements as CLI');
    check(strpos($raw,'mock@example.invalid')===false&&strpos($raw,'mock-token')===false&&strpos($raw,'X-RateLimit')===false,'resource log contains no sensitive or raw headers');
    $r=$runner->run('daily','dry_run');$lane=$r['lanes']['stage_daily'];
    check($calls===1&&$r['ghl_requests']===0&&$lane['cooldown_deferrals']===1&&$lane['preventive_burst_pauses']===0&&$lane['burst_min_remaining']===null,'next invocation does not inherit or recount observations');
} finally {foreach($all as $c)$c->close();cleanup($root);}
echo "ALL API RESOURCE METRICS TESTS PASSED\n";
