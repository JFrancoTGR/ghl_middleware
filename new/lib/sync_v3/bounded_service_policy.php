<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/adaptive_arbitration.php';
require_once __DIR__.'/service_evidence.php';

// D4a: pure, location-wide grant/accounting transitions. NOT an API lock or
// durable ledger. The caller must serialize, persist before dispatch, and
// enforce all existing quota/deadline/pacing/snapshot guards independently.
final class BoundedServicePolicy
{
    private string $hash;
    private array $ids;
    private array $limits;
    public function __construct(string $location,array $projects,int $maxGrants=2,int $maxRequests=10,int $perGrant=5)
    {
        $this->hash=ServiceMemory::initial($location,1,'stage_daily','productive')['location_hash'];
        if (!$projects||count($projects)>1000||$maxGrants<1||$maxGrants>1000||$maxRequests<1||$maxRequests>100000||$perGrant<1||$perGrant>$maxRequests)
            throw new \InvalidArgumentException('invalid_service_limits');
        foreach ($projects as $id) if (!is_int($id)||$id<1) throw new \InvalidArgumentException('invalid_service_projects');
        if (count(array_unique($projects))!==count($projects)) throw new \InvalidArgumentException('invalid_service_projects');
        sort($projects,SORT_NUMERIC);$this->ids=$projects;
        $this->limits=['promoted_grants'=>$maxGrants,'promoted_requests'=>$maxRequests,'requests_per_promotion'=>$perGrant];
    }
    public function initial():array
    {
        return ['schema'=>1,'location_hash'=>$this->hash,'projects'=>$this->ids,'limits'=>$this->limits,
            'revision'=>0,'tie_round'=>0,'promoted_grants'=>0,'promoted_requests'=>0,'grant'=>null];
    }
    private static function fields(array $a,array $b):bool {return !array_diff_key($a,$b)&&!array_diff_key($b,$a);}
    private static function invalid():void {throw new \InvalidArgumentException('invalid_bounded_service_state');}
    public function validate(array $s):void
    {
        $base=$this->initial();
        if (!self::fields($s,$base)) self::invalid();
        foreach (['schema','location_hash','projects','limits'] as $k) if ($s[$k]!==$base[$k]) self::invalid();
        foreach (['revision','tie_round','promoted_grants','promoted_requests'] as $k) if (!is_int($s[$k])||$s[$k]<0) self::invalid();
        if ($s['tie_round']>$s['revision']||$s['promoted_grants']>$this->limits['promoted_grants']||
            $s['promoted_requests']>$this->limits['promoted_requests']||$s['promoted_grants']>$s['tie_round']||
            ($s['promoted_requests']>0&&$s['promoted_grants']===0)) self::invalid();
        $g=$s['grant'];if ($g===null) return;
        if (!is_array($g)||!self::fields($g,array_fill_keys(['grant_id','project_id','lane','mode','nominal_priority','effective_priority','requests_reserved'],null))||
            !is_int($g['grant_id'])||$g['grant_id']<1||$g['grant_id']>$s['revision']||$s['tie_round']<1||
            !in_array($g['project_id'],$this->ids,true)||!in_array($g['lane'],ServiceMemory::LANES,true)||!in_array($g['mode'],ServiceMemory::MODES,true)||
            !is_int($g['requests_reserved'])||$g['requests_reserved']<0||$g['requests_reserved']!==$s['revision']-$g['grant_id']) self::invalid();
        $p=(int)array_search($g['lane'],ServiceMemory::LANES,true)+1;$e=$g['effective_priority'];
        if ($g['nominal_priority']!==$p||!is_int($e)||$e> $p||$e<min($p,2)) self::invalid();
        if ($e<$p&&($g['requests_reserved']>$this->limits['requests_per_promotion']||$s['promoted_grants']<1||
            $s['promoted_requests']<min($g['requests_reserved'],$this->limits['promoted_requests']))) self::invalid();
    }
    private function advance(array $s):array
    {
        if ($s['revision']===PHP_INT_MAX) throw new \OverflowException('bounded_service_revision_exhausted');
        ++$s['revision'];return $s;
    }
    // D3 is a trusted in-process producer; this checks shape, complete inventory,
    // timestamp and tie round, not liveness or the provenance of D2 metadata.
    private function candidates(array $s,array $rank,int $now):array
    {
        if ($now<1||($rank['as_of_epoch']??null)!==$now||($rank['tie_round']??null)!==$s['tie_round']||
            !in_array($rank['mode']??null,ServiceMemory::MODES,true)||!is_array($rank['candidates']??null)||!is_array($rank['excluded']??null)||
            !array_is_list($rank['candidates'])||!array_is_list($rank['excluded'])||($rank['scope_count']??null)!==count($this->ids)*4||
            ($rank['candidate_count']??null)!==count($rank['candidates'])||($rank['excluded_count']??null)!==count($rank['excluded'])||
            count($rank['candidates'])+count($rank['excluded'])!==count($this->ids)*4||
            ($rank['rotation_start_project']??null)!==$this->ids[$s['tie_round']%count($this->ids)]) throw new \InvalidArgumentException('invalid_bounded_service_rank');
        $seen=[];$last=0;$fallbacks=0;
        foreach (['candidates','excluded'] as $kind) foreach ($rank[$kind] as $i=>$r) {
            if (!is_array($r)||!in_array($r['project_id']??null,$this->ids,true)||!in_array($r['lane']??null,ServiceMemory::LANES,true)) throw new \InvalidArgumentException('invalid_bounded_service_rank');
            $p=(int)array_search($r['lane'],ServiceMemory::LANES,true)+1;$key=$r['project_id'].':'.$p;
            if (isset($seen[$key])||($r['nominal_priority']??null)!==$p) throw new \InvalidArgumentException('invalid_bounded_service_rank');
            $seen[$key]=true;
            if ($kind==='excluded') continue;
            $e=$r['effective_priority']??null;$f=$r['nominal_fallback']??null;
            if (!is_int($e)||$e<min($p,2)||$e>$p||$e<$last||!is_bool($f)||($r['rank']??null)!==$i+1||
                ($r['promotion_level']??null)!==$p-$e||!is_int($r['urgency_milli']??null)||$r['urgency_milli']<0||$r['urgency_milli']>4000||
                ($f&&($e!==$p||$r['urgency_milli']!==0))||($f!== (($r['source']??null)!=='verified'))) throw new \InvalidArgumentException('invalid_bounded_service_rank');
            $last=$e;if ($f) ++$fallbacks;
        }
        if (($rank['nominal_fallback_count']??null)!==$fallbacks) throw new \InvalidArgumentException('invalid_bounded_service_rank');
        return $rank['candidates'];
    }
    private static function nativeP2(array $rows):?array
    { foreach ($rows as $r) if ($r['nominal_priority']===2) return $r;return null; }
    private static function same(array $r,int $project,string $lane):bool
    {return $r['project_id']===$project&&$r['lane']===$lane;}
    private function limitReached(array $s):bool
    {return $s['promoted_grants']>=$this->limits['promoted_grants']||$s['promoted_requests']>=$this->limits['promoted_requests'];}
    // The first P1 always wins. After the contested allowance is spent, a
    // nominal P2 candidate wins before any Historical. Uncertain P2 is still
    // a contender, never silently treated as idle.
    public function select(array $s,array $rank,int $now):array
    {
        $this->validate($s);$rows=$this->candidates($s,$rank,$now);
        if ($s['grant']!==null) return ['reason'=>'grant_open','candidate'=>null];
        $first=$rows[0]??null;
        if ($first===null) return ['reason'=>'no_candidates','candidate'=>null];
        if ($first['nominal_priority']===1) return ['reason'=>'p1_reserved','candidate'=>$first];
        $p2=self::nativeP2($rows);
        if ($p2!==null&&$this->limitReached($s)) return ['reason'=>'terminal_daily_protected','candidate'=>$p2];
        return ['reason'=>'ranked','candidate'=>$first];
    }
    // Authorization to attempt a bounded grant, NOT acquisition of api.lock.
    // Charge the grant and advance rotation immediately (even if no HTTP call
    // follows); no refund on failure. The requester must be a verified row.
    public function open(array $s,array $rank,int $now,int $project,string $lane):array
    {
        if (!in_array($project,$this->ids,true)||!in_array($lane,ServiceMemory::LANES,true)) throw new \InvalidArgumentException('invalid_grant_requester');
        $choice=$this->select($s,$rank,$now);$r=$choice['candidate'];
        if ($r===null||!self::same($r,$project,$lane)) return ['state'=>$s,'decision'=>$r===null?$choice['reason']:'not_selected','reason'=>$choice['reason']];
        if ($r['nominal_fallback']) return ['state'=>$s,'decision'=>'unverified_requester','reason'=>$choice['reason']];
        $s=$this->advance($s);++$s['tie_round'];
        if ($r['promotion_level']>0) $s['promoted_grants']=min($this->limits['promoted_grants'],$s['promoted_grants']+1);
        $s['grant']=['grant_id'=>$s['revision'],'project_id'=>$project,'lane'=>$lane,'mode'=>$rank['mode'],
            'nominal_priority'=>$r['nominal_priority'],'effective_priority'=>$r['effective_priority'],'requests_reserved'=>0];
        $this->validate($s);return ['state'=>$s,'decision'=>'opened','reason'=>$choice['reason']];
    }
    private function grant(array $s,int $id):array
    {
        $this->validate($s);$g=$s['grant'];
        if ($g===null||$g['grant_id']!==$id) throw new \InvalidArgumentException('invalid_grant_generation');
        return $g;
    }
    // Reevaluate at every reservation using fresh rank; a current promotion
    // cannot survive missing/expired evidence or a strictly higher class.
    // Existing guards still apply; no grant alone permits HTTP dispatch.
    public function reserve(array $s,int $id,array $rank,int $now):array
    {
        $g=$this->grant($s,$id);$rows=$this->candidates($s,$rank,$now);
        if ($rank['mode']!==$g['mode']) throw new \InvalidArgumentException('invalid_grant_mode');
        $deny=static fn(string $why):array=>['state'=>$s,'decision'=>$why];
        $own=null;foreach ($rows as $r) if (self::same($r,$g['project_id'],$g['lane'])) {$own=$r;break;}
        if ($own===null||$own['nominal_fallback']) return $deny('intent_unverified');
        if ($own['effective_priority']!==$g['effective_priority']) return $deny('priority_changed');
        if (($rows[0]['effective_priority']??5)<$g['effective_priority']) return $deny('higher_priority');
        $promoted=$g['effective_priority']<$g['nominal_priority'];
        if ($promoted) {
            if ($g['requests_reserved']>=$this->limits['requests_per_promotion']) return $deny('promotion_grant_exhausted');
            if (self::nativeP2($rows)!==null&&$s['promoted_requests']>=$this->limits['promoted_requests']) return $deny('terminal_daily_protected');
            $s['promoted_requests']=min($this->limits['promoted_requests'],$s['promoted_requests']+1);
        } elseif ($g['nominal_priority']===2&&$g['requests_reserved']===0) {
            // A durable P2 reservation restores the allowance, NOT a claim
            // that P2 completed service or even dispatched before a crash.
            $s['promoted_grants']=0;$s['promoted_requests']=0;
        }
        $s=$this->advance($s);++$s['grant']['requests_reserved'];$this->validate($s);
        return ['state'=>$s,'decision'=>'reserved'];
    }
    // Caller must provide only a result whose final checkpoint is durable.
    // One effective result ends this grant; revoke the D2 publication before
    // another grant. No service credit for an empty/recovered/failed grant.
    public function finish(array $s,int $id,?array $committedResult=null):array
    {
        $g=$this->grant($s,$id);
        $credited=$committedResult!==null&&ServiceEvidence::fromRecord($committedResult,$g['mode'])['effective_service'];
        $s=$this->advance($s);$s['grant']=null;$this->validate($s);
        return ['state'=>$s,'effective_service'=>$credited,'requests_reserved'=>$g['requests_reserved']];
    }
    // Crash recovery is the same as finishing without credit. The caller MUST
    // prove the previous owner is gone under an external exclusive lock.
    // There is deliberately no timeout-based reclaim or refund here.
    public function abandon(array $s,int $id):array {return $this->finish($s,$id);}
}
