<?php
declare(strict_types=1);
namespace SyncV3;

// B1: retry only before a lane has received an API budget. No HTTP, quota
// reservation, checkpoint mutation, or ownership of locks in this helper.
final class AdmissionRetry
{
    public static function wait(callable $enter,callable $sameDay,int $lockMs,int $priorityMs,
        ?callable $mono=null,?callable $sleepMicros=null):array
    {
        if ($lockMs<1||$lockMs>86400||$priorityMs<1||$priorityMs>5000) {
            throw new \InvalidArgumentException('invalid_admission_retry_policy');
        }
        $mono=$mono??static function():int{return (int)hrtime(true);};
        $sleepMicros=$sleepMicros??static function(int $us):void{usleep($us);};
        $start=$mono();
        if (!is_int($start)||$start<0) throw new \RuntimeException('invalid_admission_clock');
        $last=$start;
        $tick=static function()use($mono,&$last):int{
            $n=$mono();
            if (!is_int($n)||$n<0||$n<$last) throw new \RuntimeException('admission_clock_regressed');
            return $last=$n;
        };
        $end=$start+$lockMs*1000000;
        $priorityEnd=null;$retries=0;$priorityRetries=0;$sawPriority=false;
        $finish=static function(array $g)use($start,$tick,&$retries,&$priorityRetries,&$sawPriority):array{
            $g['admission']=[
                'admission_elapsed_ms'=>(int)floor(($tick()-$start)/1000000),
                'admission_retries'=>$retries,
                'admission_priority_retries'=>$priorityRetries,
                'admission_priority_recovered'=>($sawPriority&&$g['decision']==='admitted')?1:0,
            ];
            return $g;
        };
        while (true) {
            if (!$sameDay()) return $finish(['decision'=>'day_changed']);
            $g=$enter();
            $decision=$g['decision'];
            // Never retry cooldown, exhausted shared quota, deadline or errors.
            if ($decision!=='lock_busy'&&$decision!=='priority_yield') return $finish($g);
            $now=$tick();
            if ($decision==='priority_yield') {
                $sawPriority=true;
                if ($priorityEnd===null) $priorityEnd=$now+$priorityMs*1000000;
            }
            // Both limits apply; switching from yield to lock_busy cannot
            // extend the first priority deadline. Retain the ready intent.
            $limit=min($end,$priorityEnd??$end);
            if ($now>=$limit) return $finish($g);
            $sleepMicros(min(50000,(int)ceil(($limit-$now)/1000)));
            $after=$tick();
            if ($after<=$now) throw new \RuntimeException('admission_clock_not_advancing');
            if (!$sameDay()) return $finish(['decision'=>'day_changed']);
            if ($after>=$limit) return $finish($g);
            ++$retries;
            if ($decision==='priority_yield') ++$priorityRetries;
        }
    }
}
