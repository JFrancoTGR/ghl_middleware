<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/persistence.php';
require_once __DIR__ . '/stage_sync.php';
require_once __DIR__ . '/terminal_sync.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/priority_coordinator.php';

// Called under a project snapshot lock; no other runner may modify these
// checkpoints. Destination-first handoff: crashes can duplicate, never drop.
final class PendingHandoff
{
    public static function transfer(array $stores,array $groups,string $today,int $project): array
    {
        $states=[]; $dest=[]; $counts=[];
        foreach (Checkpoint::LANES as $lane) {
            $states[$lane]=Checkpoint::beginDay($stores[$lane]->load(),$today);
            $counts[$lane]=['in'=>0,'out'=>0,'unclassified'=>0];
            foreach ($groups[$lane] as $row) {
                $key=identityKey($project,$row['id']);
                if (isset($dest[$key])) throw new \RuntimeException('duplicate_partition_identity');
                $dest[$key]=$lane;
            }
        }
        foreach (Checkpoint::LANES as $source) {
            foreach ($states[$source]['pending'] as $key=>$pending) {
                $target=$dest[$key]??null;
                if ($target===null) { ++$counts[$source]['unclassified']; continue; }
                if ($target===$source) continue;
                $dst=$states[$target]; $existing=$dst['pending'][$key]??null;
                // Preserve the longest retry delay and highest attempt count.
                if ($existing!==null) {
                    $pending['retry_at']=max($pending['retry_at'],$existing['retry_at']);
                    $pending['attempts']=max($pending['attempts'],$existing['attempts']);
                }
                $dst['pending'][$key]=$pending;
                $states[$target]=$stores[$target]->save($dst,$dst['revision']);
                $src=Checkpoint::resolvePending($states[$source],$pending['id']);
                $states[$source]=$stores[$source]->save($src,$src['revision']);
                ++$counts[$target]['in']; ++$counts[$source]['out'];
            }
        }
        return $counts;
    }
}

final class RunnerEngineFailure extends \RuntimeException {}

final class LaneRunner
{
    // Shared readiness/processing queue: avoid divergence between the probe
    // and the actual runner. Only call while holding the project snapshot lock.
    private static function workQueue(array $s,array $rows,int $now,int $batch,array $seen=[],int $retries=0):array
    {
        $byId=[]; foreach ($rows as $row) {
            $key=identityKey($s['project_id'],$row['id']);if (!isset($seen[$key])) $byId[$key]=$row;
        }
        // Bound retries per invocation so review cases do not monopolize the scan.
        $due=Checkpoint::due($s,$now,max(1,count($s['pending'])));
        $queue=[]; $retryLimit=max(0,max(1,intdiv($batch,2))-$retries);
        if ($retryLimit>0) foreach ($due as $key=>$p) {
            if (isset($byId[$key])) $queue[]=[$byId[$key],true];
            if (count($queue)>=$retryLimit) break;
        }
        $newRows=Checkpoint::candidates($s,$rows);
        if ($seen!==[]) $newRows=array_values(array_filter($newRows,static function($row)use($s,$seen){return !isset($seen[identityKey($s['project_id'],$row['id'])]);}));
        foreach ($newRows as $row) $queue[]=[$row,false];
        return [$queue,$newRows];
    }
    public static function hasRunnableWork(CheckpointStore $store,array $rows,string $day,int $now,int $batch,array $seen=[],int $retries=0):bool
    {
        $s=Checkpoint::beginDay($store->load(),$day);
        [$queue]=self::workQueue($s,$rows,$now,$batch,$seen,$retries);
        return $queue!==[];
    }
    // Record a recovery marker BEFORE any API operation; cursor and pending
    // advance atomically. A crash after a remote write leaves an ID to re-read.
    // No operation plans, identifiers other than CAPISoft ID, or response bodies
    // are persisted. Caller holds project and admitted lane locks throughout.
    public static function run(CheckpointStore $store,array $rows,string $day,string $lane,string $mode,
        RequestBudget $budget,RunMetrics $metrics,JsonlLogger $log,callable $reconcile,callable $gate,
        callable $now,array $policy,int $batch,?array &$continuation=null,?ServiceObserver $observer=null): array
    {
        $s=$store->load(); $s=Checkpoint::beginDay($s,$day);
        $s=$store->save($s,$s['revision']);
        $metrics->setEligible(count($rows));
        $processed=$continuation['processed']??0; $stop=null; $abortGroup=false;
        [$queue,$newRows]=self::workQueue($s,$rows,$now(),$batch,$continuation['seen']??[],$continuation['retries']??0);
        $retryBudget=$continuation['retry_budget']??max(1,intdiv($budget->remaining(),2));
        if ($continuation!==null) $continuation['retry_budget']=$retryBudget;
        foreach ($queue as [$row,$retry]) {
            // With a fresh scan backlog, do not spend the entire lane on
            // repeated review cases. The first retry may need its full budget.
            if ($retry && $newRows && $processed>0 && $budget->used()>=$retryBudget) continue;
            if ($processed >= $batch) { $stop='batch_limit'; break; }
            if ($budget->remaining()===0) { $stop='budget_exhausted'; break; }
            $g=$gate();
            if ($g['decision']!=='ready') {
                $stop=$g['decision']; $abortGroup=true;
                self::recordGate($metrics,$log,$g); break;
            }
            $id=(int)$row['id']; $key=identityKey($s['project_id'],$id);
            $retryAt=$now()+$policy['retry_seconds'];
            $s=$retry ? Checkpoint::defer($s,$id,'in_progress',$retryAt) : Checkpoint::record($s,$row,'pending','in_progress',$retryAt);
            $s=$store->save($s,$s['revision']);
            if ($retry) $metrics->increment('retries_attempted');
            try { $result=$reconcile($row); }
            catch (\Throwable $e) { throw new RunnerEngineFailure('engine_interrupted',0,$e); }
            ++$processed;
            if ($continuation!==null) { $continuation['processed']=$processed;$continuation['seen'][$key]=true;if ($retry) ++$continuation['retries']; }
            if (strpos($lane,'stage_')===0) $metrics->recordStageResult($result); else $metrics->recordTerminalResult($result);
            $decision=$result['decision'];
            $complete=(in_array($decision,['already_aligned','changed'],true)&&$result['fully_synced']) ||
                ($decision==='dry_run_planned'&&$mode==='dry_run') || $decision==='protected_status';
            $reason=$result['stop_reason']??$result['reason']??$decision;
            // Only fixed engine codes, never API messages. Retry uncertain writes
            // from a fresh source and fresh destination read on another run.
            if ($complete) {
                $s=Checkpoint::resolvePending($s,$id);
                if ($retry) $metrics->increment('pending_resolved');
            } else {
                if (!is_string($reason)||!preg_match('/^[a-z][a-z0-9_]{0,79}$/D',$reason)) $reason='pending';
                $review=in_array($decision,['identity_conflict','ambiguous_contact','ambiguous_opportunity','identity_review_required','no_identifiers','unmapped_stage','invalid_response','contact_not_found','opportunity_not_found'],true) || !empty($result['blocked']);
                $s['pending'][$key]['reason']=$reason;
                $delay=$policy[$review?'review_retry_seconds':'retry_seconds'];
                // Repeated unresolved review cases back off; resource deferrals
                // should be eligible again promptly. No terminal retry limit.
                if ($review) $delay=min(86400,$delay*(1 << min(4,$s['pending'][$key]['attempts']-1)));
                $s['pending'][$key]['retry_at']=$now()+$delay;
                if (!$retry) $metrics->increment('pending_added');
            }
            // Persist before logging and before releasing priority resources.
            $s=$store->save($s,$s['revision']);
            // Only credit a result after its final checkpoint is durable.
            if ($observer!==null) $observer->recordCommitted($result);
            $log->decision($id,$decision,$result['http']??null,$result);
            $uncertain=false;
            foreach ($result['results'] as $write) if ($write['decision']==='verification_required'||$write['reason']==='write_verification_required') $uncertain=true;
            if ($uncertain) { $stop='write_error'; $abortGroup=true; break; }
            if (in_array($reason,['priority_yield','shared_budget_exhausted','cooldown_required','deadline','coordination_error','day_changed','rate_limit'],true)||in_array($result['http']??null,[401,403,429],true)) {
                $stop=$reason==='coordination_error'?'coordination_error':($reason==='rate_limit'||($result['http']??null)===429?'rate_limited':(in_array($result['http']??null,[401,403],true)?'lookup_error':$reason));
                $abortGroup=true; break;
            }
            if ($reason==='budget_exhausted') { $stop='budget_exhausted'; break; }
        }
        // Complete at most ONE scan per invocation. Do not endlessly re-scan
        // today's rows just because the current batch had spare capacity.
        if (!$abortGroup && !Checkpoint::candidates($s,$rows) && $s['cursor']!==null && $stop!=='budget_exhausted') {
            $s=Checkpoint::finishPass($s,$rows); $s=$store->save($s,$s['revision']);
            $metrics->increment('cycles_completed');
            // Full cycle duration may span invocations; do not claim this run's
            // elapsed time as cycle duration. Leave that measurement unknown.
            $stop='cycle_complete';
        }
        $metrics->setPending(count($s['pending']));
        return ['stop_reason'=>$stop??($s['pending']?'pending_only':'no_eligible_records'),'abort_group'=>$abortGroup];
    }
    public static function recordGate(RunMetrics $metrics,JsonlLogger $log,array $g): void
    {
        $map=['priority_yield'=>'priority_yields','shared_budget_exhausted'=>'shared_budget_deferrals','cooldown_required'=>'cooldown_deferrals','deadline'=>'deadline_deferrals','coordination_error'=>'coordination_errors','day_changed'=>'day_change_deferrals'];
        if (isset($map[$g['decision']])) $metrics->increment($map[$g['decision']]);
        if ($g['decision']==='priority_yield') {
            if (is_string($g['adaptive_reason']??null)) $log->adaptivePriorityYield($g['yield_to']??null,$g['adaptive_reason']);
            elseif (isset($g['yield_to'])) $log->priorityYield($g['yield_to']);
        }
    }
}
