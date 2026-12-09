<?php
declare(strict_types=1);

use SyncV3\ServiceMemory;
use SyncV3\ServiceMemoryStore;

$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/service_memory.php';
const LOCATION='qa-location-c1';
const AT=1796832000;

function store(string $root,string $location=LOCATION,int $project=1,string $lane='stage_historical',string $mode='productive'):ServiceMemoryStore
{ return new ServiceMemoryStore($root,$location,$project,$lane,$mode); }

// Independent PHP processes, sharing only the temporary private filesystem.
if (($argv[2]??'')==='--child') {
    try {
        $s=store($argv[3]);
        if ($argv[4]==='busy') {
            foreach (['load','observe'] as $op) {
                try { $op==='load'?$s->load():$s->observe(AT+20,true); throw new RuntimeException('unexpected_lock_acquisition'); }
                catch (RuntimeException $e) { if ($e->getMessage()!=='service_memory_lock_busy') throw $e; }
            }
        } elseif (in_array($argv[4],['demand','service'],true)) {
            for ($i=0;$i<20;++$i) {
                for ($attempt=0;;++$attempt) {
                    try { $s->observe(AT+30,$argv[4]==='demand'?true:null,$argv[4]==='service'); break; }
                    catch (RuntimeException $e) {
                        if ($e->getMessage()!=='service_memory_lock_busy'||$attempt>=400) throw $e;
                        usleep(5000);
                    }
                }
            }
        } else throw new RuntimeException('unknown_child_mode');
        echo "CHILD PASS\n";exit(0);
    } catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1); }
}

$passed=0;
function check(bool $ok,string $label):void
{
    global $passed;
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    ++$passed;echo 'PASS '.$label.PHP_EOL;
}
function rejects(callable $fn,string $reason,string $label):void
{
    try { $fn(); }
    catch (Throwable $e) { check($e->getMessage()===$reason,$label.' ('.$e->getMessage().')');return; }
    throw new RuntimeException('FAIL: '.$label.' accepted invalid operation');
}
function launch(string $root,string $mode):array
{
    global $repo;
    $pipes=[];
    $p=proc_open([PHP_BINARY,__FILE__,$repo,'--child',$root,$mode],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true]);
    if (!is_resource($p)) throw new RuntimeException('QA proc_open failed');
    fclose($pipes[0]);return [$p,$pipes];
}
function finish(array $child):bool
{
    [$p,$pipes]=$child;
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($p);
    if ($code!==0||trim($out)!=='CHILD PASS'||trim($err)!=='') { echo 'Child error: '.$out.$err.PHP_EOL;return false; }
    return true;
}
function removeTree(string $dir):void
{
    if (!is_dir($dir)) return;
    foreach (new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $entry) {
        if ($entry->isDir()&&!$entry->isLink()) removeTree($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($dir);
}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-c1-'.bin2hex(random_bytes(8));
$exit=0;
try {
    if (!mkdir($root,0700)) throw new RuntimeException('QA root creation failed');
    $s=store($root);$path=$s->path();$initial=$s->load();
    check($initial===ServiceMemory::initial(LOCATION,1,'stage_historical','productive'),'initial schema and scope');
    check($initial['revision']===0&&$initial['first_observed_at']===null&&$initial['last_observed_at']===null,'initial timestamps and revision');
    check($initial['demand_state']==='unknown'&&$initial['demand_observed_at']===null&&$initial['last_effective_service_at']===null,'unknown is not idle or serviced');
    check(!file_exists($path),'read does not create state JSON');
    check(is_file($path.'.lock'),'stable sidecar exists');
    $expected=$root.DIRECTORY_SEPARATOR.'service-memory'.DIRECTORY_SEPARATOR.'location-'.hash('sha256',LOCATION).DIRECTORY_SEPARATOR.'productive'.DIRECTORY_SEPARATOR.'project-1'.DIRECTORY_SEPARATOR.'stage_historical.json';
    check($path===$expected,'isolated storage path');
    rejects(fn()=>store($root,'../escape'),'invalid_service_memory_scope','reject unsafe location');
    rejects(fn()=>store($root,LOCATION,0),'invalid_service_memory_scope','reject project zero');
    rejects(fn()=>store($root,LOCATION,1,'unknown'),'invalid_service_memory_scope','reject invalid lane');
    rejects(fn()=>store($root,LOCATION,1,'stage_daily','other'),'invalid_service_memory_scope','reject invalid mode');
    rejects(fn()=>store($root.'/missing'),'service_memory_root_must_exist','reject missing root');
    rejects(fn()=>$s->observe(0,true),'invalid_service_memory_observation','reject epoch zero');
    rejects(fn()=>$s->observe(AT,null),'invalid_service_memory_observation','reject observation without evidence');
    check(!file_exists($path),'invalid first observations do not persist');

    $a=$s->observe(AT,true);
    check($a['revision']===1&&$a['first_observed_at']===AT&&$a['last_observed_at']===AT,'first demand committed');
    check($a['demand_state']==='runnable'&&$a['demand_observed_at']===AT,'runnable observation');
    check($a['last_effective_service_at']===null,'demand alone is not service');
    check(store($root)->load()===$a,'persisted across independent store instance');
    check(is_file($path)&&is_file($path.'.lock'),'state and stable lock both exist');
    if (DIRECTORY_SEPARATOR!=='\\') {
        check((fileperms($path)&0777)===0600,'private state permissions');
        check((fileperms($path.'.lock')&0777)===0600,'private lock permissions');
    } else {
        // Same assertion count; Windows ACLs are not inferred from Unix modes.
        check(is_readable($path),'Windows state readable');
        check(is_readable($path.'.lock'),'Windows lock readable');
    }
    $b=$s->observe(AT+1,null,true);
    check($b['last_effective_service_at']===AT+1,'explicit effective service recorded');
    check($b['demand_state']==='runnable'&&$b['demand_observed_at']===AT,'missing demand signal retains latest known demand');
    check($b['revision']===2&&$b['first_observed_at']===AT&&$b['last_observed_at']===AT+1,'second observation chronology');
    $c=$s->observe(AT+2,false);
    check($c['demand_state']==='idle'&&$c['demand_observed_at']===AT+2,'explicit idle observation');
    check($c['last_effective_service_at']===AT+1,'idle does not clear or advance service');
    $d=$s->observe(AT+3,true);
    check($d['demand_state']==='runnable'&&$d['last_effective_service_at']===AT+1,'renewed demand is not new service');
    $e=$s->observe(AT+3,null,true);
    check($e['revision']===5&&$e['last_effective_service_at']===AT+3,'same-second observations are serialized');
    check($e['first_observed_at']===AT&&$e['last_observed_at']===AT+3,'first timestamp remains stable');
    $hash=hash_file('sha256',$path);
    rejects(fn()=>$s->observe(AT+2,false),'service_memory_stale_observation','reject stale demand');
    rejects(fn()=>$s->observe(AT+2,null,true),'service_memory_stale_observation','reject stale service');
    check(hash_file('sha256',$path)===$hash&&$s->load()===$e,'stale operations preserve committed bytes');

    $paths=[];
    foreach ([1,2,5,13,19,12] as $project) foreach (ServiceMemory::LANES as $lane) {
        $other=store($root,LOCATION,$project,$lane);
        $paths[]=$other->path();
        if ($other->path()===$path) { check($other->load()===$e,'existing scope '.$project.'/'.$lane);continue; }
        check($other->load()['revision']===0,'new isolated scope '.$project.'/'.$lane);
        $other->observe(AT+5,false);
        check($other->load()['demand_state']==='idle'&&$other->load()['last_effective_service_at']===null,'independent idle '.$project.'/'.$lane);
    }
    check(count(array_unique($paths))===24,'24 unique productive scopes');
    $dry=store($root,LOCATION,1,'stage_historical','dry_run');
    check($dry->load()['revision']===0&&$dry->path()!==$path,'dry-run scope separate');
    $dry->observe(AT+100,true,true);
    check($dry->load()['last_effective_service_at']===AT+100,'dry-run simulated evidence isolated');
    $loc=store($root,'qa-location-other');
    check($loc->path()!==$path&&$loc->load()['revision']===0,'different location scope separate');
    $loc->observe(AT+200,true,true);
    check($s->load()===$e&&hash_file('sha256',$path)===$hash,'all scope changes preserve original productive state');
    $serviceOnly=store($root,'qa-service-only');
    $only=$serviceOnly->observe(AT,null,true);
    check($only['demand_state']==='unknown'&&$only['demand_observed_at']===null&&$only['last_effective_service_at']===AT,'service without demand evidence remains unknown');
    check(!str_contains(file_get_contents($path),LOCATION),'raw location not persisted');

    // Reject malformed or mismatched documents without auto-reset or overwrite.
    $good=file_get_contents($path);
    $badCases=[
        ['{','service_memory_invalid_json','malformed JSON'],
        ['null','service_memory_invalid_shape','null JSON'],
        ['[]','invalid_service_memory_fields','empty shape'],
        [json_encode($initial),'service_memory_uncommitted_state','persisted reset state'],
    ];
    foreach ([
        ['schema',3,'invalid_service_memory_scope'],
        ['project_id',2,'invalid_service_memory_scope'],
        ['location_hash',str_repeat('0',64),'invalid_service_memory_scope'],
        ['mode','dry_run','invalid_service_memory_scope'],
        ['lane','terminal_historical','invalid_service_memory_scope'],
        ['revision',-1,'invalid_service_memory_revision'],
        ['revision','5','invalid_service_memory_revision'],
        ['first_observed_at',null,'invalid_service_memory_order'],
        ['first_observed_at',AT+4,'invalid_service_memory_order'],
        ['last_observed_at',AT+4,'invalid_service_memory_order'],
        ['last_effective_service_at',AT+9,'invalid_service_memory_order'],
        ['last_effective_service_at',AT-1,'invalid_service_memory_order'],
        ['demand_observed_at',null,'invalid_service_memory_demand'],
        ['demand_state','unknown','invalid_service_memory_demand'],
        ['demand_state','invalid','invalid_service_memory_demand'],
        ['demand_observed_at','123','invalid_service_memory_timestamp'],
        ['first_observed_at',0,'invalid_service_memory_timestamp'],
        ['extra_field',true,'invalid_service_memory_fields'],
    ] as [$field,$value,$reason]) {
        $invalid=$e;$invalid[$field]=$value;$badCases[]=[json_encode($invalid),$reason,'invalid '.$field.' '.json_encode($value)];
    }
    $missing=$e;unset($missing['demand_state']);$badCases[]=[json_encode($missing),'invalid_service_memory_fields','missing field'];
    foreach ($badCases as [$bytes,$reason,$name]) {
        file_put_contents($path,$bytes);
        rejects(fn()=>$s->load(),$reason,'read rejects '.$name);
        rejects(fn()=>$s->observe(AT+10,true),$reason,'write rejects '.$name);
        check(file_get_contents($path)===$bytes,'failed operations preserve '.$name);
    }
    $overflow=$e;$overflow['revision']=PHP_INT_MAX;file_put_contents($path,json_encode($overflow));
    rejects(fn()=>$s->observe(AT+10,true),'service_memory_revision_exhausted','revision overflow rejected');
    check($s->load()===$overflow,'overflow preserves state');
    file_put_contents($path,$good);
    check($s->load()===$e,'valid state restored for concurrency QA');

    // Stable file identity and actual independent process contention.
    file_put_contents($path.'.lock','c1-lock-marker');
    $lock=fopen($path.'.lock','c+b');
    if ($lock===false||!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('QA lock setup failed');
    try { check(finish(launch($root,'busy')),'separate process reports busy for read and write'); }
    finally { flock($lock,LOCK_UN);fclose($lock); }
    check($s->load()===$e,'lock contention preserves prior state');
    $child1=launch($root,'demand');$child2=null;
    try { $child2=launch($root,'service'); }
    finally {
        $one=finish($child1);
        $two=$child2!==null&&finish($child2);
    }
    check($one&&$two,'two concurrent writers completed');
    $final=$s->load();
    check($final['revision']===45,'all 40 concurrent updates retained');
    check($final['first_observed_at']===AT&&$final['last_observed_at']===AT+30,'concurrent chronology preserved');
    check($final['demand_state']==='runnable'&&$final['demand_observed_at']===AT+30,'concurrent demand retained');
    check($final['last_effective_service_at']===AT+30,'concurrent service retained');
    check(file_get_contents($path.'.lock')==='c1-lock-marker','sidecar was not replaced');
    check(glob(dirname($path).'/.service-memory-*')===[],'no temporary write files left');
    check($dry->load()['last_effective_service_at']===AT+100,'concurrent productive writes preserve dry-run state');
    check($loc->load()['last_effective_service_at']===AT+200,'concurrent writes preserve other location');
} catch (Throwable $e) {
    fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;
} finally { removeTree($root); }
echo PHP_EOL.'========== C1 SERVICE MEMORY QA SUMMARY =========='.PHP_EOL;
echo 'Assertions passed: '.$passed.PHP_EOL;
echo 'RESULT: '.($exit===0?'PASS':'FAIL').PHP_EOL;
exit($exit);
