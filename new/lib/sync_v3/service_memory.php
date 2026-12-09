<?php
declare(strict_types=1);
namespace SyncV3;

// C1/C4: observation storage only. No scheduler, checkpoints, API calls or credentials.
// All times are UTC Unix seconds. Null means unknown, never epoch zero.
final class ServiceMemory
{
    public const LANES=['stage_daily','terminal_daily','stage_historical','terminal_historical'];
    public const MODES=['productive','dry_run'];
    // Three nominal five-minute slots. Observation continuity, not priority.
    public const DEMAND_MAX_GAP_SECONDS=900;

    public static function initial(string $location,int $project,string $lane,string $mode):array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$location)||$project<1||
            !in_array($lane,self::LANES,true)||!in_array($mode,self::MODES,true)) {
            throw new \InvalidArgumentException('invalid_service_memory_scope');
        }
        return ['schema'=>2,'location_hash'=>hash('sha256',$location),'project_id'=>$project,
            'lane'=>$lane,'mode'=>$mode,'revision'=>0,'first_observed_at'=>null,
            'last_observed_at'=>null,'demand_state'=>'unknown','demand_observed_at'=>null,
            'last_effective_service_at'=>null,'runnable_since_at'=>null,'unserved_since_at'=>null];
    }

    public static function validate(array $s,string $location,int $project,string $lane,string $mode):void
    {
        $base=self::initial($location,$project,$lane,$mode);
        self::validateCore($s,$base);
        foreach (['runnable_since_at','unserved_since_at'] as $key) {
            $v=$s[$key];
            if ($v!==null&&(!is_int($v)||$s['first_observed_at']===null||
                $v<$s['first_observed_at']||$s['demand_observed_at']===null||$v>$s['demand_observed_at'])) {
                throw new \RuntimeException('invalid_service_memory_aging');
            }
        }
        $since=$s['runnable_since_at'];$unserved=$s['unserved_since_at'];$service=$s['last_effective_service_at'];
        if ($s['demand_state']!=='runnable') {
            if ($since!==null||$unserved!==null) throw new \RuntimeException('invalid_service_memory_aging');
        } elseif ($since===null||($unserved!==null&&($unserved<$since||($service!==null&&$unserved<$service)))||
            ($unserved===null&&($service===null||$service<$s['demand_observed_at']))) {
            throw new \RuntimeException('invalid_service_memory_aging');
        }
    }

    // Validate the original schema before upgrading. Never fabricate the age
    // of a prior demand episode from first_observed_at or a previous service.
    public static function upgrade(array $s,string $location,int $project,string $lane,string $mode):array
    {
        if (($s['schema']??null)===1) {
            $legacy=self::initial($location,$project,$lane,$mode);
            $legacy['schema']=1;unset($legacy['runnable_since_at'],$legacy['unserved_since_at']);
            self::validateCore($s,$legacy);
            $s['schema']=2;$s['runnable_since_at']=null;$s['unserved_since_at']=null;
            if ($s['demand_state']==='runnable') {
                $s['runnable_since_at']=$s['demand_observed_at'];
                // Equal-second legacy observations have no recoverable order.
                if ($s['last_effective_service_at']===null||$s['last_effective_service_at']<$s['demand_observed_at']) {
                    $s['unserved_since_at']=$s['demand_observed_at'];
                }
            }
        }
        self::validate($s,$location,$project,$lane,$mode);
        return $s;
    }

    private static function validateCore(array $s,array $base):void
    {
        if (array_diff_key($base,$s)||array_diff_key($s,$base)) throw new \RuntimeException('invalid_service_memory_fields');
        foreach (['schema','location_hash','project_id','lane','mode'] as $key) {
            if ($s[$key]!==$base[$key]) throw new \RuntimeException('invalid_service_memory_scope');
        }
        if (!is_int($s['revision'])||$s['revision']<0) throw new \RuntimeException('invalid_service_memory_revision');
        foreach (['first_observed_at','last_observed_at','demand_observed_at','last_effective_service_at'] as $key) {
            if ($s[$key]!==null&&(!is_int($s[$key])||$s[$key]<1)) throw new \RuntimeException('invalid_service_memory_timestamp');
        }
        if (!in_array($s['demand_state'],['unknown','idle','runnable'],true)||
            (($s['demand_state']==='unknown')!==($s['demand_observed_at']===null))) {
            throw new \RuntimeException('invalid_service_memory_demand');
        }
        if ($s['revision']===0) {
            foreach ($base as $key=>$value) if ($s[$key]!==$value) throw new \RuntimeException('invalid_service_memory_initial');
            return;
        }
        $first=$s['first_observed_at'];$last=$s['last_observed_at'];
        if ($first===null||$last===null||$first>$last) throw new \RuntimeException('invalid_service_memory_order');
        foreach (['demand_observed_at','last_effective_service_at'] as $key) {
            if ($s[$key]!==null&&($s[$key]<$first||$s[$key]>$last)) throw new \RuntimeException('invalid_service_memory_order');
        }
        if ($last!==max($s['demand_observed_at']??0,$s['last_effective_service_at']??0)) {
            throw new \RuntimeException('invalid_service_memory_order');
        }
    }

    // Caller must supply evidence; null demand is not an idle observation.
    // Effective service classification belongs to C2, not this storage primitive.
    // A dry_run service observation is simulated and never touches productive state.
    // Older observations are rejected; equal-second events follow commit order.
    public static function observe(array $s,string $location,int $project,string $lane,string $mode,
        int $at,?bool $runnable,bool $effectiveService=false):array
    {
        self::validate($s,$location,$project,$lane,$mode);
        if ($at<1||($runnable===null&&!$effectiveService)) throw new \InvalidArgumentException('invalid_service_memory_observation');
        if ($s['last_observed_at']!==null&&$at<$s['last_observed_at']) throw new \RuntimeException('service_memory_stale_observation');
        if ($s['revision']===PHP_INT_MAX) throw new \RuntimeException('service_memory_revision_exhausted');
        ++$s['revision'];
        $s['first_observed_at']=$s['first_observed_at']??$at;
        $s['last_observed_at']=$at;
        if ($runnable!==null) {
            if ($runnable) {
                $continuous=$s['demand_state']==='runnable'&&$at-$s['demand_observed_at']<=self::DEMAND_MAX_GAP_SECONDS;
                if (!$continuous) {
                    $s['runnable_since_at']=$at;$s['unserved_since_at']=$at;
                } elseif ($s['unserved_since_at']===null) $s['unserved_since_at']=$at;
            } else { $s['runnable_since_at']=null;$s['unserved_since_at']=null; }
            $s['demand_state']=$runnable?'runnable':'idle';
            $s['demand_observed_at']=$at;
        }
        if ($effectiveService) {
            $s['last_effective_service_at']=$at;
            // A serviced record does not certify remaining demand. Wait for a
            // subsequent runnable probe before starting another unserved episode.
            $s['unserved_since_at']=null;
        }
        self::validate($s,$location,$project,$lane,$mode);
        return $s;
    }
}

// Root is supplied by the caller and must already be private and exist.
// Separate namespace from checkpoint, quota and coordinator files.
// Stable sidecar lock; no unlink or replacement of lock files during operation.
final class ServiceMemoryStore
{
    private string $path;
    private string $location;
    private int $project;
    private string $lane;
    private string $mode;

    public function __construct(string $root,string $location,int $project,string $lane,string $mode)
    {
        $base=ServiceMemory::initial($location,$project,$lane,$mode);
        if (trim($root)===''||!is_dir($root)) throw new \InvalidArgumentException('service_memory_root_must_exist');
        $dir=rtrim($root,'/\\').DIRECTORY_SEPARATOR.'service-memory'.DIRECTORY_SEPARATOR.'location-'.$base['location_hash'].
            DIRECTORY_SEPARATOR.$mode.DIRECTORY_SEPARATOR.'project-'.$project;
        if (!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir)) throw new \RuntimeException('service_memory_mkdir_failed');
        $this->path=$dir.DIRECTORY_SEPARATOR.$lane.'.json';
        $this->location=$location;$this->project=$project;$this->lane=$lane;$this->mode=$mode;
    }
    public function path():string { return $this->path; }

    // Do not wait while a future caller might hold another resource. A busy
    // lock is explicit, never interpreted as unknown/idle. Retry policy is C3.
    private function locked(int $kind,callable $fn):array
    {
        $path=$this->path.'.lock';
        clearstatcache(true,$path);
        if (is_link($path)) throw new \RuntimeException('service_memory_invalid_lock_path');
        $fp=@fopen($path,'c+b');
        if ($fp===false) throw new \RuntimeException('service_memory_lock_open_failed');
        try {
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($path,0600)) throw new \RuntimeException('service_memory_permissions_failed');
            $blocked=0;
            if (!flock($fp,$kind|LOCK_NB,$blocked)) throw new \RuntimeException($blocked===1?'service_memory_lock_busy':'service_memory_lock_failed');
            try { return $fn(); }
            finally { flock($fp,LOCK_UN); }
        } finally { fclose($fp); }
    }

    private function readUnlocked():array
    {
        clearstatcache(true,$this->path);
        if (is_link($this->path)) throw new \RuntimeException('service_memory_invalid_state_path');
        if (!file_exists($this->path)) return ServiceMemory::initial($this->location,$this->project,$this->lane,$this->mode);
        if (!is_file($this->path)) throw new \RuntimeException('service_memory_invalid_state_path');
        $raw=@file_get_contents($this->path);
        if ($raw===false) throw new \RuntimeException('service_memory_read_failed');
        try { $s=json_decode($raw,true,512,JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new \RuntimeException('service_memory_invalid_json'); }
        if (!is_array($s)) throw new \RuntimeException('service_memory_invalid_shape');
        // Read-only migration; upgrade is persisted only with the next valid observation.
        $s=ServiceMemory::upgrade($s,$this->location,$this->project,$this->lane,$this->mode);
        // Never mistake a present but reset document for a new scope.
        if ($s['revision']===0) throw new \RuntimeException('service_memory_uncommitted_state');
        return $s;
    }
    public function load():array
    { return $this->locked(LOCK_SH,function():array { return $this->readUnlocked(); }); }

    // Read/modify/replace under one exclusive lock, so a prior load by a caller
    // is never used as a stale replacement document.
    public function observe(int $at,?bool $runnable,bool $effectiveService=false):array
    {
        return $this->locked(LOCK_EX,function()use($at,$runnable,$effectiveService):array {
            $s=ServiceMemory::observe($this->readUnlocked(),$this->location,$this->project,$this->lane,$this->mode,$at,$runnable,$effectiveService);
            $this->writeUnlocked($s);
            return $s;
        });
    }

    // C3a: commit a lane's ordered observations with one lock and one replace.
    // If any event is invalid or stale, none of the batch is persisted.
    public function observeBatch(array $events):array
    {
        if (!$events||count($events)>1024||array_keys($events)!==range(0,count($events)-1)) {
            throw new \InvalidArgumentException('invalid_service_memory_batch');
        }
        foreach ($events as $event) {
            if (!is_array($event)||array_diff_key($event,['at'=>1,'runnable'=>1,'effective_service'=>1])||
                count($event)!==3||!is_int($event['at']??null)||!array_key_exists('runnable',$event)||
                ($event['runnable']!==null&&!is_bool($event['runnable']))||!is_bool($event['effective_service']??null)) {
                throw new \InvalidArgumentException('invalid_service_memory_batch_event');
            }
        }
        return $this->locked(LOCK_EX,function()use($events):array {
            $s=$this->readUnlocked();
            foreach ($events as $event) {
                $s=ServiceMemory::observe($s,$this->location,$this->project,$this->lane,$this->mode,
                    $event['at'],$event['runnable'],$event['effective_service']);
            }
            $this->writeUnlocked($s);
            return $s;
        });
    }

    private function writeUnlocked(array $s):void
    {
        $data=json_encode($s,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
        $tmp=tempnam(dirname($this->path),'.service-memory-');
        if ($tmp===false) throw new \RuntimeException('service_memory_temp_failed');
        try {
            if (realpath(dirname($tmp))!==realpath(dirname($this->path))) throw new \RuntimeException('service_memory_temp_wrong_directory');
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($tmp,0600)) throw new \RuntimeException('service_memory_permissions_failed');
            $fp=@fopen($tmp,'wb');
            if ($fp===false) throw new \RuntimeException('service_memory_temp_open_failed');
            try {
                $written=0;$length=strlen($data);
                while ($written<$length) {
                    $n=fwrite($fp,substr($data,$written));
                    if ($n===false||$n===0) throw new \RuntimeException('service_memory_write_failed');
                    $written+=$n;
                }
                if (!fflush($fp)) throw new \RuntimeException('service_memory_flush_failed');
                if (function_exists('fsync')&&!fsync($fp)) throw new \RuntimeException('service_memory_fsync_failed');
            } finally { fclose($fp); }
            // Same-directory atomic replacement, never unlink live state first.
            if (!@rename($tmp,$this->path)) throw new \RuntimeException('service_memory_replace_failed');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
}
