<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/checkpoint.php';
require_once __DIR__ . '/request_budget.php';
require_once __DIR__ . '/api_resource_metrics.php';
require_once __DIR__ . '/admission_retry.php';
require_once __DIR__ . '/adaptive_runtime_config.php';
require_once __DIR__ . '/lane_intent_lease.php';
require_once __DIR__ . '/adaptive_runtime_session.php';

// One host, one private shared root per deployment. Same location => same locks
// and quota, including dry-run reads. Never unlink lock files while jobs run.
// The entrypoint owns the process lifetime and must close() in a finally block.
final class PriorityCoordinator
{
    private string $dir;
    private int $project;
    private string $group;
    private array $policy;
    private $wall;
    private $mono;
    private $sleepMicros;
    private int $minRequestIntervalMs;
    private ?int $pacingAnchorNs=null;
    private bool $adaptiveBurstEnabled;
    private bool $adaptiveCooldownEnabled;
    private bool $demandAwareAdmission;
    private int $burstSlowThresholdPct;
    private int $burstPauseThresholdPct;
    private int $burstSlowIntervalMs;
    private ?int $burstSlowObservedNs=null;
    private int $burstSlowValidityMs=0;
    private $groupLock=null;
    private ?LaneIntentLease $intent=null;
    private $apiLock=null;
    private ?int $started=null;
    private int $priority=0;
    private int $lastLane=0;
    private int $epoch=0;
    private bool $issued=false;
    private bool $boundaryRecoveryUsed=false;
    private bool $snapshotSuspended=false;
    private bool $closed=false;
    private bool $poisoned=false;
    // Latest response is process-local; preventive cooldown uses shared quota state.
    private ?array $lastRateLimitObservation=null;
    private ApiResourceMetrics $resourceMetrics;

    public function __construct(string $root,string $location,int $project,string $group,array $policy,?callable $wall=null,?callable $mono=null,?callable $sleepMicros=null,private ?AdaptiveRuntimeSession $adaptive=null)
    {
        if (!is_dir($root)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$location)||$project<1||!in_array($group,['daily','historical'],true)) throw new \InvalidArgumentException('invalid_coordinator_scope');
        foreach (['window_limit','window_seconds','cooldown_fallback_seconds','deadline_seconds'] as $key) {
            if (!is_int($policy[$key]??null)||$policy[$key]<1||$policy[$key]>86400) throw new \InvalidArgumentException('invalid_coordinator_policy');
        }
        if ($adaptive===null) {
            AdaptiveRuntimeConfig::assertRuntimeDisabled($policy);
            AdaptiveRuntimeSession::assertNominalAllowed($root,$location);
        } else $adaptive->assertScope($root,$location,$project,$policy);
        // Missing policy is legacy-compatible; deployment defaults explicitly enable pacing.
        $interval=array_key_exists('min_request_interval_ms',$policy)?$policy['min_request_interval_ms']:0;
        if (!is_int($interval)||$interval<0||$interval>5000) throw new \InvalidArgumentException('invalid_coordinator_policy');
        $this->minRequestIntervalMs=$interval;
        $demandAware=$policy['demand_aware_admission']??false;
        if (array_key_exists('demand_aware_admission',$policy)&&!is_bool($policy['demand_aware_admission'])) throw new \InvalidArgumentException('invalid_coordinator_policy');
        $this->demandAwareAdmission=$demandAware;
        $enabled=$policy['adaptive_burst_enabled']??false;
        $adaptiveCooldown=array_key_exists('adaptive_cooldown_enabled',$policy)?$policy['adaptive_cooldown_enabled']:false;
        if (!is_bool($adaptiveCooldown)) throw new \InvalidArgumentException('invalid_coordinator_policy');
        $this->adaptiveCooldownEnabled=$adaptiveCooldown;
        $slow=$policy['burst_slow_threshold_pct']??50;
        $pause=$policy['burst_pause_threshold_pct']??20;
        $slowInterval=$policy['burst_slow_interval_ms']??500;
        foreach (['adaptive_burst_enabled','burst_slow_threshold_pct','burst_pause_threshold_pct','burst_slow_interval_ms'] as $key) {
            if (array_key_exists($key,$policy)&&$policy[$key]===null) throw new \InvalidArgumentException('invalid_coordinator_policy');
        }
        if (!is_bool($enabled)||!is_int($slow)||!is_int($pause)||$pause<0||$slow<=$pause||$slow>100||
            !is_int($slowInterval)||$slowInterval<1||$slowInterval>5000) throw new \InvalidArgumentException('invalid_coordinator_policy');
        $this->adaptiveBurstEnabled=$enabled;$this->burstSlowThresholdPct=$slow;
        $this->burstPauseThresholdPct=$pause;$this->burstSlowIntervalMs=$slowInterval;
        $this->sleepMicros=$sleepMicros??static function(int $us):void { usleep($us); };
        $this->dir=rtrim($root,'/\\').DIRECTORY_SEPARATOR.'location-'.hash('sha256',$location);
        if (!is_dir($this->dir)&&!@mkdir($this->dir,0700,true)&&!is_dir($this->dir)) throw new \RuntimeException('coordinator_mkdir_failed');
        $this->project=$project;$this->group=$group;$this->policy=$policy;
        $this->resourceMetrics=new ApiResourceMetrics();
        $this->wall=$wall??static function():int{return time();};
        $this->mono=$mono??static function():int{return (int)hrtime(true);};
    }
    private function path(string $name):string { return $this->dir.DIRECTORY_SEPARATOR.$name; }
    private static function release(&$fp):void
    { if (is_resource($fp)) { flock($fp,LOCK_UN);fclose($fp); } $fp=null; }
    // Return null only for genuine contention; IO failure must not mean "free".
    private function lock(string $path)
    {
        $fp=@fopen($path,'c+b');
        if ($fp===false) throw new ApiFailure('coordination_error');
        if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($path,0600)) { fclose($fp);throw new ApiFailure('coordination_error'); }
        $blocked=0;
        if (!flock($fp,LOCK_EX|LOCK_NB,$blocked)) {
            fclose($fp);
            if ($blocked===1) return null;
            throw new ApiFailure('coordination_error');
        }
        return $fp;
    }
    private function intentPath(int $priority,string $kind):string
    { return $this->path('intent-p'.$priority.'-project-'.$this->project.'-'.$kind.'.lock'); }
    // Explicit injected session only. The CLI independently gates activation.
    private function acquireLaneIntent(int $priority):?LaneIntentLease
    { return LaneIntentLease::tryNominal(fn()=>$this->lock($this->intentPath($priority,'lane'))); }
    private function releaseLaneIntent():void
    { if ($this->adaptive!==null) $this->adaptive->releaseIntent();if ($this->intent!==null) $this->intent->close();$this->intent=null; }
    private function ownsLaneIntent():bool {return $this->adaptive!==null?$this->adaptive->hasIntent():$this->intent!==null;}
    public function bindAdaptiveLane(string $lane,ServiceObserver $observer,callable $probe,?callable $recovery=null):void
    { if ($this->adaptive===null) throw new \LogicException('adaptive_session_required');$this->adaptive->bind($lane,$observer,$probe,$recovery); }
    private function adaptiveCall(callable $fn,string $operation)
    { try {return $fn();} catch (\Throwable $e) {$this->poisoned=true;throw new ApiFailure('coordination_error',0,null,[],$e,$operation);} }
    private function acquireIntent(int $p):array
    {
        if ($this->adaptive===null) {
            if ($this->intent===null) $this->intent=$this->acquireLaneIntent($p);
            return $this->outcome($this->intent===null?'lock_busy':'ready');
        }
        $s=$this->adaptiveCall(fn()=>$this->adaptive->acquireIntent(Checkpoint::LANES[$p-1],$this->now()),'admission');
        return $s==='active'?$this->outcome('ready'):($s==='busy'?$this->outcome('lock_busy'):$this->outcome('priority_yield'));
    }
    private function releaseApi():void
    { try {if ($this->adaptive!==null) $this->adaptiveCall(fn()=>$this->adaptive->releaseGrant(),'release_grant');} finally {self::release($this->apiLock);} }
    private function admissionGate():array
    {
        if ($this->adaptive===null) return $this->gate();
        if ($this->apiLock===null||$this->poisoned) throw new ApiFailure('coordination_error');
        if ($this->expired()) return $this->outcome('deadline');
        $now=$this->now();$g=$this->quotaGate($this->state($now),$now);
        return $g['decision']!=='ready'?$g:$this->adaptiveCall(fn()=>$this->adaptive->openGrant($now),'open_grant');
    }
    // Keep the stable group lock name for duplicate exclusion. In demand-aware
    // mode only ready lane intents take part in API priority arbitration.
    // Every runner sharing a location must use the same policy.
    public function start():bool
    {
        if ($this->closed||$this->groupLock!==null) throw new \LogicException('invalid_coordinator_lifecycle');
        $this->groupLock=$this->lock($this->intentPath($this->group==='daily'?2:4,'group'));
        if ($this->groupLock===null) return false;
        $this->started=($this->mono)();return true;
    }
    private function higher(int $priority):?int
    {
        for ($p=1;$p<$priority;++$p) {
            $paths=glob($this->path('intent-p'.$p.'-*.lock'));
            if ($paths===false) throw new ApiFailure('coordination_error');
            foreach ($paths as $path) {
                if ($this->demandAwareAdmission&&substr($path,-11)==='-group.lock') continue;
                $probe=$this->lock($path);
                if ($probe===null) return $p;
                self::release($probe);
            }
        }
        return null;
    }
    private function expired():bool
    {
        if ($this->started===null) throw new \LogicException('coordinator_not_started');
        $elapsed=($this->mono)()-$this->started;
        if ($elapsed<0) throw new ApiFailure('coordination_error');
        return $elapsed/1000000000 >= $this->policy['deadline_seconds'];
    }
    private function now():int
    { $n=($this->wall)();if (!is_int($n)||$n<0) throw new ApiFailure('coordination_error');return $n; }
    private function outcome(string $decision,?int $yieldTo=null,?string $retry=null):array
    { return ['decision'=>$decision,'yield_to'=>$yieldTo,'retry_after'=>$retry]; }
    // Only an admitted lane owns api.lock. State reads/writes below require it.
    private function state(int $now):array
    {
        $path=$this->path('quota.json');
        $base=['schema'=>1,'window_limit'=>$this->policy['window_limit'],'window_seconds'=>$this->policy['window_seconds'],'cooldown_until'=>0,'last_seen'=>$now,'requests'=>[]];
        if (!file_exists($path)) return $base;
        try { $raw=@file_get_contents($path);if ($raw===false) throw new \RuntimeException('quota_read_failed');$s=json_decode($raw,true,512,JSON_THROW_ON_ERROR); }
        catch (\Throwable $e) { throw new ApiFailure('coordination_error',0,null,[],$e instanceof \JsonException?new \RuntimeException('quota_json_invalid',0,$e):$e,'quota_read'); }
        if (!is_array($s)||array_diff_key($base,$s)||array_diff_key($s,$base)||$s['schema']!==1||$s['window_limit']!==$base['window_limit']||$s['window_seconds']!==$base['window_seconds']||
            !is_int($s['last_seen'])||$s['last_seen']<0||$s['last_seen']>$now||!is_int($s['cooldown_until'])||$s['cooldown_until']<0||!is_array($s['requests'])||!isList($s['requests'])||count($s['requests'])>$base['window_limit']) throw new ApiFailure('coordination_error',0,null,[],new \RuntimeException('quota_state_invalid'),'quota_read');
        $previous=-1;
        foreach ($s['requests'] as $ts) {
            if (!is_int($ts)||$ts<0||$ts<$previous||$ts>$s['last_seen']) throw new ApiFailure('coordination_error',0,null,[],new \RuntimeException('quota_timestamp_invalid'),'quota_read');
            $previous=$ts;
        }
        // Whole-second timestamps: keep the boundary second conservatively.
        $s['requests']=array_values(array_filter($s['requests'],function($ts)use($now){return $ts>=$now-$this->policy['window_seconds'];}));
        $s['last_seen']=$now;return $s;
    }
    private function save(array $s):void
    {
        $tmp=@tempnam($this->dir,'quota-');
        if ($tmp===false) throw new ApiFailure('coordination_error');
        $fp=null;
        try {
            if (dirname($tmp)!==$this->dir&&realpath(dirname($tmp))!==realpath($this->dir)) throw new ApiFailure('coordination_error');
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($tmp,0600)) throw new ApiFailure('coordination_error');
            $fp=@fopen($tmp,'wb');if ($fp===false) throw new ApiFailure('coordination_error');
            $json=json_encode($s,JSON_THROW_ON_ERROR)."\n";
            if (fwrite($fp,$json)!==strlen($json)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp))) throw new ApiFailure('coordination_error');
            fclose($fp);$fp=null;
            if (!@rename($tmp,$this->path('quota.json'))) throw new ApiFailure('coordination_error');
        } finally { if (is_resource($fp)) fclose($fp);if (file_exists($tmp)) @unlink($tmp); }
    }
    private function quotaGate(array $s,int $now):array
    {
        if ($s['cooldown_until']>$now) return $this->outcome('cooldown_required',null,(string)($s['cooldown_until']-$now));
        if (count($s['requests']) >= $this->policy['window_limit']) return $this->outcome('shared_budget_exhausted',null,(string)max(1,$this->policy['window_seconds']+1-($now-$s['requests'][0])));
        return $this->outcome('ready');
    }
    // Nonblocking admission. On contention retain intent until retry, leaveLane,
    // or close. Caller must bound waiting; no sleeps or hidden retry loop here.
    public function enterLane(string $lane):array
    {
        $i=array_search($lane,Checkpoint::LANES,true);$p=$i===false?0:$i+1;
        if ($this->snapshotSuspended||$this->issued||$this->groupLock===null||$this->closed||$this->apiLock!==null||$p<1||($p<=2)!==($this->group==='daily')||$p<=$this->lastLane||($this->priority!==0&&$this->priority!==$p)) throw new \LogicException('invalid_lane_admission');
        if ($this->expired()) return $this->outcome('deadline');
        $intent=$this->acquireIntent($p);if ($intent['decision']!=='ready') return $intent;
        $this->priority=$p;
        if ($this->adaptive===null&&($higher=$this->higher($p))!==null) return $this->outcome('priority_yield',$higher);
        $this->apiLock=$this->lock($this->path('api.lock'));
        if ($this->apiLock===null) return $this->outcome('lock_busy');
        try {
            $gate=$this->admissionGate();
            if ($gate['decision']!=='ready') { $this->releaseApi();return $gate; }
            // Across lanes/processes api.lock serializes requests. If there is
            // any earlier durable reservation, use admission as a conservative
            // anchor; no new persistent schema or cross-process clock required.
            clearstatcache(true,$this->path('quota.json'));
            $this->pacingAnchorNs=$this->minRequestIntervalMs>0&&file_exists($this->path('quota.json'))?$this->monotonicNow():null;
            $this->issued=false;++$this->epoch;
            return $this->outcome('admitted');
        } catch (\Throwable $e) { $this->releaseApi();throw $e; }
    }
    // Safe boundary: no request in flight is interrupted. An intent can arrive
    // immediately after this check; the next boundary will observe it.
    public function gate():array
    {
        if ($this->apiLock===null||$this->poisoned) throw new ApiFailure('coordination_error');
        if ($this->expired()) return $this->outcome('deadline');
        if ($this->adaptive===null&&($p=$this->higher($this->priority))!==null) return $this->outcome('priority_yield',$p);
        $now=$this->now();$g=$this->quotaGate($this->state($now),$now);
        return $this->adaptive===null||$g['decision']!=='ready'?$g:$this->adaptiveCall(fn()=>$this->adaptive->gate($now),'reserve');
    }
    // B2a: only the caller's pre-record gate may suspend an admitted lane.
    // No record/HTTP operation is in flight. The project snapshot and ready
    // intent remain held. Reuse the exact same budget, epoch and metrics.
    public function historicalBoundaryGate(callable $sameDay,int $waitMs):array
    {
        if ($waitMs<1||$waitMs>5000||$this->group!=='historical'||
            !$this->demandAwareAdmission||!$this->issued) throw new \LogicException('invalid_boundary_recovery');
        if (!$sameDay()) return $this->outcome('day_changed');
        $g=$this->gate();
        if ($g['decision']!=='priority_yield'||$this->boundaryRecoveryUsed||
            ($this->adaptive!==null&&($g['adaptive_reason']??null)!=='higher_priority')) return $g;
        // One bounded pause per lane, including an unsuccessful pause.
        $this->boundaryRecoveryUsed=true;
        $this->releaseApi();$this->pacingAnchorNs=null;
        $r=AdmissionRetry::wait(
            function()use($sameDay){return $this->resumeBoundary($sameDay);},
            $sameDay,$waitMs,$waitMs,$this->mono,$this->sleepMicros);
        $a=$r['admission'];unset($r['admission']);
        $recovered=$r['decision']==='admitted';
        if ($recovered) $r['decision']='ready';
        $r['boundary_recovery']=['boundary_wait_ms'=>$a['admission_elapsed_ms'],
            'boundary_retries'=>$a['admission_retries'],'boundary_recovered'=>$recovered?1:0];
        return $r;
    }
    // Reacquire only api.lock. Never call enterLane()/budget() on resume:
    // that would advance the epoch or replace the budget/observations.
    private function resumeBoundary(callable $sameDay):array
    {
        if ($this->apiLock!==null||!$this->ownsLaneIntent()||$this->poisoned||!$this->issued) throw new ApiFailure('coordination_error');
        if ($this->expired()) return $this->outcome('deadline');
        if ($this->adaptive===null&&($p=$this->higher($this->priority))!==null) return $this->outcome('priority_yield',$p);
        $this->apiLock=$this->lock($this->path('api.lock'));
        if ($this->apiLock===null) return $this->outcome('lock_busy');
        try {
            $g=$this->admissionGate();
            if ($g['decision']!=='ready') { $this->releaseApi();return $g; }
            if (!$sameDay()) { $this->releaseApi();return $this->outcome('day_changed'); }
            // Another lane may have reserved a request while we were paused.
            $this->pacingAnchorNs=$this->minRequestIntervalMs>0?$this->monotonicNow():null;
            return $this->outcome('admitted');
        } catch (\Throwable $e) { $this->releaseApi();throw $e; }
    }
    // B2b.3: release API and ready intent without closing the lane/group or
    // minting a new budget. Only the runner's durable record boundary calls this.
    public function snapshotDeadlineReached():bool { return $this->expired(); }
    public function suspendForSnapshot():void
    {
        if ($this->group!=='historical'||!$this->demandAwareAdmission||$this->groupLock===null||$this->closed||$this->poisoned||$this->snapshotSuspended) throw new \LogicException('invalid_snapshot_suspension');
        try {$this->releaseApi();} finally {$this->releaseLaneIntent();}$this->pacingAnchorNs=null;
        $this->snapshotSuspended=$this->issued;
        if (!$this->issued) $this->priority=0;
    }
    // The caller must own a newly acquired snapshot and have rebuilt all
    // source-dependent objects. Keep the original epoch, pacing and quota.
    public function resumeSnapshot(string $lane,callable $sameDay):array
    {
        if (!$this->snapshotSuspended||!$this->issued||$this->apiLock!==null||$this->poisoned||$this->groupLock===null||$this->closed||
            (Checkpoint::LANES[$this->priority-1]??null)!==$lane) throw new \LogicException('invalid_snapshot_resume');
        if (!$sameDay()) return $this->outcome('day_changed');
        if ($this->expired()) return $this->outcome('deadline');
        $intent=$this->acquireIntent($this->priority);if ($intent['decision']!=='ready') return $intent;
        $g=$this->resumeBoundary($sameDay);
        if ($g['decision']==='admitted') $this->snapshotSuspended=false;
        return $g;
    }
    // Optional engine hook checks priority only. All actual HTTP calls must
    // use the guarded budget, which preserves exact deadline/quota reasons.
    public function mayContinue():bool
    {
        if ($this->apiLock===null||$this->poisoned) throw new ApiFailure('coordination_error');
        return $this->adaptive!==null?$this->adaptiveCall(fn()=>$this->adaptive->gate($this->now()),'reserve')['decision']==='ready':$this->higher($this->priority)===null;
    }
    public function budget(int $limit, ?callable $beforeRequest=null):RequestBudget
    {
        if ($this->apiLock===null||$this->issued||$limit<1||$limit>$this->policy['window_limit']) throw new \LogicException('invalid_coordinated_budget');
        $this->issued=true;$epoch=$this->epoch;
        $this->boundaryRecoveryUsed=false;
        $this->resourceMetrics=new ApiResourceMetrics();
        return new RequestBudget($limit,function()use($epoch,$beforeRequest){$this->reserve($epoch,$beforeRequest);},function(?string $retry,array $limits)use($epoch){$this->publish429($epoch,$retry,$limits);},
            function(int $status,array $limits)use($epoch){$this->observeResponse($epoch,$status,$limits);});
    }
    private function observeResponse(int $epoch,int $status,array $limits):void
    {
        $this->activeEpoch($epoch);
        $this->lastRateLimitObservation=['http'=>$status,'priority'=>$this->priority,'rate_limits'=>$limits];
        $this->resourceMetrics->observe($status,$limits);
        // 429 is handled before observation by markRateLimited. A successful
        // response may consume the very last daily request: honor the response
        // and block future calls, even if burst protection is disabled.
        if ($status<200||$status>=300) return;
        if ($this->adaptiveCooldownEnabled&&($limits['daily_remaining']??null)===0) {
            try { $this->extendCooldown($this->dailyDelay($limits),null,'daily'); }
            catch (\Throwable $e) { $this->poisoned=true;throw new ApiFailure('coordination_error',$status); }
        }
        if (!$this->adaptiveBurstEnabled) return;
        $remaining=$limits['burst_remaining']??null;$limit=$limits['burst_limit']??null;
        if (!is_int($remaining)||$remaining<0) return;
        // A valid zero is sufficient even when the limit header is missing.
        // Positive remaining needs a valid denominator and a consistent pair.
        if ($remaining!==0&&(!is_int($limit)||$limit<1||$remaining>$limit)) return;
        if (is_int($limit)&&$limit<1) return;
        $pct=$remaining===0?0.0:100.0*($remaining/$limit);
        $interval=$limits['burst_interval_ms']??null;
        // GHL documents 10s, not time remaining. Accept a bounded positive
        // interval; missing/implausible data uses the existing safe fallback.
        $validMs=is_int($interval)&&$interval>=1000&&$interval<=60000?$interval:$this->policy['cooldown_fallback_seconds']*1000;
        try {
            if ($pct<=$this->burstPauseThresholdPct) {
                // Whole-second clock: add one guard second so we do not
                // reopen before a full burst window has elapsed.
                $this->extendCooldown(self::guardedMilliseconds($validMs),null,'burst');
                $this->burstSlowObservedNs=null;
            } elseif ($pct<=$this->burstSlowThresholdPct) {
                $this->burstSlowObservedNs=$this->monotonicNow();
                $this->burstSlowValidityMs=$validMs;
            } else {
                $this->burstSlowObservedNs=null;
            }
        } catch (\Throwable $e) {
            $this->poisoned=true;
            // RequestBudget converts this post-response failure into an
            // observation error; a PUT must be verified, not blindly retried.
            throw new ApiFailure('coordination_error',$status);
        }
    }
    public function resourceMetrics():ApiResourceMetrics { return clone $this->resourceMetrics; }
    public function lastRateLimitObservation():?array { return $this->lastRateLimitObservation; }
    private function activeEpoch(int $epoch):void
    { if ($this->snapshotSuspended||$this->apiLock===null||$this->epoch!==$epoch||$this->poisoned) throw new ApiFailure('coordination_error'); }
    private function monotonicNow():int
    {
        $n=($this->mono)();
        if (!is_int($n)||$n<0) throw new ApiFailure('coordination_error');
        return $n;
    }
    private function effectiveIntervalMs():int
    {
        if ($this->minRequestIntervalMs===0||$this->burstSlowObservedNs===null) return $this->minRequestIntervalMs;
        $elapsed=$this->monotonicNow()-$this->burstSlowObservedNs;
        if ($elapsed<0) throw new ApiFailure('coordination_error');
        if ($elapsed/1000000 >= $this->burstSlowValidityMs) {
            $this->burstSlowObservedNs=null;
            return $this->minRequestIntervalMs;
        }
        return max($this->minRequestIntervalMs,$this->burstSlowIntervalMs);
    }
    private function reserve(int $epoch,?callable $beforeRequest=null):void
    {
        // Wait only for the unelapsed part of the interval. Re-evaluate all
        // admission guards (including runner day) every <=50ms; never charge
        // either budget while merely waiting. No in-flight request is stopped.
        $waited=false;
        while (true) {
            $this->activeEpoch($epoch);
            if ($beforeRequest!==null) $beforeRequest();
            $g=$this->gate();if ($g['decision']!=='ready') throw new ApiFailure($g['decision'],0,$g['retry_after']);
            $interval=$this->effectiveIntervalMs();
            if ($interval===0||$this->pacingAnchorNs===null) break;
            $tick=$this->monotonicNow();
            if ($tick<$this->pacingAnchorNs) throw new ApiFailure('coordination_error');
            $remaining=$interval*1000000-($tick-$this->pacingAnchorNs);
            if ($remaining<=0) break;
            if (!$waited) { $this->resourceMetrics->beginWait();$waited=true; }
            ($this->sleepMicros)(min(50000,(int)ceil($remaining/1000)));
            $after=$this->monotonicNow();
            if ($after<=$tick) throw new ApiFailure('coordination_error');
            $this->resourceMetrics->waited($after-$tick);
        }
        $now=$this->now();$s=$this->state($now);$g=$this->quotaGate($s,$now);
        if ($g['decision']!=='ready') throw new ApiFailure($g['decision'],0,$g['retry_after']);
        if ($this->adaptive!==null) {
            $a=$this->adaptiveCall(fn()=>$this->adaptive->gate($now,true),'reserve');
            if ($a['decision']!=='ready') throw new ApiFailure($a['decision'],0,$a['retry_after']);
        }
        $s['requests'][]=$now;
        // Reserve durably BEFORE transport; crashes may overcount, never refund.
        try {
            $this->save($s);
            // Timestamp as close to transport dispatch as possible, after fsync.
            // A crash still leaves the shared reservation, not a refund.
            if ($this->minRequestIntervalMs>0) $this->pacingAnchorNs=$this->monotonicNow();
            if ($interval>$this->minRequestIntervalMs) $this->resourceMetrics->slowReservation();
        } catch(\Throwable $e) {$this->poisoned=true;throw new ApiFailure('coordination_error');}
    }
    private function retrySeconds(?string $retry,int $now):?int
    {
        if ($retry!==null) {
            $retry=trim($retry);
            if (preg_match('/^[0-9]+$/D',$retry)) {
                $digits=ltrim($retry,'0');$digits=$digits===''?'0':$digits;
                if (strlen($digits)>strlen((string)PHP_INT_MAX)||(strlen($digits)===strlen((string)PHP_INT_MAX)&&strcmp($digits,(string)PHP_INT_MAX)>0)) return PHP_INT_MAX;
                return max(1,(int)$digits);
            }
            if (preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D',$retry)) {
                $d=\DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \\G\\M\\T',$retry,new \DateTimeZone('UTC'));
                if ($d!==false&&$d->format('D, d M Y H:i:s \\G\\M\\T')===$retry) return max(1,$d->getTimestamp()-$now);
            }
        }
        return null;
    }
    // Only bounded, validated durations reach this conversion. Avoid adding
    // 999 to an arbitrary header value (which could overflow an integer).
    private static function guardedMilliseconds(int $ms):int
    { return intdiv($ms,1000)+($ms%1000===0?0:1)+1; }
    private function burstDelay(array $limits):int
    {
        $ms=$limits['burst_interval_ms']??null;
        return is_int($ms)&&$ms>=1000&&$ms<=60000?self::guardedMilliseconds($ms):$this->policy['cooldown_fallback_seconds']+1;
    }
    private function dailyDelay(array $limits):int
    {
        $ms=$limits['daily_reset_ms']??null;
        // GHL reports remaining milliseconds in a fixed 24-hour window.
        // Zero is valid at the reset boundary. Reject implausible values.
        return is_int($ms)&&$ms>=0&&$ms<=86400000?self::guardedMilliseconds($ms):$this->policy['cooldown_fallback_seconds']+1;
    }
    private function extendCooldown(int $seconds,?int $now=null,string $reason='429'):void
    {
        $now=$now??$this->now();$s=$this->state($now);
        $until=$now+min(PHP_INT_MAX-$now,$seconds);
        $s['cooldown_until']=max($s['cooldown_until'],$until);
        $this->save($s);
        $this->resourceMetrics->published($reason,$s['cooldown_until']);
    }
    private function publish429(int $epoch,?string $retry,array $limits):void
    {
        // Publish even if a higher priority arrived or deadline elapsed DURING
        // the request. Never shorten a live cooldown.
        try {
            $this->activeEpoch($epoch);$now=$this->now();
            $retrySeconds=$this->retrySeconds($retry,$now);
            $seconds=$retrySeconds??$this->policy['cooldown_fallback_seconds'];
            if ($this->adaptiveCooldownEnabled) {
                $delays=[];
                // A zero remaining is the documented exhaustion signal. A
                // reset/interval alone is not evidence that a limit was hit.
                if (($limits['burst_remaining']??null)===0) $delays[]=$this->burstDelay($limits);
                if (($limits['daily_remaining']??null)===0) $delays[]=$this->dailyDelay($limits);
                if (!$delays) $delays[]=$this->policy['cooldown_fallback_seconds'];
                // Retry-After is a lower bound. Relative seconds need a guard
                // against the whole-second wall clock; absolute dates do not.
                if ($retrySeconds!==null) {
                    if (preg_match('/^[0-9]+$/D',trim($retry??''))) $retrySeconds+=min(1,PHP_INT_MAX-$retrySeconds);
                    $delays[]=$retrySeconds;
                }
                $seconds=max($delays);
            }
            $this->extendCooldown($seconds,$now);
        } catch (\Throwable $e) { $this->poisoned=true;throw new ApiFailure('coordination_error',429,$retry); }
    }
    public function leaveLane():void
    {
        try {$this->releaseApi();} finally {
            $this->releaseLaneIntent();
            if ($this->priority>0) $this->lastLane=$this->priority;
            $this->priority=0;$this->issued=false;$this->snapshotSuspended=false;$this->pacingAnchorNs=null;
        }
    }
    public function close():void
    { try {$this->leaveLane();} finally {self::release($this->groupLock);$this->closed=true;} }
    public function __destruct() { try {$this->close();} catch (\Throwable $ignored) {} }
}
