<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/lib/sync_v3/capisoft_client.php';
require_once $root . '/lib/sync_v3/ghl_client.php';
require_once $root . '/lib/sync_v3/partition.php';
$config = require $root . '/juarez/sync_v3_config.php';
use SyncV3\{HttpClient, CapisoftClient, GhlClient, RequestBudget, ApiFailure};
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    echo 'PASS ' . $label . PHP_EOL;
}
function expectFailure(callable $fn, string $reason): void {
    try { $fn(); } catch (ApiFailure $e) { check($e->reason === $reason, $reason); return; }
    throw new RuntimeException('FAIL expected ' . $reason);
}
function response(int $status, string $body, int $errno = 0, ?string $retry = null): array {
    return ['status' => $status, 'body' => $body, 'errno' => $errno, 'retry_after' => $retry];
}
$now = new DateTimeImmutable('2026-12-04T12:19:35-06:00');
$row = static function ($id, $key, $date, $stage, $project = 1) { return ['id'=>$id, 'clave'=>$key, 'created_at'=>$date, 'etapa_id'=>$stage, 'proyecto_id'=>$project]; };
$rows = [$row(1,'a','2026-12-04 09:00:00',1), $row(2,'b','2026-12-04 10:00:00',6),
    $row(3,'c','2026-12-03 09:00:00',2), $row(4,'c','2026-12-02 09:00:00',6),
    $row(5,'d','2026-12-03 08:00:00',4), $row(6,'e','2025-12-31 23:59:59',6),
    $row(7,'f','2026-02-30 00:00:00',6), $row(8,'g','2026-12-05 00:00:00',6),
    $row(9,'h','2026-12-03 00:00:00',999), $row(10,'i','2026-12-04 00:00:00',6,2),
    $row(11,'j','2026-12-04 00:00:00',6), $row(11,'k','2026-12-03 00:00:00',1)];
$capiCalls = 0;
$client = new CapisoftClient(new HttpClient(static function ($method, $url, $headers, $body) use (&$capiCalls, $rows) {
    ++$capiCalls;
    check($method === 'GET' && substr($url, -38) === '?proyecto_id=1&pagina=1&por_pagina=400' && $body === null, 'CAPISoft GET project and explicit pagination');
    return response(200,json_encode(['error'=>false,'mensaje'=>'ok','data'=>array_slice($rows,0,2),'paginacion'=>['pagina'=>1,'por_pagina'=>400,'total'=>2,'total_paginas'=>1]], JSON_THROW_ON_ERROR));
}), 'mock-token');
$fetch = $client->fetch(1);
check($fetch['rows']===array_slice($rows,0,2),'valid acquisition preserves rows');
// Classification tests deliberately contain malformed source rows independently of acquisition.
$p = SyncV3\partition($rows, $config, $now);
check($capiCalls === 1, 'one CAPISoft request');
check(array_map('count',$p['groups']) === ['stage_daily'=>1,'terminal_daily'=>1,'stage_historical'=>1,'terminal_historical'=>2], 'four partitions');
check(array_column($p['groups']['terminal_historical'],'id') === [5,4], 'historical descending');
foreach (['outside_since_date'=>1,'invalid_created_at'=>1,'future_date'=>1,'unexpected_project'=>1,'unmapped_stage'=>1,'duplicate_id_rows'=>2,'duplicate_claves'=>1] as $key=>$n) check($p['stats'][$key] === $n, $key);
$tomorrow = SyncV3\partition($rows,$config,$now->modify('+1 day'));
check(count($tomorrow['groups']['stage_daily'])===0 && count($tomorrow['groups']['stage_historical'])===2, 'midnight classification');
foreach ([[200,'{"error":true,"data":[]}',0,'invalid_capisoft_envelope'], [200,'{"error":false}',0,'invalid_capisoft_envelope'], [200,'{"error":false,"data":{}}',0,'invalid_capisoft_envelope'], [200,'not JSON',0,'invalid_json'], [401,'{}',0,'http_error'], [0,'',28,'transport_error']] as [$status,$body,$errno,$reason]) {
    $bad = new CapisoftClient(new HttpClient(static function () use ($status,$body,$errno) { return response($status,$body,$errno); }), 'mock-token');
    expectFailure(static function () use ($bad) { $bad->fetch(1); }, $reason);
}
$calls = 0;
$b = new RequestBudget(2);
$ghl = new GhlClient(new HttpClient(static function ($method,$url,$headers,$body) use (&$calls) {
    ++$calls;
    if ($method === 'POST') {
        $p = json_decode($body,true);
        check($p['filters'][0]['field']==='email' && $p['filters'][0]['operator']==='eq' && $p['pageLimit']===10,'GHL search contract');
        return response(200,'{"contacts":[]}');
    }
    return response(200,'{"contact":{"id":"mock-id","opportunities":[]}}');
}), $b, 'mock-token', 'mock-location');
check($ghl->searchContacts('email','mock@example.invalid')['contacts']===[], 'empty search is valid');
check($ghl->getContact('mock-id')['id']==='mock-id', 'contact GET');
expectFailure(static function () use ($ghl) { $ghl->getContact('mock-id'); }, 'budget_exhausted');
check($calls===2 && $b->used()===2 && $b->remaining()===0,'hard budget before transport');
$b = new RequestBudget(10); $calls=0;
$ghl = new GhlClient(new HttpClient(static function () use (&$calls) { ++$calls; return response(429,'{}',0,'30'); }),$b,'mock-token','mock-location');
try { $ghl->getContact('mock-id'); throw new RuntimeException('FAIL expected 429'); }
catch (ApiFailure $e) { check($e->reason==='rate_limit' && $e->retryAfter==='30','429 and Retry-After'); }
expectFailure(static function () use ($ghl) { $ghl->getContact('mock-id'); },'cooldown_required');
check($calls===1 && $b->used()===1,'no second transport after 429');
$b = new RequestBudget(1);
$ghl = new GhlClient(new HttpClient(static function () { return response(200,'{"unexpected":[]}'); }),$b,'mock-token','mock-location');
expectFailure(static function () use ($ghl) { $ghl->searchContacts('email','mock@example.invalid'); },'invalid_contacts_envelope');
if (isset($argv[1])) {
    $raw = file_get_contents($argv[1]);
    if ($raw === false) throw new RuntimeException('fixture not readable');
    $fixture = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (($fixture['error']??null)!==false || !is_array($fixture['data']??null) || isset($fixture['paginacion'])) throw new RuntimeException('expected legacy full fixture');
    $p = SyncV3\partition($fixture['data'],$config,$now);
    $counts = array_map('count',$p['groups']);
    echo json_encode(['fixture_stats'=>$p['stats'],'fixture_counts'=>$counts],JSON_PRETTY_PRINT), PHP_EOL;
    check($counts===['stage_daily'=>9,'terminal_daily'=>0,'stage_historical'=>428,'terminal_historical'=>1272], 'Juarez evidence 2026-12-04');
}
echo 'ALL TESTS PASSED', PHP_EOL;
