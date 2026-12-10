<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/dynamic_intent.php';

// D3: pure ranking of D2 inspection reports, NOT admission or an API grant.
// Caller supplies the complete set of scopes and fresh reports from one mode.
// Never acquire a lock or infer liveness from metadata alone here.
final class AdaptiveArbitration
{
    private array $thresholds;
    public function __construct(array $thresholds=AdaptivePriorityPolicy::DEFAULT_THRESHOLDS)
    {
        new AdaptivePriorityPolicy($thresholds); // shared D1 policy validation
        $this->thresholds=$thresholds;
    }

    // D2 already validates the document and both locks. Recheck the fields
    // used for ranking, scope, uniform policy, and expiry at the ranking time.
    // This is not an independent proof of provenance or current lock ownership.
    private function activeDecision(array $r,array $scope,int $p,int $now):?array
    {
        $m=$r['metadata']??null;
        if (($r['status']??null)!=='active'||($r['nominal_active']??null)!==true||
            ($r['nominal_priority']??null)!==$p||!is_array($m)||($m['schema']??null)!==1||
            !is_string($m['intent_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$m['intent_id'])||
            !is_int($m['published_at']??null)||!is_int($m['expires_at']??null)||
            $m['published_at']<1||$m['published_at']>$now||$m['published_at']>PHP_INT_MAX-DynamicIntent::TTL_SECONDS||
            $m['expires_at']<=$now||!is_array($m['decision']??null)) return null;
        $d=$m['decision'];
        foreach (['location_hash','project_id','lane','mode'] as $key) if (($d[$key]??null)!==$scope[$key]) return null;
        foreach (['review_only','memory_revision','unserved_demand_seconds','demand_freshness_seconds','demand_status'] as $key)
            if (!array_key_exists($key,$d)) return null;
        $t=$this->thresholds[$scope['lane']];$w=$d['unserved_demand_seconds'];$f=$d['demand_freshness_seconds'];
        if (($d['nominal_priority']??null)!==$p||($d['runnable']??null)!==true||
            ($d['as_of_epoch']??null)!==$m['published_at']||($d['threshold_seconds']??null)!==$t||
            !in_array($d['review_only'],[true,false,null],true)||
            !in_array($d['demand_status'],['runnable','idle','unknown','stale',null],true)) return null;
        foreach (['memory_revision','unserved_demand_seconds','demand_freshness_seconds'] as $key)
            if ($d[$key]!==null&&(!is_int($d[$key])||$d[$key]<0)) return null;
        if (($w!==null&&$w>=$m['published_at'])||($f!==null&&$f>=$m['published_at'])) return null;
        $reason=$d['reason']??null;$u=0;$promotion=0;$ttl=DynamicIntent::TTL_SECONDS;
        if (in_array($reason,['aged_demand','below_threshold','nominal_priority_floor'],true)) {
            if ($d['review_only']===true||$d['demand_status']!=='runnable'||$w===null||$f===null||$w<$f||
                $f>ServiceMemory::DEMAND_MAX_GAP_SECONDS||$d['memory_revision']===null||$d['memory_revision']<1) return null;
            $u=intdiv(min($w,4*$t)*1000,$t);
            $promotion=$p>2?min($p-2,intdiv($w,$t)):0;
            if ($reason!==($w<$t?'below_threshold':($promotion>0?'aged_demand':'nominal_priority_floor'))) return null;
            $ttl=min($ttl,ServiceMemory::DEMAND_MAX_GAP_SECONDS-$f+1);
        } else {
            // For non-scoring reasons preserve nominal candidacy, not wait credit.
            $ok=match($reason) {
                'memory_unavailable','invalid_memory','future_memory'=>$d['memory_revision']===null&&$d['demand_status']===null&&$w===null&&$f===null,
                'review_only'=>$d['review_only']===true&&$d['memory_revision']!==null,
                'stale_demand'=>$d['review_only']!==true&&$d['demand_status']==='stale'&&$w===null&&$f!==null&&$f>ServiceMemory::DEMAND_MAX_GAP_SECONDS,
                'new_demand'=>$d['review_only']!==true&&$d['demand_status']==='idle'&&$w===null&&$f!==null&&$f<=ServiceMemory::DEMAND_MAX_GAP_SECONDS,
                'unconfirmed_demand'=>$d['review_only']!==true&&$d['demand_status']==='unknown'&&$w===null&&$f===null,
                'awaiting_confirmation'=>$d['review_only']!==true&&$d['demand_status']==='runnable'&&$w===null&&$f!==null&&$f<=ServiceMemory::DEMAND_MAX_GAP_SECONDS,
                default=>false,
            };
            if (!$ok) return null;
        }
        if (($d['urgency_milli']??null)!==$u||($d['promotion_level']??null)!==$promotion||
            ($d['effective_priority']??null)!==$p-$promotion||$m['expires_at']!==$m['published_at']+$ttl) return null;
        return $d;
    }

    // $units: [{project_id:int,lane:string,report:?array}, ...]. Include idle
    // scopes as well: rotation uses the complete configured project inventory.
    // $tieRound is an explicit, shared nonnegative epoch; D5 must define it.
    // An exact tie rotates among sorted project IDs, never input/scan order.
    public function rank(string $location,string $mode,int $now,int $tieRound,array $units):array
    {
        ServiceMemory::initial($location,1,'stage_daily',$mode);
        if ($now<1||$tieRound<0||!$units) throw new \InvalidArgumentException('invalid_arbitration_scope');
        $rows=[];$excluded=[];$seen=[];$projects=[];
        foreach ($units as $unit) {
            if (!is_array($unit)||!is_int($unit['project_id']??null)||!is_string($unit['lane']??null)||
                !array_key_exists('report',$unit)||($unit['report']!==null&&!is_array($unit['report'])))
                throw new \InvalidArgumentException('invalid_arbitration_unit');
            $id=$unit['project_id'];$lane=$unit['lane'];
            $scope=ServiceMemory::initial($location,$id,$lane,$mode);
            $p=(int)array_search($lane,ServiceMemory::LANES,true)+1;$key=$id.':'.$p;
            if (isset($seen[$key])) throw new \InvalidArgumentException('duplicate_arbitration_unit');
            $seen[$key]=true;$projects[$id]=true;
            $r=$unit['report']??[];$status=$r['status']??null;
            $base=['project_id'=>$id,'lane'=>$lane,'nominal_priority'=>$p];
            // Only an explicitly inactive D2 report can exclude a scope.
            if ($status==='inactive'&&($r['nominal_active']??null)===false&&
                ($r['nominal_priority']??null)===$p&&array_key_exists('metadata',$r)&&$r['metadata']===null) {
                $excluded[]=$base;continue;
            }
            $d=$this->activeDecision($r,$scope,$p,$now);
            $knownFallback=['unpublished','orphaned','expired','future_metadata','other_mode','invalid_metadata','guard_busy','storage_error'];
            $source=$d!==null?'verified':(in_array($status,$knownFallback,true)?$status:($unit['report']===null?'missing_report':'invalid_report'));
            $rows[]=$base+['effective_priority'=>$d['effective_priority']??$p,
                'urgency_milli'=>$d['urgency_milli']??0,'promotion_level'=>$d['promotion_level']??0,
                'unserved_demand_seconds'=>$d!==null&&in_array($d['reason'],['aged_demand','below_threshold','nominal_priority_floor'],true)?$d['unserved_demand_seconds']:null,
                'source'=>$source,'nominal_fallback'=>$d===null];
        }
        $ids=array_keys($projects);sort($ids,SORT_NUMERIC);$n=count($ids);$offset=$tieRound%$n;$rotation=[];
        foreach ($ids as $i=>$id) $rotation[$id]=($i-$offset+$n)%$n;
        usort($rows,static function(array $a,array $b)use($rotation):int {
            // Unknown contenders keep nominal priority and conservative precedence
            // within that effective class. No fabricated urgency or promotion.
            return ($a['effective_priority']<=>$b['effective_priority'])?:
                ($b['nominal_fallback']<=>$a['nominal_fallback'])?:
                ($b['urgency_milli']<=>$a['urgency_milli'])?:
                (($b['unserved_demand_seconds']??-1)<=>($a['unserved_demand_seconds']??-1))?:
                ($a['nominal_priority']<=>$b['nominal_priority'])?:
                ($rotation[$a['project_id']]<=>$rotation[$b['project_id']]);
        });
        usort($excluded,static fn(array $a,array $b):int=>($a['project_id']<=>$b['project_id'])?:($a['nominal_priority']<=>$b['nominal_priority']));
        foreach ($rows as $i=>&$row) $row['rank']=$i+1;
        unset($row);
        return ['as_of_epoch'=>$now,'mode'=>$mode,'tie_round'=>$tieRound,'rotation_start_project'=>$ids[$offset],
            'scope_count'=>count($units),'candidate_count'=>count($rows),'excluded_count'=>count($excluded),
            'nominal_fallback_count'=>count(array_filter($rows,static fn(array $r):bool=>$r['nominal_fallback'])),
            'candidates'=>$rows,'excluded'=>$excluded];
    }
}
