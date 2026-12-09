<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/service_memory.php';

// C4: pure observational projection. No disk, API, arbitration or quota changes.
// Ages are elapsed seconds, not accumulated waiting time across episodes.
final class ServiceAging
{
    public static function evaluate(array $state,string $location,int $project,string $lane,string $mode,int $now):array
    {
        ServiceMemory::validate($state,$location,$project,$lane,$mode);
        if ($now<1||($state['last_observed_at']!==null&&$now<$state['last_observed_at'])) {
            throw new \InvalidArgumentException('service_aging_invalid_clock');
        }
        $age=static function(?int $at)use($now):?int {return $at===null?null:$now-$at;};
        $freshness=$age($state['demand_observed_at']);
        $status=$state['demand_state'];
        if ($freshness!==null&&$freshness>ServiceMemory::DEMAND_MAX_GAP_SECONDS) $status='stale';
        $runnable=$status==='runnable';
        return [
            'service_age_seconds'=>$age($state['last_effective_service_at']),
            'demand_age_seconds'=>$runnable?$age($state['runnable_since_at']):null,
            'unserved_demand_seconds'=>$runnable?$age($state['unserved_since_at']):null,
            'observation_age_seconds'=>$age($state['last_observed_at']),
            'demand_freshness_seconds'=>$freshness,
            'demand_status'=>$status,
            'awaiting_demand_confirmation'=>$runnable&&$state['unserved_since_at']===null,
        ];
    }
}
