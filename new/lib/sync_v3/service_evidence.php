<?php
declare(strict_types=1);
namespace SyncV3;

// C2: pure classification. No persistence, API, clocks or scheduling decisions.
// Demand evidence and completed record evidence are independent observations.
final class ServiceEvidence
{
    private const MODES=['productive','dry_run'];
    private const REVIEW=['identity_conflict','ambiguous_contact','ambiguous_opportunity','identity_review_required',
        'no_identifiers','unmapped_stage','invalid_response','contact_not_found','opportunity_not_found'];
    private const RESOURCE=['priority_yield','lock_busy','shared_budget_exhausted','budget_exhausted','cooldown_required',
        'deadline','coordination_error','day_changed','rate_limit','rate_limited','snapshot_yield','batch_limit'];

    private static function evidence(string $mode,string $kind,?bool $runnable=null,bool $effective=false):array
    {
        if (!in_array($mode,self::MODES,true)) throw new \InvalidArgumentException('invalid_service_evidence_mode');
        return ['mode'=>$mode,'kind'=>$kind,'runnable'=>$runnable,'effective_service'=>$effective];
    }

    // Only a successful readiness probe can establish runnable or idle demand.
    // Null means unobserved, not idle. Neither probe establishes effective service.
    public static function fromProbe(?bool $runnable,string $mode):array
    {
        return self::evidence($mode,$runnable===null?'demand_unknown':($runnable?'demand_runnable':'demand_idle'),$runnable);
    }

    // False positives would hide starvation. Require a complete, consistent
    // engine result before promoting any record to effective service.
    public static function fromRecord(array $r,string $mode):array
    {
        $out=static function(string $kind,bool $effective=false)use($mode):array {
            // A processed row is not proof that the remaining queue is runnable.
            return self::evidence($mode,$kind,null,$effective);
        };
        if (!in_array($mode,self::MODES,true)) throw new \InvalidArgumentException('invalid_service_evidence_mode');
        $decision=$r['decision']??null;
        if (!is_string($decision)||!preg_match('/^[a-z][a-z0-9_]{0,79}$/D',$decision)||!is_bool($r['fully_synced']??null)) return $out('invalid_evidence');
        foreach (['operations_planned','operations_not_attempted','writes_succeeded','writes_failed','operations_simulated'] as $key) {
            if (!is_int($r[$key]??null)||$r[$key]<0) return $out('invalid_evidence');
        }
        if (!array_key_exists('stop_reason',$r)||!array_key_exists('http',$r)||!is_array($r['results']??null)||
            (array_key_exists('blocked',$r)&&!is_array($r['blocked']))) return $out('invalid_evidence');
        $stop=$r['stop_reason'];$reason=$r['reason']??null;$http=$r['http'];$blocked=$r['blocked']??[];
        foreach ([$stop,$reason] as $code) if ($code!==null&&(!is_string($code)||!preg_match('/^[a-z][a-z0-9_]{0,79}$/D',$code))) return $out('invalid_evidence');
        if ($http!==null&&(!is_int($http)||$http<0||$http>599)) return $out('invalid_evidence');
        $planned=$r['operations_planned'];$left=$r['operations_not_attempted'];
        $writes=$r['writes_succeeded'];$failed=$r['writes_failed'];$sim=$r['operations_simulated'];
        if ($left>$planned||$writes>$planned-$left||$failed>$planned-$left-$writes||
            $sim!==$planned-$left-$writes-$failed||count($r['results'])>$planned||
            ($mode==='dry_run'&&($writes>0||$failed>0))||($mode==='productive'&&$sim>0)) return $out('invalid_evidence');
        $complete=in_array($decision,['already_aligned','changed'],true);
        if ($r['fully_synced']!==$complete) return $out('invalid_evidence');
        if ($complete||$decision==='dry_run_planned') {
            if ($stop!==null||$reason!==null||$blocked!==[]||$failed!==0||$left!==0||
                ($http!==null&&($http<200||$http>=300))) return $out('invalid_evidence');
            if ($decision==='already_aligned') {
                if ($planned!==0||$r['results']!==[]) return $out('invalid_evidence');
                // Verified no-op in either mode; the scope remains isolated.
                return $out('verified_aligned',true);
            }
            $changed=$decision==='changed';
            if ($planned<1||count($r['results'])!==$planned||
                ($changed?($mode!=='productive'||$writes!==$planned):($mode!=='dry_run'||$sim!==$planned))) return $out('invalid_evidence');
            foreach ($r['results'] as $write) {
                if (!is_array($write)||($write['decision']??null)!==($changed?'acknowledged':'simulated')||
                    ($write['attempted']??null)!==$changed||($write['reason']??null)!==($changed?'write_acknowledged':'dry_run')||
                    ($changed?(!is_int($write['http']??null)||$write['http']<200||$write['http']>=300):($write['http']??null)!==0)) return $out('invalid_evidence');
            }
            return $changed?$out('verified_changed',true):$out('simulated');
        }
        // Never turn a protected terminal record, a partial write or a planned
        // dry-run mutation into service credit. Review classes mirror LaneRunner.
        if ($decision==='protected_status') {
            if ($planned!==0||$stop!==null||$reason!==null||$blocked!==[]||$r['results']!==[]||$http!==null) return $out('invalid_evidence');
            return $out('protected');
        }
        if (in_array($decision,['verification_required','partially_applied'],true)||$writes>0) return $out('verification_pending');
        foreach ($r['results'] as $write) {
            if (!is_array($write)) return $out('invalid_evidence');
            if (($write['decision']??null)==='verification_required'||($write['reason']??null)==='write_verification_required') return $out('verification_pending');
        }
        if (in_array($http,[401,403],true)) return $out('access_error');
        if ($http===429||in_array($decision,self::RESOURCE,true)||in_array($stop,self::RESOURCE,true)||in_array($reason,self::RESOURCE,true)) return $out('resource_deferred');
        if (in_array($decision,self::REVIEW,true)||$blocked!==[]) return $out('review_required');
        if (in_array($decision,['pending','lookup_error'],true)) return $out('retry_required');
        return $out('unclassified');
    }

    // C1 rejects empty observations; C3 must not persist those as fake events.
    public static function shouldPersist(array $e):bool
    {
        return is_bool($e['runnable']??null)||($e['effective_service']??false)===true;
    }
}
