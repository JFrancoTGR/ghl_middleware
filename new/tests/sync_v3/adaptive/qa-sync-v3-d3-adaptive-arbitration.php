<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(403);exit;}
use SyncV3\{AdaptiveArbitration,AdaptivePriorityPolicy,DynamicIntent,ServiceMemory};
$repo=$argv[1]??dirname(__DIR__,4);
require_once $repo.'/new/lib/sync_v3/adaptive_arbitration.php';
const LOC='qa-d3-location';const NOW=2000000000;
$passed=0;$owners=[];$roots=[];$exit=0;
function check(bool $ok,string $label):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$label);++$passed;echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $label):void {try{$fn();}catch(InvalidArgumentException $e){check(true,$label);return;}throw new RuntimeException('FAIL '.$label);}
function root():string {global $roots;$p=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-d3-'.bin2hex(random_bytes(8));if(!mkdir($p,0700))throw new RuntimeException('fixture_root');$roots[]=$p;return $p;}
function cleanup(string $p):void {foreach(new FilesystemIterator($p,FilesystemIterator::SKIP_DOTS) as $f){if($f->isDir()&&!$f->isLink())cleanup($f->getPathname());else unlink($f->getPathname());}rmdir($p);}
function decision(int $id,string $lane,int $wait, int $fresh=0,string $mode='productive',?bool $review=null,?array $thresholds=null):array {
    $s=ServiceMemory::initial(LOC,$id,$lane,$mode);$end=NOW-$fresh;
    for($at=NOW-$wait;$at<$end;$at+=300)$s=ServiceMemory::observe($s,LOC,$id,$lane,$mode,$at,true);
    $s=ServiceMemory::observe($s,LOC,$id,$lane,$mode,$end,true);
    return (new AdaptivePriorityPolicy($thresholds??AdaptivePriorityPolicy::DEFAULT_THRESHOLDS))->evaluate(LOC,$id,$lane,$mode,NOW,true,$s,$review);
}
function unit(int $id,string $lane,?array $r):array {return ['project_id'=>$id,'lane'=>$lane,'report'=>$r];}
function publication(string $root,array $d,string $inspectMode='productive',int $at=NOW):array {
    global $owners;$o=new DynamicIntent($root,LOC,$d['project_id'],$d['lane']);
    if(!$o->tryPublish($d,NOW))throw new RuntimeException('fixture_publish');$owners[]=$o;
    return unit($d['project_id'],$d['lane'],(new DynamicIntent($root,LOC,$d['project_id'],$d['lane']))->inspect($inspectMode,$at));
}
function status(string $status,int $p,?bool $active):array {return ['status'=>$status,'nominal_active'=>$active,'nominal_priority'=>$p,'metadata'=>null];}
function order(array $r):array {return array_map(static fn($x)=>$x['project_id'].':'.$x['nominal_priority'],$r['candidates']);}
function tree(string $root):array {$r=[];clearstatcache();foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $f){$p=$f->getPathname();$r[$p]=[$f->getMTime(),$f->getPerms()&0777,$f->isFile()?hash_file('sha256',$p):null];}ksort($r);return $r;}
try {
    $a=new AdaptiveArbitration();$r=root();$lanes=ServiceMemory::LANES;
    $spec=[[1,0,120],[2,1,180],[1,2,300],[2,2,2700],[1,3,600],[2,3,3000]];
    $units=[];foreach($spec as [$id,$i,$w])$units[]=publication($r,decision($id,$lanes[$i],$w));
    $before=tree($r);$result=$a->rank(LOC,'productive',NOW,0,$units);
    check(order($result)===['1:1','2:3','2:4','2:2','1:3','1:4'],'proposed six candidate ranking');
    check($result['candidate_count']===6&&$result['nominal_fallback_count']===0,'all genuine D2 reports accepted');
    check(array_column($result['candidates'],'effective_priority')===[1,2,2,2,3,4],'effective priority order');
    check(array_column($result['candidates'],'rank')===range(1,6),'contiguous ranks');
    check(tree($r)===$before,'rank leaves storage inventory bytes modes and mtimes unchanged');
    check($a->rank(LOC,'productive',NOW,0,array_reverse($units))===$result,'reverse scan order independent');
    for($i=0;$i<count($units);++$i){$permuted=array_merge(array_slice($units,$i),array_slice($units,0,$i));check($a->rank(LOC,'productive',NOW,0,$permuted)===$result,'cyclic scan order '.$i);}
    // All D2 unavailable statuses retain nominal candidacy without promotion.
    foreach(['unpublished','orphaned','expired','future_metadata','other_mode','invalid_metadata','guard_busy','storage_error'] as $s){
        foreach($lanes as $i=>$lane){$out=$a->rank(LOC,'productive',NOW,0,[unit(1,$lane,status($s,$i+1,in_array($s,['guard_busy','storage_error'],true)?null:true))]);$x=$out['candidates'][0];
            check($x['source']===$s&&$x['nominal_fallback']&&$x['effective_priority']===$i+1&&$x['urgency_milli']===0&&$x['unserved_demand_seconds']===null&&$x['promotion_level']===0,'fallback '.$s.' P'.($i+1));}
    }
    $x=$a->rank(LOC,'productive',NOW,0,[unit(1,$lanes[0],null)]);check($x['candidate_count']===1&&$x['candidates'][0]['source']==='missing_report','missing report is not inactive');
    $x=$a->rank(LOC,'productive',NOW,0,[unit(1,$lanes[0],status('inactive',1,false))]);check($x['candidate_count']===0&&$x['excluded_count']===1,'certified inactive excluded');
    $x=$a->rank(LOC,'productive',NOW,0,[unit(1,$lanes[0],status('inactive',1,true))]);check($x['candidate_count']===1&&$x['nominal_fallback_count']===1,'contradictory inactive report retained');
    $x=$a->rank(LOC,'productive',NOW,0,[unit(1,$lanes[0],status('inactive',2,false))]);check($x['candidate_count']===1,'wrong priority inactive cannot exclude');
    $x=$a->rank(LOC,'productive',NOW,0,[$units[3],unit(5,$lanes[1],status('guard_busy',2,null))]);check(order($x)===['5:2','2:3'],'uncertain nominal P2 protected against promoted P3');
    $x=$a->rank(LOC,'productive',NOW,0,[$units[3],unit(5,$lanes[0],status('unpublished',1,true))]);check(order($x)===['5:1','2:3'],'nominal P1 protected');
    $x=$a->rank(LOC,'productive',NOW,0,[$units[0],unit(5,$lanes[3],status('guard_busy',4,null))]);check(order($x)===['1:1','5:4'],'unknown P4 cannot become P1');
    // Revalidate scope, score, promotion and expiry even after D2 inspection.
    $original=$units[5];$mutations=['project_id'=>99,'lane'=>$lanes[0],'mode'=>'dry_run','location_hash'=>str_repeat('a',64),
        'nominal_priority'=>1,'effective_priority'=>1,'urgency_milli'=>4001,'promotion_level'=>0,'threshold_seconds'=>1,'runnable'=>false,
        'review_only'=>true,'demand_status'=>'idle','demand_freshness_seconds'=>901,'unserved_demand_seconds'=>-1,'memory_revision'=>0,'reason'=>'bogus','as_of_epoch'=>NOW-1];
    foreach($mutations as $key=>$value){$u=$original;$u['report']['metadata']['decision'][$key]=$value;$x=$a->rank(LOC,'productive',NOW,0,[$u])['candidates'][0];check($x['source']==='invalid_report'&&$x['effective_priority']===4&&$x['urgency_milli']===0,'invalid decision '.$key);}
    foreach(['schema'=>2,'intent_id'=>'invalid','published_at'=>NOW+1,'expires_at'=>NOW+181] as $key=>$value){$u=$original;$u['report']['metadata'][$key]=$value;check($a->rank(LOC,'productive',NOW,0,[$u])['nominal_fallback_count']===1,'invalid envelope '.$key);}
    check($a->rank(LOC,'productive',NOW+179,0,[$original])['nominal_fallback_count']===0,'last valid TTL second');
    check($a->rank(LOC,'productive',NOW+180,0,[$original])['nominal_fallback_count']===1,'exclusive expiry rechecked');
    check($a->rank(LOC,'productive',NOW-1,0,[$original])['nominal_fallback_count']===1,'future publication rechecked');
    $fresh=publication(root(),decision(2,$lanes[3],3000,900));
    check($a->rank(LOC,'productive',NOW,0,[$fresh])['nominal_fallback_count']===0,'freshness inclusive 900');
    check($a->rank(LOC,'productive',NOW+1,0,[$fresh])['nominal_fallback_count']===1,'freshness expiry rechecked');
    $dry=publication(root(),decision(2,$lanes[3],3000,0,'dry_run'),'dry_run');
    check($a->rank(LOC,'dry_run',NOW,0,[$dry])['candidates'][0]['effective_priority']===2,'dry run own mode ranking');
    check($a->rank(LOC,'productive',NOW,0,[$dry])['nominal_fallback_count']===1,'dry run cannot promote productive');
    $other=publication(root(),decision(2,$lanes[3],3000,0,'dry_run'));
    check($a->rank(LOC,'productive',NOW,0,[$other])['candidates'][0]['source']==='other_mode','real D2 other mode retains nominal contention');
    $rev=publication(root(),decision(2,$lanes[3],3000,0,'productive',true));
    check($a->rank(LOC,'productive',NOW,0,[$rev])['candidates'][0]['effective_priority']===4,'review only not promoted');
    $custom=AdaptivePriorityPolicy::DEFAULT_THRESHOLDS;$custom[$lanes[3]]=600;$u=publication(root(),decision(2,$lanes[3],1200,0,'productive',null,$custom));
    check($a->rank(LOC,'productive',NOW,0,[$u])['nominal_fallback_count']===1,'mixed thresholds do not grant promotion');
    check((new AdaptiveArbitration($custom))->rank(LOC,'productive',NOW,0,[$u])['candidates'][0]['effective_priority']===2,'uniform custom thresholds accepted');
    // Complete six-project scope: ties rotate for each class, not by scan order.
    $ids=[1,2,5,12,13,19];$all=[];$r=root();
    foreach($ids as $id)foreach($lanes as $i=>$lane)$all[]=publication($r,decision($id,$lane,[300,300,900,1200][$i]));
    for($round=0;$round<12;++$round){$out=$a->rank(LOC,'productive',NOW,$round,$all);$expected=$ids[$round%6];
        check($out['scope_count']===24&&$out['candidate_count']===24&&$out['nominal_fallback_count']===0,'complete scope round '.$round);
        check($out['candidates'][0]['project_id']===$expected&&$out['candidates'][0]['nominal_priority']===1,'rotating P1 winner round '.$round);
        check($a->rank(LOC,'productive',NOW,$round,array_reverse($all))===$out,'complete scan invariance round '.$round);
        foreach([1,2,3,4] as $p){$group=array_values(array_filter($out['candidates'],static fn($x)=>$x['nominal_priority']===$p));$rot=array_merge(array_slice($ids,$round%6),array_slice($ids,0,$round%6));check(array_column($group,'project_id')===$rot,'rotation within P'.$p.' round '.$round);}
    }
    $x=$a->rank(LOC,'productive',NOW,1,[unit(1,$lanes[0],status('inactive',1,false)),$all[4],$all[8]]);check($x['rotation_start_project']===2&&$x['scope_count']===3,'inactive scope included in rotation inventory');
    $r=root();$long=publication($r,decision(2,$lanes[3],7200));$short=publication($r,decision(1,$lanes[3],6000));
    check(order($a->rank(LOC,'productive',NOW,0,[$short,$long]))===['2:4','1:4'],'longer proven wait breaks capped urgency tie');
    rejects(fn()=>$a->rank(LOC,'productive',NOW,0,[$original,$original]),'duplicate scope rejected');
    rejects(fn()=>$a->rank(LOC,'productive',NOW,-1,[$original]),'negative tie round rejected');
    rejects(fn()=>$a->rank(LOC,'productive',0,0,[$original]),'invalid time rejected');
    rejects(fn()=>$a->rank(LOC,'productive',NOW,0,[]),'empty inventory rejected');
    rejects(fn()=>$a->rank(LOC,'invalid',NOW,0,[$original]),'invalid mode rejected');
    rejects(fn()=>$a->rank(LOC,'productive',NOW,0,[unit(0,$lanes[0],null)]),'invalid project rejected');
    rejects(fn()=>$a->rank(LOC,'productive',NOW,0,[unit(1,'bad',null)]),'invalid lane rejected');
    rejects(fn()=>new AdaptiveArbitration([]),'invalid threshold config rejected');
} catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);$exit=1;}
finally {foreach($owners as $o)$o->close();foreach($roots as $r)cleanup($r);}
echo "\n========== D3 ADAPTIVE ARBITRATION QA SUMMARY ==========\nAssertions passed: $passed\nRESULT: ".($exit===0?'PASS':'FAIL').PHP_EOL;exit($exit);
