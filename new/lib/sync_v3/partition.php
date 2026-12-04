<?php
declare(strict_types=1);
namespace SyncV3;

// Strict numeric source IDs: avoid PHP coercions such as "241x" -> 241.
function sourcePositiveId($value): ?int
{
    if (!is_int($value)&&!is_string($value)) return null;
    $s=(string)$value;
    return preg_match('/^[1-9][0-9]*$/D',$s)===1&&(string)(int)$s===$s?(int)$s:null;
}

// Pure classification: no API calls, state mutations or disk writes.
function partition(array $rows, array $config, \DateTimeImmutable $now): array
{
    $today = $now->setTimezone(new \DateTimeZone($config['timezone']))->format('Y-m-d');
    $groups = ['stage_daily' => [], 'terminal_daily' => [], 'stage_historical' => [], 'terminal_historical' => []];
    $stats = ['total' => count($rows), 'outside_since_date' => 0, 'invalid_created_at' => 0,
        'future_date' => 0, 'unexpected_project' => 0, 'unmapped_stage' => 0,
        'invalid_id' => 0, 'duplicate_id_rows' => 0, 'within_since_date' => 0,
        'updated_at_present' => 0, 'duplicate_claves' => 0];
    $ids = []; $keys = [];
    foreach ($rows as $row) {
        if (array_key_exists('updated_at', $row)) ++$stats['updated_at_present'];
        if (sourcePositiveId($row['proyecto_id'] ?? null) !== $config['project_id']) continue;
        $id = sourcePositiveId($row['id'] ?? null);
        $key = is_scalar($row['clave']??null)?(string)$row['clave']:'';
        if ($id !== null) $ids[$id] = ($ids[$id] ?? 0) + 1;
        if ($key !== '') $keys[$key] = ($keys[$key] ?? 0) + 1;
    }
    $stats['duplicate_claves'] = count(array_filter($keys, static function ($n) { return $n > 1; }));
    foreach ($rows as $row) {
        if (sourcePositiveId($row['proyecto_id'] ?? null) !== $config['project_id']) { ++$stats['unexpected_project']; continue; }
        $raw = $row['created_at'] ?? null;
        if (!is_string($raw) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $raw)) { ++$stats['invalid_created_at']; continue; }
        // Literal CAPISoft date; timezone of source still to be verified.
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new \DateTimeZone($config['timezone']));
        if ($dt === false || $dt->format('Y-m-d H:i:s') !== $raw) { ++$stats['invalid_created_at']; continue; }
        $date = substr($raw, 0, 10);
        if ($date < $config['since_date']) { ++$stats['outside_since_date']; continue; }
        if ($date > $today) { ++$stats['future_date']; continue; }
        ++$stats['within_since_date'];
        $id = sourcePositiveId($row['id'] ?? null);
        if ($id === null) { ++$stats['invalid_id']; continue; }
        if ($ids[$id] !== 1) { ++$stats['duplicate_id_rows']; continue; }
        $stage = sourcePositiveId($row['etapa_id'] ?? null);
        $type = $stage===null?null:(isset($config['stage_map'][$stage]) ? 'stage' : (isset($config['terminal_map'][$stage]) ? 'terminal' : null));
        if ($type === null) { ++$stats['unmapped_stage']; continue; }
        $groups[$type . ($date === $today ? '_daily' : '_historical')][] = $row;
    }
    foreach ($groups as &$group) {
        usort($group, static function ($a, $b) {
            return strcmp($b['created_at'], $a['created_at']) ?: ((int)$b['id'] <=> (int)$a['id']);
        });
    }
    unset($group);
    return ['today' => $today, 'stats' => $stats, 'groups' => $groups];
}
