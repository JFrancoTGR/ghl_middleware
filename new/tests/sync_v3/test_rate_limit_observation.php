<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/priority_coordinator.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/ghl_client.php';
require_once dirname(__DIR__,2).'/lib/sync_v3/capisoft_client.php';
use SyncV3\{ApiFailure, HttpClient, GhlClient, CapisoftClient, RequestBudget, PriorityCoordinator};
function check(bool $ok,string $label):void {
    if (!$ok) throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
function expectFailure(callable $fn,string $reason):void {
    try { $fn(); } catch (ApiFailure $e) { check($e->reason===$reason,$reason); return; }
    throw new RuntimeException('FAIL expected '.$reason);
}
function reply(int $status,string $body,array $limits=[],?string $retry=null,int $errno=0):array {
    return ['status'=>$status,'body'=>$body,'errno'=>$errno,'retry_after'=>$retry,'rate_limit_headers'=>$limits];
}
$raw=['X-RateLimit-Max'=>'100','X-RateLimit-Remaining'=>'0','X-RateLimit-Interval-Milliseconds'=>'10000',
    'X-RateLimit-Limit-Daily'=>'200000','X-RateLimit-Daily-Remaining'=>'179000','X-RateLimit-Daily-Reset'=>'3600000'];
$limits=['burst_limit'=>100,'burst_remaining'=>0,'burst_interval_ms'=>10000,'daily_limit'=>200000,'daily_remaining'=>179000,'daily_reset_ms'=>3600000];
check(HttpClient::normalizeRateLimitHeaders($raw)===$limits,'all six headers including zero');
check(HttpClient::normalizeRateLimitHeaders(['x-ratelimit-max'=>'000100','X-RateLimit-Max'=>100])===['burst_limit'=>100],'equivalent duplicate');
check(HttpClient::normalizeRateLimitHeaders(['x-ratelimit-max'=>'100','X-RateLimit-Max'=>'101',' X-Ratelimit-Max '=>'100'])===[],'contradictory duplicate remains unknown');
check(HttpClient::normalizeRateLimitHeaders(['x-ratelimit-max'=>'-1','x-ratelimit-remaining'=>'1.5','x-ratelimit-daily-reset'=>strval(PHP_INT_MAX).'0','Authorization'=>'secret'])===[],'malformed overflow and unrelated headers discarded');
check(HttpClient::normalizeRateLimitHeaders(['x-ratelimit-remaining'=>' 000 '])===['burst_remaining'=>0],'zero not missing');
check(HttpClient::normalizeRateLimitHeaders([])===[],'absent headers remain unknown');
$observations=[];$calls=0;$cooldowns=[];
$b=new RequestBudget(6,null,static function($retry)use(&$cooldowns){$cooldowns[]=$retry;},static function($status,$rate)use(&$observations){$observations[]=[$status,$rate];});
$queue=[reply(200,'{"contacts":[]}',$raw),reply(200,'{"contacts":{}}',$raw),reply(200,'bad-json',$raw),reply(503,'{}',$raw),reply(200,'{"contacts":[]}'),reply(429,'not-json',$raw,'17')];
$http=new HttpClient(static function()use(&$queue,&$calls){++$calls;return array_shift($queue);});
$g=new GhlClient($http,$b,'mock','loc');
$search=static function()use($g){return $g->searchContacts('email','mock@example.invalid');};
check($search()===['contacts'=>[]]&&$observations===[[200,$limits]],'successful read observed exactly once');
expectFailure($search,'invalid_contacts_envelope');
check(count($observations)===2&&$observations[1]===[200,$limits],'invalid envelope still observed once');
expectFailure($search,'invalid_json');
check(count($observations)===3&&$observations[2]===[200,$limits],'invalid JSON observation retained');
expectFailure($search,'http_error');
check(count($observations)===4&&$observations[3]===[503,$limits],'non-429 HTTP failure observed');
check($search()===['contacts'=>[]]&&$observations[4]===[200,[]],'missing headers do not reuse previous observation');
try { $search(); throw new RuntimeException('FAIL expected 429'); }
catch(ApiFailure $e) { check($e->reason==='rate_limit'&&$e->status===429&&$e->retryAfter==='17'&&$e->rateLimits===$limits,'429 preserves error contract'); }
check($cooldowns===['17']&&$observations[5]===[429,$limits],'429 observed and cooldown published');
expectFailure($search,'cooldown_required');
check($calls===6&&$b->used()===6&&count($observations)===6,'no transport or observation after rejection');
$b=new RequestBudget(1);$g=new GhlClient(new HttpClient(static function(){return ['status'=>200,'body'=>'{"contacts":[]}','errno'=>0];}),$b,'mock','loc');
check($g->searchContacts('email','mock@example.invalid')===['contacts'=>[]]&&$b->used()===1,'legacy transport and budget compatible');
expectFailure(static function()use($g){$g->searchContacts('email','mock@example.invalid');},'budget_exhausted');
// Mock PUT only; post-transport observation failure must not claim no write attempted.
$config=['project_id'=>1,'ghl_location_id'=>'loc','ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1'],'owner_map'=>[63=>'A']];
$writes=0;$b=new RequestBudget(4,null,null,static function(){throw new RuntimeException('observer');});
$g=new GhlClient(new HttpClient(static function()use(&$writes){++$writes;return reply(200,'{"contact":{"id":"c","assignedTo":"A"}}');}),$b,'mock','loc','productive',$config);
$r=$g->updateContact('c',['assignedTo'=>'A']);
check($r['decision']==='verification_required'&&$r['attempted']===true&&$writes===1,'observer failure after PUT requires verification');
$r=$g->updateContact('c',['assignedTo'=>'A']);
check($r['decision']==='deferred'&&$r['attempted']===false&&$writes===1,'uncertain write latch prevents subsequent PUT');
// Real coordinator locks and persistence, synthetic API replies only.
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-rate-observe-'.bin2hex(random_bytes(8));
if (!mkdir($root,0700)) throw new RuntimeException('fixture_root');
$c=null;$c2=null;$wall=2000000000;
$policy=['window_limit'=>60,'window_seconds'=>60,'cooldown_fallback_seconds'=>60,'deadline_seconds'=>180];
try {
    $c=new PriorityCoordinator($root,'loc',1,'daily',$policy,static function()use(&$wall){return $wall;});
    check($c->start()&&$c->enterLane('stage_daily')['decision']==='admitted'&&$c->lastRateLimitObservation()===null,'coordinator starts with no observations');
    $b=$c->budget(20);$queue=[reply(200,'{"contacts":[]}',$raw),reply(200,'{"contacts":[]}'),reply(429,'{}',$raw)];
    $g=new GhlClient(new HttpClient(static function()use(&$queue){return array_shift($queue);}),$b,'mock','loc');
    $g->searchContacts('email','mock@example.invalid');
    check($c->lastRateLimitObservation()===['http'=>200,'priority'=>1,'rate_limits'=>$limits],'coordinator receives normalized quota');
    check($c->gate()['decision']==='ready','zero quota observation does not yet alter policy');
    $g->searchContacts('email','mock@example.invalid');
    check($c->lastRateLimitObservation()===['http'=>200,'priority'=>1,'rate_limits'=>[]],'coordinator replaces stale data with unknown');
    expectFailure(static function()use($g){$g->searchContacts('email','mock@example.invalid');},'rate_limit');
    check($c->lastRateLimitObservation()===['http'=>429,'priority'=>1,'rate_limits'=>$limits],'coordinator receives 429 quota');
    check($c->gate()['decision']==='cooldown_required'&&$c->gate()['retry_after']==='60','existing fallback cooldown unchanged');
    $s=json_decode(file_get_contents($root.'/location-'.hash('sha256','loc').'/quota.json'),true,512,JSON_THROW_ON_ERROR);
    check($s['schema']===1&&count($s['requests'])===3&&count($s)===6&&$s['cooldown_until']===$wall+60,'quota schema and request accounting unchanged');
    $c->close();
    $c2=new PriorityCoordinator($root,'loc',1,'historical',$policy,static function()use(&$wall){return $wall;});
    check($c2->start()&&$c2->enterLane('stage_historical')['decision']==='cooldown_required'&&$c2->lastRateLimitObservation()===null,'cooldown persists but observations remain process local');
    $c2->close();
} finally {
    if ($c!==null) $c->close(); if ($c2!==null) $c2->close();
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){if($f->isDir())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($root);
}
echo 'ALL TESTS PASSED'.PHP_EOL;
