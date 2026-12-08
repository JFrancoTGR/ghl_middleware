<?php
declare(strict_types=1);
namespace SyncV3;

// Per admitted lane. Numeric aggregates only; no header values outside the
// fixed quota contract, request bodies, identifiers, or extra API calls.
final class ApiResourceMetrics
{
    private array $data = [
        'ghl_http_responses'=>0, 'ghl_no_http_observations'=>0,
        'rate_limit_observations'=>0, 'rate_limit_unknown'=>0,
        'burst_limit'=>null, 'burst_min_remaining'=>null, 'burst_min_remaining_pct'=>null,
        'daily_limit'=>null, 'daily_min_remaining'=>null, 'daily_min_remaining_pct'=>null,
        'pacing_wait_events'=>0, 'adaptive_slow_requests'=>0,
        'preventive_burst_pauses'=>0, 'preventive_daily_pauses'=>0,
        'reactive_cooldowns'=>0, 'cooldown_published_until'=>null,
    ];
    private int $waitNs=0;

    public function observe(int $status,array $limits):void
    {
        if ($status<100||$status>599) { ++$this->data['ghl_no_http_observations']; return; }
        ++$this->data['ghl_http_responses'];
        $known=false;
        foreach (['burst','daily'] as $kind) {
            $limit=$limits[$kind.'_limit']??null;
            $remaining=$limits[$kind.'_remaining']??null;
            if (is_int($limit)&&$limit>0) {
                $this->data[$kind.'_limit']=$limit; // latest valid limit, not necessarily the limit at the minimum
                $known=true;
            }
            if (is_int($remaining)&&$remaining>=0&&(!is_int($limit)||($limit>0&&$remaining<=$limit))) {
                $key=$kind.'_min_remaining';
                $this->data[$key]=min($this->data[$key]??$remaining,$remaining);
                $known=true;
                // Pair within one response only; never combine with a stale limit.
                if (is_int($limit)&&$limit>0) {
                    $pct=100.0*($remaining/$limit);$key=$kind.'_min_remaining_pct';
                    $this->data[$key]=min($this->data[$key]??$pct,$pct);
                }
            }
        }
        $burstMs=$limits['burst_interval_ms']??null;$dailyMs=$limits['daily_reset_ms']??null;
        if ((is_int($burstMs)&&$burstMs>=1000&&$burstMs<=60000)||
            (is_int($dailyMs)&&$dailyMs>=0&&$dailyMs<=86400000)) $known=true;
        ++$this->data[$known?'rate_limit_observations':'rate_limit_unknown'];
    }
    public function beginWait():void { ++$this->data['pacing_wait_events']; }
    public function waited(int $ns):void
    {
        if ($ns>0) $this->waitNs+=min($ns,PHP_INT_MAX-$this->waitNs);
    }
    public function slowReservation():void { ++$this->data['adaptive_slow_requests']; }
    public function published(string $reason,int $until):void
    {
        if ($reason==='burst') ++$this->data['preventive_burst_pauses'];
        elseif ($reason==='daily') ++$this->data['preventive_daily_pauses'];
        elseif ($reason==='429') ++$this->data['reactive_cooldowns'];
        else return;
        $this->data['cooldown_published_until']=max($this->data['cooldown_published_until']??0,$until);
    }
    public function summary():array
    {
        // Keep actual sleep duration, including cooperative cancellation, not
        // HTTP latency or the time until a persisted cooldown expires.
        return $this->data+['pacing_wait_total_ms'=>round($this->waitNs/1000000,3)];
    }
}
