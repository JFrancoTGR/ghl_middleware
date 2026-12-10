<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/bounded_service_policy.php';

// D4b: one location, one stable exclusive lease held across a grant.
// Never unlink/replace the sidecar. No implicit initialization or time-based
// recovery. This is NOT api.lock; D5 must establish a common lock order and
// independently enforce live intent, checkpoint, quota and transport guards.
final class SharedServiceLedger
{
    private BoundedServicePolicy $policy;
    private string $dir;
    private string $path;
    private string $lock;
    private $lease=null;
    private ?int $ownedGrant=null;

    public function __construct(string $root,string $location,array $projects,int $maxGrants=2,int $maxRequests=10,int $perGrant=5)
    {
        $this->policy=new BoundedServicePolicy($location,$projects,$maxGrants,$maxRequests,$perGrant);
        $real=realpath($root);
        if ($root===''||$real===false||!is_dir($real)) throw new \InvalidArgumentException('ledger_invalid_root');
        $norm=static fn(string $p):string=>strtolower(rtrim(str_replace('\\','/',$p),'/'));
        $base=$norm($real);$repo=$norm(dirname(__DIR__,3));
        if ($base===''||$base===$repo||str_starts_with($base,$repo.'/')||preg_match('~/(public_html|htdocs|httpdocs|wwwroot)(/|$)~i',$base)) throw new \InvalidArgumentException('ledger_public_root');
        if (!empty($_SERVER['DOCUMENT_ROOT'])&&($doc=realpath($_SERVER['DOCUMENT_ROOT']))!==false&&($base===$norm($doc)||str_starts_with($base,$norm($doc).'/'))) throw new \InvalidArgumentException('ledger_public_root');
        self::privateDirectory($real);
        $this->dir=$real.DIRECTORY_SEPARATOR.'location-'.$this->policy->initial()['location_hash'];
        $this->path=$this->dir.DIRECTORY_SEPARATOR.'adaptive-service-ledger.json';
        $this->lock=$this->path.'.lock';
    }
    private static function privateDirectory(string $p):void
    {
        clearstatcache(true,$p);
        if (is_link($p)||!is_dir($p)||!is_readable($p)||(DIRECTORY_SEPARATOR!=='\\'&&(!is_executable($p)||(fileperms($p)&0077)!==0))) throw new \RuntimeException('ledger_directory_error');
    }
    private static function exists(string $p):bool
    {clearstatcache(true,$p);return is_link($p)||file_exists($p);}
    private static function regular(string $p):void
    {
        clearstatcache(true,$p);
        if (is_link($p)||!is_file($p)||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($p)&0077)!==0)) throw new \RuntimeException('ledger_file_error');
    }
    private static function lockExclusive($fp):bool
    {
        $blocked=0;
        if (flock($fp,LOCK_EX|LOCK_NB,$blocked)) return true;
        if ($blocked===1) return false;
        throw new \RuntimeException('ledger_lock_error');
    }
    private function requireLease():void
    {if (!is_resource($this->lease)) throw new \LogicException('ledger_lease_required');}
    private function requireClosed():void
    {if (is_resource($this->lease)) throw new \LogicException('ledger_lease_already_held');}

    // Explicit one-time provisioning, never called by acquire(). A surviving
    // sidecar without state is an integrity error, not a fresh installation.
    // If provisioning fails after creating the sidecar, require operator repair.
    public function provision():void
    {
        $this->requireClosed();
        if (!self::exists($this->dir)&&!@mkdir($this->dir,0700)&&!is_dir($this->dir)) throw new \RuntimeException('ledger_mkdir_failed');
        self::privateDirectory($this->dir);
        if (self::exists($this->path)||self::exists($this->lock)) throw new \RuntimeException('ledger_already_provisioned_or_incomplete');
        $fp=@fopen($this->lock,'x+b');
        if ($fp===false) throw new \RuntimeException('ledger_provision_conflict');
        try {
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($this->lock,0600)) throw new \RuntimeException('ledger_permissions_failed');
            if (!self::lockExclusive($fp)) throw new \RuntimeException('ledger_provision_conflict');
            $this->lease=$fp;
            if (self::exists($this->path)) throw new \RuntimeException('ledger_provision_conflict');
            $this->persist($this->policy->initial());
        } finally {$this->release();if (is_resource($fp)) fclose($fp);}
    }

    // Exclusive ownership proves that a prior compliant owner is gone. If
    // there is an unfinished durable grant, abandon it BEFORE any new work.
    // Return busy without altering files, never wait or steal an active lease.
    public function acquire():array
    {
        $this->requireClosed();self::privateDirectory($this->dir);
        if (!self::exists($this->lock)||!self::exists($this->path)) throw new \RuntimeException('ledger_not_provisioned_or_incomplete');
        self::regular($this->lock);$fp=@fopen($this->lock,'r+b');
        if ($fp===false) throw new \RuntimeException('ledger_lock_open_failed');
        try {
            if (!self::lockExclusive($fp)) {fclose($fp);return ['status'=>'busy','state'=>null,'recovered'=>null];}
            $this->lease=$fp;$s=$this->read();$recovered=null;
            if ($s['grant']!==null) {
                $id=$s['grant']['grant_id'];$r=$this->policy->abandon($s,$id);
                $this->persist($r['state']);$s=$r['state'];
                $recovered=['grant_id'=>$id,'requests_reserved'=>$r['requests_reserved'],'effective_service'=>false];
            }
            return ['status'=>'acquired','state'=>$s,'recovered'=>$recovered];
        } catch (\Throwable $e) {$this->release();if (is_resource($fp)) fclose($fp);throw $e;}
    }
    private function read():array
    {
        $this->requireLease();self::regular($this->path);
        $raw=@file_get_contents($this->path,false,null,0,65537);
        if ($raw===false||strlen($raw)>65536) throw new \RuntimeException('ledger_read_failed');
        try {
            $s=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            if (!is_array($s)) throw new \InvalidArgumentException();
            $this->policy->validate($s);
        } catch (\Throwable $e) {throw new \RuntimeException('ledger_invalid_state');}
        return $s;
    }
    private function persist(array $s):void
    {
        $this->requireLease();$this->policy->validate($s);
        $raw=json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
        if (strlen($raw)>65536) throw new \RuntimeException('ledger_state_too_large');
        $tmp=$this->path.'.tmp-'.bin2hex(random_bytes(16));$fp=@fopen($tmp,'x+b');
        if ($fp===false) throw new \RuntimeException('ledger_temp_open_failed');
        try {
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($tmp,0600)) throw new \RuntimeException('ledger_permissions_failed');
            $offset=0;$len=strlen($raw);
            while ($offset<$len) {
                $n=fwrite($fp,substr($raw,$offset));
                if ($n===false||$n===0) throw new \RuntimeException('ledger_write_failed');
                $offset+=$n;
            }
            if (!fflush($fp)||(function_exists('fsync')&&!fsync($fp))) throw new \RuntimeException('ledger_flush_failed');
            if (!fclose($fp)) throw new \RuntimeException('ledger_close_failed');
            $fp=null;
            if (self::exists($this->path)) self::regular($this->path);
            if (!@rename($tmp,$this->path)) throw new \RuntimeException('ledger_rename_failed');
        } finally {if (is_resource($fp)) fclose($fp);if (self::exists($tmp)) @unlink($tmp);}
    }
    public function state():array {return $this->read();}
    private function atRevision(int $revision):array
    {
        $s=$this->read();
        if ($s['revision']!==$revision) throw new \RuntimeException('ledger_revision_conflict');
        return $s;
    }
    private function own(int $id):void
    {if ($this->ownedGrant!==$id) throw new \LogicException('ledger_grant_not_owned');}
    // Rank must be freshly produced by D3 using the current state tie_round.
    // No arbitrary callback or replacement-state interface is exposed.
    public function open(int $revision,array $rank,int $now,int $project,string $lane):array
    {
        $s=$this->atRevision($revision);$r=$this->policy->open($s,$rank,$now,$project,$lane);
        if ($r['decision']==='opened') {$this->persist($r['state']);$this->ownedGrant=$r['state']['grant']['grant_id'];}
        return $r;
    }
    public function reserve(int $revision,int $id,array $rank,int $now):array
    {
        $this->own($id);$r=$this->policy->reserve($this->atRevision($revision),$id,$rank,$now);
        if ($r['decision']==='reserved') $this->persist($r['state']);
        return $r;
    }
    public function finish(int $revision,int $id,?array $committedResult=null):array
    {
        $this->own($id);$r=$this->policy->finish($this->atRevision($revision),$id,$committedResult);
        $this->persist($r['state']);$this->ownedGrant=null;return $r;
    }
    // Release does NOT refund, finish or credit an open grant. Next owner
    // recovers it as abandoned. Explicit finish is the normal path.
    public function release():void
    {
        if (is_resource($this->lease)) {flock($this->lease,LOCK_UN);fclose($this->lease);}
        $this->lease=null;$this->ownedGrant=null;
    }
    public function __destruct() {$this->release();}
}
