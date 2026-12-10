<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
use SyncV3\{ServiceMemory,AdaptivePriorityPolicy};
$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/adaptive_priority_policy.php';
const LOC='qa-location';const PROJECT=1;const NOW=2000000000;
$passed=0;
function check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function reject(callable $f,string $label):void {try{$f();}catch(InvalidArgumentException $e){check(true,$label);return;}throw new RuntimeException('FAIL '.$label);}
function initial(string $lane,string $mode='productive'):array {return ServiceMemory::initial(LOC,PROJECT,$lane,$mode);}
function observe(array $s,int $at,?bool $runnable,bool $effective=false):array {return ServiceMemory::observe($s,LOC,PROJECT,$s['lane'],$s['mode'],$at,$runnable,$effective);}
function demand(string $lane,int $wait,string $mode='productive',int $freshness=0):array {
    // Fixtures use real C4 transitions at intervals within the continuity window.
    $start=NOW-$wait;$end=NOW-$freshness;
    $s=observe(initial($lane,$mode),$start,true);
    for($t=$start+300;$t<$end;$t+=300)$s=observe($s,$t,true);
    if($end>$start)$s=observe($s,$end,true);
    return $s;
}
function evaluate(AdaptivePriorityPolicy $p,string $lane,?array $s,?bool $probe=true,?bool $review=null,string $mode='productive',int $now=NOW):array {
    return $p->evaluate(LOC,PROJECT,$lane,$mode,$now,$probe,$s,$review);
}
try {
    $policy=new AdaptivePriorityPolicy();$thresholds=AdaptivePriorityPolicy::DEFAULT_THRESHOLDS;
    foreach(ServiceMemory::MODES as $mode)foreach(ServiceMemory::LANES as $index=>$lane){
        $n=$index+1;$t=$thresholds[$lane];
        foreach([0,1,$t-1,$t,$t+1,2*$t-1,2*$t,3*$t,4*$t,5*$t] as $wait){
            $s=demand($lane,$wait,$mode);$before=$s;$a=evaluate($policy,$lane,$s,true,null,$mode);
            $promotion=$n===4?($wait>=2*$t?2:($wait>=$t?1:0)):($n===3&&$wait>=$t?1:0);
            $label="$mode $lane wait=$wait";
            check($a['nominal_priority']===$n&&$a['lane']===$lane&&$a['project_id']===PROJECT&&$a['mode']===$mode&&$a['location_hash']===hash('sha256',LOC),$label.' identity');
            check($a['effective_priority']===$n-$promotion&&$a['promotion_level']===$promotion,$label.' exact promotion');
            check($a['urgency_milli']===min(4000,intdiv($wait*1000,$t))&&$a['threshold_seconds']===$t,$label.' exact urgency');
            check($a['unserved_demand_seconds']===$wait&&$a['demand_freshness_seconds']===0&&$a['memory_revision']===$s['revision'],$label.' evidence');
            check($a['reason']===($wait<$t?'below_threshold':($promotion?'aged_demand':'nominal_priority_floor')),$label.' reason');
            check($s===$before&&$a===evaluate($policy,$lane,$s,true,null,$mode),$label.' pure deterministic');
        }
    }
    $lane='terminal_historical';$s=demand($lane,3600);
    foreach([[false,'no_runnable_work'],[null,'probe_unknown']] as [$probe,$reason]){
        $a=evaluate($policy,$lane,$s,$probe);check($a['reason']===$reason&&$a['effective_priority']===4&&$a['urgency_milli']===0,'current probe '.$reason);
    }
    $a=evaluate($policy,$lane,null);check($a['reason']==='memory_unavailable'&&$a['effective_priority']===4&&$a['unserved_demand_seconds']===null,'missing memory no promotion');
    $a=evaluate($policy,$lane,initial($lane));check($a['reason']==='unconfirmed_demand'&&$a['promotion_level']===0,'initial unknown');
    $idle=observe($s,NOW,false);$a=evaluate($policy,$lane,$idle);check($a['reason']==='new_demand'&&$a['urgency_milli']===0,'idle breaks old episode');
    $new=observe($idle,NOW,true);$a=evaluate($policy,$lane,$new);check($a['unserved_demand_seconds']===0&&$a['promotion_level']===0,'same second new episode');
    foreach([899,900,901] as $gap){$a=evaluate($policy,$lane,demand($lane,3600,'productive',$gap));check($a['promotion_level']===($gap<=900?2:0)&&$a['demand_status']===($gap<=900?'runnable':'stale'),'freshness boundary '.$gap);}
    $after=observe($s,NOW,null,true);$a=evaluate($policy,$lane,$after);check($a['reason']==='awaiting_confirmation'&&$a['promotion_level']===0&&$a['unserved_demand_seconds']===null,'service closes episode immediately');
    $after=observe($after,NOW,true);$a=evaluate($policy,$lane,$after);check($a['unserved_demand_seconds']===0&&$a['promotion_level']===0,'new episode after service');
    $a=evaluate($policy,$lane,$s,true,true);check($a['reason']==='review_only'&&$a['promotion_level']===0&&$a['urgency_milli']===0,'known review only suppressed');
    $a=evaluate($policy,$lane,$s,true,false);check($a['promotion_level']===2&&$a['review_only']===false,'known non-review candidate');
    $a=evaluate($policy,$lane,$s);check($a['promotion_level']===2&&$a['review_only']===null,'unknown review status remains explicit, projection not grant');
    foreach([['project_id'=>2],['lane'=>'stage_historical'],['mode'=>'dry_run'],['location_hash'=>hash('sha256','other')],['schema'=>99],['revision'=>-1],['unserved_since_at'=>NOW+1],['extra'=>true]] as $bad){
        $a=evaluate($policy,$lane,array_replace($s,$bad));check($a['reason']==='invalid_memory'&&$a['promotion_level']===0&&$a['urgency_milli']===0,'invalid '.array_key_first($bad));
    }
    $a=evaluate($policy,$lane,[]);check($a['reason']==='invalid_memory','empty memory not missing');
    $a=evaluate($policy,$lane,$s,true,null,'dry_run');check($a['reason']==='invalid_memory'&&$a['promotion_level']===0,'productive cannot seed dry-run');
    $a=evaluate($policy,$lane,demand($lane,3600,'dry_run'));check($a['reason']==='invalid_memory'&&$a['promotion_level']===0,'dry-run cannot seed productive');
    $a=evaluate($policy,$lane,$s,true,null,'productive',NOW-1);check($a['reason']==='future_memory'&&$a['promotion_level']===0,'clock regression');
    $legacy=$s;$legacy['schema']=1;unset($legacy['runnable_since_at'],$legacy['unserved_since_at']);
    $a=evaluate($policy,$lane,$legacy);check($a['unserved_demand_seconds']===0&&$a['promotion_level']===0&&$legacy['schema']===1,'legacy no invented wait or mutation');
    $legacy=$after;$legacy['schema']=1;unset($legacy['runnable_since_at'],$legacy['unserved_since_at']);$a=evaluate($policy,$lane,$legacy);check($a['reason']==='awaiting_confirmation','legacy equal second conservative');
    // Valid synthetic very old evidence exercises integer saturation, not an elapsed loop.
    $huge=observe(initial($lane),1,true);$huge['demand_observed_at']=PHP_INT_MAX;$huge['last_observed_at']=PHP_INT_MAX;
    $a=evaluate($policy,$lane,$huge,true,null,'productive',PHP_INT_MAX);check($a['urgency_milli']===4000&&$a['promotion_level']===2,'saturates without overflow');
    $custom=$thresholds;$custom[$lane]=600;$p=new AdaptivePriorityPolicy($custom);
    $a=evaluate($p,$lane,demand($lane,1200));check($a['threshold_seconds']===600&&$a['urgency_milli']===2000&&$a['promotion_level']===2,'custom threshold');
    foreach([0,-1,86401,'600',600.0,true,null] as $bad){$c=$thresholds;$c[$lane]=$bad;reject(fn()=>new AdaptivePriorityPolicy($c),'invalid threshold '.gettype($bad));}
    $c=$thresholds;unset($c[$lane]);reject(fn()=>new AdaptivePriorityPolicy($c),'missing threshold');
    reject(fn()=>new AdaptivePriorityPolicy($thresholds+['other'=>1]),'extra threshold');
    $c=$thresholds;$c[$lane]=1;$a=evaluate(new AdaptivePriorityPolicy($c),$lane,demand($lane,2));check($a['promotion_level']===2&&$a['urgency_milli']===2000,'minimum threshold');
    $c[$lane]=86400;$a=evaluate(new AdaptivePriorityPolicy($c),$lane,demand($lane,3600));check($a['promotion_level']===0&&$a['threshold_seconds']===86400,'maximum threshold');
    reject(fn()=>evaluate($policy,$lane,$s,true,null,'productive',0),'invalid time');
    reject(fn()=>$policy->evaluate(LOC,0,$lane,'productive',NOW,true,$s),'invalid project');
    reject(fn()=>$policy->evaluate(LOC,PROJECT,'bad','productive',NOW,true,$s),'invalid lane');
    reject(fn()=>$policy->evaluate(LOC,PROJECT,$lane,'bad',NOW,true,$s),'invalid mode');
    reject(fn()=>$policy->evaluate('../bad',PROJECT,$lane,'productive',NOW,true,$s),'invalid location');
    echo "\n========== D1 ADAPTIVE PRIORITY POLICY QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: PASS\n";
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
