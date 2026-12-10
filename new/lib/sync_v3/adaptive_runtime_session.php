<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/dynamic_publication_lifecycle.php';
require_once __DIR__.'/shared_service_ledger.php';

// Integrated pilot. The caller owns group/snapshot and api.lock BEFORE opening
// a grant. Release grant/ledger BEFORE api.lock, then publication. No waits or
// HTTP here. The CLI requires explicit opt-in and a provisioned contract.
final class AdaptiveRuntimeSession
{
    private array $policy;
    private array $projects;
    private array $contract;
    private string $path;
    private SharedServiceLedger $ledger;
    private BoundedServicePolicy $bounds;
    private AdaptiveArbitration $arbitration;
    private ?DynamicPublicationLifecycle $publication=null;
    private ?ServiceObserver $observer=null;
    private $probe=null;
    private $recovery=null;
    private ?string $lane=null;
    private ?int $grant=null;
    private bool $leased=false;
    private ?array $lastDecision=null;
    private ?int $baselineEvidence=null;
    private ?int $grantEvidence=null;
    private array $metrics=['grants_opened'=>0,'reservations'=>0,'promoted_reservations'=>0,'effective_grants'=>0,'recovered_grants'=>0,'decisions'=>[]];

    public function __construct(private string $root,private string $location,private int $project,
        private string $mode,private array $coordination,array $projects)
    {
        $this->policy=AdaptiveRuntimeConfig::normalize($coordination);
        if (!$this->policy['adaptive_priority_enabled']||!in_array($project,$projects,true)||!array_is_list($projects)) throw new \InvalidArgumentException('adaptive_session_scope');
        ServiceMemory::initial($location,$project,'stage_daily',$mode);
        $p=$this->policy;
        $this->bounds=new BoundedServicePolicy($location,$projects,$p['adaptive_max_promoted_grants'],$p['adaptive_max_promoted_requests'],$p['adaptive_requests_per_promotion']);
        $this->projects=$this->bounds->initial()['projects'];
        $this->ledger=new SharedServiceLedger($root,$location,$projects,$p['adaptive_max_promoted_grants'],$p['adaptive_max_promoted_requests'],$p['adaptive_requests_per_promotion']);
        $this->arbitration=new AdaptiveArbitration($p['adaptive_priority_thresholds']);
        $this->path=realpath($root).DIRECTORY_SEPARATOR.'location-'.hash('sha256',$location).DIRECTORY_SEPARATOR.'adaptive-runtime-policy.json';
        // Strict deployment agreement, including legacy timing/quota guards.
        $canonical=array_replace($coordination,$p);ksort($canonical,SORT_STRING);
        $this->contract=['schema'=>1,'location_hash'=>hash('sha256',$location),'mode'=>$mode,'projects'=>$this->projects,'coordination'=>$canonical];
    }
    private function __clone() {}
    // A provisioned (or partially provisioned) adaptive location must not
    // run a new nominal binary. Older binaries must be stopped externally.
    public static function assertNominalAllowed(string $root,string $location):void
    {
        $dir=rtrim($root,'/\\').DIRECTORY_SEPARATOR.'location-'.hash('sha256',$location);
        foreach (['adaptive-runtime-policy.json','adaptive-service-ledger.json','adaptive-service-ledger.json.lock'] as $name) {
            $path=$dir.DIRECTORY_SEPARATOR.$name;clearstatcache(true,$path);
            if (file_exists($path)||is_link($path)) throw new \RuntimeException('adaptive_location_requires_runtime');
        }
    }
    // Offline provisioning only. Failure between files needs operator repair;
    // never recreate a missing contract or ledger during an ordinary run.
    public function provision():void
    {
        if (file_exists($this->path)||is_link($this->path)) throw new \RuntimeException('adaptive_contract_exists');
        $this->ledger->provision();
        $fp=@fopen($this->path,'x+b');if ($fp===false) throw new \RuntimeException('adaptive_contract_create');
        try {
            if (DIRECTORY_SEPARATOR!=='\\'&&!chmod($this->path,0600)) throw new \RuntimeException('adaptive_contract_permissions');
            $raw=json_encode($this->contract,JSON_THROW_ON_ERROR)."\n";
            if (fwrite($fp,$raw)!==strlen($raw)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp))) throw new \RuntimeException('adaptive_contract_write');
        } finally {fclose($fp);}
    }
    public function assertScope(string $root,string $location,int $project,array $coordination):void
    {
        if (realpath($root)!==realpath($this->root)||$location!==$this->location||$project!==$this->project||$coordination!==$this->coordination) throw new \InvalidArgumentException('adaptive_session_scope');
        clearstatcache(true,$this->path);
        if (is_link($this->path)||!is_file($this->path)||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($this->path)&0077)!==0)) throw new \RuntimeException('adaptive_contract_missing');
        $raw=@file_get_contents($this->path,false,null,0,65537);
        if ($raw===false||strlen($raw)>65536||json_decode($raw,true,32,JSON_THROW_ON_ERROR)!==$this->contract) throw new \RuntimeException('adaptive_contract_mismatch');
    }
    public function bind(string $lane,ServiceObserver $observer,callable $probe,?callable $recovery=null):void
    {
        if ($this->publication!==null||$this->leased||$this->grant!==null) throw new \LogicException('adaptive_bind_while_owned');
        ServiceMemory::initial($this->location,$this->project,$lane,$this->mode);
        $this->lane=$lane;$this->observer=$observer;$this->probe=$probe;$this->recovery=$recovery;
        $this->publication=new DynamicPublicationLifecycle($this->root,$this->location,$this->project,$lane,$this->mode,$this->coordination);
        $this->baselineEvidence=null;
    }
    public function acquireIntent(string $lane,int $now):string
    {
        if ($lane!==$this->lane||$this->publication===null||$this->observer===null) throw new \LogicException('adaptive_lane_not_bound');
        $recovery=false;
        if ($this->publication->status($now)==='unowned') {
            if (($this->probe)($now)!==true) return 'probe_unconfirmed';
            $this->baselineEvidence=$this->observer->adaptiveServiceMarker();
            $recovery=$this->recovery!==null&&($this->recovery)($now)===true;
        }
        return $this->publication->acquire($this->observer,$now,$recovery);
    }
    public function hasIntent():bool {return $this->publication!==null&&$this->publication->ownedPublication()!==null;}
    private function rank(array $s,int $now):array
    {
        // A single provisioned mode; never silently rank another mode as an
        // idle scope. Unknown active legacy processes prevent adaptive grants.
        $units=[];$own=null;
        $dir=dirname($this->path);
        $paths=glob($dir.DIRECTORY_SEPARATOR.'intent-p*-project-*-lane.lock');
        if ($paths===false) throw new \RuntimeException('adaptive_inventory_error');
        foreach ($paths as $path) {
            if (!preg_match('/^intent-p([1-4])-project-([1-9][0-9]*)-lane\\.lock$/D',basename($path),$m)||!in_array((int)$m[2],$this->projects,true)) throw new \RuntimeException('adaptive_unregistered_scope');
        }
        foreach ($this->projects as $id) foreach (ServiceMemory::LANES as $lane) {
            $r=(new DynamicIntent($this->root,$this->location,$id,$lane))->inspect($this->mode,$now);
            if (in_array($r['status'],['unpublished','orphaned'],true)) return ['invalid'=>true,'reason'=>'legacy_contender'];
            if ($r['status']==='other_mode') throw new \RuntimeException('adaptive_mixed_mode');
            if ($r['status']==='storage_error') throw new \RuntimeException('adaptive_intent_storage_error');
            // Unknown scopes retain their conservative D3 nominal candidacy.
            $units[]=['project_id'=>$id,'lane'=>$lane,'report'=>$r];
            if ($id===$this->project&&$lane===$this->lane) $own=$r;
        }
        $m=$this->publication===null?null:$this->publication->ownedPublication();
        if ($m===null||($own['status']??null)!=='active'||($own['metadata']??null)!==$m) return ['invalid'=>true];
        return $this->arbitration->rank($this->location,$this->mode,$now,$s['tie_round'],$units);
    }
    private function result(string $decision,?int $yield=null,?string $reason=null):array
    {
        if ($reason!==null) $this->metrics['decisions'][$reason]=($this->metrics['decisions'][$reason]??0)+1;
        return $this->lastDecision=['decision'=>$decision,'yield_to'=>$yield,'retry_after'=>null,'adaptive_reason'=>$reason];
    }
    public function lastDecision():?array {return $this->lastDecision;}
    public function summary():array {return $this->metrics+['last_decision'=>$this->lastDecision];}
    // Called only under api.lock, after existing deadline and quota gates.
    public function openGrant(int $now):array
    {
        if ($this->leased||$this->grant!==null) throw new \LogicException('adaptive_grant_already_owned');
        if ($this->publication===null||$this->publication->status($now)!=='active') return $this->result('priority_yield',null,'intent_invalidated');
        $d=$this->publication->ownedPublication()['decision'];
        if ($d['promotion_level']>0&&($this->observer->adaptiveServiceMarker()!==$this->baselineEvidence||$this->observer->adaptiveEvidenceUnsafe())) return $this->result('priority_yield',null,'effective_service_revokes_promotion');
        $a=$this->ledger->acquire();if ($a['status']!=='acquired') return $this->result('lock_busy',null,'ledger_busy');
        $this->leased=true;
        try {
            $s=$a['state'];if ($a['recovered']!==null) ++$this->metrics['recovered_grants'];$rank=$this->rank($s,$now);
            if (isset($rank['invalid'])) return $this->result('priority_yield',null,$rank['reason']??'intent_unverified');
            $choice=$this->bounds->select($s,$rank,$now);
            $r=$this->ledger->open($s['revision'],$rank,$now,$this->project,$this->lane);
            if ($r['decision']!=='opened') return $this->result('priority_yield',$choice['candidate']['effective_priority']??null,$r['decision']);
            $this->grant=$r['state']['grant']['grant_id'];++$this->metrics['grants_opened'];$this->grantEvidence=$this->observer->adaptiveServiceMarker();return $this->result('ready',null,'grant_opened');
        } finally {if ($this->grant===null) {$this->ledger->release();$this->leased=false;}}
    }
    // Preview is a pure transition. Persist only the last reservation check,
    // immediately before the coordinator's independent shared-quota reservation.
    public function gate(int $now,bool $reserve=false):array
    {
        if (!$this->leased||$this->grant===null) throw new \LogicException('adaptive_grant_not_owned');
        if ($this->publication===null||$this->publication->status($now)!=='active') return $this->result('priority_yield',null,'intent_invalidated');
        $s=$this->ledger->state();$g=$s['grant'];
        if ($g['effective_priority']<$g['nominal_priority']&&($this->observer->adaptiveServiceMarker()!==$this->baselineEvidence||$this->observer->adaptiveEvidenceUnsafe())) return $this->result('priority_yield',null,'effective_service_revokes_promotion');
        $rank=$this->rank($s,$now);
        if (isset($rank['invalid'])) return $this->result('priority_yield',null,$rank['reason']??'intent_unverified');
        $r=$reserve?$this->ledger->reserve($s['revision'],$this->grant,$rank,$now):$this->bounds->reserve($s,$this->grant,$rank,$now);
        if ($reserve&&$r['decision']==='reserved') {++$this->metrics['reservations'];if ($g['effective_priority']<$g['nominal_priority']) ++$this->metrics['promoted_reservations'];}
        return $r['decision']==='reserved'?$this->result('ready',null,$reserve?'reserved':'grant_ready'):$this->result('priority_yield',$rank['candidates'][0]['effective_priority']??null,$r['decision']);
    }
    public function releaseGrant():void
    {
        if (!$this->leased) return;
        try {
            if ($this->grant!==null) {
                $s=$this->ledger->state();
                // Service memory remains the canonical evidence. Only a
                // sanitized, certified record committed during THIS grant
                // can credit the ledger; no raw CRM data enters this class.
                $r=$this->observer->adaptiveServiceMarker()!==$this->grantEvidence?$this->observer->adaptiveCommittedResult():null;
                $finished=$this->ledger->finish($s['revision'],$this->grant,$r);if ($finished['effective_service']) ++$this->metrics['effective_grants'];
            }
        } finally {$this->ledger->release();$this->leased=false;$this->grant=null;$this->grantEvidence=null;}
    }
    public function releaseIntent():void
    {
        if ($this->leased) throw new \LogicException('adaptive_release_grant_first');
        if ($this->publication!==null) $this->publication->release();
        $this->publication=null;$this->observer=null;$this->probe=null;$this->recovery=null;$this->lane=null;$this->baselineEvidence=null;
    }
    public function __destruct() {try {$this->releaseGrant();}catch(\Throwable $ignored){}$this->releaseIntent();}
}
