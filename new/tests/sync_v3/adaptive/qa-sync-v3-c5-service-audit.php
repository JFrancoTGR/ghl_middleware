<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
use SyncV3\{ServiceMemory,ServiceMemoryStore,ServiceMemoryAudit};
$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/service_audit.php';
$passed=0;$roots=[];$held=null;
function check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $label):void {try{$fn();}catch(InvalidArgumentException $e){check(true,$label);return;}throw new RuntimeException('FAIL: '.$label);}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-c5-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function cleanup(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())cleanup($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function tree(string $root):array {
    $out=[];clearstatcache();
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $f){
        $p=$f->getPathname();$out[substr($p,strlen($root)+1)]=[$f->isDir(),$f->getPerms()&0777,$f->getMTime(),$f->isFile()?hash_file('sha256',$p):null];
    }ksort($out);return $out;
}
function store(string $root,int $id,string $lane,string $mode='productive',string $loc='qa-loc'):ServiceMemoryStore {return new ServiceMemoryStore($root,$loc,$id,$lane,$mode);}
function item(array $report,int $id,int $priority):array {foreach($report['rows'] as $r)if($r['project_id']===$id&&$r['priority']===$priority)return $r;throw new RuntimeException('missing audit row');}
function cli(string $repo,array $args):array {
    $p=proc_open(array_merge([PHP_BINARY,$repo.'/new/tools/sync_v3/service-memory-audit.php'],$args),[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('audit_proc_open');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($p),$out,$err];
}
$exit=0;
try {
    $now=time();$projects=[];
    foreach(['juarez'=>1,'liverpool'=>2,'chilpancingo'=>5,'vasconcelos'=>12,'hamburgo'=>13,'tabacalera'=>19] as $name=>$id)$projects[]=['id'=>$id,'name'=>$name,'location'=>'qa-loc'];
    $r=root();$a=ServiceMemoryAudit::collect($r,$projects,'productive',$now);
    check($a['summary']['units']===24,'six projects four lanes');
    check($a['summary']['memory_states']['missing']===24,'empty storage all missing');
    check($a['summary']['demand_states']['unknown']===24,'missing is unknown not idle');
    check($a['summary']['unreadable_units']===0&&$a['summary']['waiting_units']===0,'empty is not an error or waiting');
    check(tree($r)===[],'empty audit creates no directory or lock');
    foreach($projects as $p)foreach(ServiceMemory::LANES as $i=>$lane){$x=item($a,$p['id'],$i+1);check($x['lane']===$lane&&$x['memory_status']==='missing'&&$x['revision']===null,'scope '.$p['name'].' P'.($i+1));}
    rejects(fn()=>ServiceMemoryAudit::collect($r,$projects,'bad',$now),'invalid mode');
    rejects(fn()=>ServiceMemoryAudit::collect($r,$projects,'productive',0),'invalid time');
    rejects(fn()=>ServiceMemoryAudit::collect($r,[],'productive',$now),'empty project list');
    rejects(fn()=>ServiceMemoryAudit::collect($r,[$projects[0],$projects[0]],'productive',$now),'duplicate project');
    rejects(fn()=>ServiceMemoryAudit::collect($r,[['id'=>1,'name'=>'../bad','location'=>'qa-loc']],'productive',$now),'invalid name');
    rejects(fn()=>ServiceMemoryAudit::collect($r,[['id'=>1,'name'=>'juarez','location'=>'../bad']],'productive',$now),'invalid location');
    rejects(fn()=>ServiceMemoryAudit::collect($r.'/absent',$projects,'productive',$now),'nonexistent root');
    rejects(fn()=>ServiceMemoryAudit::collect($repo,$projects,'productive',$now),'repository root prohibited');
    $s=store($r,1,'stage_daily');$s->observe($now-300,true);$s->observe($now-60,true);
    store($r,1,'terminal_daily')->observe($now-60,false);
    $s=store($r,1,'stage_historical');$s->observe($now-600,true);$s->observe($now-30,null,true);
    store($r,1,'terminal_historical')->observe($now-901,true);
    store($r,2,'stage_daily')->observe($now-10,null,true);
    $s=store($r,2,'terminal_daily');$v=$s->observe($now-100,true);$v['schema']=1;unset($v['runnable_since_at'],$v['unserved_since_at']);file_put_contents($s->path(),json_encode($v));$legacy=hash_file('sha256',$s->path());
    $s=store($r,2,'stage_historical');$s->observe($now-10,true);file_put_contents($s->path(),'{broken SECRET_DO_NOT_LOG');
    $s=store($r,2,'terminal_historical');$s->observe($now-10,true);$held=fopen($s->path().'.lock','r+b');if(!flock($held,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock');
    $s=store($r,5,'stage_daily');$s->observe($now+60,true);
    $s=store($r,5,'terminal_daily');$s->observe($now-30,true);unlink($s->path().'.lock');
    $s=store($r,5,'stage_historical');$s->observe($now-10,true);file_put_contents($s->path(),json_encode(ServiceMemory::initial('qa-loc',5,'stage_historical','productive')));
    $s=store($r,5,'terminal_historical');$v=$s->observe($now-10,true);$v['project_id']=99;file_put_contents($s->path(),json_encode($v));
    $s=store($r,12,'stage_daily');$s->observe($now-10,true);file_put_contents($s->path(),str_repeat('x',65537));
    $s=store($r,12,'terminal_daily');touch($s->path().'.lock'); // lock without committed state
    store($r,1,'stage_daily','dry_run')->observe($now-5,false);
    store($r,19,'terminal_historical','productive','other-location')->observe($now-5,true);
    $before=tree($r);$a=ServiceMemoryAudit::collect($r,$projects,'productive',$now);
    check(tree($r)===$before,'audit does not change file bytes, modes, mtimes, inventory');
    check($a['summary']['memory_states']===['present'=>6,'missing'=>11,'lock_busy'=>1,'invalid_state'=>4,'storage_error'=>1,'newer_than_snapshot'=>1],'exact memory classifications');
    check($a['summary']['demand_states']===['runnable'=>3,'idle'=>1,'unknown'=>12,'stale'=>1],'exact demand classifications');
    check($a['summary']['unreadable_units']===7,'unavailable separated from absent');
    check($a['summary']['waiting_units']===2&&$a['summary']['max_unserved_demand_seconds']===300,'waiting count and maximum');
    check($a['summary']['awaiting_confirmation_units']===1,'post-service demand confirmation separate');
    check($a['summary']['observed_never_served_units']===4,'never served only among valid observed memory');
    $x=item($a,1,1);check($x['demand_status']==='runnable'&&$x['unserved_demand_seconds']===300&&$x['demand_freshness_seconds']===60&&$x['revision']===2,'runnable age and revision');
    $x=item($a,1,2);check($x['demand_status']==='idle'&&$x['unserved_demand_seconds']===null,'idle no waiting');
    $x=item($a,1,3);check($x['service_age_seconds']===30&&$x['awaiting_demand_confirmation']===true&&$x['unserved_demand_seconds']===null,'confirmed service closes wait');
    $x=item($a,1,4);check($x['demand_status']==='stale'&&$x['demand_age_seconds']===null&&$x['unserved_demand_seconds']===null,'stale suppresses ages');
    check(item($a,2,1)['demand_status']==='unknown'&&item($a,2,1)['service_age_seconds']===10,'service-only observation');
    check(item($a,2,2)['unserved_demand_seconds']===100,'legacy projection');
    check(hash_file('sha256',store($r,2,'terminal_daily')->path())===$legacy,'legacy document not migrated on audit');
    foreach([[2,3,'invalid_state'],[2,4,'lock_busy'],[5,1,'newer_than_snapshot'],[5,2,'storage_error'],[5,3,'invalid_state'],[5,4,'invalid_state'],[12,1,'invalid_state']] as [$id,$p,$status]){
        $x=item($a,$id,$p);check($x['memory_status']===$status&&$x['demand_status']===null&&$x['service_age_seconds']===null&&$x['unserved_demand_seconds']===null,'unavailable P'.$p.' project '.$id.' '.$status);
    }
    check(item($a,12,2)['memory_status']==='missing','lock without state not observed');
    check(item($a,19,4)['memory_status']==='missing','location isolated');
    check(!str_contains(json_encode($a),'SECRET_DO_NOT_LOG'),'no raw corrupt content');
    $table=ServiceMemoryAudit::table($a);check(str_contains($table,'SERVICE MEMORY AUDIT')&&str_contains($table,'SUMMARY')&&str_contains($table,'Missing is not idle'),'table legend and summary');
    check(str_contains($table,'lock_busy')&&str_contains($table,'runnable (confirm)')&&str_contains($table,'newer_than_snapshot'),'table distinction');
    check(!str_contains($table,'SECRET_DO_NOT_LOG'),'no raw data in table');
    $d=ServiceMemoryAudit::collect($r,$projects,'dry_run',$now);check($d['summary']['memory_states']['present']===1&&$d['summary']['memory_states']['missing']===23&&item($d,1,1)['demand_status']==='idle','dry run isolated');
    flock($held,LOCK_UN);fclose($held);$held=null;
    $b=ServiceMemoryAudit::collect($r,$projects,'productive',$now);check(item($b,2,4)['memory_status']==='present','lock contention recovery');
    // CLI exercises actual config mapping in the target repository. All state is synthetic.
    $r2=root();$args=['--root='.$r2,'--mode=productive','--format=json'];[$code,$out,$err]=cli($repo,$args);$j=json_decode($out,true,512,JSON_THROW_ON_ERROR);
    check($code===0&&$err===''&&$j['summary']['units']===24&&$j['summary']['memory_states']['missing']===24,'CLI JSON empty');
    check(tree($r2)===[],'CLI empty read-only');
    foreach($projects as $p)check(item($j,$p['id'],1)['project']===$p['name'],'CLI project map '.$p['name']);
    $c=require $repo.'/new/juarez/sync_v3_config.php';$loc=$c['ghl_location_id'];
    $s=store($r2,1,'stage_daily','productive',$loc);$s->observe(time()-10,true);
    $s2=store($r2,1,'terminal_daily','productive',$loc);$s2->observe(time()-10,false);
    $before=tree($r2);[$code,$out,$err]=cli($repo,$args);$j=json_decode($out,true,512,JSON_THROW_ON_ERROR);
    check($code===0&&$err===''&&item($j,1,1)['demand_status']==='runnable'&&item($j,1,2)['demand_status']==='idle','CLI actual location mapping');
    check(tree($r2)===$before,'CLI valid state unchanged');
    [$code,$out,$err]=cli($repo,['--root='.$r2,'--mode=dry_run','--format=table']);check($code===0&&$err===''&&str_contains($out,'dry_run')&&str_contains($out,'"missing":24'),'CLI table mode isolation');
    $held=fopen($s->path().'.lock','r+b');if(!flock($held,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture_lock');
    [$code,$out,$err]=cli($repo,$args);$j=json_decode($out,true,512,JSON_THROW_ON_ERROR);check($code===1&&$err===''&&item($j,1,1)['memory_status']==='lock_busy'&&item($j,1,2)['memory_status']==='present','CLI cross-process contention partial report exit 1');
    flock($held,LOCK_UN);fclose($held);$held=null;
    file_put_contents($s->path(),'{SECRET_DO_NOT_LOG');[$code,$out,$err]=cli($repo,$args);check($code===1&&!str_contains($out.$err,'SECRET_DO_NOT_LOG')&&str_contains($out,'invalid_state'),'CLI corruption partial report no raw data');
    foreach([['--root='.$r2,'--mode=invalid'],['--root='.$r2,'--format=bad'],['--root='.$r2,'--root='.$r2],['--root='.$r2,'--unknown=1']] as $bad){[$code,$out,$err]=cli($repo,$bad);check($code===2&&$out===''&&str_contains($err,'SERVICE_MEMORY_AUDIT_FAILED'),'CLI invalid argument exit 2');}
    [$code,$out,$err]=cli($repo,['--root='.$r2.'/absent']);check($code===2&&$out===''&&!str_contains($err,$r2),'CLI bad root no path disclosure');
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;}
finally{if(is_resource($held)){flock($held,LOCK_UN);fclose($held);}foreach($roots as $r)cleanup($r);}
echo "\n========== C5 SERVICE AUDIT QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: ".($exit===0?'PASS':'FAIL').PHP_EOL;exit($exit);
