<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/identity_resolver.php';
require_once __DIR__ . '/change_executor.php';
require_once __DIR__ . '/metrics.php';

// CAPISoft is the source of truth for terminal statuses only.
// Audit project mappings against fresh CAPISoft responses before production rollout.
// The caller owns locking, durable pending records and fresh source data on retry.
final class TerminalEngine
{
    private const STATUSES = ['open','won','lost','abandoned'];
    private const TERMINAL = ['won','lost','abandoned'];
    private GhlClient $ghl;
    private IdentityResolver $resolver;
    private ChangeExecutor $executor;
    private array $config;

    public function __construct(GhlClient $ghl, IdentityResolver $resolver, array $config)
    {
        if (!is_int($config['project_id']??null) || $config['project_id']<1 ||
            !self::validId($config['ghl_pipeline_id']??null) || !self::validId($config['ghl_location_id']??null) ||
            !is_array($config['terminal_map']??null) || !$config['terminal_map'] || !is_array($config['stage_map']??null)) {
            throw new \InvalidArgumentException('invalid_terminal_config');
        }
        foreach ($config['terminal_map'] as $id=>$status) {
            if (!is_int($id) || $id<1 || !in_array($status,self::TERMINAL,true) || array_key_exists($id,$config['stage_map'])) {
                throw new \InvalidArgumentException('invalid_terminal_config');
            }
        }
        $this->ghl=$ghl; $this->resolver=$resolver; $this->executor=new ChangeExecutor($ghl); $this->config=$config;
    }
    private static function validId($id): bool
    { return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$id)===1; }
    private static function sourceId($id): ?int
    {
        if (!is_int($id) && !is_string($id)) return null;
        $s=(string)$id;
        return preg_match('/^[1-9][0-9]*$/D',$s)===1 && (string)(int)$s===$s ? (int)$s : null;
    }
    private static function base(): array
    {
        return ['fully_synced'=>false,'status_before'=>null,'status_after'=>null,'target_status'=>null,
            'operations_planned'=>0,'operations_not_attempted'=>0,'writes_succeeded'=>0,'writes_failed'=>0,
            'operations_simulated'=>0,'results'=>[],'stop_reason'=>null,'http'=>null,'retry_after'=>null];
    }
    private static function failure(ApiFailure $e): array
    {
        $d='lookup_error';
        if (in_array($e->reason,['budget_exhausted','shared_budget_exhausted'],true)) $d='budget_exhausted';
        elseif ($e->status===0 && in_array($e->reason,['priority_yield','deadline','coordination_error','day_changed'],true)) $d='pending';
        elseif ($e->status===429 || in_array($e->reason,['rate_limit','cooldown_required'],true)) $d='rate_limited';
        elseif (strpos($e->reason,'invalid_')===0 || strpos($e->reason,'unexpected_')===0) $d='invalid_response';
        return ['decision'=>$d,'reason'=>$e->reason,'stop_reason'=>$e->reason,'http'=>$e->status,'retry_after'=>$e->retryAfter,
            'diagnostic'=>DiagnosticContext::fromException('reconciliation','terminal',$e)];
    }
    private function validateScope(array $contact,array $opp,string $expectedId,bool $direct): void
    {
        foreach ([$contact,$opp] as $object) {
            if (!self::validId($object['id']??null)) throw new ApiFailure('invalid_terminal_identity');
            if (array_key_exists('locationId',$object) && $object['locationId']!==$this->config['ghl_location_id']) throw new ApiFailure('unexpected_location');
        }
        if ($opp['id']!==$expectedId || ($opp['pipelineId']??null)!==$this->config['ghl_pipeline_id'] ||
            (($direct || array_key_exists('contactId',$opp)) && ($opp['contactId']??null)!==$contact['id'])) {
            throw new ApiFailure('unexpected_opportunity_scope');
        }
        $list=$contact['opportunities']??null;
        if (!is_array($list)||!isList($list)) throw new ApiFailure('invalid_opportunities_envelope');
        $matches=[];
        foreach ($list as $item) {
            if (!is_array($item)||!self::validId($item['id']??null)||!self::validId($item['pipelineId']??null)) throw new ApiFailure('invalid_opportunity_row');
            if ($item['pipelineId']===$this->config['ghl_pipeline_id']) $matches[]=$item['id'];
        }
        if ($matches!==[$expectedId]) throw new ApiFailure('unexpected_opportunity_scope');
    }
    private static function status(array $opp): string
    {
        $status=$opp['status']??null;
        if (!in_array($status,self::STATUSES,true)) throw new ApiFailure('invalid_opportunity_status');
        return $status;
    }
    public function reconcile(array $row,?callable $mayContinue=null): array
    {
        $r=self::base();
        $stage=self::sourceId($row['etapa_id']??null);
        if (self::sourceId($row['proyecto_id']??null)!==$this->config['project_id'] || $stage===null || !isset($this->config['terminal_map'][$stage])) return ['decision'=>'unmapped_stage']+$r;
        $target=$this->config['terminal_map'][$stage]; $r['target_status']=$target;
        if ($mayContinue!==null&&!$mayContinue()) { $r['stop_reason']='priority_yield'; return ['decision'=>'pending']+$r; }
        $lookup=$this->resolver->resolve($row);
        if ($lookup['decision']!=='resolved') return $lookup+$r;
        $contact=$lookup['contact']; $opp=$lookup['opportunity']; $id=$opp['id'];
        try {
            $this->validateScope($contact,$opp,$id,false);
            // Embedded aligned statuses are sufficient for a no-op. All mutations
            // require a direct read with explicit contact association and current status.
            if (($opp['status']??null)===$target) {
                $r['status_before']=$target; $r['status_after']=$target; $r['fully_synced']=true;
                return ['decision'=>'already_aligned']+$r;
            }
            if ($mayContinue!==null&&!$mayContinue()) { $r['stop_reason']='priority_yield'; return ['decision'=>'pending']+$r; }
            $opp=$this->ghl->getOpportunity($id);
            $this->validateScope($contact,$opp,$id,true);
            $r['status_before']=self::status($opp);
            if ($r['status_before']===$target) {
                $r['status_after']=$target; $r['fully_synced']=true;
                return ['decision'=>'already_aligned']+$r;
            }
        } catch (ApiFailure $e) { return self::failure($e)+$r; }
        // Exactly one status update. No owner, pipeline stage or contact mutation.
        $op=['action'=>'terminal_status','kind'=>'opportunity','id'=>$id,'payload'=>['status'=>$target]];
        $r=array_replace($r,$this->executor->execute([$op],$mayContinue));
        if ($r['stop_reason']!==null) {
            $last=$r['results'][0]['decision']??null;
            return ['decision'=>$last==='verification_required'?'verification_required':'pending']+$r;
        }
        if ($this->ghl->mode()==='dry_run') return ['decision'=>'dry_run_planned']+$r;
        // Acknowledgement alone is insufficient. Re-read after PUT to detect
        // workflow side effects; if verification cannot complete, retain pending.
        try {
            if ($mayContinue!==null&&!$mayContinue()) { $r['stop_reason']='priority_yield'; return ['decision'=>'verification_required']+$r; }
            $after=$this->ghl->getOpportunity($id);
            $this->validateScope($contact,$after,$id,true);
            $r['status_after']=self::status($after);
            $r['fully_synced']=$r['status_after']===$target;
            if (!$r['fully_synced']) $r['stop_reason']='post_write_mismatch';
            return ['decision'=>$r['fully_synced']?'changed':'verification_required']+$r;
        } catch (ApiFailure $e) {
            $r['stop_reason']=$e->reason; $r['http']=$e->status; $r['retry_after']=$e->retryAfter;
            $r['diagnostic']=DiagnosticContext::fromException('reconciliation','post_write_verify',$e);
            return ['decision'=>'verification_required']+$r;
        }
    }
}
