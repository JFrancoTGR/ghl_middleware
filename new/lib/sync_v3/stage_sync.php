<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/identity_resolver.php';
require_once __DIR__ . '/partition.php';
require_once __DIR__ . '/change_executor.php';
require_once __DIR__ . '/metrics.php';

// One CAPISoft row per invocation; caller owns durable checkpoints and run-level locking.
// Every retry starts from a fresh CAPISoft row and a fresh GHL identity lookup.
final class StageEngine
{
    private GhlClient $ghl;
    private IdentityResolver $resolver;
    private ChangeExecutor $executor;
    private array $config;
    public function __construct(GhlClient $ghl, IdentityResolver $resolver, array $config)
    {
        $this->ghl=$ghl; $this->resolver=$resolver; $this->executor=new ChangeExecutor($ghl); $this->config=$config;
    }
    // Explicit null/empty owner is different from an omitted or contradictory field.
    private static function owner(array $object, bool $opportunity): array
    {
        $keys=$opportunity ? ['assignedTo','assignedUserId'] : ['assignedTo']; $values=[];
        foreach ($keys as $k) {
            if (!array_key_exists($k,$object)) continue;
            $v=$object[$k];
            if ($v!==null && (!is_string($v) || ($v!=='' && !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$v)))) return [false,null];
            $values[]=$v===null ? '' : $v;
        }
        if (!$values || count(array_unique($values))!==1) return [false,null];
        return [true,$values[0]];
    }
    private static function op(string $action,string $kind,string $id,array $payload): array
    { return ['action'=>$action,'kind'=>$kind,'id'=>$id,'payload'=>$payload]; }
    private function scope(array $contact,array $opp): void
    {
        $c=$this->config;
        foreach ([$contact,$opp] as $o) {
            if (!is_string($o['id']??null) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$o['id'])) throw new ApiFailure('invalid_stage_identity');
            if (array_key_exists('locationId',$o) && $o['locationId']!==$c['ghl_location_id']) throw new ApiFailure('unexpected_location');
        }
        if (($opp['pipelineId']??null)!==$c['ghl_pipeline_id'] || (array_key_exists('contactId',$opp) && $opp['contactId']!==$contact['id'])) throw new ApiFailure('unexpected_opportunity_scope');
        $list=$contact['opportunities']??null;
        if (!is_array($list) || !isList($list)) throw new ApiFailure('invalid_opportunities_envelope');
        $matching=[];
        foreach ($list as $item) {
            if (!is_array($item) || !is_string($item['id']??null) || !is_string($item['pipelineId']??null)) throw new ApiFailure('invalid_opportunity_row');
            if ($item['pipelineId']===$c['ghl_pipeline_id']) $matching[]=$item['id'];
        }
        if ($matching!==[$opp['id']]) throw new ApiFailure('unexpected_opportunity_scope');
    }
    private function sharedContact(array $contact): bool
    {
        // No global CAPISoft owner policy yet. Other live/unknown pipeline means
        // contact-wide changes may conflict. Never infer its owner from GHL alone.
        foreach ($contact['opportunities'] as $o) {
            if ($o['pipelineId']!==$this->config['ghl_pipeline_id'] && !in_array($o['status']??null,['won','lost'],true)) return true;
        }
        return false;
    }
    private function plan(array $row,array $contact,array $opp,bool $direct=false): array
    {
        $this->scope($contact,$opp);
        $status=$opp['status']??null;
        $base=['operations'=>[],'blocked'=>[],'owner_integrity'=>null,'owner_pair_divergent'=>null,'owner_mapping_missing'=>false,'protected'=>false];
        if (in_array($status,['won','lost'],true)) { $base['protected']=true; return $base; }
        if (!in_array($status,['open','abandoned'],true)) throw new ApiFailure('invalid_opportunity_status');
        $c=$this->config; $stage=(int)$row['etapa_id']; $target=$c['stage_map'][$stage];
        if (!is_string($opp['pipelineStageId']??null) || $opp['pipelineStageId']==='') throw new ApiFailure('invalid_opportunity_stage');
        $targetOwner=$c['owner_map'][(sourcePositiveId($row['responsable_id']??null)??0)]??null;
        [$ck,$co]=self::owner($contact,false); [$ok,$oo]=self::owner($opp,true);
        // GHL can omit both owner aliases for an unassigned opportunity (verified 2026-12-08).
        // Only a scoped direct GET is authoritative; embedded, malformed and conflicting owners stay strict.
        if ($direct && !array_key_exists('assignedTo',$opp) && !array_key_exists('assignedUserId',$opp)) {
            $ok=true; $oo='';
        }
        $base['owner_mapping_missing']=$targetOwner===null;
        $base['owner_pair_divergent']=$ck&&$ok ? $co!==$oo : null;
        $base['owner_integrity']=$targetOwner!==null&&$ck&&$ok ? $co===$targetOwner&&$oo===$targetOwner : null;
        $shared=$this->sharedContact($contact); $ops=[]; $blocked=[];
        if ($shared && $targetOwner!==null) {
            foreach ($contact['opportunities'] as $other) {
                if ($other['pipelineId']===$c['ghl_pipeline_id'] || in_array($other['status']??null,['won','lost'],true)) continue;
                [$known,$otherOwner]=self::owner($other,true);
                if (!$known || $otherOwner!==$targetOwner) { $blocked[]='shared_contact_review'; break; }
            }
        }
        if ($status==='abandoned') $ops[]=self::op('reopen','opportunity',$opp['id'],['status'=>'open']);
        if ($targetOwner===null) $blocked[]='unmapped_owner';
        else {
            if (!$ck) $blocked[]='contact_owner_unverifiable';
            elseif ($co!==$targetOwner) {
                if ($shared) $blocked[]='shared_contact_owner';
                else $ops[]=self::op('contact_owner','contact',$contact['id'],['assignedTo'=>$targetOwner]);
            }
            if (!$ok) $blocked[]='opportunity_owner_unverifiable';
            elseif ($oo!==$targetOwner) $ops[]=self::op('opportunity_owner','opportunity',$opp['id'],['assignedTo'=>$targetOwner]);
        }
        if ($opp['pipelineStageId']!==$target) $ops[]=self::op('stage','opportunity',$opp['id'],['pipelineStageId'=>$target]);
        $cf=$contact['customFields']??null; $found=[]; $valid=is_array($cf)&&isList($cf);
        if ($valid) foreach ($cf as $field) {
            if (!is_array($field) || !is_string($field['id']??null)) { $valid=false; break; }
            if ($field['id']===$c['ghl_stage_field_id']) {
                if (!array_key_exists('value',$field) || ($field['value']!==null&&!is_string($field['value']))) { $valid=false; break; }
                $found[]=$field['value'];
            }
        }
        $wanted=$c['project_id'].'|'.$stage.'|'.$row['etapa'];
        if (!$valid || count($found)>1) $blocked[]='stage_field_unverifiable';
        elseif ($found!==[$wanted]) {
            if ($shared) $blocked[]='shared_contact_stage_field';
            else $ops[]=self::op('stage_field','contact',$contact['id'],['customFields'=>[['id'=>$c['ghl_stage_field_id'],'fieldValue'=>$wanted]]]);
        }
        $base['operations']=$ops; $base['blocked']=$blocked; return $base;
    }
    private static function failure(ApiFailure $e): array
    {
        $d='lookup_error';
        if (in_array($e->reason,['budget_exhausted','shared_budget_exhausted'],true)) $d='budget_exhausted';
        elseif ($e->status===0 && in_array($e->reason,['priority_yield','deadline','coordination_error','day_changed'],true)) $d='pending';
        elseif ($e->status===429 || in_array($e->reason,['rate_limit','cooldown_required'],true)) $d='rate_limited';
        elseif (strpos($e->reason,'invalid_')===0 || strpos($e->reason,'unexpected_')===0) $d='invalid_response';
        return ['decision'=>$d,'reason'=>$e->reason,'stop_reason'=>$e->reason,'http'=>$e->status,'retry_after'=>$e->retryAfter,
            'diagnostic'=>DiagnosticContext::fromException('reconciliation','stage',$e)];
    }
    private static function base(): array
    {
        return ['fully_synced'=>false,'owner_integrity_before'=>null,'owner_integrity_after'=>null,
            'owner_pair_divergent'=>null,'owner_mapping_missing'=>false,'owner_checked'=>false,'blocked'=>[],
            'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,
            'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null,'retry_after'=>null];
    }
    public function reconcile(array $row, ?callable $mayContinue=null): array
    {
        $r=self::base(); $c=$this->config;
        if (sourcePositiveId($row['proyecto_id']??null)!==$c['project_id'] || !isset($c['stage_map'][sourcePositiveId($row['etapa_id']??null)??0])) return ['decision'=>'unmapped_stage']+$r;
        $label=$row['etapa']??null; $stage=(int)$row['etapa_id'];
        if (!is_string($label)||trim($label)===''||strlen($c['project_id'].'|'.$stage.'|'.$label)>1024||preg_match('/^[^\x00-\x1f\x7f]+$/uD',$label)!==1) return ['decision'=>'invalid_response','reason'=>'invalid_stage_label']+$r;
        $lookup=$this->resolver->resolve($row);
        if ($lookup['decision']!=='resolved') return $lookup+$r;
        $contact=$lookup['contact']; $opp=$lookup['opportunity'];
        try {
            $this->scope($contact,$opp);
            // Avoid an extra GET when all required embedded fields are already readable.
            $status=$opp['status']??null;
            $direct=false;
            if (!in_array($status,['won','lost'],true) && (!in_array($status,['open','abandoned'],true) || empty($opp['pipelineStageId']) ||
                (isset($c['owner_map'][(sourcePositiveId($row['responsable_id']??null)??0)]) && !self::owner($opp,true)[0]))) {
                $opp=$this->ghl->getOpportunity($opp['id']);
                if (($opp['contactId']??null)!==$contact['id']) throw new ApiFailure('unexpected_opportunity_scope');
                $direct=true;
            }
            $p=$this->plan($row,$contact,$opp,$direct);
            // Before any PUT, recheck the opportunity directly, including its current
            // status and pipeline. Do not write based solely on an embedded snapshot.
            if (!$direct && $p['operations']) {
                $opp=$this->ghl->getOpportunity($opp['id']);
                if (($opp['contactId']??null)!==$contact['id']) throw new ApiFailure('unexpected_opportunity_scope');
                $p=$this->plan($row,$contact,$opp,true);
            }
        } catch (ApiFailure $e) { return self::failure($e)+$r; }
        if ($p['protected']) return ['decision'=>'protected_status']+$r;
        $r['owner_checked']=true; $r['owner_integrity_before']=$p['owner_integrity']; $r['owner_pair_divergent']=$p['owner_pair_divergent'];
        $r['owner_mapping_missing']=$p['owner_mapping_missing']; $r['blocked']=$p['blocked'];
        if (!$p['operations']) {
            $r['owner_integrity_after']=$p['owner_integrity']; $r['fully_synced']=!$p['blocked']&&$p['owner_integrity']===true;
            return ['decision'=>$r['fully_synced']?'already_aligned':'pending']+$r;
        }
        $r=array_replace($r,$this->executor->execute($p['operations'],$mayContinue));
        if ($this->ghl->mode()==='dry_run') return ['decision'=>$r['stop_reason']===null&&!$r['blocked']?'dry_run_planned':'pending']+$r;
        if ($r['stop_reason']!==null) return ['decision'=>$r['writes_succeeded']>0?'partially_applied':'pending']+$r;
        // PUT acknowledgement is not proof of combined integrity: workflows may change
        // owner/status as side effects. Read BOTH objects again before declaring success.
        try {
            if ($mayContinue!==null&&!$mayContinue()) { $r['stop_reason']='priority_yield'; return ['decision'=>'verification_required']+$r; }
            $contact=$this->resolver->refreshContact($lookup,$mayContinue);
            if ($mayContinue!==null&&!$mayContinue()) { $r['stop_reason']='priority_yield'; return ['decision'=>'verification_required']+$r; }
            $opp=$this->ghl->getOpportunity($opp['id']);
            if (($opp['contactId']??null)!==$contact['id']) throw new ApiFailure('unexpected_opportunity_scope');
            $after=$this->plan($row,$contact,$opp,true);
            $r['owner_integrity_after']=$after['owner_integrity'];
            $r['blocked']=$after['blocked'];
            $r['fully_synced']=!$after['protected']&&!$after['operations']&&!$after['blocked']&&$after['owner_integrity']===true;
            if (!$r['fully_synced']) $r['stop_reason']='post_write_mismatch';
            return ['decision'=>$r['fully_synced']?'changed':'verification_required']+$r;
        } catch (ApiFailure $e) {
            $r['stop_reason']=$e->reason;$r['http']=$e->status;$r['retry_after']=$e->retryAfter;
            $r['diagnostic']=DiagnosticContext::fromException('reconciliation','post_write_verify',$e);
            return ['decision'=>'verification_required']+$r;
        }
    }
}
