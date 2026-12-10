<?php
declare(strict_types=1);
// Offline operator command. Stop ALL V3 jobs first (including dry-run).
// No API clients, credentials, checkpoint or quota mutation.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
require_once dirname(__DIR__).'/lib/sync_v3/adaptive_runtime_session.php';
use SyncV3\{AdaptiveRuntimeSession,AdaptiveRuntimeConfig};
$locks=[];$rc=0;
try {
    $args=[];foreach(array_slice($argv,1) as $arg){if(!preg_match('/^--(root|mode|confirm)=(.+)$/D',$arg,$m)||isset($args[$m[1]]))throw new RuntimeException('invalid_argument');$args[$m[1]]=$m[2];}
    if(count($args)!==3||($args['confirm']??null)!=='PROVISION_ADAPTIVE'||!in_array($args['mode']??null,['productive','dry_run'],true))throw new RuntimeException('explicit_provision_confirmation_required');
    $root=realpath($args['root']);if($root===false||!is_dir($root))throw new RuntimeException('private_root_required');
    $coord=$root.DIRECTORY_SEPARATOR.'coordination';
    if(!is_dir($coord)||is_link($coord)||realpath($coord)!==$coord)throw new RuntimeException('existing_private_coordination_required');
    $configs=[];foreach(['juarez','liverpool','chilpancingo','vasconcelos','hamburgo','tabacalera'] as $name)$configs[]=require dirname(__DIR__).'/'.$name.'/sync_v3_config.php';
    $first=$configs[0];$location=$first['ghl_location_id'];$roster=$first['adaptive_project_roster'];
    $audit=AdaptiveRuntimeConfig::auditLocation($location,$roster,$configs);
    if(!$audit['policy']['adaptive_priority_enabled'])throw new RuntimeException('adaptive_config_disabled');
    foreach($configs as $c)if($c['adaptive_project_roster']!==$roster||$c['coordination']!==$first['coordination'])throw new RuntimeException('effective_coordination_policy_mismatch');
    $session=new AdaptiveRuntimeSession($coord,$location,$first['project_id'],$args['mode'],$first['coordination'],$roster);
    $dir=$coord.DIRECTORY_SEPARATOR.'location-'.hash('sha256',$location);
    if(!is_dir($dir)&&!mkdir($dir,0700))throw new RuntimeException('location_directory_required');
    if(is_link($dir)||realpath($dir)!==$dir||(DIRECTORY_SEPARATOR!=='\\'&&(fileperms($dir)&0077)!==0))throw new RuntimeException('invalid_location_directory');
    // Acquire every known group lock before api.lock. Never wait or steal.
    $paths=[];foreach($audit['projects'] as $id)foreach([2,4] as $p)$paths[]=$dir.DIRECTORY_SEPARATOR.'intent-p'.$p.'-project-'.$id.'-group.lock';$paths[]=$dir.DIRECTORY_SEPARATOR.'api.lock';
    foreach($paths as $path){if(is_link($path))throw new RuntimeException('invalid_lock_path');$fp=fopen($path,'c+b');if($fp===false)throw new RuntimeException('lock_open_failed');$locks[]=$fp;if(DIRECTORY_SEPARATOR!=='\\'&&!chmod($path,0600))throw new RuntimeException('lock_permission_error');if(!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('jobs_still_active');}
    // Do not allow a foreign project or an independently running publisher.
    $intentPaths=glob($dir.DIRECTORY_SEPARATOR.'intent-*.lock');if($intentPaths===false)throw new RuntimeException('intent_inventory_error');
    foreach($intentPaths as $path){if(in_array($path,$paths,true))continue;if(is_link($path))throw new RuntimeException('invalid_lock_path');$fp=fopen($path,'r+b');if($fp===false)throw new RuntimeException('lock_open_failed');$locks[]=$fp;if(!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('jobs_still_active');}
    $session->provision();$session->assertScope($coord,$location,$first['project_id'],$first['coordination']);
    echo "========== ADAPTIVE PROVISION ==========\nProjects: ".count($roster)."\nMode: ".$args['mode']."\nContract and ledger: PROVISIONED\nRESULT: PASS\n";
}catch(Throwable $e){fwrite(STDERR,"ADAPTIVE_PROVISION_FAILED: ".$e->getMessage()."\nRESULT: FAIL\n");$rc=1;}finally{foreach(array_reverse($locks) as $fp){flock($fp,LOCK_UN);fclose($fp);}}exit($rc);
