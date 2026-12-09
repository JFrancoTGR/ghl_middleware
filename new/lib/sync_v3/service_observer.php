<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/service_memory.php';
require_once __DIR__.'/service_evidence.php';

// C3a: one observer per lane invocation, including in-run snapshot refresh.
// Capture after the readiness probe or durable checkpoint save; no disk I/O
// until flush(), which the runner must call AFTER releasing the API lane lock.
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
        try { $this->capture(ServiceEvidence::fromProbe($runnable,$this->mode),$at); }
        catch (\Throwable $ignored) { ++$this->captureErrors; }
    }

    // Contract: caller has durably saved the corresponding checkpoint result.
    // Calling this method before that save is a caller error, not proof of commit.
    public function recordCommitted(array $result,?int $at=null):void
    {
        if ($this->final!==null) return;
        try { $this->capture(ServiceEvidence::fromRecord($result,$this->mode),$at); }
        catch (\Throwable $ignored) { ++$this->captureErrors; }
    }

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
