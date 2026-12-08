<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/capisoft_client.php';
use SyncV3\{HttpClient,CapisoftClient,ApiFailure};
function check(bool $ok,string $label):void { if (!$ok) throw new RuntimeException('FAIL '.$label); echo 'PASS '.$label.PHP_EOL; }
function rows(int $first,int $n):array { $r=[];for($i=$first;$i<$first+$n;++$i)$r[]=['id'=>$i,'proyecto_id'=>1];return $r; }
function page(int $p,int $total,array $rows, array $meta=[]):array { return ['error'=>false,'data'=>$rows,'paginacion'=>array_replace(['pagina'=>$p,'por_pagina'=>400,'total'=>$total,'total_paginas'=>(int)ceil($total/400)],$meta)]; }
function makeClient(array $pages,array &$calls,array &$bytes):CapisoftClient {
    return new CapisoftClient(new HttpClient(static function($method,$url,$headers,$body,$timeout)use($pages,&$calls,&$bytes){
        parse_str((string)parse_url($url,PHP_URL_QUERY),$q);$p=count($calls)+1;
        if($method!=='GET'||$body!==null||$q!==['proyecto_id'=>'1','pagina'=>(string)$p,'por_pagina'=>'400']||$timeout<1||$timeout>60)throw new RuntimeException('unexpected_request');
        $calls[]=$p;$item=$pages[$p-1]??null;if($item===null)throw new RuntimeException('unexpected_page');
        $status=is_int($item)?$item:200;$raw=json_encode(is_int($item)?[]:$item,JSON_THROW_ON_ERROR);$bytes[]=strlen($raw);
        return ['status'=>$status,'body'=>$raw,'errno'=>0];
    }),'mock-token');
}
function failure(array $pages,string $reason,int $attempts):void {
    $calls=[];$bytes=[];$c=makeClient($pages,$calls,$bytes);
    try{$c->fetch(1);}catch(ApiFailure $e){check($e->reason===$reason&&count($calls)===$attempts&&$c->requestsAttempted()===$attempts,$reason.' aborts without extra fetch');return;}
    throw new RuntimeException('FAIL expected '.$reason);
}
$all=rows(1,1882);$pages=[];for($p=1;$p<=5;++$p)$pages[]=page($p,1882,array_slice($all,($p-1)*400,400));
$calls=[];$bytes=[];$c=makeClient($pages,$calls,$bytes);$r=$c->fetch(1);
check($r['rows']===$all&&$r['total']===1882,'five pages form exact full snapshot');
check($calls===[1,2,3,4,5]&&$r['requests']===5&&$r['pages']===5&&$r['page_size']===400,'explicit 400 limit and exact physical request count');
check($r['bytes']===array_sum($bytes)&&$r['elapsed_ms']>=0,'aggregate bytes and elapsed');
$calls=[];$bytes=[];$c=makeClient([page(1,400,rows(1,400))],$calls,$bytes);check(count($c->fetch(1)['rows'])===400&&$calls===[1],'exact multiple no extra page');
foreach([0,1] as $n){$calls=[];$bytes=[];$c=makeClient([page(1,0,[],['total_paginas'=>$n])],$calls,$bytes);check($c->fetch(1)['rows']===[]&&$calls===[1],'validated empty universe pages='.$n);}
$calls=[];$bytes=[];$c=makeClient([page(1,2,[['id'=>'2','proyecto_id'=>'1'],['id'=>7,'proyecto_id'=>1]],['pagina'=>'1','por_pagina'=>'400','total'=>'2','total_paginas'=>'1'])],$calls,$bytes);check(count($c->fetch(1)['rows'])===2,'canonical numeric strings and noncontiguous IDs');
failure([['error'=>false,'data'=>rows(1,1)]],'invalid_capisoft_pagination',1);
failure([page(1,1,rows(1,1),['por_pagina'=>100])],'invalid_capisoft_pagination',1);
failure([page(1,1,rows(1,1),['total'=>'1junk'])],'invalid_capisoft_pagination',1);
failure([page(1,1,rows(1,1),['total_paginas'=>2])],'invalid_capisoft_pagination',1);
failure([page(1,40001,rows(1,400))],'capisoft_snapshot_limit',1);
failure([page(1,401,rows(1,399))],'capisoft_page_count_mismatch',1);
failure([page(1,401,rows(1,400)),page(2,401,[])],'capisoft_page_count_mismatch',2);
failure([page(1,401,rows(1,400)),page(1,401,rows(1,400))],'invalid_capisoft_pagination',2);
failure([page(1,401,rows(1,400)),page(2,402,rows(401,2))],'capisoft_pagination_changed',2);
failure([page(1,401,rows(1,400)),page(2,401,rows(400,1))],'capisoft_duplicate_id',2);
failure([page(1,401,rows(2,400)),page(2,401,rows(1,1))],'capisoft_id_order_changed',2);
failure([page(1,1,[['id'=>1,'proyecto_id'=>2]])],'invalid_capisoft_row_scope',1);
failure([page(1,1,[['id'=>'01','proyecto_id'=>1]])],'invalid_capisoft_row_scope',1);
failure([page(1,1,[null])],'invalid_capisoft_row',1);
failure([page(1,0,(array)[],['total_paginas'=>2])],'invalid_capisoft_pagination',1);
$empty=page(1,0,[]);$empty['data']=(object)[];failure([$empty],'invalid_capisoft_envelope',1);
failure([page(1,401,rows(1,400)),503],'http_error',2);
failure([page(1,401,rows(1,400)),429],'rate_limit',2);
echo 'ALL CAPISOFT PAGINATION TESTS PASSED'.PHP_EOL;
