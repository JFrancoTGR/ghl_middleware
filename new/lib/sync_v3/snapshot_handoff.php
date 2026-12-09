<?php
declare(strict_types=1);
namespace SyncV3;

// Snapshot demand is distinct from API demand. All participants must use
// the same private root and the existing per-project snapshot lock path.
// No network, checkpoint access or API lock acquisition in this class.
final class SnapshotHandoff
{
    private string $root;
    private int $project;
    private string $group;
    private $request=null;
    private $snapshot=null;
    private bool $closed=false;

    public function __construct(string $root,int $project,string $group)
    {
        $real=realpath($root);
        if ($real===false||!is_dir($real)||!is_writable($real)||$project<1||!in_array($group,['daily','historical'],true)) throw new \InvalidArgumentException('invalid_snapshot_scope');
        if (DIRECTORY_SEPARATOR!=='\\'&&(fileperms($real)&0077)!==0) throw new \InvalidArgumentException('invalid_snapshot_permissions');
        $this->root=$real;$this->project=$project;$this->group=$group;
    }
    private function path(bool $request):string
    { return $this->root.DIRECTORY_SEPARATOR.($request?'snapshot-daily-waiter-project-':'snapshot-project-').$this->project.'.lock'; }
    private function lock(bool $request)
    {
        $path=$this->path($request);
        if (is_link($path)) throw new \RuntimeException('snapshot_lock_symlink');
        $fp=@fopen($path,'c+b');
        if ($fp===false) throw new \RuntimeException('snapshot_lock_open_failed');
        if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($path,0600)) { fclose($fp);throw new \RuntimeException('snapshot_lock_permissions'); }
        $blocked=0;
        if (flock($fp,LOCK_EX|LOCK_NB,$blocked)) return $fp;
        fclose($fp);
        if ($blocked===1) return null;
        throw new \RuntimeException('snapshot_lock_failed');
    }
    private static function release(&$fp):void
    { if (is_resource($fp)) { flock($fp,LOCK_UN);fclose($fp); } $fp=null; }
    private function ensureOpen():void
    { if ($this->closed) throw new \LogicException('snapshot_handoff_closed'); }

    // Daily calls this only after its duplicate/group lock is acquired.
    // Contention may be a transient Historical probe; caller must bound retries.
    public function announceDailyWaiter():bool
    {
        $this->ensureOpen();
        if ($this->group!=='daily'||$this->request!==null||$this->snapshot!==null) throw new \LogicException('invalid_snapshot_waiter');
        $this->request=$this->lock(true);
        return $this->request!==null;
    }
    public function dailyWaiting():bool
    {
        $this->ensureOpen();
        if ($this->group!=='historical') throw new \LogicException('invalid_snapshot_probe');
        $fp=$this->lock(true);
        if ($fp===null) return true;
        self::release($fp);return false;
    }
    // Nonblocking. Daily must announce first; Historical must not race an
    // existing waiter for the snapshot. The second probe closes the common
    // check/acquire race; a later arrival is handled at a safe runner boundary.
    public function tryAcquire():bool
    {
        $this->ensureOpen();
        if ($this->snapshot!==null||($this->group==='daily'&&$this->request===null)) throw new \LogicException('invalid_snapshot_acquisition');
        if ($this->group==='historical'&&$this->dailyWaiting()) return false;
        $this->snapshot=$this->lock(false);
        if ($this->snapshot===null) return false;
        try {
            if ($this->group==='historical'&&$this->dailyWaiting()) { $this->releaseSnapshot();return false; }
            // Demand for the snapshot ends once Daily has acquired it.
            self::release($this->request);
            return true;
        } catch (\Throwable $e) { $this->releaseSnapshot();throw $e; }
    }
    public function ownsSnapshot():bool { return is_resource($this->snapshot); }
    public function releaseSnapshot():void { self::release($this->snapshot); }
    // Cancellation/timeout must withdraw the waiter even if never admitted.
    public function close():void
    { $this->releaseSnapshot();self::release($this->request);$this->closed=true; }
    public function __destruct() { $this->close(); }
}
