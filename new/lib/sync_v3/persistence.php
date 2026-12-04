<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/checkpoint.php';

// Storage root must be provided by the entrypoint, outside the public document root.
// No API calls or credentials. Stable sidecar lock; never lock the JSON being replaced.
final class CheckpointStore
{
    private string $path;
    private int $projectId;
    private string $lane;
    private string $mode;
    public function __construct(string $root,int $projectId,string $lane,string $mode)
    {
        Checkpoint::initial($projectId,$lane,$mode);
        if (trim($root) === '' || !is_dir($root)) throw new \InvalidArgumentException('storage_root_must_exist');
        $dir = rtrim($root,'/\\') . DIRECTORY_SEPARATOR . $mode . DIRECTORY_SEPARATOR . 'project-' . $projectId;
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new \RuntimeException('storage_mkdir_failed');
        $this->path = $dir . DIRECTORY_SEPARATOR . $lane . '.json';
        $this->projectId=$projectId; $this->lane=$lane; $this->mode=$mode;
    }
    public function path(): string { return $this->path; }
    private function locked(int $kind,callable $fn)
    {
        $lock = @fopen($this->path . '.lock','c+b');
        if ($lock === false) throw new \RuntimeException('storage_lock_open_failed');
        try {
            if (!flock($lock,$kind)) throw new \RuntimeException('storage_lock_failed');
            return $fn();
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }
    private function readUnlocked(): array
    {
        clearstatcache(true,$this->path);
        if (!file_exists($this->path)) return Checkpoint::initial($this->projectId,$this->lane,$this->mode);
        $raw = @file_get_contents($this->path);
        if ($raw === false) throw new \RuntimeException('storage_read_failed');
        try { $s = json_decode($raw,true,512,JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new \RuntimeException('storage_invalid_json'); }
        if (!is_array($s)) throw new \RuntimeException('storage_invalid_shape');
        Checkpoint::validate($s,$this->projectId,$this->lane,$this->mode);
        return $s;
    }
    public function load(): array
    {
        return $this->locked(LOCK_SH,function() { return $this->readUnlocked(); });
    }
    // Optimistic concurrency: never overwrite a checkpoint that advanced since load().
    public function save(array $s,int $expectedRevision): array
    {
        Checkpoint::validate($s,$this->projectId,$this->lane,$this->mode);
        if ($s['revision'] !== $expectedRevision) throw new \RuntimeException('storage_revision_mismatch');
        return $this->locked(LOCK_EX,function() use ($s,$expectedRevision) {
            $current = $this->readUnlocked();
            if ($current['revision'] !== $expectedRevision) throw new \RuntimeException('storage_stale_revision');
            ++$s['revision'];
            $data = json_encode($s,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $tmp = tempnam(dirname($this->path),'.sync-v3-');
            if ($tmp === false) throw new \RuntimeException('storage_temp_failed');
            try {
                if (realpath(dirname($tmp)) !== realpath(dirname($this->path))) throw new \RuntimeException('storage_temp_wrong_directory');
                if (DIRECTORY_SEPARATOR !== '\\' && !@chmod($tmp,0600)) throw new \RuntimeException('storage_permissions_failed');
                $fp = @fopen($tmp,'wb');
                if ($fp === false) throw new \RuntimeException('storage_temp_open_failed');
                try {
                    $written = 0; $length = strlen($data);
                    while ($written < $length) {
                        $n = fwrite($fp,substr($data,$written));
                        if ($n === false || $n === 0) throw new \RuntimeException('storage_write_failed');
                        $written += $n;
                    }
                    if (!fflush($fp)) throw new \RuntimeException('storage_flush_failed');
                    if (function_exists('fsync') && !fsync($fp)) throw new \RuntimeException('storage_fsync_failed');
                } finally { fclose($fp); }
                // Never unlink the live state before rename. Failure leaves prior state intact.
                if (!@rename($tmp,$this->path)) throw new \RuntimeException('storage_replace_failed');
                return $s;
            } finally { if (is_file($tmp)) @unlink($tmp); }
        });
    }
}
