<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/checkpoint.php';
require_once __DIR__ . '/metrics.php';
require_once __DIR__ . '/diagnostics.php';

// Fixed schemas only: no arbitrary context, API bodies, email, phone or secrets.
// Root must be pre-created in private storage (outside the document root).
final class JsonlLogger
{
    private const DECISIONS = [
        'resolved','contact_not_found','opportunity_not_found','ambiguous_contact',
        'ambiguous_opportunity','identity_conflict','invalid_response','lookup_error',
        'budget_exhausted','rate_limited','no_identifiers','identity_review_required',
        'already_aligned','changed','dry_run_planned','pending','skipped','write_error',
        'protected_status','unmapped_stage','unmapped_owner','destination_conflict',
        'partially_applied','verification_required',
    ];
    private const STOP_REASONS = [
        'cycle_complete','batch_limit','budget_exhausted','rate_limited','priority_yield','snapshot_yield',
        'lock_busy','no_eligible_records','pending_only','capisoft_error','storage_error',
        'lookup_error','write_error','unexpected_error','day_changed','deadline','completed',
        'shared_budget_exhausted','cooldown_required','coordination_error',
    ];
    private const ERROR_CODES = [
        'capisoft_error','lookup_error','invalid_response','rate_limited','write_error',
        'storage_error','configuration_error','unexpected_error','identity_conflict',
        'destination_conflict','lock_error','checkpoint_error','http_error','transport_error',
        'invalid_json','invalid_capisoft_envelope','budget_exhausted','cooldown_required',
        'shared_budget_exhausted','coordination_error','deadline',
    ];
    private string $dir;
    private int $projectId;
    private string $lane;
    private string $mode;
    private string $level;
    private int $priority;
    private string $runId;
    private $clock;
    private bool $started = false;
    private bool $ended = false;

    public function __construct(string $root, int $projectId, string $lane, string $mode, string $level = 'normal', ?callable $clock = null)
    {
        Checkpoint::initial($projectId,$lane,$mode);
        if (!in_array($level,['normal','debug'],true)) throw new \InvalidArgumentException('invalid_log_level');
        if (trim($root) === '' || !is_dir($root)) throw new \InvalidArgumentException('log_root_must_exist');
        $dir = rtrim($root,'/\\') . DIRECTORY_SEPARATOR . $mode . DIRECTORY_SEPARATOR . 'project-' . $projectId;
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('log_mkdir_failed');
        $this->dir = $dir; $this->projectId = $projectId; $this->lane = $lane; $this->mode = $mode;
        $this->level = $level; $this->priority = (int)array_search($lane,Checkpoint::LANES,true) + 1;
        $this->runId = bin2hex(random_bytes(16));
        $this->clock = $clock ?? static function(): \DateTimeImmutable { return new \DateTimeImmutable('now',new \DateTimeZone('UTC')); };
    }
    public function runId(): string { return $this->runId; }
    private function active(): void
    {
        if (!$this->started || $this->ended) throw new \LogicException('log_run_not_active');
    }
    private static function code(string $value, array $allowed): void
    {
        if (!in_array($value,$allowed,true)) throw new \InvalidArgumentException('invalid_log_code');
    }
    private static function validateIds(?int $id, ?int $http): void
    {
        if (($id !== null && $id < 1) || ($http !== null && $http !== 0 && ($http < 100 || $http > 599))) throw new \InvalidArgumentException('invalid_log_metadata');
    }
    private function emit(string $event,string $level,array $fields): void
    {
        $now = ($this->clock)()->setTimezone(new \DateTimeZone('UTC'));
        $entry = ['schema'=>1,'ts'=>$now->format('Y-m-d\TH:i:s.v\Z'),'event'=>$event,'level'=>$level,
            'run_id'=>$this->runId,'project_id'=>$this->projectId,'lane'=>$this->lane,'priority'=>$this->priority,'mode'=>$this->mode] + $fields;
        $line = json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES) . "\n";
        $path = $this->dir . DIRECTORY_SEPARATOR . $this->lane . '-' . $now->format('Y-m-d') . '.jsonl';
        // No truncation on open. Lock before seeking or appending, including across processes.
        $fp = @fopen($path,'c+b');
        if ($fp === false) throw new \RuntimeException('log_open_failed');
        try {
            if (!flock($fp,LOCK_EX)) throw new \RuntimeException('log_lock_failed');
            if (DIRECTORY_SEPARATOR !== '\\' && !@chmod($path,0600)) throw new \RuntimeException('log_permissions_failed');
            if (fseek($fp,0,SEEK_END) !== 0 || ($offset = ftell($fp)) === false) throw new \RuntimeException('log_seek_failed');
            // A crash can leave a partial line. Fail visibly rather than append corrupt JSONL.
            if ($offset > 0) {
                if (fseek($fp,-1,SEEK_END) !== 0 || fread($fp,1) !== "\n" || fseek($fp,0,SEEK_END) !== 0) throw new \RuntimeException('log_incomplete_tail');
            }
            try {
                $written = 0; $length = strlen($line);
                while ($written < $length) {
                    $n = fwrite($fp,substr($line,$written));
                    if ($n === false || $n === 0) throw new \RuntimeException('log_write_failed');
                    $written += $n;
                }
                if (!fflush($fp)) throw new \RuntimeException('log_flush_failed');
            } catch (\Throwable $e) {
                if (!ftruncate($fp,$offset) || !fflush($fp)) throw new \RuntimeException('log_rollback_failed',0,$e);
                throw $e;
            }
        } finally { flock($fp,LOCK_UN); fclose($fp); }
    }
    public function start(): void
    {
        if ($this->started) throw new \LogicException('log_run_already_started');
        $this->emit('RUN_START','info',[]); $this->started = true;
    }
    public function decision(int $id,string $decision,?int $http = null,?array $result = null): void
    {
        $this->active(); self::validateIds($id,$http); self::code($decision,self::DECISIONS);
        $routine = in_array($decision,['resolved','already_aligned'],true);
        if ($routine && $this->level !== 'debug') return;
        $fields=['capisoft_id'=>$id,'decision'=>$decision,'http'=>$http];
        if ($result!==null) $fields['diagnostic']=DiagnosticContext::recordContext($result);
        $this->emit('RECORD_DECISION',$routine ? 'debug' : 'info',$fields);
    }
    public function error(string $code,?int $id = null,?int $http = null,?array $diagnostic = null): void
    {
        $this->active(); self::validateIds($id,$http); self::code($code,self::ERROR_CODES);
        $fields=['code'=>$code,'capisoft_id'=>$id,'http'=>$http];
        if ($diagnostic!==null) $fields['diagnostic']=DiagnosticContext::sanitizeException($diagnostic);
        $this->emit('RUN_ERROR','error',$fields);
    }
    public function priorityYield(int $toPriority): void
    {
        $this->active();
        if ($toPriority < 1 || $toPriority >= $this->priority) throw new \InvalidArgumentException('invalid_yield_priority');
        $this->emit('PRIORITY_YIELD','info',['to_priority'=>$toPriority]);
    }
    // Adaptive arbitration compares effective priorities and can yield to a
    // peer or a protected lane. Keep the legacy contract strict.
    public function adaptivePriorityYield(?int $target,string $reason): void
    {
        $this->active();
        $context=DiagnosticContext::yieldContext($this->priority,$target,true);
        if ($context['diagnostic_code']!=='yield_context_valid') throw new \InvalidArgumentException('invalid_yield_priority');
        $this->emit('PRIORITY_YIELD','info',['to_priority'=>$target,'priority_basis'=>'effective',
            'adaptive_reason'=>DiagnosticContext::safeCode($reason)??'unclassified_reason','diagnostic'=>$context]);
    }
    public function end(RunMetrics $metrics,string $stopReason): void
    {
        $this->active(); self::code($stopReason,self::STOP_REASONS);
        if ($metrics->mode() !== $this->mode) throw new \InvalidArgumentException('log_metrics_mode_mismatch');
        $this->emit('RUN_END','info',['stop_reason'=>$stopReason] + $metrics->summary());
        $this->ended = true;
    }
}
