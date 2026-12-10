<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit(2);}
$repo=realpath($argv[1]??dirname(__DIR__,4));
$policyOnly=($argv[2]??null)==='--policy-only';
if ($repo===false||$argc>3||($argc===3&&!$policyOnly)) exit(2);
require_once $repo.'/new/lib/sync_v3/adaptive_runtime_config.php';
use SyncV3\{AdaptiveRuntimeConfig as Config,AdaptivePriorityPolicy,BoundedServicePolicy,PriorityCoordinator,SyncRunner,CapisoftClient,HttpClient};
$n=0;$rc=0;$roots=[];
function check(bool $ok,string $label):void {global $n;if(!$ok)throw new RuntimeException('FAIL: '.$label);++$n;echo "PASS | $label\n";}
function reject(callable $fn,string $reason,string $label,string $type=InvalidArgumentException::class):void {
    try{$fn();}catch(Throwable $e){check(get_class($e)===$type&&$e->getMessage()===$reason,$label);return;}
    throw new RuntimeException('FAIL: accepted '.$label);
}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d5a-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function clean(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())clean($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function tree(string $p):array {$out=[];foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $f)$out[]=substr($f->getPathname(),strlen($p)+1);sort($out);return $out;}
try {
    $defaults=require $repo.'/new/lib/sync_v3/defaults.php';$d=$defaults['coordination'];$p=Config::DEFAULTS;
    check(Config::normalize([])===$p,'legacy empty policy defaults');
    check(array_intersect_key($d,$p)===$p,'explicit global defaults match D1/D4a');
    check(Config::normalize($d)===$p,'global configuration normalizes');
    check($p['adaptive_priority_enabled']===false,'disabled by default');
    check($p['adaptive_priority_thresholds']===AdaptivePriorityPolicy::DEFAULT_THRESHOLDS,'D1 thresholds unchanged');
    check((new BoundedServicePolicy('qa',[1]))->initial()['limits']===['promoted_grants'=>2,'promoted_requests'=>10,'requests_per_promotion'=>5],'D4a limits unchanged');
    Config::assertRuntimeDisabled([]);check(true,'legacy guard permits absence');
    Config::assertRuntimeDisabled($d);check(true,'explicit disabled guard permits runtime');
    check(Config::normalize(['unrelated'=>true])===$p,'unrelated coordination settings ignored');
    foreach ([null,0,1,'false','true',[],new stdClass()] as $bad) reject(fn()=>Config::normalize(['adaptive_priority_enabled'=>$bad]),'invalid_adaptive_priority_flag','strict flag '.get_debug_type($bad).':'.json_encode($bad));
    $thresholdKey='adaptive_priority_thresholds';$t=AdaptivePriorityPolicy::DEFAULT_THRESHOLDS;
    foreach ([null,1,'bad',[],array_diff_key($t,['stage_daily'=>0]),$t+['other'=>1]] as $bad) reject(fn()=>Config::normalize([$thresholdKey=>$bad]),'invalid_adaptive_thresholds','threshold schema '.json_encode($bad));
    foreach (array_keys($t) as $lane) foreach ([0,-1,86401,1.5,'300',null,true] as $bad) reject(fn()=>Config::normalize([$thresholdKey=>array_replace($t,[$lane=>$bad])]),'invalid_adaptive_thresholds','invalid threshold '.$lane.':'.json_encode($bad));
    check(Config::normalize([$thresholdKey=>array_reverse($t,true)])===$p,'canonical lane order');
    $custom=array_replace($t,['stage_daily'=>1,'terminal_historical'=>86400]);
    check(Config::normalize([$thresholdKey=>$custom])[$thresholdKey]===$custom,'threshold bounds inclusive');
    foreach (['adaptive_max_promoted_grants','adaptive_max_promoted_requests','adaptive_requests_per_promotion'] as $key) foreach ([null,false,'2',1.5,0,-1] as $bad) reject(fn()=>Config::normalize([$key=>$bad]),'invalid_service_limits','invalid limit '.$key.':'.json_encode($bad));
    foreach (['adaptive_max_promoted_grants'=>1001,'adaptive_max_promoted_requests'=>100001,'adaptive_requests_per_promotion'=>11] as $key=>$bad) reject(fn()=>Config::normalize([$key=>$bad]),'invalid_service_limits','upper or relational bound '.$key);
    reject(fn()=>Config::normalize(['adaptive_max_promoted_requests'=>4]),'invalid_service_limits','per-grant cannot exceed total');
    $min=Config::normalize(['adaptive_max_promoted_grants'=>1,'adaptive_max_promoted_requests'=>1,'adaptive_requests_per_promotion'=>1]);check($min['adaptive_requests_per_promotion']===1,'minimum service limits');
    $max=Config::normalize(['adaptive_max_promoted_grants'=>1000,'adaptive_max_promoted_requests'=>100000,'adaptive_requests_per_promotion'=>100000]);check($max['adaptive_max_promoted_requests']===100000,'D4a maximum service limits');
    $on=['adaptive_priority_enabled'=>true,'demand_aware_admission'=>true,'service_memory_enabled'=>true];
    foreach (['demand_aware_admission','service_memory_enabled'] as $key) foreach ([false,null,1,'true'] as $bad) reject(fn()=>Config::normalize(array_replace($on,[$key=>$bad])),'adaptive_priority_requires_memory_and_demand','strict prerequisite '.$key.':'.json_encode($bad));
    foreach (['demand_aware_admission','service_memory_enabled'] as $key) reject(fn()=>Config::normalize(array_diff_key($on,[$key=>0])),'adaptive_priority_requires_memory_and_demand','missing prerequisite '.$key);
    check(Config::normalize($on)['adaptive_priority_enabled']===true,'valid future policy can be evaluated offline');
    reject(fn()=>Config::assertRuntimeDisabled($on),'adaptive_priority_runtime_not_integrated','runtime hard guard',LogicException::class);
    $ids=[1,2,5,12,13,19];$loc='qa-loc';$configs=[];
    foreach ($ids as $id) $configs[]=['project_id'=>$id,'ghl_location_id'=>$loc,'coordination'=>$d,'productive_enabled'=>$id<3];
    $audit=Config::auditLocation($loc,$ids,$configs);
    check($audit===['location_hash'=>hash('sha256',$loc),'projects'=>$ids,'policy'=>$p],'six-project offline audit includes disabled');
    check(Config::auditLocation($loc,array_reverse($ids),array_reverse($configs))===$audit,'audit independent of input order');
    $legacy=$configs;$legacy[0]['coordination']=array_diff_key($d,$p);check(Config::auditLocation($loc,$ids,$legacy)===$audit,'legacy and explicit disabled settings equivalent');
    $reordered=$configs;$reordered[0]['coordination'][$thresholdKey]=array_reverse($t,true);check(Config::auditLocation($loc,$ids,$reordered)===$audit,'canonical policy equality');
    $enabled=$configs;foreach($enabled as &$c)$c['coordination']=array_replace($c['coordination'],$on);unset($c);
    check(Config::auditLocation($loc,$ids,$enabled)['policy']['adaptive_priority_enabled']===true,'offline consistent future configuration');
    $mixed=$enabled;$mixed[0]=$configs[0];reject(fn()=>Config::auditLocation($loc,$ids,$mixed),'adaptive_location_policy_mismatch','mixed enablement rejected');
    foreach ([$thresholdKey=>$custom,'adaptive_max_promoted_grants'=>3,'adaptive_max_promoted_requests'=>11,'adaptive_requests_per_promotion'=>4] as $key=>$value) {
        $mixed=$configs;$mixed[5]['coordination'][$key]=$value;reject(fn()=>Config::auditLocation($loc,$ids,$mixed),'adaptive_location_policy_mismatch','location mismatch '.$key);
    }
    reject(fn()=>Config::auditLocation($loc,$ids,array_slice($configs,0,5)),'incomplete_adaptive_location_roster','missing disabled project');
    reject(fn()=>Config::auditLocation($loc,$ids,[]),'incomplete_adaptive_location_roster','no configs');
    foreach ([[],[1,1],[0],['1'],[2=>1]] as $bad) reject(fn()=>Config::auditLocation($loc,$bad,$configs),'invalid_adaptive_project_roster','invalid roster '.json_encode($bad));
    foreach ([['project_id'=>99],['project_id'=>2],['project_id'=>'1'],['ghl_location_id'=>'other'],['coordination'=>null]] as $change) {
        $mixed=$configs;$mixed[0]=array_replace($mixed[0],$change);reject(fn()=>Config::auditLocation($loc,$ids,$mixed),'invalid_adaptive_location_config','invalid location member '.json_encode($change));
    }
    reject(fn()=>Config::auditLocation('../bad',$ids,$configs),'invalid_service_memory_scope','invalid location scope');
    // Full suite: real repository configuration and actual runtime constructors.
    // --policy-only is intentionally distinct and never a full-regression PASS.
    if (!$policyOnly) {
        require_once $repo.'/new/lib/sync_v3/sync_runner.php';
        $actual=[];
        foreach (['juarez'=>1,'liverpool'=>2,'chilpancingo'=>5,'vasconcelos'=>12,'hamburgo'=>13,'tabacalera'=>19] as $name=>$id) {
            $c=require $repo.'/new/'.$name.'/sync_v3_config.php';
            check($c['project_id']===$id&&$c['productive_enabled']===($id<3),$name.' identity and productive flag unchanged');
            check(Config::normalize($c['coordination'])===$p,$name.' effective adaptive settings disabled');$actual[]=$c;
        }
        $a=Config::auditLocation($actual[0]['ghl_location_id'],$ids,$actual);check($a['projects']===$ids&&$a['policy']===$p,'actual six-project policy audit');
        $cfg=array_replace($defaults,['project_id'=>1,'ghl_location_id'=>$loc,'ghl_pipeline_id'=>'pipe','ghl_stage_field_id'=>'cf','stage_map'=>[1=>'s1'],'owner_map'=>[63=>'A'],'terminal_map'=>[4=>'won']]);
        $calls=0;$transport=static function(...$args)use(&$calls){++$calls;throw new RuntimeException('unexpected_transport');};
        $http=new HttpClient($transport);$capi=new CapisoftClient($http,'qa');
        $r=root();$newRunner=static fn(array $c)=>new SyncRunner($c,$r,$capi,$http,'qa');
        $newCoord=static fn(array $c)=>new PriorityCoordinator($r,$loc,1,'daily',$c);
        $valid=$cfg;$valid['coordination']=array_replace($d,$on);
        reject(fn()=>$newRunner($valid),'adaptive_priority_runtime_not_integrated','runner refuses early activation',LogicException::class);
        reject(fn()=>$newCoord($valid['coordination']),'adaptive_priority_runtime_not_integrated','coordinator refuses early activation',LogicException::class);
        check(tree($r)===[],'activation rejection has no storage effects');
        $invalid=$cfg;$invalid['coordination']['adaptive_priority_enabled']=null;
        reject(fn()=>$newRunner($invalid),'invalid_adaptive_priority_flag','runner rejects explicit null flag');
        reject(fn()=>$newCoord($invalid['coordination']),'invalid_adaptive_priority_flag','coordinator rejects explicit null flag');
        $invalid=$cfg;$invalid['coordination']['adaptive_max_promoted_requests']=0;
        reject(fn()=>$newRunner($invalid),'invalid_service_limits','runner rejects invalid limit even disabled');
        reject(fn()=>$newCoord($invalid['coordination']),'invalid_service_limits','coordinator rejects invalid limit even disabled');
        $invalid=$cfg;$invalid['coordination']['adaptive_priority_enabled']=true;
        reject(fn()=>$newRunner($invalid),'adaptive_priority_requires_memory_and_demand','runner rejects missing prerequisites');
        reject(fn()=>$newCoord($invalid['coordination']),'adaptive_priority_requires_memory_and_demand','coordinator rejects missing prerequisites');
        check(tree($r)===[],'all failed constructors leave storage untouched');
        $legacy=$cfg;$legacy['coordination']=array_diff_key($d,$p);
        check($newRunner($legacy) instanceof SyncRunner,'legacy runner constructs');check($newRunner($cfg) instanceof SyncRunner,'default runner constructs');
        check(tree($r)===[],'disabled runner construction creates no files');
        foreach ([$legacy['coordination'],$cfg['coordination']] as $policy) {$c=$newCoord($policy);check($c instanceof PriorityCoordinator,'disabled coordinator constructs');$c->close();}
        check(tree($r)===['location-'.hash('sha256',$loc)],'only legacy location directory created');
        check($calls===0,'zero HTTP transport calls');
    }
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$rc=1;}
finally{foreach($roots as $r)clean($r);}
$label=$policyOnly?'D5A POLICY-ONLY':'D5A ADAPTIVE RUNTIME CONFIG';
echo "\n========== $label QA SUMMARY ==========\nAssertions passed: $n\nRESULT: ".($rc===0?'PASS':'FAIL').PHP_EOL;exit($rc);
