<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . "/http_client.php";

/** RC3.2 B1: fixed diagnostic vocabulary. No raw exception text, payloads,
 * paths, stack traces or arbitrary context. Not yet wired to JsonlLogger. */
final class DiagnosticContext
{
    private const OPERATIONS=[
        'coordination'=>['admission','open_grant','reserve','release_grant','quota_read','quota_write','priority_yield'],
        'logger'=>['priority_yield','emit','run_end'],
        'lookup'=>['search_email','search_phone','get_contact','get_opportunity','inventory_page'],
        'membership'=>['inventory_page','classify','state_read','state_write','revalidate'],
        'reconciliation'=>['stage','owner','terminal','post_write_verify'],
        'storage'=>['checkpoint_read','checkpoint_write','snapshot_lock','membership_read','membership_write'],
        'runner'=>['admission','reconcile','finalize'],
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
    ];
    public static function fromException(string $component,string $operation,\Throwable $error): array
    {
        if (!in_array($operation,self::OPERATIONS[$component]??[],true)) throw new \InvalidArgumentException('invalid_diagnostic_operation');
        $out=['component'=>$component,'operation'=>$operation,'diagnostic_code'=>'unclassified_exception','outer_code'=>null,'http'=>null];
        // Preserve a known inner cause when a future adapter retains previous.
        // Exact allowlist only, never pass through an arbitrary string.
        for ($e=$error,$depth=0;$e!==null&&$depth<8;$e=$e->getPrevious(),++$depth) {
            $reason=$e instanceof ApiFailure?$e->reason:$e->getMessage();
            if ($e instanceof ApiFailure&&$out['http']===null&&($e->status===0||($e->status>=100&&$e->status<=599))) $out['http']=$e->status;
            if (in_array($reason,self::CODES,true)) {
                if ($depth===0) $out['outer_code']=$reason;
                $out['diagnostic_code']=$reason;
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
