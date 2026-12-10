<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/service_memory.php';
require_once __DIR__.'/service_evidence.php';

// C3a: one observer per lane invocation, including in-run snapshot refresh.
// Capture after the readiness probe or durable checkpoint save. Capture has no
// disk I/O; D5b.2 preparation is explicitly read-only. Call flush() AFTER
// releasing the API lane lock.
// No raw engine result or source identifiers are retained in this buffer.
final class ServiceObserver
{
    private string $root;
    private string $location;
    private int $project;
    private string $lane;
    private string $mode;
    private $clock;
    private array $events=[];
    private array $counts=[];
    private int $captureErrors=0;
    private ?array $final=null;
    private ?int $adaptiveProbeAt=null;
    private int $adaptiveEffectiveCount=0;
    private ?array $adaptiveEffectiveResult=null;

    public function __construct(string $root,string $location,int $project,string $lane,string $mode,?callable $clock=null)
    {
        ServiceMemory::initial($location,$project,$lane,$mode);
        $this->root=$root;$this->location=$location;$this->project=$project;$this->lane=$lane;$this->mode=$mode;
        $this->clock=$clock??static function():int{return time();};
    }

    // An unknown probe is diagnostic only; never overwrite known demand.
    public function probe(?bool $runnable,?int $at=null):void
    {
        if ($this->final!==null) return;
        $this->adaptiveProbeAt=null;
        try {
            $this->capture(ServiceEvidence::fromProbe($runnable,$this->mode),$at);
            if ($runnable===true) $this->adaptiveProbeAt=$this->events[count($this->events)-1]['at'];
        } catch (\Throwable $ignored) { ++$this->captureErrors; }
    }

    // Contract: caller has durably saved the corresponding checkpoint result.
    // Calling this method before that save is a caller error, not proof of commit.
    public function recordCommitted(array $result,?int $at=null):void
    {
        if ($this->final!==null) return;
        // A record result is not a new readiness probe, even in the same second.
        $this->adaptiveProbeAt=null;
        try {
            $e=ServiceEvidence::fromRecord($result,$this->mode);
            $this->capture($e,$at);
            if ($e['effective_service']) {
                $keys=['decision','fully_synced','operations_planned','operations_not_attempted','writes_succeeded','writes_failed','operations_simulated','stop_reason','http','reason','blocked'];
                $safe=array_intersect_key($result,array_fill_keys($keys,true));
                $safe['results']=array_map(static fn(array $w):array=>array_intersect_key($w,array_fill_keys(['decision','attempted','reason','http'],true)),$result['results']);
                ++$this->adaptiveEffectiveCount;$this->adaptiveEffectiveResult=$safe;
            }
        }
        catch (\Throwable $ignored) { ++$this->captureErrors; }
    }

    public function adaptiveEvidenceUnsafe():bool {return $this->captureErrors>0;}
    public function adaptiveServiceMarker():int {return $this->adaptiveEffectiveCount;}
    public function adaptiveCommittedResult():?array {return $this->adaptiveEffectiveResult;}

    private function capture(array $e,?int $at):void
    {
        $kind=$e['kind'];$this->counts[$kind]=($this->counts[$kind]??0)+1;
        if (!ServiceEvidence::shouldPersist($e)) return;
        $at=$at??($this->clock)();
        if (!is_int($at)||$at<1||count($this->events)>=1024||
            ($this->events&&$at<$this->events[count($this->events)-1]['at'])) {
            throw new \RuntimeException('service_observer_invalid_event');
        }
        $this->events[]=['at'=>$at,'runnable'=>$e['runnable'],'effective_service'=>$e['effective_service']];
    }

    // D5b.2: prepare a D1 envelope, never publish or grant. Caller holds the
    // project snapshot/group and invokes this after the current readiness probe,
    // before acquiring lane/API ownership. D5a still blocks runtime activation.
    // Keep memory_revision durable: buffered events may veto old age, but never
    // create a virtual revision, extend freshness or award effective service.
    public function prepareAdaptiveDecision(array $coordination,int $now,bool $recoveryNominal=false):array
    {
        require_once __DIR__.'/adaptive_runtime_config.php';
        $p=AdaptiveRuntimeConfig::normalize($coordination);
        $out=['status'=>'disabled','memory_status'=>'not_read','decision'=>null];
        if (!$p['adaptive_priority_enabled']) return $out;
        if ($now<1) throw new \InvalidArgumentException('invalid_adaptive_clock');
        if ($this->final!==null) { $out['status']='observer_closed';return $out; }
        if ($this->adaptiveProbeAt!==$now) { $out['status']='probe_unconfirmed';return $out; }
        $out['status']='prepared';$memory=null;
        // Invalid capture, an intervening idle or a committed effective result
        // can invalidate old persisted age. Suppress until the normal flush;
        // don't flush early (would break C3b ordering and batch atomicity).
        $reset=false;
        foreach ($this->events as $event) {
            if ($event['runnable']===false||$event['effective_service']) { $reset=true;break; }
        }
        if ($recoveryNominal) $out['memory_status']='recovery_nominal';
        elseif ($this->captureErrors>0) $out['memory_status']='capture_error';
        elseif ($reset) $out['memory_status']='buffered_reset';
        else {
            require_once __DIR__.'/service_audit.php';
            try {
                $read=ServiceMemoryAudit::readScope($this->root,$this->location,$this->project,$this->lane,$this->mode);
                $out['memory_status']=$read['status'];$memory=$read['state'];
                if ($memory!==null&&$memory['last_observed_at']>$now) {
                    $out['memory_status']='newer_than_snapshot';$memory=null;
                } elseif ($memory!==null&&$this->events[0]['at']<$memory['last_observed_at']) {
                    // The eventual batch cannot commit against this revision.
                    $out['memory_status']='buffer_conflict';$memory=null;
                }
            } catch (\Throwable $ignored) { $out['memory_status']='storage_error';$memory=null; }
        }
        $out['decision']=(new AdaptivePriorityPolicy($p['adaptive_priority_thresholds']))->evaluate(
            $this->location,$this->project,$this->lane,$this->mode,$now,true,$memory);
        return $out;
    }

    // D5b.3a: one-shot readiness for publication attempts. The pure prepare
    // method remains reusable for diagnostics. Even same-second contention
    // or snapshot reacquisition requires another certified probe.
    public function consumeAdaptiveDecision(array $coordination,int $now,bool $recoveryNominal=false):array
    {
        $out=$this->prepareAdaptiveDecision($coordination,$now,$recoveryNominal);
        if ($out['status']!=='disabled') $this->adaptiveProbeAt=null;
        return $out;
    }

    // Best effort, nonblocking, once per observer. A failed batch is reported,
    // never replayed with a new timestamp or allowed to abort synchronization.
    // The caller must keep same-lane group exclusion until this returns.
    public function flush():array
    {
        if ($this->final!==null) return $this->final;
        $n=count($this->events);$status='no_evidence';$persisted=0;$revision=null;
        if ($this->captureErrors>0) $status='capture_error';
        elseif ($n>0) {
            try {
                $store=new ServiceMemoryStore($this->root,$this->location,$this->project,$this->lane,$this->mode);
                $s=$store->observeBatch($this->events);
                $persisted=$n;$revision=$s['revision'];$status='persisted';
            } catch (\Throwable $e) {
                // Never expose arbitrary exception text, file paths or API data.
                $status=$e->getMessage()==='service_memory_lock_busy'?'lock_busy':
                    ($e->getMessage()==='service_memory_stale_observation'?'stale_observation':'storage_error');
            }
        }
        ksort($this->counts,SORT_STRING);
        $this->final=['status'=>$status,'observations_captured'=>$n,'observations_persisted'=>$persisted,
            'capture_errors'=>$this->captureErrors,'revision'=>$revision,'evidence_counts'=>$this->counts];
        $this->events=[];
        return $this->final;
    }
}
