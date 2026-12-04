<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/checkpoint.php';
require_once __DIR__ . '/request_budget.php';

// One host, one private shared root per deployment. Same location => same locks
// and quota, including dry-run reads. Never unlink lock files while jobs run.
// The entrypoint owns the process lifetime and must close() in a finally block.
final class PriorityCoordinator
{
    private string $dir;
    private int $project;
    private string $group;
    private array $policy;
    private $wall;
    private $mono;
    private $groupLock=null;
    private $intent=null;
    private $apiLock=null;
    private ?int $started=null;
    private int $priority=0;
    private int $lastLane=0;
    private int $epoch=0;
    private bool $issued=false;
    private bool $closed=false;
    private bool $poisoned=false;

    public function __construct(string $root,string $location,int $project,string $group,array $policy,?callable $wall=null,?callable $mono=null)
    {
        if (!is_dir($root)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$location)||$project<1||!in_array($group,['daily','historical'],true)) throw new \InvalidArgumentException('invalid_coordinator_scope');
        foreach (['window_limit','window_seconds','cooldown_fallback_seconds','deadline_seconds'] as $key) {
            if (!is_int($policy[$key]??null)||$policy[$key]<1||$policy[$key]>86400) throw new \InvalidArgumentException('invalid_coordinator_policy');
        }
        $this->dir=rtrim($root,'/\\').DIRECTORY_SEPARATOR.'location-'.hash('sha256',$location);
        if (!is_dir($this->dir)&&!@mkdir($this->dir,0700,true)&&!is_dir($this->dir)) throw new \RuntimeException('coordinator_mkdir_failed');
        $this->project=$project;$this->group=$group;$this->policy=$policy;
        $this->wall=$wall??static function():int{return time();};
        $this->mono=$mono??static function():int{return (int)hrtime(true);};
    }
    private function path(string $name):string { return $this->dir.DIRECTORY_SEPARATOR.$name; }
    private static function release(&$fp):void
    { if (is_resource($fp)) { flock($fp,LOCK_UN);fclose($fp); } $fp=null; }
    // Return null only for genuine contention; IO failure must not mean "free".
    private function lock(string $path)
    {
        $fp=@fopen($path,'c+b');
        if ($fp===false) throw new ApiFailure('coordination_error');
        if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($path,0600)) { fclose($fp);throw new ApiFailure('coordination_error'); }
        $blocked=0;
        if (!flock($fp,LOCK_EX|LOCK_NB,$blocked)) {
            fclose($fp);
            if ($blocked===1) return null;
            throw new ApiFailure('coordination_error');
        }
        return $fp;
    }
    private function intentPath(int $priority,string $kind):string
    { return $this->path('intent-p'.$priority.'-project-'.$this->project.'-'.$kind.'.lock'); }
    // The group lock doubles as an intent at P2/P4, including the CAPISoft
    // fetch and the gap between lanes. Higher lanes publish their own intent.
    public function start():bool
    {
        if ($this->closed||$this->groupLock!==null) throw new \LogicException('invalid_coordinator_lifecycle');
        $this->groupLock=$this->lock($this->intentPath($this->group==='daily'?2:4,'group'));
        if ($this->groupLock===null) return false;
        $this->started=($this->mono)();return true;
    }
    private function higher(int $priority):?int
    {
        for ($p=1;$p<$priority;++$p) {
            $paths=glob($this->path('intent-p'.$p.'-*.lock'));
            if ($paths===false) throw new ApiFailure('coordination_error');
            foreach ($paths as $path) {
                $probe=$this->lock($path);
                if ($probe===null) return $p;
                self::release($probe);
            }
        }
        return null;
    }
    private function expired():bool
    {
        if ($this->started===null) throw new \LogicException('coordinator_not_started');
        $elapsed=($this->mono)()-$this->started;
        if ($elapsed<0) throw new ApiFailure('coordination_error');
        return $elapsed/1000000000 >= $this->policy['deadline_seconds'];
    }
    private function now():int
    { $n=($this->wall)();if (!is_int($n)||$n<0) throw new ApiFailure('coordination_error');return $n; }
    private function outcome(string $decision,?int $yieldTo=null,?string $retry=null):array
    { return ['decision'=>$decision,'yield_to'=>$yieldTo,'retry_after'=>$retry]; }
    // Only an admitted lane owns api.lock. State reads/writes below require it.
    private function state(int $now):array
    {
        $path=$this->path('quota.json');
        $base=['schema'=>1,'window_limit'=>$this->policy['window_limit'],'window_seconds'=>$this->policy['window_seconds'],'cooldown_until'=>0,'last_seen'=>$now,'requests'=>[]];
        if (!file_exists($path)) return $base;
        try { $raw=@file_get_contents($path);if ($raw===false) throw new \RuntimeException();$s=json_decode($raw,true,512,JSON_THROW_ON_ERROR); }
        catch (\Throwable $e) { throw new ApiFailure('coordination_error'); }
        if (!is_array($s)||array_diff_key($base,$s)||array_diff_key($s,$base)||$s['schema']!==1||$s['window_limit']!==$base['window_limit']||$s['window_seconds']!==$base['window_seconds']||
            !is_int($s['last_seen'])||$s['last_seen']<0||$s['last_seen']>$now||!is_int($s['cooldown_until'])||$s['cooldown_until']<0||!is_array($s['requests'])||!isList($s['requests'])||count($s['requests'])>$base['window_limit']) throw new ApiFailure('coordination_error');
        $previous=-1;
        foreach ($s['requests'] as $ts) {
            if (!is_int($ts)||$ts<0||$ts<$previous||$ts>$s['last_seen']) throw new ApiFailure('coordination_error');
            $previous=$ts;
        }
        // Whole-second timestamps: keep the boundary second conservatively.
        $s['requests']=array_values(array_filter($s['requests'],function($ts)use($now){return $ts>=$now-$this->policy['window_seconds'];}));
        $s['last_seen']=$now;return $s;
    }
    private function save(array $s):void
    {
        $tmp=@tempnam($this->dir,'quota-');
        if ($tmp===false) throw new ApiFailure('coordination_error');
        $fp=null;
        try {
            if (dirname($tmp)!==$this->dir&&realpath(dirname($tmp))!==realpath($this->dir)) throw new ApiFailure('coordination_error');
            if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($tmp,0600)) throw new ApiFailure('coordination_error');
            $fp=@fopen($tmp,'wb');if ($fp===false) throw new ApiFailure('coordination_error');
            $json=json_encode($s,JSON_THROW_ON_ERROR)."\n";
            if (fwrite($fp,$json)!==strlen($json)||!fflush($fp)||(function_exists('fsync')&&!fsync($fp))) throw new ApiFailure('coordination_error');
            fclose($fp);$fp=null;
            if (!@rename($tmp,$this->path('quota.json'))) throw new ApiFailure('coordination_error');
        } finally { if (is_resource($fp)) fclose($fp);if (file_exists($tmp)) @unlink($tmp); }
    }
    private function quotaGate(array $s,int $now):array
    {
        if ($s['cooldown_until']>$now) return $this->outcome('cooldown_required',null,(string)($s['cooldown_until']-$now));
        if (count($s['requests']) >= $this->policy['window_limit']) return $this->outcome('shared_budget_exhausted',null,(string)max(1,$this->policy['window_seconds']+1-($now-$s['requests'][0])));
        return $this->outcome('ready');
    }
    // Nonblocking admission. On contention retain intent until retry, leaveLane,
    // or close. Caller must bound waiting; no sleeps or hidden retry loop here.
    public function enterLane(string $lane):array
    {
        $i=array_search($lane,Checkpoint::LANES,true);$p=$i===false?0:$i+1;
        if ($this->groupLock===null||$this->closed||$this->apiLock!==null||$p<1||($p<=2)!==($this->group==='daily')||$p<=$this->lastLane||($this->priority!==0&&$this->priority!==$p)) throw new \LogicException('invalid_lane_admission');
        if ($this->expired()) return $this->outcome('deadline');
        if ($this->intent===null) {
            $this->intent=$this->lock($this->intentPath($p,'lane'));
            if ($this->intent===null) return $this->outcome('lock_busy');
            $this->priority=$p;
        }
        if (($higher=$this->higher($p))!==null) return $this->outcome('priority_yield',$higher);
        $this->apiLock=$this->lock($this->path('api.lock'));
        if ($this->apiLock===null) return $this->outcome('lock_busy');
        try {
            $gate=$this->gate();
            if ($gate['decision']!=='ready') { self::release($this->apiLock);return $gate; }
            $this->issued=false;++$this->epoch;
            return $this->outcome('admitted');
        } catch (\Throwable $e) { self::release($this->apiLock);throw $e; }
    }
    // Safe boundary: no request in flight is interrupted. An intent can arrive
    // immediately after this check; the next boundary will observe it.
    public function gate():array
    {
        if ($this->apiLock===null||$this->poisoned) throw new ApiFailure('coordination_error');
        if ($this->expired()) return $this->outcome('deadline');
        if (($p=$this->higher($this->priority))!==null) return $this->outcome('priority_yield',$p);
        $now=$this->now();return $this->quotaGate($this->state($now),$now);
    }
    // Optional engine hook checks priority only. All actual HTTP calls must
    // use the guarded budget, which preserves exact deadline/quota reasons.
    public function mayContinue():bool
    {
        if ($this->apiLock===null||$this->poisoned) throw new ApiFailure('coordination_error');
        return $this->higher($this->priority)===null;
    }
    public function budget(int $limit, ?callable $beforeRequest=null):RequestBudget
    {
        if ($this->apiLock===null||$this->issued||$limit<1||$limit>$this->policy['window_limit']) throw new \LogicException('invalid_coordinated_budget');
        $this->issued=true;$epoch=$this->epoch;
        return new RequestBudget($limit,function()use($epoch,$beforeRequest){if ($beforeRequest!==null) $beforeRequest();$this->reserve($epoch);},function(?string $retry)use($epoch){$this->publish429($epoch,$retry);});
    }
    private function activeEpoch(int $epoch):void
    { if ($this->apiLock===null||$this->epoch!==$epoch||$this->poisoned) throw new ApiFailure('coordination_error'); }
    private function reserve(int $epoch):void
    {
        $this->activeEpoch($epoch);
        $g=$this->gate();if ($g['decision']!=='ready') throw new ApiFailure($g['decision'],0,$g['retry_after']);
        $now=$this->now();$s=$this->state($now);$g=$this->quotaGate($s,$now);
        if ($g['decision']!=='ready') throw new ApiFailure($g['decision'],0,$g['retry_after']);
        $s['requests'][]=$now;
        // Reserve durably BEFORE transport; crashes may overcount, never refund.
        try {$this->save($s);}catch(\Throwable $e){$this->poisoned=true;throw new ApiFailure('coordination_error');}
    }
    private function retrySeconds(?string $retry,int $now):int
    {
        if ($retry!==null) {
            $retry=trim($retry);
            if (preg_match('/^[0-9]+$/D',$retry)) {
                $digits=ltrim($retry,'0');$digits=$digits===''?'0':$digits;
                if (strlen($digits)>strlen((string)PHP_INT_MAX)||(strlen($digits)===strlen((string)PHP_INT_MAX)&&strcmp($digits,(string)PHP_INT_MAX)>0)) return PHP_INT_MAX;
                return max(1,(int)$digits);
            }
            if (preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D',$retry)) {
                $d=\DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \\G\\M\\T',$retry,new \DateTimeZone('UTC'));
                if ($d!==false&&$d->format('D, d M Y H:i:s \\G\\M\\T')===$retry) return max(1,$d->getTimestamp()-$now);
            }
        }
        return $this->policy['cooldown_fallback_seconds'];
    }
    private function publish429(int $epoch,?string $retry):void
    {
        // Publish even if a higher priority arrived or deadline elapsed DURING
        // the request. Never shorten a live cooldown.
        try {
            $this->activeEpoch($epoch);$now=$this->now();$s=$this->state($now);
            $until=$now+min(PHP_INT_MAX-$now,$this->retrySeconds($retry,$now));
            $s['cooldown_until']=max($s['cooldown_until'],$until);$this->save($s);
        } catch (\Throwable $e) { $this->poisoned=true;throw new ApiFailure('coordination_error',429,$retry); }
    }
    public function leaveLane():void
    {
        self::release($this->apiLock);self::release($this->intent);
        if ($this->priority>0) $this->lastLane=$this->priority;
        $this->priority=0;$this->issued=false;
    }
    public function close():void
    { $this->leaveLane();self::release($this->groupLock);$this->closed=true; }
    public function __destruct() { $this->close(); }
}
