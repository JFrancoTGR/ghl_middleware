<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/service_aging.php';

// C5: strictly read-only. Do not instantiate ServiceMemoryStore: its constructor
// creates directories and load() creates/chmods the sidecar. Reuse its schema
// validator and take only a non-blocking shared lock on an existing sidecar.
final class ServiceMemoryAudit
{
    public const STATES=['present','missing','lock_busy','invalid_state','storage_error','newer_than_snapshot'];
    public const DEMAND=['runnable','idle','unknown','stale'];
    public const AGE_FIELDS=['service_age_seconds','demand_age_seconds','unserved_demand_seconds',
        'observation_age_seconds','demand_freshness_seconds'];

    private static function root(string $root):string
    {
        $path=realpath($root);
        if ($root===''||$path===false||!is_dir($path)||!self::searchable($path)) throw new \InvalidArgumentException('audit_invalid_root');
        $norm=static function(string $p):string{return strtolower(rtrim(str_replace('\\','/',$p),'/'));};
        $r=$norm($path);$forbidden=[dirname(__DIR__,3)];
        if (!empty($_SERVER['DOCUMENT_ROOT'])&&realpath($_SERVER['DOCUMENT_ROOT'])!==false) $forbidden[]=realpath($_SERVER['DOCUMENT_ROOT']);
        foreach ($forbidden as $base) if ($r===$norm($base)||strpos($r,$norm($base).'/')===0) throw new \InvalidArgumentException('audit_public_root');
        if (preg_match('~/(?:public_html|htdocs|httpdocs|wwwroot)(?:/|$)~i',$r)) throw new \InvalidArgumentException('audit_public_root');
        if (DIRECTORY_SEPARATOR!=='\\'&&((fileperms($path)&0077)!==0)) throw new \InvalidArgumentException('audit_root_permissions');
        return $path;
    }

    private static function searchable(string $dir):bool
    { return is_readable($dir)&&(DIRECTORY_SEPARATOR==='\\'||is_executable($dir)); }

    private static function read(string $root,string $location,int $project,string $lane,string $mode):array
    {
        $initial=ServiceMemory::initial($location,$project,$lane,$mode);
        $dir=$root;
        foreach (['service-memory','location-'.$initial['location_hash'],$mode,'project-'.$project] as $part) {
            $dir.=DIRECTORY_SEPARATOR.$part;
            clearstatcache(true,$dir);
            if (is_link($dir)) return ['storage_error',null];
            if (!file_exists($dir)) return [self::searchable(dirname($dir))?'missing':'storage_error',null];
            if (!is_dir($dir)||!self::searchable($dir)) return ['storage_error',null];
        }
        $path=$dir.DIRECTORY_SEPARATOR.$lane.'.json';$lock=$path.'.lock';
        clearstatcache(true,$lock);clearstatcache(true,$path);
        if (is_link($lock)||is_link($path)) return ['storage_error',null];
        if (!file_exists($lock)) {
            // No sidecar and no state: no committed observation at this read.
            // Existing state without its stable lock is an integrity fault.
            return [file_exists($path)?'storage_error':'missing',null];
        }
        if (!is_file($lock)) return ['storage_error',null];
        $fp=@fopen($lock,'rb');
        if ($fp===false) return ['storage_error',null];
        try {
            $blocked=0;
            if (!flock($fp,LOCK_SH|LOCK_NB,$blocked)) return [$blocked===1?'lock_busy':'storage_error',null];
            try {
                clearstatcache(true,$path);
                if (is_link($path)) return ['storage_error',null];
                if (!file_exists($path)) return ['missing',null];
                if (!is_file($path)) return ['storage_error',null];
                $raw=@file_get_contents($path,false,null,0,65537);
                if ($raw===false) return ['storage_error',null];
                if (strlen($raw)>65536) return ['invalid_state',null];
                try {
                    $s=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
                    if (!is_array($s)) return ['invalid_state',null];
                    $s=ServiceMemory::upgrade($s,$location,$project,$lane,$mode);
                    if ($s['revision']===0) return ['invalid_state',null];
                    return ['present',$s];
                } catch (\Throwable $ignored) { return ['invalid_state',null]; }
            } finally { flock($fp,LOCK_UN); }
        } finally { fclose($fp); }
    }

    // D5b.2: single-scope committed read for the scheduler's observer. The
    // same private-root, bounded-read and stable-sidecar rules apply as C5.
    // No directory, lock, state or revision is created or modified here.
    public static function readScope(string $root,string $location,int $project,string $lane,string $mode):array
    {
        [$status,$state]=self::read(self::root($root),$location,$project,$lane,$mode);
        return ['status'=>$status,'state'=>$state];
    }

    // One reference time for all rows; not a location-wide atomic snapshot.
    // If a writer commits newer evidence during the scan, do not invent ages.
    public static function collect(string $root,array $projects,string $mode,int $now):array
    {
        $root=self::root($root);
        if ($now<1||!in_array($mode,ServiceMemory::MODES,true)||!$projects) throw new \InvalidArgumentException('audit_invalid_scope');
        $ids=[];$rows=[];$states=array_fill_keys(self::STATES,0);$demand=array_fill_keys(self::DEMAND,0);
        $waiting=0;$awaiting=0;$neverServed=0;$maxWait=null;
        foreach ($projects as $p) {
            if (!is_array($p)||!is_int($p['id']??null)||isset($ids[$p['id']])||!is_string($p['location']??null)||
                !is_string($p['name']??null)||!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$p['name'])) throw new \InvalidArgumentException('audit_invalid_project');
            $ids[$p['id']]=true;
            foreach (ServiceMemory::LANES as $index=>$lane) {
                [$status,$s]=self::read($root,$p['location'],$p['id'],$lane,$mode);
                $row=['project_id'=>$p['id'],'project'=>$p['name'],'priority'=>$index+1,'lane'=>$lane,'memory_status'=>$status,
                    'revision'=>null,'last_observed_at'=>null,'last_effective_service_at'=>null,'demand_status'=>null,
                    'awaiting_demand_confirmation'=>null]+array_fill_keys(self::AGE_FIELDS,null);
                if ($status==='present'&&$s['last_observed_at']>$now) $row['memory_status']=$status='newer_than_snapshot';
                if ($status==='present') {
                    $row=array_replace($row,ServiceAging::evaluate($s,$p['location'],$p['id'],$lane,$mode,$now));
                    foreach (['revision','last_observed_at','last_effective_service_at'] as $key) $row[$key]=$s[$key];
                    if ($s['last_effective_service_at']===null) ++$neverServed;
                    if ($row['awaiting_demand_confirmation']) ++$awaiting;
                    if ($row['unserved_demand_seconds']!==null) { ++$waiting;$maxWait=max($maxWait??0,$row['unserved_demand_seconds']); }
                } elseif ($status==='missing') $row['demand_status']='unknown';
                ++$states[$status];
                if ($row['demand_status']!==null) ++$demand[$row['demand_status']];
                $rows[]=$row;
            }
        }
        $errors=count($rows)-$states['present']-$states['missing'];
        return ['schema'=>1,'mode'=>$mode,'as_of_utc'=>gmdate('Y-m-d\TH:i:s\Z',$now),'as_of_epoch'=>$now,
            'demand_max_gap_seconds'=>ServiceMemory::DEMAND_MAX_GAP_SECONDS,
            'summary'=>['units'=>count($rows),'memory_states'=>$states,'demand_states'=>$demand,'unreadable_units'=>$errors,
                'waiting_units'=>$waiting,'awaiting_confirmation_units'=>$awaiting,'observed_never_served_units'=>$neverServed,
                'max_unserved_demand_seconds'=>$maxWait],'rows'=>$rows];
    }

    public static function table(array $report):string
    {
        $out=['SERVICE MEMORY AUDIT | '.$report['mode'].' | '.$report['as_of_utc'].' | ages in seconds',
            sprintf('%-15s %-3s %-20s %-20s %10s %10s %10s %10s %10s %7s','PROJECT','P','MEMORY','DEMAND','SERVICE','DEMAND_AGE','WAIT','OBS_AGE','FRESHNESS','REV')];
        $fmt=static function($v):string{return $v===null?'-':(string)$v;};
        foreach ($report['rows'] as $r) {
            $status=$r['demand_status']??'-';
            if ($r['awaiting_demand_confirmation']===true) $status.=' (confirm)';
            $out[]=sprintf('%-15s P%-2d %-20s %-20s %10s %10s %10s %10s %10s %7s',$r['project'],$r['priority'],$r['memory_status'],$status,
                $fmt($r['service_age_seconds']),$fmt($r['demand_age_seconds']),$fmt($r['unserved_demand_seconds']),$fmt($r['observation_age_seconds']),$fmt($r['demand_freshness_seconds']),$fmt($r['revision']));
        }
        $out[]='SUMMARY '.json_encode($report['summary'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $out[]='Missing is not idle; unavailable rows have no inferred demand or wait. Rows are individually consistent, not a global atomic snapshot.';
        return implode(PHP_EOL,$out).PHP_EOL;
    }
}
