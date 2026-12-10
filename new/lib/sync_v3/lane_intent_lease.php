<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/dynamic_intent.php';

// D5b.1: exclusive ownership adapter, not an arbitration or activation API.
// The nominal branch uses the coordinator's original lock implementation.
// The dynamic branch delegates the SAME nominal lock to D2, never both.
final class LaneIntentLease
{
    private $nominal=null;
    private ?DynamicIntent $dynamic=null;
    private function __construct() {}
    private function __clone() {}

    // Callback transfers sole ownership of a locked stream, or returns null
    // for genuine contention. Existing acquisition errors propagate unchanged.
    public static function tryNominal(callable $acquire):?self
    {
        $fp=$acquire();
        if ($fp===null) return null;
        if (!is_resource($fp)||get_resource_type($fp)!=='stream') throw new \LogicException('invalid_nominal_intent_lease');
        $owner=new self();$owner->nominal=$fp;return $owner;
    }

    // Standalone protocol branch for the next integration step. The caller
    // must first certify readiness and supply a fresh D1 decision. No runtime
    // caller uses this while the D5a activation barrier remains in place.
    public static function tryDynamic(string $root,string $location,int $project,string $lane,array $decision,int $now):?self
    {
        $intent=new DynamicIntent($root,$location,$project,$lane);
        if (!$intent->tryPublish($decision,$now)) return null;
        $owner=new self();$owner->dynamic=$intent;return $owner;
    }

    public function ownedPublication():?array
    {return $this->dynamic===null?null:$this->dynamic->ownedPublication();}

    public function close():void
    {
        if ($this->dynamic!==null) {
            $intent=$this->dynamic;$this->dynamic=null;$intent->close();
        }
        if (is_resource($this->nominal)) {flock($this->nominal,LOCK_UN);fclose($this->nominal);}
        $this->nominal=null;
    }
    public function __destruct() {$this->close();}
}
