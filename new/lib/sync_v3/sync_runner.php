<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/capisoft_client.php';
require_once __DIR__ . '/partition.php';
require_once __DIR__ . '/lane_runner.php';
require_once __DIR__ . '/admission_retry.php';
require_once __DIR__ . '/snapshot_handoff.php';
require_once __DIR__ . '/service_observer.php';
require_once __DIR__ . '/adaptive_runtime_config.php';

// All processes must use ONE private root. A per-project snapshot lock prevents
// two groups from migrating checkpoints using competing CAPISoft snapshots.
// Legacy mode announces Daily before snapshot; demand-aware mode announces
// only runnable lanes after the snapshot and pending handoff.
final class SyncRunner
{
    private array $config;
    private string $root;
    private CapisoftClient $capi;
    private HttpClient $ghlHttp;
    private string $ghlToken;
    private $clock;

    public function __construct(array $config,string $root,CapisoftClient $capi,HttpClient $ghlHttp,string $ghlToken,?callable $clock=null,private ?array $adaptiveProjects=null)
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
        $priorityWait=array_key_exists('priority_admission_wait_ms',$config['coordination'])?$config['coordination']['priority_admission_wait_ms']:0;
        if (!is_int($priorityWait)||$priorityWait<0||$priorityWait>5000||
            ($priorityWait>0&&($config['coordination']['demand_aware_admission']??false)!==true)) {
            throw new \InvalidArgumentException('invalid_admission_retry_policy');
        }
        $boundaryWait=array_key_exists('boundary_priority_wait_ms',$config['coordination'])?$config['coordination']['boundary_priority_wait_ms']:0;
        if (!is_int($boundaryWait)||$boundaryWait<0||$boundaryWait>5000||
            ($boundaryWait>0&&($config['coordination']['demand_aware_admission']??false)!==true)) {
            throw new \InvalidArgumentException('invalid_boundary_recovery_policy');
        }
        $snapshotEnabled=array_key_exists('snapshot_handoff_enabled',$config['coordination'])?$config['coordination']['snapshot_handoff_enabled']:false;
        if (!is_bool($snapshotEnabled)||($snapshotEnabled&&($config['coordination']['demand_aware_admission']??false)!==true)) {
            throw new \InvalidArgumentException('invalid_snapshot_handoff_policy');
        }
        $refreshWait=array_key_exists('snapshot_refresh_wait_ms',$config['coordination'])?$config['coordination']['snapshot_refresh_wait_ms']:0;
        if (!is_int($refreshWait)||$refreshWait<0||$refreshWait>30000||($refreshWait>0&&!$snapshotEnabled)) {
            throw new \InvalidArgumentException('invalid_snapshot_refresh_policy');
        }
        $independent=array_key_exists('historical_lane_independence',$config['coordination'])?$config['coordination']['historical_lane_independence']:false;
        if (!is_bool($independent)||($independent&&!$snapshotEnabled)) throw new \InvalidArgumentException('invalid_lane_independence_policy');
        $memory=array_key_exists('service_memory_enabled',$config['coordination'])?$config['coordination']['service_memory_enabled']:false;
        if (!is_bool($memory)||($memory&&($config['coordination']['demand_aware_admission']??false)!==true)) throw new \InvalidArgumentException('invalid_service_memory_policy');
        if ($adaptiveProjects===null) AdaptiveRuntimeConfig::assertRuntimeDisabled($config['coordination']);
        elseif (!AdaptiveRuntimeConfig::normalize($config['coordination'])['adaptive_priority_enabled']) throw new \InvalidArgumentException('adaptive_session_scope');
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
    // One wait budget for the marker AND snapshot, never holding api.lock.
    private function acquireHandoff(SnapshotHandoff $handoff,string $group):bool
    {
        $end=hrtime(true)+$this->config['runner']['admission_wait_ms']*1000000;
        $announced=$group!=='daily';
        do {
            if (!$announced) $announced=$handoff->announceDailyWaiter();
            if ($announced&&$handoff->tryAcquire()) return true;
            $remaining=$end-hrtime(true);
            if ($remaining<=0) return false;
            usleep(min(50000,(int)ceil($remaining/1000)));
            if (hrtime(true)>=$end) return false;
        } while (true);
    }
    // Reacquisition and readmission share the original monotonic deadline.
    // A timeout is a safe deferral, not permission to reuse the old snapshot.
    private function refreshGuard(PriorityCoordinator $coord,string $day,int $end):?string
    {
        if ($this->day()!==$day) return 'day_changed';
        if ($coord->snapshotDeadlineReached()) return 'deadline';
        return hrtime(true)>=$end?'snapshot_yield':null;
    }
    private function recoverSnapshot(SnapshotHandoff $snapshot,PriorityCoordinator $coord,string $day,int $end):?string
    {
        while (($stop=$this->refreshGuard($coord,$day,$end))===null) {
            if ($snapshot->tryAcquire()) return $this->refreshGuard($coord,$day,$end);
            usleep((int)min(50000,max(1,ceil(($end-hrtime(true))/1000))));
        }
        return $stop;
    }
    private function resumeSnapshotApi(PriorityCoordinator $coord,string $lane,string $day,int $end,callable $snapshotYield):array
    {
        do {
            $stop=$this->refreshGuard($coord,$day,$end);
            if ($stop!==null) return ['decision'=>$stop];
            if ($snapshotYield()) return ['decision'=>'snapshot_yield'];
            $g=$coord->resumeSnapshot($lane,function()use($day){return $this->day()===$day;});
            if (!in_array($g['decision'],['lock_busy','priority_yield'],true)) return $g;
            usleep((int)min(50000,max(1,ceil(($end-hrtime(true))/1000))));
        } while (true);
    }
    private function enter(PriorityCoordinator $coord,string $lane,string $day,?callable $snapshotYield=null,?int $refreshEnd=null):array
    {
        $priorityWait=$this->config['coordination']['priority_admission_wait_ms']??0;
        if ($priorityWait>0) {
            return AdmissionRetry::wait(
                function()use($coord,$lane,$day,$snapshotYield,$refreshEnd){
                    if ($refreshEnd!==null&&($stop=$this->refreshGuard($coord,$day,$refreshEnd))!==null) return ['decision'=>$stop];
                    if ($snapshotYield!==null&&$snapshotYield()) return ['decision'=>'snapshot_yield'];
                    return $coord->enterLane($lane);
                },
                function()use($day){return $this->day()===$day;},
                $this->config['runner']['admission_wait_ms'],$priorityWait);
        }
        // Preserve the exact legacy admission loop when B1 is disabled.
        $end=hrtime(true)+$this->config['runner']['admission_wait_ms']*1000000;
        do {
            if ($this->day()!==$day) return ['decision'=>'day_changed'];
            if ($refreshEnd!==null&&($stop=$this->refreshGuard($coord,$day,$refreshEnd))!==null) return ['decision'=>$stop];
            if ($snapshotYield!==null&&$snapshotYield()) return ['decision'=>'snapshot_yield'];
            $g=$coord->enterLane($lane);
            if ($g['decision']!=='lock_busy'||hrtime(true)>=$end) return $g;
            usleep(50000);
        } while (true);
    }
    // Reuse the exact admission probe; memory never performs its own scan.
    private static function probeDemand(CheckpointStore $store,array $rows,string $day,int $now,int $batch,array $seen,int $retries,?ServiceObserver $observer):bool
    {
        $runnable=LaneRunner::hasRunnableWork($store,$rows,$day,$now,$batch,$seen,$retries);
        if ($observer!==null) $observer->probe($runnable,$now);
        return $runnable;
    }
    // Called only after releasing the API and lane intent. Group exclusion
    // stays held so the next same-lane invocation cannot overtake this batch.
    private static function flushMemory(ServiceObserver $observer,RunMetrics $metrics):void
    {
        try { $metrics->setServiceMemory($observer->flush()); }
        catch (\Throwable $ignored) {
            $metrics->setServiceMemory(['status'=>'storage_error','observations_captured'=>0,
                'observations_persisted'=>0,'capture_errors'=>0,'revision'=>null,'evidence_counts'=>[]]);
        }
    }
    // No network calls until duplicate/group and project snapshot locks acquired.
    // Tests may use a productive mode ONLY with injected mock transports; the CLI
    // independently enforces the deployment activation guard.
    public function run(string $group,string $mode,string $level='normal'):array
    {
        if (!in_array($group,['daily','historical'],true)||!in_array($mode,['dry_run','productive'],true)||!in_array($level,['normal','debug'],true)) throw new \InvalidArgumentException('invalid_runner_mode');
        $c=$this->config;$project=$c['project_id'];
        $demandAware=($c['coordination']['demand_aware_admission']??false)===true;
        $memoryEnabled=($c['coordination']['service_memory_enabled']??false)===true;
        $out=['ok'=>true,'project_id'=>$project,'group'=>$group,'mode'=>$mode,'run_id'=>bin2hex(random_bytes(16)),
            'capisoft_fetches'=>0,'capisoft_requests'=>0,'capisoft_pages'=>0,'capisoft_page_size'=>CapisoftClient::PAGE_SIZE,'fetch_id'=>null,'today'=>null,'partition_stats'=>null,'lane_counts'=>null,'handoff'=>null,'lanes'=>[],'ghl_requests'=>0,'stop_reason'=>null];
        $coord=null;$lock=null;$snapshot=null;$snapshotYield=null;$logger=null;$metrics=null;$budget=null;$phase='storage_error';$observer=null;
        $refreshWait=$group==='historical'?($c['coordination']['snapshot_refresh_wait_ms']??0):0;
        $refreshUsed=false;$refreshFetching=false;$refreshEnd=null;
        $independent=$group==='historical'&&($c['coordination']['historical_lane_independence']??false)===true;
        try {
            $stateRoot=$this->directory('state');$logs=$this->directory('logs');$coordRoot=$this->directory('coordination');
            $phase='coordination_error';
            $adaptive=$this->adaptiveProjects===null?null:new AdaptiveRuntimeSession($coordRoot,$c['ghl_location_id'],$project,$mode,$c['coordination'],$this->adaptiveProjects);
            $coord=new PriorityCoordinator($coordRoot,$c['ghl_location_id'],$project,$group,$c['coordination'],
                function():int { return $this->now()->getTimestamp(); },adaptive:$adaptive);
            if (!$coord->start()) { $out['stop_reason']='lock_busy';return $out; }
            $phase='storage_error';
            if (($c['coordination']['snapshot_handoff_enabled']??false)===true) {
                $snapshot=new SnapshotHandoff($this->root,$project,$group);
                if (!$this->acquireHandoff($snapshot,$group)) { $out['stop_reason']='lock_busy';return $out; }
                if ($group==='historical') $snapshotYield=static function()use($snapshot):bool {
                    if (!$snapshot->ownsSnapshot()) throw new \LogicException('snapshot_not_owned');
                    return $snapshot->dailyWaiting();
                };
            } else {
                $lock=$this->snapshotLock();
                if ($lock===null) { $out['stop_reason']='lock_busy';return $out; }
            }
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
                $observer=$memoryEnabled?new ServiceObserver($this->root,$c['ghl_location_id'],$project,$lane,$mode,
                    function():int{return $this->now()->getTimestamp();}):null;
                $continuation=$refreshWait>0?['processed'=>0,'seen'=>[],'retry_budget'=>null,'retries'=>0]:null;
                $admissionRecorded=false;$refreshEnd=null;
                do {
                    // Only admission or a pre-record gate may certify a local deferral.
                    // A result returned by an engine mid-record is deliberately excluded.
                    $safeLaneDeferral=false;
                    // Probe under the project snapshot lock. Frozen time is used
                    // for the no-work path so a retry becoming due cannot turn it
                    // into unadmitted API work. No extra clock read in legacy mode.
                    $phase='storage_error';
                    $probe=$demandAware?$this->now():null;
                    $probeNow=$probe===null?0:$probe->getTimestamp();
                    if ($demandAware&&$probe->setTimezone(new \DateTimeZone($c['timezone']))->format('Y-m-d')!==$day) {
                        LaneRunner::recordGate($metrics,$logger,['decision'=>'day_changed']);
                        $result=['stop_reason'=>'day_changed','abort_group'=>true];
                    } elseif ($refreshEnd!==null&&($stop=$this->refreshGuard($coord,$day,$refreshEnd))!==null) {
                        LaneRunner::recordGate($metrics,$logger,['decision'=>$stop]);
                        $result=['stop_reason'=>$stop,'abort_group'=>true];
                    } elseif ($snapshotYield!==null&&$snapshotYield()) {
                        $result=['stop_reason'=>'snapshot_yield','abort_group'=>true];
                    } elseif ($demandAware&&!self::probeDemand($stores[$lane],$p['groups'][$lane],$day,$probeNow,$c['batch_size'],$continuation['seen']??[],$continuation['retries']??0,$observer)) {
                        // Preserve the original checkpoint/cycle bookkeeping, but
                        // never publish intent, take api.lock or construct a GHL client.
                        $idleGuard=static function(){throw new \LogicException('unexpected_idle_work');};
                        $idleBudget=$budget??new RequestBudget($c['budgets'][$lane],$idleGuard);
                        $result=LaneRunner::run($stores[$lane],$p['groups'][$lane],$day,$lane,$mode,$idleBudget,$metrics,$logger,
                            $idleGuard,$idleGuard,static function()use($probeNow){return $probeNow;},$c['runner'],$c['batch_size'],$continuation,$observer);
                        $metrics->captureBudget($idleBudget);
                    } else {
                        $phase='coordination_error';
                        if ($adaptive!==null) {
                            $coord->bindAdaptiveLane($lane,$observer,function(int $now)use($stores,$lane,$p,$day,$c,$continuation,$observer):bool {
                                if ((new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone($c['timezone']))->format('Y-m-d')!==$day) return false;
                                return self::probeDemand($stores[$lane],$p['groups'][$lane],$day,$now,$c['batch_size'],$continuation['seen']??[],$continuation['retries']??0,$observer);
                            },static function(int $now)use($stores,$lane):bool {
                                // A prior mid-record yield may have spent a full promoted grant.
                                // Let due durable recovery run with the original nominal budget.
                                foreach ($stores[$lane]->load()['pending'] as $pending) {
                                    if ($pending['retry_at']<=$now&&in_array($pending['reason'],['priority_yield','in_progress','verification_required','partially_applied','write_error','lookup_error'],true)) return true;
                                }
                                return false;
                            });
                        }
                        $g=$budget!==null
                            ?$this->resumeSnapshotApi($coord,$lane,$day,$refreshEnd,$snapshotYield)
                            :$this->enter($coord,$lane,$day,$snapshotYield,$refreshEnd);
                        if ($refreshEnd!==null&&$g['decision']==='admitted'&&($stop=$this->refreshGuard($coord,$day,$refreshEnd))!==null) $g=['decision'=>$stop];
                        if (isset($g['admission'])&&!$admissionRecorded) { $metrics->setAdmission($g['admission']);$admissionRecorded=true; }
                        if ($g['decision']!=='admitted') {
                            $safeLaneDeferral=in_array($g['decision'],['priority_yield','lock_busy'],true);
                            LaneRunner::recordGate($metrics,$logger,$g);$result=['stop_reason'=>$g['decision'],'abort_group'=>true];
                        } else {
                            $checkDay=function()use($day):void { if ($this->day()!==$day) throw new ApiFailure('day_changed'); };
                            if ($budget===null) $budget=$coord->budget($c['budgets'][$lane],$checkDay);
                            if ($refreshEnd!==null) $metrics->markSnapshotReadmitted();
                            $phase='unexpected_error';
                            $ghl=new GhlClient($this->ghlHttp,$budget,$this->ghlToken,$c['ghl_location_id'],$mode,$c);
                            $resolver=new IdentityResolver($ghl,$index,$c['ghl_pipeline_id'],$c['ghl_location_id']);
                            $engine=strpos($lane,'stage_')===0?new StageEngine($ghl,$resolver,$c):new TerminalEngine($ghl,$resolver,$c);
                            $phase='storage_error';
                            $result=LaneRunner::run($stores[$lane],$p['groups'][$lane],$day,$lane,$mode,$budget,$metrics,$logger,
                                static function($row)use($engine,$coord){return $engine->reconcile($row,[$coord,'mayContinue']);},
                                function()use($coord,$day,$group,$c,$metrics,$snapshotYield,&$safeLaneDeferral){
                                    // Only at a pre-record boundary; never interrupt a
                                    // write or verification already in progress.
                                    if ($snapshotYield!==null) {
                                        if ($this->day()!==$day) return ['decision'=>'day_changed'];
                                        if ($snapshotYield()) return ['decision'=>'snapshot_yield'];
                                    }
                                    $wait=$c['coordination']['boundary_priority_wait_ms']??0;
                                    $g=$group!=='historical'||$wait===0
                                        ?($this->day()===$day?$coord->gate():['decision'=>'day_changed'])
                                        :$coord->historicalBoundaryGate(function()use($day){return $this->day()===$day;},$wait);
                                    if (isset($g['boundary_recovery'])) $metrics->setBoundaryRecovery($g['boundary_recovery']);
                                    // A Daily waiter can arrive while B2a is paused.
                                    if ($wait>0&&$group==='historical'&&$g['decision']==='ready'&&$snapshotYield!==null&&$snapshotYield()) return ['decision'=>'snapshot_yield'];
                                    $safeLaneDeferral=in_array($g['decision'],['priority_yield','lock_busy'],true);
                                    return $g;
                                },
                                function(){return $this->now()->getTimestamp();},$c['runner'],$c['batch_size'],$continuation,$observer);
                            $metrics->captureBudget($budget);
                            $metrics->captureApiResources($coord->resourceMetrics());
                        }
                    }
                    if ($result['stop_reason']!=='snapshot_yield'||$refreshWait===0||$refreshUsed||
                        ($budget!==null&&$budget->remaining()===0)) break;
                    if ($snapshot===null||!$snapshot->ownsSnapshot()||!$result['abort_group']) throw new \LogicException('invalid_snapshot_yield');
                    $refreshUsed=true;$refreshEnd=hrtime(true)+$refreshWait*1000000;
                    $metrics->beginSnapshotRefresh();
                    // Drop every old source-dependent object before releasing the
                    // snapshot. Keep the group lock, budget, epoch, and lane metrics.
                    unset($engine,$resolver,$ghl,$index,$p,$fetch);
                    $phase='coordination_error';$coord->suspendForSnapshot();
                    $phase='storage_error';$snapshot->releaseSnapshot();
                    $stop=$this->recoverSnapshot($snapshot,$coord,$day,$refreshEnd);
                    if ($stop!==null) {
                        LaneRunner::recordGate($metrics,$logger,['decision'=>$stop]);
                        $metrics->clearPendingMeasurement();
                        $result=['stop_reason'=>$stop,'abort_group'=>true];break;
                    }
                    $phase='capisoft_error';$refreshFetching=true;++$out['capisoft_fetches'];
                    $fetch=$this->capi->fetch($project);$refreshFetching=false;
                    $out['capisoft_requests']+=$fetch['requests'];$out['capisoft_pages']+=$fetch['pages'];
                    $out['fetch_id']=bin2hex(random_bytes(16));
                    $metrics->setSnapshotRefreshFetch($out['fetch_id'],count($fetch['rows']),$fetch['elapsed_ms'],$fetch['bytes'],$fetch['requests'],$fetch['pages']);
                    if (($stop=$this->refreshGuard($coord,$day,$refreshEnd))!==null) {
                        LaneRunner::recordGate($metrics,$logger,['decision'=>$stop]);$metrics->clearPendingMeasurement();
                        $result=['stop_reason'=>$stop,'abort_group'=>true];break;
                    }
                    $p=partition($fetch['rows'],$c,$this->now());
                    if ($p['today']!==$day) {
                        LaneRunner::recordGate($metrics,$logger,['decision'=>'day_changed']);$metrics->clearPendingMeasurement();
                        $result=['stop_reason'=>'day_changed','abort_group'=>true];break;
                    }
                    $out['partition_stats']=$p['stats'];$out['lane_counts']=array_map('count',$p['groups']);
                    $index=new IdentityIndex($project,$fetch['rows']);
                    $phase='storage_error';
                    $freshHandoff=PendingHandoff::transfer($stores,$p['groups'],$day,$project);
                    foreach (Checkpoint::LANES as $key) {
                        foreach (['in','out'] as $k) $out['handoff'][$key][$k]+=$freshHandoff[$key][$k];
                        $out['handoff'][$key]['unclassified']=$freshHandoff[$key]['unclassified'];
                    }
                    foreach (['in'=>'pending_transferred_in','out'=>'pending_transferred_out','unclassified'=>'pending_unclassified'] as $k=>$counter) {
                        $n=$freshHandoff[$lane][$k];if ($n>0) $metrics->increment($counter,$n);
                    }
                    $metrics->setEligible(count($p['groups'][$lane]));
                    $metrics->setPending(count($stores[$lane]->load()['pending']));
                } while (true);
                // B3: only P3 -> P4, after a certified safe local deferral.
                // Keep the original group deadline and the protected snapshot.
                // A failed/attempted refresh or mid-record stop is not eligible.
                $continueLane=$independent&&$lane==='stage_historical'&&$result['abort_group']&&$safeLaneDeferral&&
                    in_array($result['stop_reason'],['priority_yield','lock_busy'],true)&&$refreshEnd===null&&
                    $snapshot!==null&&$snapshot->ownsSnapshot()&&$this->day()===$day&&!$coord->snapshotDeadlineReached()&&!$snapshotYield();
                if ($continueLane) $metrics->markNextLaneAllowed();
                if ($observer!==null) {
                    $coord->leaveLane();self::flushMemory($observer,$metrics);$observer=null;
                }
                $logger->end($metrics,$result['stop_reason']);
                $out['lanes'][$lane]=['stop_reason'=>$result['stop_reason'],'run_id'=>$logger->runId()]+$metrics->summary();
                $out['ghl_requests']+=$budget===null?0:$budget->used();
                $logger=null;$metrics=null;$budget=null;
                // Legacy ordering stays unchanged; memory mode released above.
                $coord->leaveLane();
                if ($result['stop_reason']==='snapshot_yield') {
                    // A second yield or expired recovery ends this invocation.
                    if ($snapshot===null||!$result['abort_group']) throw new \LogicException('invalid_snapshot_yield');
                    if ($snapshot->ownsSnapshot()) $snapshot->releaseSnapshot();
                }
                if ($result['abort_group']) {
                    // Report the original partial outcome even if P4 completes.
                    // P4 may override it with its own group-wide stop reason.
                    $out['stop_reason']=$result['stop_reason'];
                    if (!$continueLane) break;
                    $out['lane_service_continuations']=($out['lane_service_continuations']??0)+1;
                }
            }
            $out['stop_reason']=$out['stop_reason']??'completed';
            if (in_array($out['stop_reason'],['coordination_error','write_error','lookup_error'],true)) $out['ok']=false;
            if ($adaptive!==null) $out['adaptive']=$adaptive->summary();
            return $out;
        } catch (\Throwable $e) {
            $out['ok']=false;$out['stop_reason']=$e instanceof RunnerEngineFailure?'unexpected_error':$phase;
            if ($e instanceof ApiFailure) {
                $out['http']=$e->status;
                if ($phase==='capisoft_error') { if ($refreshFetching) { $attempts=$this->capi->requestsAttempted();$out['capisoft_requests']+=$attempts;$metrics->setSnapshotRefreshFailure($attempts); } else if ($out['capisoft_fetches']===1) $out['capisoft_requests']=$this->capi->requestsAttempted();$out['capisoft_failure_reason']=$e->reason; }
                if ($phase!=='capisoft_error'&&$e->reason==='coordination_error') $out['stop_reason']='coordination_error';
            }
            if ($budget!==null) $out['ghl_requests']+=$budget->used();
            // Preserve only allowlisted diagnostic codes, including before RUN_START.
            $out['diagnostic']=DiagnosticContext::runnerException($phase,$e);
            // Best effort RUN_END; storage/log errors must not permit later writes.
            if ($logger!==null&&$metrics!==null) {
                try {
                    if ($budget!==null) {
                        $metrics->captureBudget($budget);
                        $metrics->captureApiResources($coord->resourceMetrics());
                    }
                    if ($observer!==null) {
                        $coord->leaveLane();self::flushMemory($observer,$metrics);$observer=null;
                    }
                    try { if ($snapshot!==null&&!$snapshot->ownsSnapshot()) $metrics->clearPendingMeasurement();else $metrics->setPending(count($stores[$lane]->load()['pending'])); }
                    catch (\Throwable $ignored) { $metrics->clearPendingMeasurement(); }
                    $logger->error($out['stop_reason'],null,null,$out['diagnostic']);$logger->end($metrics,$out['stop_reason']);
                    $out['lanes'][$lane]=['stop_reason'=>$out['stop_reason'],'run_id'=>$logger->runId()]+$metrics->summary();
                } catch (\Throwable $ignored) { $out['log_incomplete']=true;$out['finalize_diagnostic']=DiagnosticContext::fromException('runner','finalize',$ignored); }
            }
            if (isset($adaptive)) $out['adaptive']=$adaptive->summary();
            return $out;
        } finally {
            try {if ($coord!==null) $coord->close();} finally {
                if ($snapshot!==null) $snapshot->close();
                if (is_resource($lock)) { flock($lock,LOCK_UN);fclose($lock); }
            }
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
    $adaptiveProjects=null;
    if (AdaptiveRuntimeConfig::normalize($config['coordination'])['adaptive_priority_enabled']) {
        if (getenv('SYNC_V3_ALLOW_ADAPTIVE')!=='1') {fwrite(STDERR,"SYNC_V3_ADAPTIVE_DISABLED\n");return 2;}
        $adaptiveProjects=$config['adaptive_project_roster']??null;
        if (!is_array($adaptiveProjects)||!$adaptiveProjects) {fwrite(STDERR,"SYNC_V3_ADAPTIVE_ROSTER_REQUIRED\n");return 2;}
    }
    $runner=new SyncRunner($config,\env_required('SYNC_V3_STORAGE_ROOT'),new CapisoftClient(new HttpClient(),\env_required('CAPISOFT_TOKEN')),new HttpClient(),\env_required('GHL_TOKEN'),adaptiveProjects:$adaptiveProjects);
    $result=$runner->run($group,$mode,$level);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),PHP_EOL;
    return $result['ok']?0:1;
}
