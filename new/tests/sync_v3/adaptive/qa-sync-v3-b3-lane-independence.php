<?php
declare(strict_types=1);
// B3 integration QA: real runner, storage and locks; all HTTP is simulated.
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/sync_runner.php';
use SyncV3\SyncRunner;
use SyncV3\PriorityCoordinator;
use SyncV3\SnapshotHandoff;
use SyncV3\CheckpointStore;
use SyncV3\CapisoftClient;
use SyncV3\HttpClient;
$n=0;$root=null;$objects=[];$rc=0;
function check(bool $ok,string $label):void {global $n;if (!$ok) throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function rmTree(string $p):void {if (is_link($p)||!is_dir($p)) {if (file_exists($p)||is_link($p)) unlink($p);return;}foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f) rmTree($f->getPathname());rmdir($p);}
function row(int $id,bool $terminal=false,bool $daily=false):array {
    return ['id'=>$id,'proyecto_id'=>2,'created_at'=>($daily?'2026-12-09':'2026-12-08').' '.sprintf('%02d:00:00',$id%24),'etapa_id'=>$terminal?19:16,'etapa'=>$terminal?'Vendido':'Asignado','emails'=>'qa-'.$id.'@example.invalid','responsable_id'=>7];
}
function source(array $rows,callable $onFetch):CapisoftClient {
    usort($rows,static fn($a,$b)=>$a['id']<=>$b['id']);
    return new CapisoftClient(new HttpClient(static function($method,$url)use($rows,$onFetch):array {
        if ($method!=='GET'||strpos($url,'proyecto_id=2&pagina=1&por_pagina=400')===false) throw new RuntimeException('unexpected CAPISoft call');
        $onFetch();return ['status'=>200,'body'=>json_encode(['error'=>false,'data'=>$rows,'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>count($rows),'total_paginas'=>1]],JSON_THROW_ON_ERROR)];
    }),'mock');
}
function state(string $dir,string $lane):array {return (new CheckpointStore($dir.'/state',2,$lane,'dry_run'))->load();}
function endLog(string $dir,string $lane):array {
    $ends=[];foreach (glob($dir.'/logs/dry_run/project-2/'.$lane.'-*.jsonl')?:[] as $file) foreach (file($file,FILE_IGNORE_NEW_LINES) as $line) {
        $j=json_decode($line,true,512,JSON_THROW_ON_ERROR);if ($j['event']==='RUN_END') $ends[]=$j;
    }
    if (count($ends)>1) throw new RuntimeException('duplicate lane RUN_END');return $ends[0]??[];
}
function activeLock(string $path):bool {
    clearstatcache(true,$path);if (!is_file($path)) return false;
    $fp=fopen($path,'c+b');if ($fp===false) throw new RuntimeException('qa lock open failed');
    try { $blocked=0;if (flock($fp,LOCK_EX|LOCK_NB,$blocked)) {flock($fp,LOCK_UN);return false;}if ($blocked!==1) throw new RuntimeException('qa lock probe failed');return true; }
    finally {fclose($fp);}
}
function scenario(string $kind,array $cfg):void {
    global $root,$objects;
    $dir=$root.'/'.$kind;if (!mkdir($dir,0700)||!mkdir($dir.'/coordination',0700)) throw new RuntimeException('qa mkdir failed');
    $now=new DateTimeImmutable('2026-12-09T12:00:00-06:00');$wall=static fn()=> $now->getTimestamp();
    $cfg['coordination']['historical_lane_independence']=$kind!=='disabled';
    if ($kind==='quota') $cfg['coordination']['window_limit']=20;
    $group=$kind==='daily'?'daily':'historical';$first=$group==='daily'?'stage_daily':'stage_historical';$second=$group==='daily'?'terminal_daily':'terminal_historical';
    $block=null;$waiter=null;$seen=false;$released=false;$fetches=0;$calls=[];
    $loc=$dir.'/coordination/location-'.hash('sha256','qa-location');
    $firstIntent=$loc.'/intent-p'.($group==='daily'?1:3).'-project-2-lane.lock';
    $makeBlock=static function(string $blockGroup)use($dir,$cfg,$wall,&$objects):PriorityCoordinator {
        $c=$objects[]=new PriorityCoordinator($dir.'/coordination','qa-location',1,$blockGroup,$cfg['coordination'],$wall);
        if (!$c->start()) throw new RuntimeException('mock blocker group unavailable');return $c;
    };
    if (in_array($kind,['disabled','persistent','priority-clears','idle-next','lock-clears','daily','day-change','cooldown','quota','next-auth','waiter-after-deferral'],true)) {
        $same=in_array($kind,['lock-clears','daily'],true);$block=$makeBlock($same?'historical':'daily');
        $g=$block->enterLane($same?'stage_historical':'stage_daily');if ($g['decision']!=='admitted') throw new RuntimeException('mock blocker not admitted');
        if ($kind==='cooldown'||$kind==='quota') {
            $b=$block->budget(20);$limit=$kind==='quota'?20:1;
            for ($i=0;$i<$limit;++$i) $b->reserve();
            if ($kind==='cooldown') $b->markRateLimited('60');$block->close();$block=null;
        }
    }
    $clock=static function()use($now,$firstIntent,$kind,$dir,&$seen,&$released,&$block,&$waiter,&$objects):DateTimeImmutable {
        if ($block!==null&&!$released&&in_array($kind,['priority-clears','idle-next','lock-clears','boundary','day-change','next-auth','waiter-after-deferral'],true)) {
            $held=activeLock($firstIntent);
            if ($held) {
                $seen=true;if ($kind==='day-change') return $now->modify('+1 day');
                if ($kind==='waiter-after-deferral'&&$waiter===null) {
                    $waiter=$objects[]=new SnapshotHandoff($dir,2,'daily');if (!$waiter->announceDailyWaiter()) throw new RuntimeException('late waiter not announced');
                }
            }
            elseif ($seen) {$block->close();$released=true;}
        }
        return $now;
    };
    $rows=[row(7,false,$group==='daily'),row(8,false,$group==='daily')];if ($kind!=='idle-next') $rows[]=row(9,true,$group==='daily');
    $ghl=new HttpClient(static function($method,$url,$headers,$body)use($kind,$dir,$makeBlock,&$calls,&$block,&$waiter,&$objects):array {
        if ($method!=='POST'||strpos($url,'/contacts/search')===false) throw new RuntimeException('unexpected GHL transport');
        $email=json_decode($body??'',true,512,JSON_THROW_ON_ERROR)['filters'][0]['value'];$calls[]=$email;
        if (count($calls)===1&&in_array($kind,['boundary','mid-record'],true)) {
            $block=$makeBlock('daily');$g=$block->enterLane('stage_daily');
            if ($g['decision']!=='lock_busy') throw new RuntimeException('expected blocked urgent intent');
            if ($kind==='mid-record') return ['status'=>200,'body'=>'{"contacts":[{"id":"qa-contact","opportunities":[]}],"total":1}'];
        }
        if (count($calls)===1&&$kind==='snapshot') {
            $waiter=$objects[]=new SnapshotHandoff($dir,2,'daily');if (!$waiter->announceDailyWaiter()) throw new RuntimeException('waiter not announced');
        }
        if ($kind==='rate') return ['status'=>429,'body'=>'{}','retry_after'=>'60'];
        if (in_array($kind,['auth','next-auth'],true)) return ['status'=>403,'body'=>'{}'];
        return ['status'=>200,'body'=>'{"contacts":[],"total":0}'];
    });
    $runner=new SyncRunner($cfg,$dir,source($rows,static function()use(&$fetches){++$fetches;}),$ghl,'mock',$clock);
    $out=$runner->run($group,'dry_run');$m=$out['lanes'][$first]??[];$next=$out['lanes'][$second]??null;
    $allowed=in_array($kind,['persistent','priority-clears','idle-next','lock-clears','boundary','next-auth'],true);
    $expectedReason=['disabled'=>'priority_yield','persistent'=>'priority_yield','priority-clears'=>'priority_yield','idle-next'=>'priority_yield','lock-clears'=>'lock_busy','daily'=>'lock_busy','day-change'=>'priority_yield','boundary'=>'priority_yield','mid-record'=>'priority_yield','snapshot'=>'snapshot_yield','cooldown'=>'cooldown_required','quota'=>'shared_budget_exhausted','rate'=>'rate_limited','auth'=>'lookup_error','next-auth'=>'priority_yield','waiter-after-deferral'=>'priority_yield'][$kind];
    check($fetches===1&&$out['capisoft_fetches']===1,"$kind: no additional CAPISoft fetch");
    check(($m['stop_reason']??null)===$expectedReason,"$kind: first lane reason preserved");
    check(($out['ok']??null)===(!in_array($kind,['auth','next-auth'],true)),"$kind: group success/failure consistent");
    check(($out['stop_reason']??null)===($kind==='next-auth'?'lookup_error':$expectedReason),"$kind: group reports partial or safety stop");
    check(($next!==null)===$allowed,"$kind: next lane attempted only when allowed");
    check(($out['lane_service_continuations']??0)===($allowed?1:0),"$kind: group continuation count accurate");
    check(($m['next_lane_allowed_after_deferral']??0)===($allowed?1:0),"$kind: lane continuation marker accurate");
    $log=endLog($dir,$first);check(($log['stop_reason']??null)===$expectedReason&&($log['next_lane_allowed_after_deferral']??0)===($allowed?1:0),"$kind: durable first lane telemetry");
    check($out['ghl_requests']===count($calls),"$kind: aggregate API accounting exact");
    $expectedCalls=in_array($kind,['priority-clears','lock-clears','next-auth'],true)?['qa-9@example.invalid']:($kind==='boundary'?['qa-8@example.invalid','qa-9@example.invalid']:(in_array($kind,['mid-record','snapshot','rate','auth'],true)?['qa-8@example.invalid']:[]));
    check($calls===$expectedCalls,"$kind: exact simulated transport sequence");
    $s=state($dir,$first);
    if (in_array($kind,['boundary','mid-record','snapshot','rate','auth'],true)) {
        check(($s['cursor']['id']??null)===8&&isset($s['pending']['2:8'])&&!isset($s['pending']['2:7']),"$kind: durable prior marker and untouched next row");
    } else check($s['revision']===0&&$s['cursor']===null&&$s['pending']===[],"$kind: no first-lane checkpoint advancement");
    if ($allowed) {
        $expectedNext=$kind==='persistent'?'priority_yield':($kind==='idle-next'?'no_eligible_records':($kind==='next-auth'?'lookup_error':'cycle_complete'));
        check(($next['stop_reason']??null)===$expectedNext,"$kind: P4 independent stop reason");
        $nextUsed=in_array($kind,['priority-clears','lock-clears','boundary','next-auth'],true)?1:0;
        check($next['ghl_requests']===$nextUsed&&$next['ghl_budget']===12,"$kind: P4 own budget and actual consumption");
        check(endLog($dir,$second)['stop_reason']===$expectedNext,"$kind: independent P4 RUN_END");
        check($next['capisoft_fetch_id']===$m['capisoft_fetch_id'],"$kind: same protected snapshot");
        if (in_array($kind,['priority-clears','idle-next','lock-clears','boundary','next-auth'],true)) check($seen&&$released,"$kind: blocker cleared only after first intent released");
    } else check(endLog($dir,$second)===[],"$kind: no second-lane RUN_END");
    if ($kind==='waiter-after-deferral') check($waiter!==null&&$waiter->tryAcquire(),'late Daily waiter receives released snapshot');
    if ($block!==null) $block->close();if ($waiter!==null) $waiter->close();
    $h=$objects[]=new SnapshotHandoff($dir,2,'historical');check($h->tryAcquire(),"$kind: snapshot released after group exit");$h->close();
    check(!activeLock($loc.'/api.lock'),"$kind: API lock released after group exit");
}
try {
    umask(0077);$root=sys_get_temp_dir().'/sync-v3-b3-qa-'.bin2hex(random_bytes(12));if (!mkdir($root,0700)) throw new RuntimeException('private QA root unavailable');
    $cfg=require $repo.'/new/lib/sync_v3/defaults.php';check(($cfg['coordination']['historical_lane_independence']??null)===false,'B3 disabled by default');
    $cfg['project_id']=2;$cfg['ghl_location_id']='qa-location';$cfg['ghl_pipeline_id']='qa-pipeline';$cfg['ghl_stage_field_id']='qa-stage-field';$cfg['stage_map']=[16=>'qa-stage'];$cfg['owner_map']=[7=>'qa-owner'];$cfg['terminal_map']=[19=>'won'];
    $cfg['coordination']['demand_aware_admission']=true;$cfg['coordination']['snapshot_handoff_enabled']=true;$cfg['coordination']['snapshot_refresh_wait_ms']=0;$cfg['coordination']['priority_admission_wait_ms']=0;$cfg['coordination']['boundary_priority_wait_ms']=0;$cfg['coordination']['min_request_interval_ms']=0;$cfg['runner']['admission_wait_ms']=30;
    $noHttp=new HttpClient(static function(){throw new RuntimeException('unexpected HTTP');});$capi=new CapisoftClient($noHttp,'mock');
    foreach (['nonboolean','without-handoff'] as $kind) {
        $bad=$cfg;$bad['coordination']['historical_lane_independence']=$kind==='nonboolean'?1:true;if ($kind==='without-handoff') $bad['coordination']['snapshot_handoff_enabled']=false;
        try {new SyncRunner($bad,$root,$capi,$noHttp,'mock');throw new RuntimeException('invalid B3 policy accepted');}
        catch(InvalidArgumentException $e) {check($e->getMessage()==='invalid_lane_independence_policy',"$kind: invalid policy rejected");}
    }
    foreach (['disabled','persistent','priority-clears','idle-next','lock-clears','boundary','mid-record','snapshot','cooldown','quota','rate','auth','daily','day-change','next-auth','waiter-after-deferral'] as $kind) scenario($kind,$cfg);
    echo "\n========== B3 LANE INDEPENDENCE QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch(Throwable $e) {fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally {foreach(array_reverse($objects) as $o) $o->close();if ($root!==null&&is_dir($root)) rmTree($root);}
exit($rc);
