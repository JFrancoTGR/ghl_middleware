<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||$argc!==2) exit(2);
$repo=realpath($argv[1]);if ($repo===false) exit(2);
require_once $repo.'/new/lib/sync_v3/snapshot_handoff.php';
use SyncV3\SnapshotHandoff;
$n=0;$root=null;$objects=[];$raw=null;$rc=0;
function check(bool $ok,string $label):void {global $n;if (!$ok) throw new RuntimeException($label);++$n;echo "PASS | $label\n";}
function make(string $root,int $p,string $group):SnapshotHandoff {global $objects;return $objects[]=new SnapshotHandoff($root,$p,$group);}
function logic(callable $f,string $msg,string $label):void {try {$f();}catch(LogicException $e){check($e->getMessage()===$msg,$label);return;}throw new RuntimeException($label.' (missing exception)');}
try {
    umask(0077);$root=sys_get_temp_dir().'/sync-v3-b2b1-'.bin2hex(random_bytes(12));if (!mkdir($root,0700)) throw new RuntimeException('qa_root_failed');
    $h=make($root,2,'historical');$d=make($root,2,'daily');$other=make($root,1,'historical');$competitor=make($root,2,'historical');
    check(!$h->dailyWaiting(),'no Daily waiter initially');
    check($h->tryAcquire()&&$h->ownsSnapshot(),'Historical owns canonical snapshot');
    check(!$competitor->tryAcquire(),'same project snapshot exclusion');
    logic(fn()=>$d->tryAcquire(),'invalid_snapshot_acquisition','Daily must publish before acquiring');
    logic(fn()=>$h->announceDailyWaiter(),'invalid_snapshot_waiter','Historical cannot announce Daily');
    check($d->announceDailyWaiter(),'Daily publishes real snapshot intent');
    check($h->dailyWaiting(),'Historical sees same-project waiter');
    check(!$d->tryAcquire(),'Daily waits while Historical owns snapshot');
    check($h->ownsSnapshot()&&$h->dailyWaiting(),'waiting does not release Historical snapshot implicitly');
    check(!$other->dailyWaiting()&&$other->tryAcquire(),'other project independent');
    $h->releaseSnapshot();check(!$h->ownsSnapshot(),'Historical releases snapshot explicitly');
    check(!$h->tryAcquire()&&!$competitor->tryAcquire(),'Historical cannot jump announced Daily waiter');
    check($d->tryAcquire()&&$d->ownsSnapshot(),'Daily receives snapshot');
    check(!$h->dailyWaiting(),'snapshot waiter withdrawn after acquisition');
    check(!$h->tryAcquire(),'active Daily still protects snapshot');
    $d->releaseSnapshot();check($h->tryAcquire(),'Historical can reacquire after Daily');
    check(!$competitor->tryAcquire(),'mutual exclusion retained after reacquisition');
    $h->releaseSnapshot();
    check($d->announceDailyWaiter(),'new wait can be announced');
    $d->close();check(!$h->dailyWaiting()&&$h->tryAcquire(),'cancelled Daily does not leave phantom waiter');
    $h->releaseSnapshot();
    logic(fn()=>$d->announceDailyWaiter(),'snapshot_handoff_closed','closed instance cannot announce');
    $h->close();$h->close();check(!$h->ownsSnapshot(),'close idempotent');
    // Compatibility with the unchanged SyncRunner lock path and raw flock.
    $raw=fopen($root.'/snapshot-project-2.lock','c+b');if ($raw===false) throw new RuntimeException('raw_open_failed');
    check(flock($raw,LOCK_EX|LOCK_NB),'legacy lock acquired');
    check(!$competitor->tryAcquire(),'protocol respects existing snapshot lock');
    flock($raw,LOCK_UN);fclose($raw);$raw=null;
    check($competitor->tryAcquire(),'protocol uses identical lock after legacy release');
    $competitor->releaseSnapshot();
    $raw=fopen($root.'/snapshot-daily-waiter-project-2.lock','c+b');if ($raw===false) throw new RuntimeException('raw_open_failed');
    check(flock($raw,LOCK_EX|LOCK_NB),'simulate transient marker contention');
    $d2=make($root,2,'daily');check(!$d2->announceDailyWaiter(),'marker contention returns retryable false');
    flock($raw,LOCK_UN);fclose($raw);$raw=null;
    check($d2->announceDailyWaiter()&&$competitor->dailyWaiting(),'marker retry succeeds');
    $d2->close();check(!$competitor->dailyWaiting(),'marker released on cancellation');
    check(is_file($root.'/snapshot-project-2.lock')&&is_file($root.'/snapshot-daily-waiter-project-2.lock'),'stable lock files not unlinked');
    check($other->ownsSnapshot(),'other project unaffected throughout');
    echo "\n========== B2B1 SNAPSHOT PROTOCOL QA SUMMARY ==========\nAssertions passed: $n\nRESULT: PASS\n";
} catch(Throwable $e) {fwrite(STDERR,"FAIL | ".$e->getMessage()."\nAssertions passed: $n\nRESULT: FAIL\n");$rc=1;}
finally {if (is_resource($raw)) {flock($raw,LOCK_UN);fclose($raw);}foreach(array_reverse($objects) as $o) $o->close();if ($root!==null&&is_dir($root)){foreach(glob($root.'/*.lock')?:[] as $f) unlink($f);rmdir($root);}}
exit($rc);
