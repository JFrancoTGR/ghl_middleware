<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/persistence.php';
use SyncV3\{Checkpoint,CheckpointStore};
function check(bool $ok,string $name): void { if (!$ok) throw new RuntimeException('FAIL '.$name);echo 'PASS '.$name.PHP_EOL; }
function failure(callable $f,string $reason): void {try {$f();}catch(RuntimeException $e){check($e->getMessage()===$reason,$reason);return;}throw new RuntimeException('FAIL expected '.$reason);}
function item(int $id,string $date): array {return ['id'=>$id,'proyecto_id'=>1,'created_at'=>$date];}
function removeTree(string $path): void {foreach(scandir($path) as $n){if($n==='.'||$n==='..')continue;$p=$path.DIRECTORY_SEPARATOR.$n;if(is_dir($p)&&!is_link($p))removeTree($p);else unlink($p);}rmdir($path);}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'sync-v3-test-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new RuntimeException('temp directory failed');
try {
    $store=new CheckpointStore($root,1,'stage_historical','dry_run');
    $s=Checkpoint::beginDay($store->load(),'2026-12-04');
    $a=item(9,'2026-12-03 10:00:00');$b=item(8,'2026-12-03 10:00:00');$c=item(7,'2026-12-02 11:00:00');
    check(array_column(Checkpoint::candidates($s,[$c,$b,$a]),'id')===[9,8,7],'stable descending tuple');
    $s=Checkpoint::record($s,$a,'completed');$s=$store->save($s,0);
    check($s['revision']===1 && $store->load()===$s,'atomic first write and load');
    $stale=$s;
    $new=item(10,'2026-12-03 12:00:00');
    check(array_column(Checkpoint::candidates($s,[$new,$b,$c]),'id')===[8,7],'insertion and removal do not shift cursor');
    check(Checkpoint::record($s,$b,'pause')===$s,'budget pause leaves cursor unchanged');
    $s=Checkpoint::record($s,$b,'pending','lookup_error',200);$s=$store->save($s,1);
    check($store->load()['cursor']['id']===8 && isset($store->load()['pending']['1:8']),'pending and cursor committed together');
    check(Checkpoint::due($s,199,1)===[] && array_keys(Checkpoint::due($s,200,1))===['1:8'],'retry eligibility');
    failure(static function()use($store,$stale){$store->save($stale,1);},'storage_stale_revision');
    check($store->load()===$s,'stale writer cannot overwrite state');
    $s=Checkpoint::beginDay($s,'2026-12-05');
    check($s['cursor']['id']===8 && isset($s['pending']['1:8']),'historical midnight preserves progress and pending');
    $s=Checkpoint::record($s,$c,'completed');
    $s=Checkpoint::finishPass($s,[$new,$b,$c]);
    check($s['cycle']===1 && $s['cursor']===null && isset($s['pending']['1:8']),'scan completion is separate from pending');
    check(array_column(Checkpoint::candidates($s,[$new,$b,$c]),'id')===[10,7],'newer insert enters next pass, pending excluded');
    $s=Checkpoint::defer($s,8,'lookup_error',400);check($s['pending']['1:8']['attempts']===2,'retry attempts increase');
    $s=Checkpoint::resolvePending($s,8);check($s['pending']===[],'explicit pending completion');
    $s=$store->save($s,2);check($store->load()===$s,'atomic replacement of existing state');
    $prod=new CheckpointStore($root,1,'stage_historical','productive');
    $terminal=new CheckpointStore($root,1,'terminal_historical','dry_run');
    $other=new CheckpointStore($root,2,'stage_historical','dry_run');
    check($prod->load()['revision']===0 && $terminal->load()['revision']===0 && $other->load()['revision']===0 && $prod->path()!==$store->path(),'isolation by mode lane and project');
    $day=Checkpoint::beginDay(Checkpoint::initial(1,'stage_daily','dry_run'),'2026-12-04');
    $day=Checkpoint::record($day,item(20,'2026-12-04 09:00:00'),'pending','lookup_error',100);
    $day=Checkpoint::beginDay($day,'2026-12-05');check($day['cursor']===null && isset($day['pending']['1:20']),'daily midnight reset without pending loss');
    failure(static function()use($day){Checkpoint::beginDay($day,'2026-12-03');},'checkpoint_clock_regressed');
    file_put_contents($store->path(),'{truncated');
    failure(static function()use($store){$store->load();},'storage_invalid_json');
    failure(static function()use($store,$s){$store->save($s,$s['revision']);},'storage_invalid_json');
    check(file_get_contents($store->path())==='{truncated','corrupt state never silently reset');
    file_put_contents($store->path(),json_encode(array_replace($s,['project_id'=>2])));
    failure(static function()use($store){$store->load();},'invalid_checkpoint_scope');
    $invalid=$s;$invalid['cursor']=['created_at'=>'2026-02-30 00:00:00','id'=>1];
    failure(static function()use($store,$invalid){$store->save($invalid,$invalid['revision']);},'invalid_checkpoint_cursor');
} finally {removeTree($root);}
echo 'ALL PERSISTENCE TESTS PASSED'.PHP_EOL;
