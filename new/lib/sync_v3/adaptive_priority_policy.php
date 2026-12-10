<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/service_aging.php';

// D1: pure projection, NOT a grant. No coordinator, locks, storage or clock reads.
// Never use the effective priority as a lane identifier or budget selector.
final class AdaptivePriorityPolicy
{
    public const DEFAULT_THRESHOLDS=[
        'stage_daily'=>300,'terminal_daily'=>300,
        'stage_historical'=>900,'terminal_historical'=>1200,
    ];
    public const MAX_URGENCY_MILLI=4000;
    private array $thresholds;

    public function __construct(array $thresholds=self::DEFAULT_THRESHOLDS)
    {
        if (array_diff_key(self::DEFAULT_THRESHOLDS,$thresholds)||array_diff_key($thresholds,self::DEFAULT_THRESHOLDS)) {
            throw new \InvalidArgumentException('invalid_adaptive_thresholds');
        }
        foreach ($thresholds as $value) {
            if (!is_int($value)||$value<1||$value>86400) throw new \InvalidArgumentException('invalid_adaptive_thresholds');
        }
        $this->thresholds=$thresholds;
    }

    // $runnable is the successful current queue probe at $now, NOT remembered
    // demand. $reviewOnly is independent evidence: true suppresses urgency;
    // null is unknown (C4 cannot distinguish resource denial from review work).
    // A missing/unreadable state is null, never a fabricated idle observation.
    public function evaluate(string $location,int $project,string $lane,string $mode,int $now,
        ?bool $runnable,?array $memory,?bool $reviewOnly=null):array
    {
        $scope=ServiceMemory::initial($location,$project,$lane,$mode);
        if ($now<1) throw new \InvalidArgumentException('invalid_adaptive_clock');
        $nominal=(int)array_search($lane,ServiceMemory::LANES,true)+1;
        $threshold=$this->thresholds[$lane];
        $out=['location_hash'=>$scope['location_hash'],'project_id'=>$project,'lane'=>$lane,'mode'=>$mode,
            'as_of_epoch'=>$now,'nominal_priority'=>$nominal,'effective_priority'=>$nominal,
            'runnable'=>$runnable,'review_only'=>$reviewOnly,'memory_revision'=>null,
            'demand_status'=>null,'unserved_demand_seconds'=>null,'demand_freshness_seconds'=>null,
            'threshold_seconds'=>$threshold,'urgency_milli'=>0,'promotion_level'=>0,'reason'=>'memory_unavailable'];
        if ($runnable!==true) {
            $out['reason']=$runnable===false?'no_runnable_work':'probe_unknown';return $out;
        }
        if ($memory===null) return $out;
        try { $state=ServiceMemory::upgrade($memory,$location,$project,$lane,$mode); }
        catch (\RuntimeException|\InvalidArgumentException $ignored) { $out['reason']='invalid_memory';return $out; }
        if ($state['last_observed_at']!==null&&$state['last_observed_at']>$now) {
            $out['reason']='future_memory';return $out;
        }
        $ages=ServiceAging::evaluate($state,$location,$project,$lane,$mode,$now);
        $out['memory_revision']=$state['revision'];
        foreach (['demand_status','unserved_demand_seconds','demand_freshness_seconds'] as $key) $out[$key]=$ages[$key];
        if ($reviewOnly===true) { $out['reason']='review_only';return $out; }
        if ($ages['demand_status']!=='runnable') {
            $out['reason']=match($ages['demand_status']) {
                'stale'=>'stale_demand','idle'=>'new_demand','unknown'=>'unconfirmed_demand',
            };return $out;
        }
        $wait=$ages['unserved_demand_seconds'];
        if ($wait===null) { $out['reason']='awaiting_confirmation';return $out; }
        // Integer fixed-point score: 1000 = 1x threshold. Bound before
        // multiplying so even extremely old valid memory cannot overflow.
        $out['urgency_milli']=intdiv(min($wait,4*$threshold)*1000,$threshold);
        if ($wait<$threshold) { $out['reason']='below_threshold';return $out; }
        // P1 is reserved for nominal P1. P2 is the ceiling for Historical.
        // Daily can gain urgency within its class, but is never reidentified.
        $promotion=$nominal>2?min($nominal-2,intdiv($wait,$threshold)):0;
        $out['promotion_level']=$promotion;
        $out['effective_priority']=$nominal-$promotion;
        $out['reason']=$promotion>0?'aged_demand':'nominal_priority_floor';
        return $out;
    }
}
