<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/sync_v3/lane_runner.php';
use SyncV3\ApiFailure;
use SyncV3\DiagnosticContext;
use SyncV3\JsonlLogger;
use SyncV3\LaneRunner;
use SyncV3\RunMetrics;
use SyncV3\PriorityCoordinator;
use SyncV3\RequestBudget;
use SyncV3\HttpClient;
use SyncV3\GhlClient;
use SyncV3\IdentityIndex;
use SyncV3\IdentityResolver;

$checks=0;
function check(bool $ok,string $label):void { global $checks; ++$checks; if(!$ok) throw new RuntimeException($label); }
function rejects(callable $fn,string $label):void {
    try{$fn();}catch(InvalidArgumentException $e){check($e->getMessage()==='invalid_yield_priority',$label);return;}
    check(false,$label);
}
function cleanup(string $root):void {
    if (!is_dir($root)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname());
    }
    rmdir($root);
}
function sourceRow(int $id):array {return ['id'=>$id,'proyecto_id'=>5,'emails'=>'qa-person@example.invalid','telefonos'=>'+525512345678'];}
function resolver(array $responses,array $row,?RequestBudget $budget=null):array {
    $calls=0;$methods=[];
    $http=new HttpClient(static function(string $method,string $url,array $headers,?string $body,int $timeout) use(&$responses,&$calls,&$methods):array {
        ++$calls;$methods[]=$method;
        if (!$responses) throw new RuntimeException('unexpected_mock_request');
        $r=array_shift($responses);
        return ['status'=>$r[0],'body'=>json_encode($r[1],JSON_THROW_ON_ERROR),'errno'=>0,'rate_limit_headers'=>[],'retry_after'=>null];
    });
    $budget=$budget??new RequestBudget(10);
    $client=new GhlClient($http,$budget,'synthetic-token','LOC');
    $result=(new IdentityResolver($client,new IdentityIndex(5,[$row]),'PIPE','LOC'))->resolve($row);
    return [$result,$calls,$methods,$budget->used()];
}
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'rc32-b2-'.bin2hex(random_bytes(8));
try {
    if (!mkdir($root,0700)) throw new RuntimeException('qa_root_failed');
    $clock=static fn()=>new DateTimeImmutable('2026-12-14T18:00:00Z');
    $log=new JsonlLogger($root,5,'stage_historical','dry_run','normal',$clock);
    $metrics=new RunMetrics('dry_run',17);$log->start();
    // RC3.1 contract rejects a same-priority target; keep it strict for legacy.
    rejects(fn()=>$log->priorityYield(3),'legacy peer denied');
    // Actual LaneRunner -> JsonlLogger path; synthetic but real-shaped gate.
    foreach ([[3,'not_selected'],[4,'terminal_daily_protected'],[null,'intent_invalidated'],[2,'higher_priority']] as [$target,$why]) {
        LaneRunner::recordGate($metrics,$log,['decision'=>'priority_yield','yield_to'=>$target,'adaptive_reason'=>$why]);
    }
    LaneRunner::recordGate($metrics,$log,['decision'=>'priority_yield','yield_to'=>2]);
    rejects(fn()=>$log->adaptivePriorityYield(5,'not_selected'),'adaptive out of range');
    check($metrics->summary()['priority_yields']===5,'one metric per valid gate');
    check($metrics->summary()['ghl_requests']===0,'gate has no requests');
    // Invoke the actual private adapter in isolation, no locks, no network.
    $reflection=new ReflectionClass(PriorityCoordinator::class);$coordinator=$reflection->newInstanceWithoutConstructor();
    $method=$reflection->getMethod('adaptiveCall');$method->setAccessible(true);
    $cause=new LogicException('adaptive_grant_already_owned');
    try { $method->invoke($coordinator,static function()use($cause){throw $cause;},'open_grant');throw new RuntimeException('expected_adapter_failure'); }
    catch(ApiFailure $e) {
        check($e->reason==='coordination_error'&&$e->status===0,'outer safety contract');
        check($e->getPrevious()===$cause,'previous retained');
        $d=DiagnosticContext::runnerException('coordination_error',$e);
        check($d['operation']==='open_grant'&&$d['component']==='coordination','actual operation');
        check($d['diagnostic_code']==='adaptive_grant_already_owned'&&$d['outer_code']==='coordination_error','actual inner cause');
        $log->error('coordination_error',null,null,$d);
    }
    $property=$reflection->getProperty('poisoned');$property->setAccessible(true);
    check($property->getValue($coordinator)===true,'poison latch unchanged');
    $rb=new RequestBudget(1,null,null,static function(){throw new RuntimeException('quota_state_invalid');});
    try{$rb->observeResponse(200,[]);throw new RuntimeException('expected_observer_failure');}
    catch(ApiFailure $e){check($e->reason==='response_observation_failed'&&$e->status===200,'post-response safety');check(DiagnosticContext::fromException('lookup','get_contact',$e)['diagnostic_code']==='quota_state_invalid','observer cause preserved');}
    $secret='QA_PRIVATE_person@example.invalid TOKEN=very-secret';
    $safe=DiagnosticContext::fromException('lookup','get_contact',new RuntimeException($secret));
    check($safe['diagnostic_code']==='unclassified_exception','unknown code sanitized');
    $log->decision(101,'pending',null,['reason'=>$secret,'blocked'=>['shared_contact_review','stage_field_unverifiable',$secret],
        'conflict'=>['keys'=>[$secret],'reasons'=>['email','phone',$secret]],'matched_value'=>$secret,'contact'=>['email'=>$secret],
        'results'=>[['action'=>'stage_field','decision'=>'verification_required','reason'=>'write_response_unconfirmed','http'=>200,'payload'=>$secret]],
        'diagnostic'=>['component'=>'lookup','operation'=>'get_contact','diagnostic_code'=>$secret,'outer_code'=>$secret,'http'=>403,'payload'=>$secret]]);
    $log->decision(102,'already_aligned',null,['matched_value'=>$secret]);
    $log->end($metrics,'priority_yield');
    $file=$root.'/dry_run/project-5/stage_historical-2026-12-14.jsonl';$raw=file_get_contents($file);
    check(is_string($raw)&&!str_contains($raw,'QA_PRIVATE')&&!str_contains($raw,'very-secret'),'no raw secrets in JSONL');
    $events=array_map(static fn($l)=>json_decode($l,true,512,JSON_THROW_ON_ERROR),file($file,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
    check(count($events)===9,'legacy event count and routine suppression');
    check($events[0]['event']==='RUN_START'&&$events[8]['event']==='RUN_END','run framing');
    check($events[1]['event']==='PRIORITY_YIELD'&&$events[1]['to_priority']===3&&$events[1]['priority_basis']==='effective','peer event');
    check($events[2]['to_priority']===4&&$events[3]['to_priority']===null,'protected and unknown targets');
    check($events[5]['to_priority']===2&&!isset($events[5]['priority_basis']),'legacy event retained');
    check($events[6]['code']==='coordination_error'&&$events[6]['diagnostic']['diagnostic_code']==='adaptive_grant_already_owned','error event detail');
    $ctx=$events[7]['diagnostic'];
    check($ctx['reason']==='unclassified_reason'&&$ctx['blocked']===['shared_contact_review','stage_field_unverifiable','unclassified_reason'],'specific blocked reasons');
    check($ctx['identity_conflict_peer_count']===1&&$ctx['identity_conflict_reasons']===['email','phone','unclassified_reason'],'conflict summary');
    check($ctx['writes'][0]['reason']==='write_response_unconfirmed'&&$ctx['writes'][0]['http']===200,'write outcome');
    check($ctx['exception']['diagnostic_code']==='unclassified_exception'&&$ctx['exception']['http']===403,'diagnostic boundary');
    // Resolver integration using mocked HTTP, including the negative class from P3.
    $row=sourceRow(1);$empty=[200,['contacts'=>[],'total'=>0]];
    [$r,$n,$m,$used]=resolver([$empty,$empty],$row);
    check($r['decision']==='contact_not_found'&&$n===2&&$used===2,'both identifiers miss');
    check($r['lookup_detail']==='all_identifiers_missed'&&$r['email_candidates']===1&&$r['phone_candidates']===1,'negative evidence detail');
    check($m===['POST','POST'],'read-only search operations');
    [$r,$n]=resolver([[200,['contacts'=>[['id'=>'A'],['id'=>'B']],'total'=>2]]],$row);
    check($r['decision']==='ambiguous_contact'&&$r['lookup_detail']==='multiple_contact_matches'&&$n===1,'multiple matches unchanged');
    [$r,$n]=resolver([[200,['contacts'=>[['id'=>'A']],'total'=>2]]],$row);
    check($r['decision']==='ambiguous_contact'&&$r['lookup_detail']==='additional_contact_pages'&&$n===1,'pagination ambiguity');
    [$r,$n]=resolver([[403,[]]],$row);
    check($r['decision']==='lookup_error'&&$r['diagnostic']['operation']==='search_email'&&$r['diagnostic']['http']===403&&$n===1,'email failure detail');
    [$r,$n]=resolver([$empty,[200,['contacts'=>(object)[]]]],$row);
    check($r['decision']==='invalid_response'&&$r['diagnostic']['diagnostic_code']==='invalid_contacts_envelope'&&$r['diagnostic']['operation']==='search_phone'&&$n===2,'phone envelope detail');
    [$r,$n]=resolver([[200,['contacts'=>[['id'=>'A','locationId'=>'LOC','opportunities'=>[]]],'total'=>1]],[200,['contact'=>['id'=>'A','locationId'=>'LOC','opportunities'=>[]]]]],$row);
    check($r['decision']==='opportunity_not_found'&&$r['matching_opportunities']===0&&$n===2,'destination pipeline absence');
    [$r,$n]=resolver([],['id'=>2,'proyecto_id'=>5,'emails'=>null,'telefonos'=>null]);
    check($r['decision']==='no_identifiers'&&$r['email_candidates']===0&&$r['phone_candidates']===0&&$n===0,'no identifiers no requests');
    [$r,$n]=resolver([$empty],$row,new RequestBudget(1));
    check($r['decision']==='budget_exhausted'&&$r['diagnostic']['operation']==='search_phone'&&$n===1,'budget stop not absence');
    echo "========== RC3.2 B2 QA ==========\nAssertions: $checks\nExternal API requests: 0\nProduction writes: 0\nRESULT: PASS\n";
} catch(Throwable $e) {
    // Fixtures only, no live configuration or data read.
    fwrite(STDERR,"RC3.2 B2 QA FAILED: ".$e->getMessage()."\n");exit(1);
} finally { cleanup($root); }
