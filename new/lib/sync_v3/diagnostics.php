<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . "/http_client.php";

/** RC3.2 B2: fixed diagnostic vocabulary. No raw exception text, payloads,
 * paths, stack traces or arbitrary context. */
final class DiagnosticContext
{
    private const OPERATIONS=[
        'coordination'=>['coordinate','admission','open_grant','reserve','release_grant','quota_read','quota_write','priority_yield'],
        'logger'=>['priority_yield','emit','run_end'],
        'lookup'=>['search_email','search_phone','get_contact','get_opportunity','inventory_page'],
        'membership'=>['inventory_page','classify','state_read','state_write','revalidate'],
        'reconciliation'=>['stage','owner','terminal','post_write_verify','write_contact','write_opportunity'],
        'storage'=>['checkpoint_read','checkpoint_write','snapshot_lock','membership_read','membership_write'],
        'runner'=>['admission','reconcile','finalize','capisoft_fetch','storage'],
    ];
    private const CODES=[
        'invalid_yield_priority','adaptive_grant_already_owned','adaptive_grant_not_owned','adaptive_session_required','coordinator_not_started',
        'coordination_error','priority_yield','shared_budget_exhausted','budget_exhausted','cooldown_required','deadline','day_changed',
        'rate_limit','http_error','transport_error','invalid_json','invalid_json_shape','invalid_contacts_total','invalid_contacts_envelope',
        'invalid_contact_row','invalid_contact_envelope','invalid_opportunities_envelope','invalid_opportunity_row','unexpected_opportunity_contact',
        'unexpected_opportunity_inventory','unexpected_contact','unexpected_location','invalid_opportunity_envelope','unexpected_pipeline',
        'log_open_failed','log_lock_failed','log_permissions_failed','log_seek_failed','log_incomplete_tail','log_flush_failed','log_rollback_failed',
        'engine_interrupted','membership_invalid_page','membership_total_changed','membership_invalid_contact_scope','membership_duplicate_contact',
        'membership_invalid_identifier','membership_incomplete_identifiers','membership_count_exceeded','membership_incomplete_inventory','membership_snapshot_closed',
        'quota_read_failed','quota_json_invalid','quota_state_invalid','quota_timestamp_invalid','response_observation_failed',
        'invalid_lane_admission','invalid_boundary_recovery','invalid_snapshot_suspension','invalid_snapshot_resume','invalid_snapshot_yield',
        'invalid_grant_generation','invalid_grant_mode','invalid_grant_requester','invalid_change_operation',
        'log_write_failed','log_mkdir_failed','log_run_not_active','log_run_already_started','invalid_log_code','invalid_log_metadata',
        'snapshot_lock_failed','duplicate_partition_identity','invalid_capisoft_identity','identity_not_indexed','unexpected_project',
        'invalid_capisoft_envelope','invalid_stage_label','invalid_terminal_identity','unexpected_opportunity_scope','invalid_opportunity_status',
        'shared_contact_review','shared_contact_owner','shared_contact_stage_field','unmapped_owner','contact_owner_unverifiable',
        'opportunity_owner_unverifiable','stage_field_unverifiable','unmapped_stage','post_write_mismatch',
        'too_many_identifiers','additional_contact_pages','multiple_contact_matches','different_contact_matches',
        'all_identifiers_missed','no_opportunity_in_pipeline','no_identifiers','contact_not_found','opportunity_not_found',
        'identity_conflict','identity_review_required','ambiguous_contact','ambiguous_opportunity','invalid_response','lookup_error',
        'pending','resolved','already_aligned','changed','protected_status','skipped','destination_conflict','partially_applied',
        'dry_run_planned','rate_limited','write_error','verification_required','write_verification_required','unexpected_write_failure',
        'write_response_unconfirmed','write_acknowledged','acknowledged','simulated','deferred','rejected','dry_run',
        'duplicate_id','invalid_peer_id','prospect','clave','email','phone',
        'contact_owner','opportunity_owner','stage_field','stage','reopen','terminal_status','pipeline_stage',
        'not_selected','grant_open','no_candidates','p1_reserved','terminal_daily_protected','ranked','unverified_requester',
        'intent_unverified','intent_invalidated','legacy_contender','effective_service_revokes_promotion','ledger_busy',
        'priority_changed','higher_priority','promotion_grant_exhausted',
        'capisoft_error','storage_error','unexpected_error','configuration_error','checkpoint_error','lock_error',
    ];
    public static function fromException(string $component,string $operation,\Throwable $error): array
    {
        if (!in_array($operation,self::OPERATIONS[$component]??[],true)) throw new \InvalidArgumentException('invalid_diagnostic_operation');
        $out=['component'=>$component,'operation'=>$operation,'diagnostic_code'=>'unclassified_exception','outer_code'=>null,'http'=>null];
        // Preserve the deepest known cause and the first typed coordination operation.
        // Exact allowlist only, never pass through an arbitrary string.
        $typedOperation=false;
        for ($e=$error,$depth=0;$e!==null&&$depth<8;$e=$e->getPrevious(),++$depth) {
            if (!$typedOperation && $e instanceof ApiFailure && isset($e->diagnosticOperation) &&
                in_array($e->diagnosticOperation,self::OPERATIONS['coordination'],true)) {
                $out['component']='coordination';$out['operation']=$e->diagnosticOperation;$typedOperation=true;
            }
            $reason=$e instanceof ApiFailure?$e->reason:$e->getMessage();
            if ($e instanceof ApiFailure&&$out['http']===null&&($e->status===0||($e->status>=100&&$e->status<=599))) $out['http']=$e->status;
            if (in_array($reason,self::CODES,true)) {
                if ($depth===0) $out['outer_code']=$reason;
                $out['diagnostic_code']=$reason;
            }
        }
        return $out;
    }
    public static function safeCode($value): ?string
    {
        return is_string($value)&&in_array($value,self::CODES,true)?$value:null;
    }
    private static function safeHttp($value): ?int
    {
        return is_int($value)&&($value===0||($value>=100&&$value<=599))?$value:null;
    }
    public static function sanitizeException(array $raw): array
    {
        $component=$raw['component']??null;$operation=$raw['operation']??null;
        if (!is_string($component)||!is_string($operation)||!in_array($operation,self::OPERATIONS[$component]??[],true)) {
            $component='runner';$operation='reconcile';
        }
        return ['component'=>$component,'operation'=>$operation,
            'diagnostic_code'=>self::safeCode($raw['diagnostic_code']??null)??'unclassified_exception',
            'outer_code'=>self::safeCode($raw['outer_code']??null),'http'=>self::safeHttp($raw['http']??null)];
    }
    public static function runnerException(string $phase,\Throwable $error): array
    {
        if ($phase==='coordination_error') return self::fromException('coordination','coordinate',$error);
        $operation=$error instanceof RunnerEngineFailure?'reconcile':($phase==='capisoft_error'?'capisoft_fetch':($phase==='storage_error'?'storage':'reconcile'));
        return self::fromException('runner',$operation,$error);
    }
    private static function safeReasonList($values): array
    {
        $out=[];
        if (is_array($values)) foreach (array_slice($values,0,16) as $value) {
            $out[]=self::safeCode($value)??'unclassified_reason';
        }
        return array_values(array_unique($out));
    }
    // Select fixed fields only; never serialize engine result, API bodies,
    // peer IDs, matched values, emails, phone numbers or write payloads.
    public static function recordContext(array $result): array
    {
        $out=[];
        foreach (['reason','stop_reason','lookup_detail'] as $key) {
            if (isset($result[$key])) $out[$key]=self::safeCode($result[$key])??'unclassified_reason';
        }
        if (isset($result['lookup_operation'])) $out['lookup_operation']=in_array($result['lookup_operation'],self::OPERATIONS['lookup'],true)?$result['lookup_operation']:'unclassified_operation';
        foreach (['email_candidates','phone_candidates','matching_opportunities'] as $key) {
            if (is_int($result[$key]??null)&&$result[$key]>=0) $out[$key]=$result[$key];
        }
        if (!empty($result['blocked'])) $out['blocked']=self::safeReasonList($result['blocked']);
        $conflict=$result['conflict']??null;
        if (is_array($conflict)) {
            $out['identity_conflict_reasons']=self::safeReasonList($conflict['reasons']??null);
            if (is_array($conflict['keys']??null)) $out['identity_conflict_peer_count']=count($conflict['keys']);
        }
        if (is_array($result['diagnostic']??null)) $out['exception']=self::sanitizeException($result['diagnostic']);
        if (is_array($result['results']??null)&&$result['results']!==[]) {
            $out['writes']=[];
            foreach (array_slice($result['results'],0,16) as $write) {
                if (!is_array($write)) continue;
                $entry=['action'=>self::safeCode($write['action']??null)??'unclassified_operation',
                    'decision'=>self::safeCode($write['decision']??null)??'unclassified_reason',
                    'reason'=>self::safeCode($write['reason']??null)??'unclassified_reason','http'=>self::safeHttp($write['http']??null)];
                if (is_array($write['diagnostic']??null)) $entry['exception']=self::sanitizeException($write['diagnostic']);
                $out['writes'][]=$entry;
            }
        }
        return $out;
    }
    public static function yieldContext(int $nominal,?int $target,bool $adaptive): array
    {
        if ($nominal<1||$nominal>4) throw new \InvalidArgumentException('invalid_diagnostic_priority');
        $valid=$target===null? $adaptive : ($target>=1&&$target<=4&&($adaptive||$target<$nominal));
        return ['component'=>'coordination','operation'=>'priority_yield','nominal_priority'=>$nominal,
            'target_priority'=>$target!==null&&$target>=1&&$target<=4?$target:null,'adaptive'=>$adaptive,
            'diagnostic_code'=>$valid?'yield_context_valid':'invalid_yield_priority'];
    }
}
