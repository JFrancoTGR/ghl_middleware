<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/adaptive_runtime_config.php';
require_once __DIR__.'/service_observer.php';
require_once __DIR__.'/lane_intent_lease.php';

// D5b.3a: publication lifecycle only. No coordinator activation, API access,
// arbitration, budget or deadline extension. Caller owns the group/snapshot,
// certifies a fresh readiness probe before every unowned acquisition attempt,
// and releases API/grant ownership BEFORE calling release().
final class DynamicPublicationLifecycle
{
    private array $coordination;
    private bool $enabled;
    private string $root;
    private string $location;
    private int $project;
    private string $lane;
    private string $mode;
    private ?LaneIntentLease $lease=null;
    private bool $invalidated=false;
    private ?int $lastCheck=null;

    public function __construct(string $root,string $location,int $project,string $lane,string $mode,array $coordination)
    {
        ServiceMemory::initial($location,$project,$lane,$mode);
        $this->enabled=AdaptiveRuntimeConfig::normalize($coordination)['adaptive_priority_enabled'];
        $this->coordination=$coordination;$this->root=$root;$this->location=$location;
        $this->project=$project;$this->lane=$lane;$this->mode=$mode;
    }
    private function __clone() {}

    // Repeated admission attempts with an owned generation never prepare,
    // republish or extend it. Expiry/clock rollback latches invalidation until
    // explicit release. The owner remains held: releasing here could let a
    // peer take the lane before the caller has safely released API ownership.
    public function status(int $now):string
    {
        if (!$this->enabled) return 'disabled';
        if ($now<1) throw new \InvalidArgumentException('invalid_adaptive_clock');
        if ($this->lease===null) return 'unowned';
        $m=$this->lease->ownedPublication();
        if ($m===null||$now<$m['published_at']||($this->lastCheck!==null&&$now<$this->lastCheck)||$now>=$m['expires_at']) $this->invalidated=true;
        $this->lastCheck=$now;
        return $this->invalidated?'invalidated':'active';
    }

    public function acquire(ServiceObserver $observer,int $now,bool $recoveryNominal=false):string
    {
        $s=$this->status($now);
        if ($s!=='unowned') return $s;
        $prepared=$observer->consumeAdaptiveDecision($this->coordination,$now,$recoveryNominal);
        if ($prepared['status']!=='prepared'||$prepared['decision']===null) return $prepared['status'];
        $d=$prepared['decision'];
        if ($d['mode']!==$this->mode||$d['project_id']!==$this->project||$d['lane']!==$this->lane||
            $d['location_hash']!==hash('sha256',$this->location)) throw new \InvalidArgumentException('dynamic_publication_scope_mismatch');
        // D2 performs exact envelope and publication-clock validation. On
        // contention no ownership is retained and a later attempt needs a
        // freshly certified probe. It never renews a previous generation.
        $this->lease=LaneIntentLease::tryDynamic($this->root,$this->location,$this->project,$this->lane,$d,$now);
        if ($this->lease===null) return 'busy';
        $this->lastCheck=$now;return 'active';
    }

    public function ownedPublication():?array
    {return $this->lease===null?null:$this->lease->ownedPublication();}

    public function release():void
    {
        if ($this->lease!==null) {$this->lease->close();$this->lease=null;}
        $this->invalidated=false;$this->lastCheck=null;
    }
    public function __destruct() {$this->release();}
}
