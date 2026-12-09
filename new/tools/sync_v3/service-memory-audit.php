<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403);exit; }
require_once dirname(__DIR__,2).'/lib/sync_v3/service_audit.php';
use SyncV3\ServiceMemoryAudit;

// Explicit root or existing environment variable. Do not load .env, bootstrap,
// credentials or network clients. The project configs are code-only mappings.
try {
    $args=[];
    foreach (array_slice($argv,1) as $arg) {
        if (!preg_match('/^--(root|mode|format)=(.+)$/D',$arg,$m)||isset($args[$m[1]])) throw new InvalidArgumentException('audit_invalid_argument');
        $args[$m[1]]=$m[2];
    }
    $root=$args['root']??getenv('SYNC_V3_STORAGE_ROOT');
    $mode=$args['mode']??'productive';$format=$args['format']??'table';
    if (!is_string($root)||$root===''||!in_array($mode,['productive','dry_run'],true)||!in_array($format,['table','json'],true)) throw new InvalidArgumentException('audit_invalid_argument');
    $projects=[];
    foreach (['juarez'=>1,'liverpool'=>2,'chilpancingo'=>5,'vasconcelos'=>12,'hamburgo'=>13,'tabacalera'=>19] as $name=>$id) {
        $path=dirname(__DIR__,2).'/'.$name.'/sync_v3_config.php';
        if (!is_file($path)) throw new RuntimeException('audit_config_missing');
        $c=require $path;
        if (!is_array($c)||($c['project_id']??null)!==$id||!is_string($c['ghl_location_id']??null)) throw new RuntimeException('audit_config_invalid');
        $projects[]=['id'=>$id,'name'=>$name,'location'=>$c['ghl_location_id']];
    }
    $report=ServiceMemoryAudit::collect($root,$projects,$mode,time());
    echo $format==='json'?json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL:ServiceMemoryAudit::table($report);
    exit($report['summary']['unreadable_units']===0?0:1);
} catch (Throwable $ignored) {
    // No path, config payload, state data or exception message in CLI errors.
    fwrite(STDERR,"SERVICE_MEMORY_AUDIT_FAILED\nUsage: php service-memory-audit.php --root=<private sync_v3 root> --mode=productive|dry_run --format=table|json\n");
    exit(2);
}
