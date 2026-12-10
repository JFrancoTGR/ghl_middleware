<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/adaptive_priority_policy.php';

// D2: independent publication protocol. A snapshot is not an API grant.
// One nominal lock across modes, same pathname as PriorityCoordinator.
// A unique generation lease prevents a later nominal lock owner from inheriting
// an earlier publication. All readers/writers of metadata use the stable guard.
final class DynamicIntent
{
    public const TTL_SECONDS=180;
    private string $dir;
    private string $prefix;
    private string $nominal;
    private string $hash;
    private int $priority;
    private int $project;
    private string $lane;
    private $intent=null;
    private $lease=null;
    private ?string $id=null;
    private ?array $publication=null;

    public function __construct(string $coordinationRoot,string $location,int $project,string $lane)
    {
        $s=ServiceMemory::initial($location,$project,$lane,'productive');
        $root=realpath($coordinationRoot);
        if ($root===false||!is_dir($root)||!is_readable($root)||
            (DIRECTORY_SEPARATOR!=='\\'&&((fileperms($root)&0077)!==0))) throw new \InvalidArgumentException('dynamic_intent_invalid_root');
        $this->hash=$s['location_hash'];$this->project=$project;$this->lane=$lane;
        $this->priority=(int)array_search($lane,ServiceMemory::LANES,true)+1;
        $this->dir=$root.DIRECTORY_SEPARATOR.'location-'.$this->hash;
        $suffix='p'.$this->priority.'-project-'.$project;
        $this->nominal=$this->dir.DIRECTORY_SEPARATOR.'intent-'.$suffix.'-lane.lock';
        $this->prefix=$this->dir.DIRECTORY_SEPARATOR.'adaptive-'.$suffix;
    }
    // Owner-local immutable envelope. Not an arbitration result or proof of
    // external storage integrity; no reader lock or disk access is needed.
    public function ownedPublication():?array
    {return is_resource($this->intent)&&is_resource($this->lease)?$this->publication:null;}
    public function nominalPath():string {return $this->nominal;}
    public function metadataPath():string {return $this->prefix.'.json';}
    public function guardPath():string {return $this->prefix.'.guard';}
    private function leasePath(string $id):string {return $this->prefix.'-'.$id.'.lease';}

    private function directory(bool $create):bool
    {
        if (!is_readable(dirname($this->dir))||(DIRECTORY_SEPARATOR!=='\\'&&!is_executable(dirname($this->dir)))) throw new \RuntimeException('dynamic_intent_storage_error');
        clearstatcache(true,$this->dir);
        if (is_link($this->dir)) throw new \RuntimeException('dynamic_intent_storage_error');
        if (!file_exists($this->dir)) {
            if (!$create) return false;
            if (!@mkdir($this->dir,0700)&&!is_dir($this->dir)) throw new \RuntimeException('dynamic_intent_storage_error');
        }
        if (!is_dir($this->dir)||!is_readable($this->dir)||realpath($this->dir)!==$this->dir||
            (DIRECTORY_SEPARATOR!=='\\'&&(!is_executable($this->dir)||((fileperms($this->dir)&0077)!==0)))) throw new \RuntimeException('dynamic_intent_storage_error');
        return true;
    }
    private static function exists(string $path):bool
    {
        clearstatcache(true,$path);
        if (is_link($path)||(file_exists($path)&&!is_file($path))) throw new \RuntimeException('dynamic_intent_storage_error');
        return file_exists($path);
    }
    // Null is genuine contention only. Never silently treat an IO error as free.
    private static function lock(string $path,int $kind,bool $create=false,bool $exclusiveCreate=false)
    {
        self::exists($path);
        $fp=@fopen($path,$exclusiveCreate?'x+b':($create?'c+b':($kind===LOCK_EX?'r+b':'rb')));
        if ($fp===false) throw new \RuntimeException('dynamic_intent_storage_error');
        if ($create&&DIRECTORY_SEPARATOR!=='\\'&&!@chmod($path,0600)) {fclose($fp);throw new \RuntimeException('dynamic_intent_storage_error');}
        $blocked=0;
        if (!flock($fp,$kind|LOCK_NB,$blocked)) {
            fclose($fp);if ($blocked===1) return null;
            throw new \RuntimeException('dynamic_intent_storage_error');
        }
        return $fp;
    }
    private static function unlock(&$fp):void
    {if (is_resource($fp)) {flock($fp,LOCK_UN);fclose($fp);}$fp=null;}
    private static function held(string $path):bool
    {
        if (!self::exists($path)) return false;
        $fp=self::lock($path,LOCK_SH);
        if ($fp===null) return true;
        self::unlock($fp);return false;
    }

    // Validate the exact D1 envelope and recompute its bounded mathematical
    // projection. This is structural validation, not proof of source provenance.
    private function decision(array $d,int $now):void
    {
        $keys=['location_hash','project_id','lane','mode','as_of_epoch','nominal_priority','effective_priority',
            'runnable','review_only','memory_revision','demand_status','unserved_demand_seconds','demand_freshness_seconds',
            'threshold_seconds','urgency_milli','promotion_level','reason'];
        $fail=static function():void {throw new \InvalidArgumentException('dynamic_intent_invalid_decision');};
        if (array_diff($keys,array_keys($d))||array_diff(array_keys($d),$keys)||
            $d['location_hash']!==$this->hash||$d['project_id']!==$this->project||$d['lane']!==$this->lane||
            !in_array($d['mode'],ServiceMemory::MODES,true)||$d['as_of_epoch']!==$now||$now<1||$now>PHP_INT_MAX-self::TTL_SECONDS||
            $d['nominal_priority']!==$this->priority||$d['runnable']!==true||!in_array($d['review_only'],[true,false,null],true)||
            !in_array($d['demand_status'],['runnable','idle','unknown','stale',null],true)) $fail();
        foreach (['memory_revision','unserved_demand_seconds','demand_freshness_seconds'] as $k)
            if ($d[$k]!==null&&(!is_int($d[$k])||$d[$k]<0)) $fail();
        $t=$d['threshold_seconds'];$w=$d['unserved_demand_seconds'];$f=$d['demand_freshness_seconds'];
        if (!is_int($t)||$t<1||$t>86400||($w!==null&&$w>=$now)||($f!==null&&$f>=$now)) $fail();
        $u=0;$p=0;$reason=$d['reason'];
        if (in_array($reason,['below_threshold','aged_demand','nominal_priority_floor'],true)) {
            if ($d['review_only']===true||$d['demand_status']!=='runnable'||$w===null||$f===null||$w<$f||
                $f>ServiceMemory::DEMAND_MAX_GAP_SECONDS||$d['memory_revision']===null||$d['memory_revision']<1) $fail();
            $u=intdiv(min($w,4*$t)*1000,$t);
            $p=$this->priority>2?min($this->priority-2,intdiv($w,$t)):0;
            $expected=$w<$t?'below_threshold':($p>0?'aged_demand':'nominal_priority_floor');
            if ($reason!==$expected) $fail();
        } else {
            $ok=match($reason) {
                'memory_unavailable','invalid_memory','future_memory'=>$d['memory_revision']===null&&$d['demand_status']===null&&$w===null&&$f===null,
                'review_only'=>$d['review_only']===true&&$d['memory_revision']!==null,
                'stale_demand'=>$d['review_only']!==true&&$d['demand_status']==='stale'&&$w===null&&$f!==null&&$f>ServiceMemory::DEMAND_MAX_GAP_SECONDS,
                'new_demand'=>$d['review_only']!==true&&$d['demand_status']==='idle'&&$w===null&&$f!==null&&$f<=ServiceMemory::DEMAND_MAX_GAP_SECONDS,
                'unconfirmed_demand'=>$d['review_only']!==true&&$d['demand_status']==='unknown'&&$w===null&&$f===null,
                'awaiting_confirmation'=>$d['review_only']!==true&&$d['demand_status']==='runnable'&&$w===null&&$f!==null&&$f<=ServiceMemory::DEMAND_MAX_GAP_SECONDS,
                default=>false,
            };
            if (!$ok) $fail();
        }
        if ($d['urgency_milli']!==$u||$d['promotion_level']!==$p||$d['effective_priority']!==$this->priority-$p) $fail();
    }
    private static function expiry(array $d):int
    {
        $ttl=self::TTL_SECONDS;
        if (in_array($d['reason'],['below_threshold','aged_demand','nominal_priority_floor'],true)) {
            // Inclusive C4 freshness boundary, exclusive lease expiry.
            $ttl=min($ttl,ServiceMemory::DEMAND_MAX_GAP_SECONDS-$d['demand_freshness_seconds']+1);
        }
        return $d['as_of_epoch']+$ttl;
    }
    private function validate(array $m):void
    {
        if (array_keys($m)!==['schema','intent_id','published_at','expires_at','decision']||$m['schema']!==1||
            !is_string($m['intent_id'])||!preg_match('/^[a-f0-9]{32}$/D',$m['intent_id'])||
            !is_int($m['published_at'])||!is_array($m['decision'])) throw new \InvalidArgumentException('dynamic_intent_invalid_metadata');
        $this->decision($m['decision'],$m['published_at']);
        if ($m['expires_at']!==self::expiry($m['decision'])) throw new \InvalidArgumentException('dynamic_intent_invalid_metadata');
    }
    private function atomicWrite(array $m):void
    {
        $path=$this->metadataPath();self::exists($path);
        $tmp=$this->prefix.'-'.bin2hex(random_bytes(16)).'.tmp';
        $fp=@fopen($tmp,'x+b');if ($fp===false) throw new \RuntimeException('dynamic_intent_storage_error');
        try {
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($tmp,0600)) throw new \RuntimeException('dynamic_intent_storage_error');
            $data=json_encode($m,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
            for ($offset=0;$offset<strlen($data);$offset+=$n) {
                $n=fwrite($fp,substr($data,$offset));if ($n===false||$n===0) throw new \RuntimeException('dynamic_intent_storage_error');
            }
            if (!fflush($fp)||(function_exists('fsync')&&!fsync($fp))) throw new \RuntimeException('dynamic_intent_storage_error');
            fclose($fp);$fp=null;
            if (!@rename($tmp,$path)) throw new \RuntimeException('dynamic_intent_storage_error');
        } finally {if (is_resource($fp)) fclose($fp);if (file_exists($tmp)) @unlink($tmp);}
    }
    // Only under exclusive publication guard AND nominal lock. Generation files
    // are never reused; only unlocked obsolete generations may be removed.
    private function sweep():void
    {
        foreach (new \FilesystemIterator($this->dir,\FilesystemIterator::SKIP_DOTS) as $entry) {
            $path=$entry->getPathname();
            if (strpos($path,$this->prefix.'-')!==0||!preg_match('/^[a-f0-9]{32}\.(lease|tmp)$/D',substr($path,strlen($this->prefix)+1),$m)) continue;
            if (!self::exists($path)) continue;
            if ($m[1]==='tmp'||!self::held($path)) @unlink($path);
        }
    }
    // A participating publisher owns the canonical nominal lock itself. Never
    // call while the legacy coordinator owns it. Integration belongs to D5.
    // False is contention; invalid evidence or IO errors are explicit failures.
    public function tryPublish(array $decision,int $now):bool
    {
        if ($this->id!==null||is_resource($this->intent)) throw new \LogicException('dynamic_intent_already_active');
        $this->decision($decision,$now);$this->directory(true);
        $guard=self::lock($this->guardPath(),LOCK_EX,true);
        if ($guard===null) return false;
        $ok=false;
        try {
            $this->intent=self::lock($this->nominal,LOCK_EX,true);
            if ($this->intent===null) return false;
            $this->sweep();
            $id=bin2hex(random_bytes(16));
            $this->lease=self::lock($this->leasePath($id),LOCK_EX,true,true);
            if ($this->lease===null) throw new \RuntimeException('dynamic_intent_storage_error');
            $this->id=$id;
            $m=['schema'=>1,'intent_id'=>$id,'published_at'=>$now,'expires_at'=>self::expiry($decision),'decision'=>$decision];
            $this->atomicWrite($m);$this->publication=$m;
            $ok=true;return true;
        } finally {
            if (!$ok) $this->drop();
            self::unlock($guard);
        }
    }
    // Non-mutating reader. Unavailable metadata is never permission to ignore
    // nominal contention. Reports represent a moment in time, not a lease grant.
    public function inspect(string $mode,int $now):array
    {
        if (!in_array($mode,ServiceMemory::MODES,true)||$now<1) throw new \InvalidArgumentException('dynamic_intent_invalid_query');
        $report=function(string $status,?bool $active,?array $m=null):array {
            return ['status'=>$status,'nominal_active'=>$active,'nominal_priority'=>$this->priority,'metadata'=>$m];
        };
        $guard=null;$active=null;
        try {
            if (!$this->directory(false)) return $report('inactive',false);
            if (!self::exists($this->guardPath())) {
                $active=self::held($this->nominal);
                return $report($active?'unpublished':'inactive',$active);
            }
            $guard=self::lock($this->guardPath(),LOCK_SH);
            if ($guard===null) return $report('guard_busy',null);
            $active=self::held($this->nominal);
            if (!$active) return $report('inactive',false);
            if (!self::exists($this->metadataPath())) return $report('unpublished',true);
            $raw=@file_get_contents($this->metadataPath(),false,null,0,16385);
            if ($raw===false) return $report('storage_error',true);
            try {
                if (strlen($raw)>16384) throw new \RuntimeException();
                $m=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
                if (!is_array($m)) throw new \RuntimeException();
                $this->validate($m);
            } catch (\Throwable $ignored) {return $report('invalid_metadata',true);}
            if (!self::held($this->leasePath($m['intent_id']))) return $report('orphaned',true);
            if ($m['decision']['mode']!==$mode) return $report('other_mode',true);
            if ($now<$m['published_at']) return $report('future_metadata',true);
            if ($now>=$m['expires_at']) return $report('expired',true);
            return $report('active',true,$m);
        } catch (\Throwable $ignored) {return $report('storage_error',$active);}
        finally {self::unlock($guard);}
    }
    private function drop():void
    {
        self::unlock($this->lease);self::unlock($this->intent);$this->id=null;$this->publication=null;
    }
    // Never block on a reader. If the guard is busy, leave harmless orphan
    // files for the next publisher. Release liveness before nominal ownership.
    public function close():void
    {
        if ($this->id===null) {$this->drop();return;}
        $guard=null;
        try {
            $guard=self::lock($this->guardPath(),LOCK_EX);
            if ($guard!==null) {
                $path=$this->leasePath($this->id);
                self::unlock($this->lease);
                @unlink($this->metadataPath());@unlink($path);
            }
        } catch (\Throwable $ignored) {} finally {$this->drop();self::unlock($guard);}
    }
    public function __destruct() {$this->close();}
}
