<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/identity_resolver.php';

// One state document per project, execution mode and responsibility.
// Cursor, pending and revision must be committed in the same atomic write.
final class Checkpoint
{
    public const LANES = ['stage_daily', 'terminal_daily', 'stage_historical', 'terminal_historical'];
    public static function initial(int $projectId, string $lane, string $mode): array
    {
        if ($projectId < 1 || !in_array($lane,self::LANES,true) || !in_array($mode,['dry_run','productive'],true)) throw new \InvalidArgumentException('invalid_checkpoint_scope');
        return ['schema'=>1,'project_id'=>$projectId,'lane'=>$lane,'mode'=>$mode,'revision'=>0,'day'=>null,'cycle'=>0,'cursor'=>null,'pending'=>[]];
    }
    public static function isDate($value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return false;
        return checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4));
    }
    private static function isTimestamp($value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D',$value) === 1 && self::isDate(substr($value,0,10));
    }
    public static function validate(array $s, int $projectId, string $lane, string $mode): void
    {
        $base = self::initial($projectId,$lane,$mode);
        if (array_diff_key($base,$s) || array_diff_key($s,$base)) throw new \RuntimeException('invalid_checkpoint_fields');
        foreach (['schema','project_id','lane','mode'] as $k) if ($s[$k] !== $base[$k]) throw new \RuntimeException('invalid_checkpoint_scope');
        foreach (['revision','cycle'] as $k) if (!is_int($s[$k]) || $s[$k] < 0) throw new \RuntimeException('invalid_checkpoint_counter');
        if ($s['day'] !== null && !self::isDate($s['day'])) throw new \RuntimeException('invalid_checkpoint_day');
        if ($s['cursor'] !== null) {
            if (!is_array($s['cursor']) || array_diff_key($s['cursor'],['created_at'=>1,'id'=>1]) || !self::isTimestamp($s['cursor']['created_at'] ?? null) || !is_int($s['cursor']['id'] ?? null) || $s['cursor']['id'] < 1) throw new \RuntimeException('invalid_checkpoint_cursor');
        }
        if (!is_array($s['pending'])) throw new \RuntimeException('invalid_checkpoint_pending');
        foreach ($s['pending'] as $key => $p) {
            if (!is_array($p) || array_diff_key($p,['id'=>1,'reason'=>1,'attempts'=>1,'retry_at'=>1]) || !is_int($p['id'] ?? null) || $key !== identityKey($projectId,$p['id']) || !is_string($p['reason'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,79}$/D',$p['reason']) || !is_int($p['attempts'] ?? null) || $p['attempts'] < 1 || !is_int($p['retry_at'] ?? null) || $p['retry_at'] < 0) throw new \RuntimeException('invalid_pending_entry');
        }
    }
    public static function beginDay(array $s, string $today): array
    {
        if (!self::isDate($today)) throw new \InvalidArgumentException('invalid_day');
        if ($s['day'] !== null && $today < $s['day']) throw new \RuntimeException('checkpoint_clock_regressed');
        if ($s['day'] !== $today) {
            if (substr($s['lane'],-6) === '_daily') $s['cursor'] = null;
            // Historical cursor is NOT reset. Pending entries remain durable in both lanes.
            $s['day'] = $today;
        }
        return $s;
    }
    private static function tuple(array $s,array $row): array
    {
        if ((int)($row['proyecto_id'] ?? 0) !== $s['project_id']) throw new \InvalidArgumentException('unexpected_checkpoint_project');
        identityKey($s['project_id'],$row['id'] ?? null);
        if (!self::isTimestamp($row['created_at'] ?? null)) throw new \InvalidArgumentException('invalid_checkpoint_date');
        $date = substr($row['created_at'],0,10);
        $daily = substr($s['lane'],-6) === '_daily';
        if ($s['day'] === null || ($daily ? $date !== $s['day'] : $date >= $s['day'])) throw new \InvalidArgumentException('unexpected_checkpoint_day');
        return ['created_at'=>$row['created_at'],'id'=>(int)$row['id']];
    }
    private static function compare(array $a,array $b): int
    {
        return strcmp($a['created_at'],$b['created_at']) ?: ($a['id'] <=> $b['id']);
    }
    // Keyset traversal, not positional index. New candidates above the cursor enter next pass.
    public static function candidates(array $s,array $rows): array
    {
        $out = []; $seen = [];
        foreach ($rows as $row) {
            $tuple = self::tuple($s,$row);
            $key = identityKey($s['project_id'],$tuple['id']);
            if (isset($seen[$key])) throw new \InvalidArgumentException('duplicate_checkpoint_candidate');
            $seen[$key] = true;
            if (isset($s['pending'][$key])) continue;
            if ($s['cursor'] === null || self::compare($tuple,$s['cursor']) < 0) $out[] = $row;
        }
        usort($out,static function($a,$b) { return strcmp($b['created_at'],$a['created_at']) ?: ((int)$b['id'] <=> (int)$a['id']); });
        return $out;
    }
    // Caller passes the FIRST eligible row from candidates(). No HTTP is performed here.
    // Only success or a durable retry record may advance the cursor.
    public static function record(array $s,array $row,string $decision,?string $reason=null,int $retryAt=0): array
    {
        $tuple = self::tuple($s,$row);
        $key = identityKey($s['project_id'],$tuple['id']);
        if (isset($s['pending'][$key]) || ($s['cursor'] !== null && self::compare($tuple,$s['cursor']) >= 0)) throw new \LogicException('checkpoint_out_of_order');
        if ($decision === 'pause') return $s;
        if ($decision === 'pending') $s = self::defer($s,$tuple['id'],$reason ?? '',$retryAt);
        elseif ($decision !== 'completed') throw new \InvalidArgumentException('unknown_checkpoint_decision');
        $s['cursor'] = $tuple;
        return $s;
    }
    // Only IDs and operational metadata; no response bodies or PII.
    public static function defer(array $s,int $id,string $reason,int $retryAt): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,79}$/D',$reason) || $retryAt < 0) throw new \InvalidArgumentException('invalid_pending_reason');
        $key = identityKey($s['project_id'],$id);
        $s['pending'][$key] = ['id'=>$id,'reason'=>$reason,'attempts'=>($s['pending'][$key]['attempts'] ?? 0)+1,'retry_at'=>$retryAt];
        return $s;
    }
    public static function due(array $s,int $now,int $limit): array
    {
        if ($now < 0 || $limit < 1) throw new \InvalidArgumentException('invalid_retry_window');
        $p = array_filter($s['pending'],static function($p) use ($now) { return $p['retry_at'] <= $now; });
        uasort($p,static function($a,$b) { return $a['retry_at'] <=> $b['retry_at'] ?: $a['id'] <=> $b['id']; });
        return array_slice($p,0,$limit,true);
    }
    public static function resolvePending(array $s,int $id): array
    {
        $key = identityKey($s['project_id'],$id);
        if (!isset($s['pending'][$key])) throw new \LogicException('pending_not_found');
        unset($s['pending'][$key]); return $s;
    }
    public static function finishPass(array $s,array $rows): array
    {
        if (self::candidates($s,$rows)) throw new \LogicException('pass_not_finished');
        // A completed scan is NOT proof all writes succeeded; pending remains independent.
        ++$s['cycle']; $s['cursor'] = null; return $s;
    }
}
