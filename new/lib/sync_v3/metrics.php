<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/request_budget.php';
require_once __DIR__ . '/api_resource_metrics.php';

// One metrics object per lane invocation. No API, disk or persistent state writes.
final class RunMetrics
{
    public const COUNTERS = [
        'records_processed', 'already_aligned', 'changes_detected', 'changes_applied',
        'writes_succeeded', 'writes_failed', 'identity_conflicts', 'lookup_errors',
        'rate_limit_events', 'priority_yields', 'retries_attempted', 'pending_added',
        'pending_resolved', 'cycles_completed', 'records_deferred', 'dry_run_planned',
        'owner_checks','owners_verifiable','owners_aligned','owner_divergences','owner_source_mismatches',
        'contact_owner_updates','opportunity_owner_updates','owner_integrity_restored','owner_integrity_pending',
        'owner_unverifiable','owner_mapping_missing',
        'shared_budget_deferrals','cooldown_deferrals','deadline_deferrals','coordination_errors',
        'pending_transferred_in','pending_transferred_out','pending_unclassified','day_change_deferrals',
    ];
    private string $mode;
    private int $budget;
    private int $used = 0;
    private ApiResourceMetrics $apiResources;
    private array $counts;
    private $clock;
    private int $started;
    private ?array $fetch = null;
    private ?int $eligible = null;
    private ?int $pending = null;
    private ?int $oldestPending = null;
    private ?int $cycleDuration = null;
    private int $latencyCount = 0;
    private int $latencySum = 0;
    private ?int $latencyMax = null;

    public function __construct(string $mode, int $budget, ?callable $clock = null)
    {
        if (!in_array($mode,['dry_run','productive'],true) || $budget < 0) throw new \InvalidArgumentException('invalid_metrics_scope');
        $this->mode = $mode; $this->budget = $budget;
        $this->counts = array_fill_keys(self::COUNTERS,0);
        $this->apiResources = new ApiResourceMetrics();
        $this->clock = $clock ?? static function(): int { return (int)hrtime(true); };
        $this->started = ($this->clock)();
    }
    public function mode(): string { return $this->mode; }
    public function increment(string $name, int $amount = 1): void
    {
        if (!array_key_exists($name,$this->counts) || $amount < 1) throw new \InvalidArgumentException('invalid_metric_counter');
        if ($this->mode === 'dry_run' && in_array($name,['changes_applied','writes_succeeded','writes_failed','contact_owner_updates','opportunity_owner_updates','owner_integrity_restored'],true)) throw new \LogicException('dry_run_write_metric');
        if ($this->mode === 'productive' && $name === 'dry_run_planned') throw new \LogicException('productive_dry_run_metric');
        if ($amount > PHP_INT_MAX - $this->counts[$name]) throw new \OverflowException('metric_overflow');
        $this->counts[$name] += $amount;
    }
    // Shared counters for both engines; count records independently of HTTP writes.
    private function recordEngineResult(array $r): void
    {
        $this->increment('records_processed');
        if ($r['decision']==='already_aligned') $this->increment('already_aligned');
        if ($r['operations_planned']>0) $this->increment('changes_detected');
        if ($r['decision']==='changed' && $r['fully_synced']) $this->increment('changes_applied');
        if ($r['operations_simulated']>0) $this->increment('dry_run_planned');
        foreach (['writes_succeeded','writes_failed'] as $counter) if ($r[$counter]>0) $this->increment($counter,$r[$counter]);
        if ($r['decision']==='identity_conflict') $this->increment('identity_conflicts');
        if (in_array($r['decision'],['lookup_error','invalid_response'],true)) $this->increment('lookup_errors');
        if (($r['http']??null)===429) $this->increment('rate_limit_events');
        $stop=$r['stop_reason']??$r['reason']??null;
        if ($stop==='priority_yield') $this->increment('priority_yields');
        $coordCounters=['shared_budget_exhausted'=>'shared_budget_deferrals','cooldown_required'=>'cooldown_deferrals','deadline'=>'deadline_deferrals','coordination_error'=>'coordination_errors','day_changed'=>'day_change_deferrals'];
        if (isset($coordCounters[$stop])) $this->increment($coordCounters[$stop]);
        if (!in_array($r['decision'],['already_aligned','changed','dry_run_planned','protected_status'],true)) $this->increment('records_deferred');
    }
    public function recordTerminalResult(array $r): void
    {
        $this->recordEngineResult($r);
    }
    // Owner score uses pre-write observations; restored integrity is counted
    // separately only after a fresh confirmation.
    public function recordStageResult(array $r): void
    {
        $this->recordEngineResult($r);
        if (!$r['owner_checked']) return;
        $this->increment('owner_checks');
        if ($r['owner_mapping_missing']) $this->increment('owner_mapping_missing');
        elseif ($r['owner_integrity_before']===null) $this->increment('owner_unverifiable');
        else {
            $this->increment('owners_verifiable');
            $this->increment($r['owner_integrity_before']?'owners_aligned':'owner_source_mismatches');
        }
        if ($r['owner_pair_divergent']===true) $this->increment('owner_divergences');
        foreach ($r['results'] as $write) {
            if ($write['decision']!=='acknowledged') continue;
            if ($write['action']==='contact_owner') $this->increment('contact_owner_updates');
            if ($write['action']==='opportunity_owner') $this->increment('opportunity_owner_updates');
        }
        if ($r['owner_integrity_before']!==true && $r['owner_integrity_after']===true && $this->mode==='productive') $this->increment('owner_integrity_restored');
        if ($r['owner_integrity_after']!==true) $this->increment('owner_integrity_pending');
    }
    // Reuse fetch_id for both lanes consuming the same CAPISoft GET. Aggregators
    // must deduplicate by fetch_id, not add repeated fetch metrics across lanes.
    public function setFetch(string $fetchId, int $records, int $elapsedMs, int $bytes): void
    {
        if ($this->fetch !== null) throw new \LogicException('fetch_already_recorded');
        if (!preg_match('/^[a-f0-9]{32}$/D',$fetchId) || min($records,$elapsedMs,$bytes) < 0) throw new \InvalidArgumentException('invalid_fetch_metrics');
        $this->fetch = ['capisoft_fetch_id'=>$fetchId,'capisoft_records'=>$records,'capisoft_fetch_ms'=>$elapsedMs,'capisoft_bytes'=>$bytes];
    }
    public function setEligible(int $count): void
    {
        if ($count < 0) throw new \InvalidArgumentException('invalid_eligible_count');
        $this->eligible = $count;
    }
    // Capture the actual instance counter (includes attempted HTTP calls that fail).
    public function captureBudget(RequestBudget $budget): void
    {
        if ($budget->used() + $budget->remaining() !== $this->budget || $budget->used() < $this->used) throw new \InvalidArgumentException('invalid_budget_metrics');
        $this->used = $budget->used();
    }
    public function captureApiResources(ApiResourceMetrics $resources):void
    { $this->apiResources=clone $resources; }
    // Age is optional until the checkpoint stores a trustworthy first-pending timestamp.
    public function setPending(int $count, ?int $oldestAgeSeconds = null): void
    {
        if ($count < 0 || ($oldestAgeSeconds !== null && ($oldestAgeSeconds < 0 || $count === 0))) throw new \InvalidArgumentException('invalid_pending_metrics');
        $this->pending = $count; $this->oldestPending = $oldestAgeSeconds;
    }
    public function clearPendingMeasurement(): void
    { $this->pending=null; $this->oldestPending=null; }
    public function setCycleDuration(int $milliseconds): void
    {
        if ($milliseconds < 0) throw new \InvalidArgumentException('invalid_cycle_duration');
        $this->cycleDuration = $milliseconds;
    }
    // Caller must provide measured first-observed difference -> confirmed GHL sync.
    // Not CAPISoft modification -> GHL latency. Never count simulated writes.
    public function observeSyncLatency(int $milliseconds): void
    {
        if ($this->mode !== 'productive' || $milliseconds < 0) throw new \InvalidArgumentException('invalid_sync_latency');
        if ($milliseconds > PHP_INT_MAX - $this->latencySum || $this->latencyCount === PHP_INT_MAX) throw new \OverflowException('metric_overflow');
        ++$this->latencyCount; $this->latencySum += $milliseconds;
        $this->latencyMax = max($this->latencyMax ?? 0,$milliseconds);
    }
    public function summary(): array
    {
        $elapsed = ($this->clock)() - $this->started;
        if ($elapsed < 0) throw new \RuntimeException('metrics_clock_regressed');
        if ($this->counts['changes_applied'] > $this->counts['changes_detected'] ||
            $this->counts['already_aligned'] + $this->counts['changes_applied'] > $this->counts['records_processed']) throw new \LogicException('inconsistent_record_metrics');
        return ['runtime_ms'=>(int)floor($elapsed / 1000000)] +
            ($this->fetch ?? ['capisoft_fetch_id'=>null,'capisoft_records'=>null,'capisoft_fetch_ms'=>null,'capisoft_bytes'=>null]) +
            ['eligible_records'=>$this->eligible] + $this->counts + [
                'ghl_requests'=>$this->used,'ghl_budget'=>$this->budget,
                'ghl_budget_utilization_pct'=>$this->budget > 0 ? round(100 * $this->used / $this->budget,2) : null,
                'ghl_requests_per_record'=>$this->counts['records_processed'] > 0 ? round($this->used / $this->counts['records_processed'],4) : null,
                'pending_records'=>$this->pending,'oldest_pending_age_seconds'=>$this->oldestPending,
                'cycle_duration_ms'=>$this->cycleDuration,
                'first_seen_to_synced_samples'=>$this->latencyCount,
                'first_seen_to_synced_sum_ms'=>$this->latencySum,
                'first_seen_to_synced_avg_ms'=>$this->latencyCount > 0 ? round($this->latencySum / $this->latencyCount,2) : null,
                'first_seen_to_synced_max_ms'=>$this->latencyMax,
            ] + $this->apiResources->summary();
    }
}
