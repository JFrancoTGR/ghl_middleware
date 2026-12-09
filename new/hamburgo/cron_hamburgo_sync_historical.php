<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
ini_set('display_errors','0');
try {
    require_once dirname(__DIR__).'/lib/sync_v3/bootstrap.php';
    $config=require __DIR__.'/sync_v3_config.php';
    exit(SyncV3\syncCli($argv,$config,'historical'));
} catch (Throwable $e) {
    fwrite(STDERR,"SYNC_V3_STARTUP_ERROR\n");
    exit(1);
}
