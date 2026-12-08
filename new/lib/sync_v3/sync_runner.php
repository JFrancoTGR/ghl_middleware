<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/capisoft_client.php';
require_once __DIR__ . '/partition.php';
require_once __DIR__ . '/lane_runner.php';

// All processes must use ONE private root. A per-project snapshot lock prevents
// two groups from migrating checkpoints using competing CAPISoft snapshots.
// Daily announces intent before waiting; historical yields at its next API boundary.
final class SyncRunner
{
    private array $config;
    private string $root;
    private CapisoftClient $capi;
    private HttpClient $ghlHttp;
    private string $ghlToken;
    private $clock;

    public function __construct(array $config,string $root,CapisoftClient $capi,HttpClient $ghlHttp,string $ghlToken,?callable $clock=null)
    {
        $this->config=$config; $this->root=self::privateRoot($root); $this->capi=$capi;
        $this->ghlHttp=$ghlHttp; $this->ghlToken=$ghlToken;
        $this->clock=$clock??static function(): \DateTimeImmutable { return new \DateTimeImmutable('now'); };
        if (!is_int($config['project_id']??null)||$config['project_id']<1||!Checkpoint::isDate($config['since_date']??null)||
            !is_int($config['batch_size']??null)||$config['batch_size']<1||$config['batch_size']>1000) throw new \InvalidArgumentException('invalid_runner_config');
        new \DateTimeZone($config['timezone']);
        foreach (['admission_wait_ms','retry_seconds','review_retry_seconds'] as $key) {
            $v=$config['runner'][$key]??null;
            if (!is_int($v)||$v<1||$v>86400) throw new \InvalidArgumentException('invalid_runner_policy');
        }
        foreach (Checkpoint::LANES as $lane) {
            $limit=$config['budgets'][$lane]??null;
            $minimum=strpos($lane,'stage_')===0?17:12;
            if (!is_int($limit)||$limit<$minimum||$limit>($config['coordination']['window_limit']??0)) throw new \InvalidArgumentException('invalid_lane_budget');
        }
    }
    private static function privateRoot(string $path): string
    {
        $root=realpath($path);
        if ($root===false||!is_dir($root)||!is_writable($root)) throw new \InvalidArgumentException('private_root_required');
        // Refuse repository/deployment tree, document root, and common web roots.
        $norm=static function(string $s):string { return strtolower(rtrim(str_replace('\\','/',$s),'/')); };
        $r=$norm($root);
        $forbidden=[dirname(__DIR__,3)];
        if (!empty($_SERVER['DOCUMENT_ROOT'])&&realpath($_SERVER['DOCUMENT_ROOT'])!==false) $forbidden[]=realpath($_SERVER['DOCUMENT_ROOT']);
        foreach ($forbidden as $base) {
            $b=$norm($base); if ($r===$b||strpos($r,$b.'/')===0) throw new \InvalidArgumentException('private_root_inside_web_tree');
        }
        if (preg_match('~/(?:public_html|htdocs|httpdocs|wwwroot)(?:/|$)~i',$r)) throw new \InvalidArgumentException('private_root_inside_web_tree');
        if (DIRECTORY_SEPARATOR!=='\\'&&((fileperms($root)&0077)!==0)) throw new \InvalidArgumentException('private_root_permissions');
        return $root;
    }
    private function directory(string $name):string
    {
        $p=$this->root.DIRECTORY_SEPARATOR.$name;
        if (!is_dir($p)&&!@mkdir($p,0700)&&!is_dir($p)) throw new \RuntimeException('runner_mkdir_failed');
        if (is_link($p)||realpath($p)!==$p||!is_writable($p)) throw new \RuntimeException('invalid_runner_directory');
        if (DIRECTORY_SEPARATOR!=='\\'&&((fileperms($p)&0077)!==0)) throw new \RuntimeException('runner_directory_permissions');
        return $p;
    }
    private function now():\DateTimeImmutable { return ($this->clock)(); }
    private function day():string { return $this->now()->setTimezone(new \DateTimeZone($this->config['timezone']))->format('Y-m-d'); }
    private function snapshotLock()
    {
        $path=$this->root.DIRECTORY_SEPARATOR.'snapshot-project-'.$this->config['project_id'].'.lock';
        $fp=@fopen($path,'c+b'); if ($fp===false) throw new \RuntimeException('snapshot_lock_open_failed');
        if (DIRECTORY_SEPARATOR!=='\\'&&!@chmod($path,0600)) { fclose($fp);throw new \RuntimeException('snapshot_lock_permissions'); }
        $end=hrtime(true)+$this->config['runner']['admission_wait_ms']*1000000;
        do {
            $blocked=0;
            if (flock($fp,LOCK_EX|LOCK_NB,$blocked)) return $fp;
            if ($blocked!==1) { fclose($fp);throw new \RuntimeException('snapshot_lock_failed'); }
            if (hrtime(true)>=$end) { fclose($fp);return null; }
            usleep(50000);
        } while (true);
    }
    private function enter(PriorityCoordinator $coord,string $lane,string $day):array
    {
        $end=hrtime(true)+$this->config['runner']['admission_wait_ms']*1000000;
        do {
            if ($this->day()!==$day) return ['decision'=>'day_changed'];
            $g=$coord->enterLane($lane);
            if ($g['decision']!=='lock_busy'||hrtime(true)>=$end) return $g;
            usleep(50000);
        } while (true);
    }
    // No network calls until duplicate/group and project snapshot locks acquired.
    // Tests may use a productive mode ONLY with injected mock transports; the CLI
    // independently enforces the deployment activation guard.
    public function run(string $group,string $mode,string $level='normal'):array
    {
        if (!in_array($group,['daily','historical'],true)||!in_array($mode,['dry_run','productive'],true)||!in_array($level,['normal','debug'],true)) throw new \InvalidArgumentException('invalid_runner_mode');
        $c=$this->config;$project=$c['project_id'];
        $out=['ok'=>true,'project_id'=>$project,'group'=>$group,'mode'=>$mode,'run_id'=>bin2hex(random_bytes(16)),
            'capisoft_fetches'=>0,'capisoft_requests'=>0,'capisoft_pages'=>0,'capisoft_page_size'=>CapisoftClient::PAGE_SIZE,'fetch_id'=>null,'today'=>null,'partition_stats'=>null,'lane_counts'=>null,'handoff'=>null,'lanes'=>[],'ghl_requests'=>0,'stop_reason'=>null];
        $coord=null;$lock=null;$logger=null;$metrics=null;$budget=null;$phase='storage_error';
        try {
            $stateRoot=$this->directory('state');$logs=$this->directory('logs');$coordRoot=$this->directory('coordination');
            $phase='coordination_error';
            $coord=new PriorityCoordinator($coordRoot,$c['ghl_location_id'],$project,$group,$c['coordination'],
                function():int { return $this->now()->getTimestamp(); });
            if (!$coord->start()) { $out['stop_reason']='lock_busy';return $out; }
            $phase='storage_error';
            $lock=$this->snapshotLock();
            if ($lock===null) { $out['stop_reason']='lock_busy';return $out; }
            $day=$this->day();$out['today']=$day;
            $phase='capisoft_error';++$out['capisoft_fetches'];$fetch=$this->capi->fetch($project);
            $out['capisoft_requests']=$fetch['requests'];$out['capisoft_pages']=$fetch['pages'];
            $out['fetch_id']=bin2hex(random_bytes(16));
            if ($this->day()!==$day) { $out['stop_reason']='day_changed';return $out; }
            $p=partition($fetch['rows'],$c,$this->now());
            if ($p['today']!==$day) { $out['stop_reason']='day_changed';return $out; }
            $out['partition_stats']=$p['stats'];$out['lane_counts']=array_map('count',$p['groups']);
            // Complete source index includes other dates and stages, not just this lane.
            $index=new IdentityIndex($project,$fetch['rows']);
            $phase='storage_error';$stores=[];
            foreach (Checkpoint::LANES as $lane) $stores[$lane]=new CheckpointStore($stateRoot,$project,$lane,$mode);
            $out['handoff']=PendingHandoff::transfer($stores,$p['groups'],$day,$project);
            $lanes=$group==='daily'?array_slice(Checkpoint::LANES,0,2):array_slice(Checkpoint::LANES,2,2);
            foreach ($lanes as $lane) {
                $phase='storage_error';$metrics=new RunMetrics($mode,$c['budgets'][$lane]);$budget=null;
                $metrics->setFetch($out['fetch_id'],count($fetch['rows']),$fetch['elapsed_ms'],$fetch['bytes']);
                $metrics->setEligible(count($p['groups'][$lane]));
                foreach (['in'=>'pending_transferred_in','out'=>'pending_transferred_out','unclassified'=>'pending_unclassified'] as $k=>$counter) {
                    $n=$out['handoff'][$lane][$k];if ($n>0) $metrics->increment($counter,$n);
                }
                $metrics->setPending(count($stores[$lane]->load()['pending']));
                $logger=new JsonlLogger($logs,$project,$lane,$mode,$level);$logger->start();
                $phase='coordination_error';$g=$this->enter($coord,$lane,$day);
                if ($g['decision']!=='admitted') {
                    LaneRunner::recordGate($metrics,$logger,$g);$result=['stop_reason'=>$g['decision'],'abort_group'=>true];
                } else {
                    $checkDay=function()use($day):void { if ($this->day()!==$day) throw new ApiFailure('day_changed'); };
                    $budget=$coord->budget($c['budgets'][$lane],$checkDay);
                    $phase='unexpected_error';
                    $ghl=new GhlClient($this->ghlHttp,$budget,$this->ghlToken,$c['ghl_location_id'],$mode,$c);
                    $resolver=new IdentityResolver($ghl,$index,$c['ghl_pipeline_id'],$c['ghl_location_id']);
                    $engine=strpos($lane,'stage_')===0?new StageEngine($ghl,$resolver,$c):new TerminalEngine($ghl,$resolver,$c);
                    $phase='storage_error';
                    $result=LaneRunner::run($stores[$lane],$p['groups'][$lane],$day,$lane,$mode,$budget,$metrics,$logger,
                        static function($row)use($engine,$coord){return $engine->reconcile($row,[$coord,'mayContinue']);},
                        function()use($coord,$day){return $this->day()===$day?$coord->gate():['decision'=>'day_changed'];},
                        function(){return $this->now()->getTimestamp();},$c['runner'],$c['batch_size']);
                    $metrics->captureBudget($budget);
                    $metrics->captureApiResources($coord->resourceMetrics());
                }
                $logger->end($metrics,$result['stop_reason']);
                $out['lanes'][$lane]=['stop_reason'=>$result['stop_reason'],'run_id'=>$logger->runId()]+$metrics->summary();
                $out['ghl_requests']+=$budget===null?0:$budget->used();
                $logger=null;$metrics=null;$budget=null;
                // Only release once the lane has saved its progress and RUN_END.
                $coord->leaveLane();
                if ($result['abort_group']) { $out['stop_reason']=$result['stop_reason'];break; }
            }
            $out['stop_reason']=$out['stop_reason']??'completed';
            if (in_array($out['stop_reason'],['coordination_error','write_error','lookup_error'],true)) $out['ok']=false;
            return $out;
        } catch (\Throwable $e) {
            $out['ok']=false;$out['stop_reason']=$e instanceof RunnerEngineFailure?'unexpected_error':$phase;
            if ($e instanceof ApiFailure) {
                $out['http']=$e->status;
                if ($phase==='capisoft_error') { $out['capisoft_requests']=$this->capi->requestsAttempted();$out['capisoft_failure_reason']=$e->reason; }
                if ($phase!=='capisoft_error'&&$e->reason==='coordination_error') $out['stop_reason']='coordination_error';
            }
            if ($budget!==null) $out['ghl_requests']+=$budget->used();
            // Never include exception text, stack traces, raw source or identifiers.
            // Best effort RUN_END; storage/log errors must not permit later writes.
            if ($logger!==null&&$metrics!==null) {
                try {
                    if ($budget!==null) {
                        $metrics->captureBudget($budget);
                        $metrics->captureApiResources($coord->resourceMetrics());
                    }
                    try { $metrics->setPending(count($stores[$lane]->load()['pending'])); }
                    catch (\Throwable $ignored) { $metrics->clearPendingMeasurement(); }
                    $logger->error($out['stop_reason']);$logger->end($metrics,$out['stop_reason']);
                    $out['lanes'][$lane]=['stop_reason'=>$out['stop_reason'],'run_id'=>$logger->runId()]+$metrics->summary();
                } catch (\Throwable $ignored) { $out['log_incomplete']=true; }
            }
            return $out;
        } finally {
            if ($coord!==null) $coord->close();
            if (is_resource($lock)) { flock($lock,LOCK_UN);fclose($lock); }
        }
    }
}

// Explicit opt-in will only be enabled after the pilot's mapping/API QA.
function syncCli(array $argv,array $config,string $group): int
{
    $mode='dry_run';$level='normal';$seen=[];
    foreach (array_slice($argv,1) as $arg) {
        if (!preg_match('/^--(mode|log-level)=(.+)$/D',$arg,$m)||isset($seen[$m[1]])) { fwrite(STDERR,"SYNC_V3_INVALID_ARGUMENT\n");return 2; }
        $seen[$m[1]]=true;
        if ($m[1]==='mode') $mode=$m[2];else $level=$m[2];
    }
    if (!in_array($mode,['dry_run','productive'],true)||!in_array($level,['normal','debug'],true)) { fwrite(STDERR,"SYNC_V3_INVALID_ARGUMENT\n");return 2; }
    if ($mode==='productive'&&(($config['productive_enabled']??false)!==true||getenv('SYNC_V3_ALLOW_PRODUCTIVE')!=='1')) { fwrite(STDERR,"SYNC_V3_PRODUCTIVE_DISABLED\n");return 2; }
    $runner=new SyncRunner($config,\env_required('SYNC_V3_STORAGE_ROOT'),new CapisoftClient(new HttpClient(),\env_required('CAPISOFT_TOKEN')),new HttpClient(),\env_required('GHL_TOKEN'));
    $result=$runner->run($group,$mode,$level);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),PHP_EOL;
    return $result['ok']?0:1;
}
