<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit;}
use SyncV3\{SharedServiceLedger,BoundedServicePolicy,AdaptiveArbitration,AdaptivePriorityPolicy,DynamicIntent,ServiceMemory};
$repo=$argv[1]??dirname(__DIR__,4);require_once $repo.'/new/lib/sync_v3/shared_service_ledger.php';
const LOC='qa-d4b-location';const NOW=2000000000;const IDS=[1,2,5,12,13,19];
$passed=0;$roots=[];$owners=[];$ledgers=[];$children=[];
function check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $label,?string $reason=null):void {
    try{$fn();}catch(RuntimeException|LogicException $e){if($reason!==null&&$e->getMessage()!==$reason)throw new RuntimeException('FAIL '.$label.': '.$e->getMessage());check(true,$label);return;}throw new RuntimeException('FAIL '.$label);
}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d4b-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function cleanup(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())cleanup($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function ledger(string $root,string $loc=LOC,array $ids=IDS,int $max=2):SharedServiceLedger {global $ledgers;$l=new SharedServiceLedger($root,$loc,$ids,$max);$ledgers[]=$l;return $l;}
function path(string $root,string $loc=LOC):string {return $root.'/location-'.hash('sha256',$loc).'/adaptive-service-ledger.json';}
function publish(string $root,int $id,int $p,int $wait,string $mode='productive'):DynamicIntent {
    global $owners;$lane=ServiceMemory::LANES[$p-1];$s=ServiceMemory::initial(LOC,$id,$lane,$mode);
    for($at=NOW-$wait;$at<NOW;$at+=300)$s=ServiceMemory::observe($s,LOC,$id,$lane,$mode,$at,true);
    $s=ServiceMemory::observe($s,LOC,$id,$lane,$mode,NOW,true);$d=(new AdaptivePriorityPolicy())->evaluate(LOC,$id,$lane,$mode,NOW,true,$s);
    $o=new DynamicIntent($root,LOC,$id,$lane);if(!$o->tryPublish($d,NOW))throw new RuntimeException('fixture_publish');$owners[]=$o;return $o;
}
function rank(string $root,array $s,string $mode='productive',int $now=NOW):array {
    $units=[];foreach(IDS as $id)foreach(ServiceMemory::LANES as $lane){$o=new DynamicIntent($root,LOC,$id,$lane);$units[]=['project_id'=>$id,'lane'=>$lane,'report'=>$o->inspect($mode,$now)];}
    return (new AdaptiveArbitration())->rank(LOC,$mode,$now,$s['tie_round'],$units);
}
function openGrant(SharedServiceLedger $l,string $root,int $project=2,string $lane='stage_historical',string $mode='productive'):array {
    $s=$l->state();$r=$l->open($s['revision'],rank($root,$s,$mode),NOW,$project,$lane);if($r['decision']!=='opened')throw new RuntimeException('fixture_open_'.$r['decision']);return $r['state'];
}
function reserveGrant(SharedServiceLedger $l,string $root,string $mode='productive'):array {$s=$l->state();return $l->reserve($s['revision'],$s['grant']['grant_id'],rank($root,$s,$mode),NOW);}
function finishGrant(SharedServiceLedger $l,?array $result=null):array {$s=$l->state();return $l->finish($s['revision'],$s['grant']['grant_id'],$result);}
function bytes(string $path):string {return file_get_contents($path);}
function diskState(string $path):array {return json_decode(bytes($path),true,512,JSON_THROW_ON_ERROR);}
function child(string $repo,string $root,string $action):array {
    global $children;$out=$root.'/child-'.bin2hex(random_bytes(6)).'.out';$err=$out.'.err';
    $p=proc_open([PHP_BINARY,__FILE__,$repo,'worker',$root,$action],[0=>['pipe','r'],1=>['file',$out,'w'],2=>['file',$err,'w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('fixture_proc_open');fclose($pipes[0]);$children[]=$p;
    $until=microtime(true)+10;
    do {clearstatcache(true,$out);$v=@file_get_contents($out);if(is_string($v)&&str_contains(str_replace("\r\n","\n",$v),"READY\n"))return [$p,$out,$err];$st=proc_get_status($p);if(!$st['running']){clearstatcache(true,$out);$v=@file_get_contents($out);if(is_string($v)&&str_contains(str_replace("\r\n","\n",$v),"READY\n")&&$st['exitcode']===0)return [$p,$out,$err,0];throw new RuntimeException('worker exited: '.@file_get_contents($err));}usleep(20000);}while(microtime(true)<$until);
    throw new RuntimeException('worker timeout: '.@file_get_contents($err));
}
if(($argv[2]??null)==='worker') {
    try {$root=$argv[3];$l=ledger($root);$a=$l->acquire();
        if($argv[4]==='busy'){if($a['status']!=='busy')throw new RuntimeException('expected busy');echo "READY\n";fflush(STDOUT);exit(0);}
        if($a['status']!=='acquired')throw new RuntimeException('worker not acquired');
        publish($root,2,3,2700);$s=openGrant($l,$root);$r=reserveGrant($l,$root);if($r['decision']!=='reserved')throw new RuntimeException('worker reserve');
        echo "READY\n";fflush(STDOUT);sleep(30);exit(0);
    }catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(1);}
}
$exit=0;
try {
    $r=root();$l=ledger($r);$path=path($r);$lock=$path.'.lock';$initial=(new BoundedServicePolicy(LOC,IDS))->initial();
    check(scandir($r)===['.','..'],'constructor creates nothing');
    rejects(fn()=>$l->state(),'read without lease','ledger_lease_required');
    rejects(fn()=>$l->acquire(),'acquire without provisioning');
    check(scandir($r)===['.','..'],'failed acquire creates nothing');
    $l->provision();check(diskState($path)===$initial,'explicit initialization exact D4a schema');
    check(is_file($lock),'stable sidecar exists');
    if(DIRECTORY_SEPARATOR!=='\\')check((fileperms($path)&0777)===0600&&(fileperms($lock)&0777)===0600,'private files');
    else check(is_file($path)&&is_file($lock),'Windows file existence (POSIX modes not applicable)');
    $before=bytes($path);rejects(fn()=>$l->provision(),'cannot re-provision','ledger_already_provisioned_or_incomplete');check(bytes($path)===$before,'duplicate provision no change');
    $a=$l->acquire();check($a===['status'=>'acquired','state'=>$initial,'recovered'=>null],'initial acquire');
    rejects(fn()=>$l->acquire(),'cannot double acquire','ledger_lease_already_held');
    $other=ledger($r);check($other->acquire()===['status'=>'busy','state'=>null,'recovered'=>null],'same process contention');check(bytes($path)===$before,'busy does not mutate');
    $child=child($repo,$r,'busy');[$cp,$out,$err]=$child;$code=proc_close($cp);check($code===0||($code===-1&&($child[3]??null)===0),'cross-process busy');check(bytes($path)===$before,'cross-process busy no mutation');
    $h=publish($r,2,3,2700);$d=publish($r,1,2,0);$s=$l->state();
    $bad=$l->open(0,rank($r,$s),NOW,1,'terminal_daily');check($bad['decision']==='not_selected'&&bytes($path)===$before,'nonwinner no write');
    $s=openGrant($l,$r);$id=$s['grant']['grant_id'];check($s===diskState($path)&&$s['promoted_grants']===1&&$s['tie_round']===1,'grant persisted before return');
    rejects(fn()=>$other->finish($s['revision'],$id),'other instance cannot finish','ledger_grant_not_owned');
    rejects(fn()=>$l->reserve(0,$id,rank($r,$s),NOW),'stale CAS rejected','ledger_revision_conflict');
    rejects(fn()=>$l->reserve($s['revision'],$id+1,rank($r,$s),NOW),'wrong grant rejected','ledger_grant_not_owned');
    rejects(fn()=>$l->reserve($s['revision'],$id,rank($r,$s,'dry_run'),NOW),'cross-mode reservation rejected');
    check(diskState($path)===$s,'rejections leave durable state unchanged');
    for($i=1;$i<=5;++$i){$x=reserveGrant($l,$r);$s=$x['state'];check($x['decision']==='reserved'&&$s===diskState($path)&&$s['grant']['requests_reserved']===$i&&$s['promoted_requests']===$i,'durable reservation '.$i);}
    $before=bytes($path);$x=reserveGrant($l,$r);check($x['decision']==='promotion_grant_exhausted'&&bytes($path)===$before,'sixth request denied without write');
    $f=finishGrant($l);check(!$f['effective_service']&&$f['requests_reserved']===5&&$f['state']===diskState($path)&&$f['state']['grant']===null,'finish no refund');
    rejects(fn()=>$l->finish($f['state']['revision'],$id),'cannot finish twice','ledger_grant_not_owned');
    $s=openGrant($l,$r);$x=reserveGrant($l,$r);$s=$x['state'];$id=$s['grant']['grant_id'];$l->release();
    check(diskState($path)===$s,'release leaves abandoned grant durable');
    rejects(fn()=>$l->state(),'released cannot read','ledger_lease_required');
    $a=$other->acquire();$s=$a['state'];check($a['recovered']===['grant_id'=>$id,'requests_reserved'=>1,'effective_service'=>false],'abandon recovered under exclusive lease');
    check($s['grant']===null&&$s['promoted_grants']===2&&$s['promoted_requests']===6&&$s===diskState($path),'recovery preserves accounting');
    $before=bytes($path);$x=$other->open($s['revision'],rank($r,$s),NOW,2,'stage_historical');check($x['decision']==='not_selected'&&$x['reason']==='terminal_daily_protected'&&bytes($path)===$before,'recovery does not restore promotion allowance');
    $s=openGrant($other,$r,1,'terminal_daily');check($s['promoted_grants']===2,'P2 opening does not reset');$x=reserveGrant($other,$r);check($x['state']['promoted_grants']===0&&$x['state']['promoted_requests']===0,'P2 reservation resets allowance');
    $aligned=['decision'=>'already_aligned','fully_synced'=>true,'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null];
    $f=finishGrant($other,$aligned);check($f['effective_service']&&$f['state']===diskState($path),'C2 service credit on explicit finish');$other->release();$h->close();$d->close();
    $a=$l->acquire();check($a['recovered']===null&&$a['state']===$f['state'],'clean restart no recovery write');$l->release();
    // Independently started owner process, terminated while holding a durable grant.
    [$cp,$out,$err]=child($repo,$r,'crash');$s=diskState($path);check($s['grant']['requests_reserved']===1&&$s['promoted_requests']===1,'child durably reserved');
    check($l->acquire()['status']==='busy','cannot recover live child');
    check(proc_terminate($cp,9),'terminate independent owner');proc_close($cp);
    $a=$l->acquire();check($a['recovered']['grant_id']===$s['grant']['grant_id']&&$a['recovered']['requests_reserved']===1,'abrupt owner death recovered');
    check($a['state']['revision']===$s['revision']+1&&$a['state']['tie_round']===$s['tie_round']&&$a['state']['promoted_requests']===$s['promoted_requests']&&$a['state']['promoted_grants']===$s['promoted_grants'],'crash recovery no refund or rotation');
    $l->release();$before=bytes($path);$a=$l->acquire();check($a['recovered']===null&&bytes($path)===$before,'recovery exactly once');$l->release();
    // Independent locations, same ledger across modes; config drift fails closed.
    $iso=ledger($r,'other-location');$iso->provision();$a=$iso->acquire();check($a['state']['revision']===0&&$a['state']['location_hash']!==$s['location_hash'],'location isolated');$iso->release();check(bytes($path)===$before,'other location no change');
    $mismatch=ledger($r,LOC,IDS,3);rejects(fn()=>$mismatch->acquire(),'changed limits rejected','ledger_invalid_state');
    $mismatch=ledger($r,LOC,[1,2]);rejects(fn()=>$mismatch->acquire(),'changed inventory rejected','ledger_invalid_state');check(bytes($path)===$before,'configuration drift no rewrite');
    $dry=publish($r,1,2,0,'dry_run');$l->acquire();$s=openGrant($l,$r,1,'terminal_daily','dry_run');check($s['grant']['mode']==='dry_run'&&$s['revision']>0,'dry run shares location ledger');
    $x=reserveGrant($l,$r,'dry_run');check($x['decision']==='reserved','dry run reservation');finishGrant($l);$l->release();$dry->close();
    // Fail closed on corruption, oversize, missing state/sidecar, symlink.
    $valid=bytes($path);foreach(['{bad',str_repeat('x',65537),json_encode(array_replace(diskState($path),['revision'=>-1]))] as $i=>$v){file_put_contents($path,$v);rejects(fn()=>$l->acquire(),'invalid bytes '.$i);check(bytes($path)===$v,'invalid bytes preserved '.$i);file_put_contents($path,$valid);}
    unlink($path);rejects(fn()=>$l->acquire(),'missing state fails closed');rejects(fn()=>$l->provision(),'missing state cannot re-provision');check(!file_exists($path),'no implicit reset');file_put_contents($path,$valid);if(DIRECTORY_SEPARATOR!=='\\')chmod($path,0600);
    unlink($lock);rejects(fn()=>$l->acquire(),'missing sidecar fails closed');rejects(fn()=>$l->provision(),'existing state cannot re-provision');check(!file_exists($lock)&&bytes($path)===$valid,'sidecar not silently recreated');
    // Isolated fixture repair, never recommended on live storage.
    touch($lock);if(DIRECTORY_SEPARATOR!=='\\')chmod($lock,0600);
    if(DIRECTORY_SEPARATOR!=='\\'){chmod($path,0644);rejects(fn()=>$l->acquire(),'unsafe state permissions');chmod($path,0600);$target=$path.'.fixture';rename($path,$target);symlink($target,$path);rejects(fn()=>$l->acquire(),'symlink state rejected');unlink($path);rename($target,$path);}
    else {check(is_file($path),'Windows permission fixture skipped');check(is_file($path),'Windows symlink fixture skipped');}
    $a=$l->acquire();check($a['state']===diskState($path)&&$a['recovered']===null,'valid document readable after fixture repair');$l->release();
    check(glob($path.'.tmp-*')===[],'no temporary files after normal operations');
    rejects(fn()=>new SharedServiceLedger($repo,LOC,IDS),'repository root rejected');
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;}
finally {foreach($children as $p)if(is_resource($p)){proc_terminate($p,9);proc_close($p);}foreach($ledgers as $l)$l->release();foreach($owners as $o)$o->close();foreach($roots as $r)cleanup($r);}
echo "\n========== D4B SHARED SERVICE LEDGER QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: ".($exit===0?'PASS':'FAIL').PHP_EOL;exit($exit);
