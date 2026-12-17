<?php
// Exercise early startup in child processes because a safe maintenance response exits.
$mode=$argv[1]??'all';$core=$argv[2]??'';
$cases=['admin','frontend','rest','ajax','control','bad-nonce','idle-bad-nonce','idle-busy','idle','expired-protected','blocked-recovery','missing','missing-signed','missing-cron','inactive'];
if($mode==='all'){
 foreach($cases as $case){passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($case).' '.escapeshellarg($core),$status);if($status)exit($status);}
 exit;
}
if(!in_array($mode,array_merge($cases,['cached-missing']),true))throw new RuntimeException('Unknown mode');
$root=sys_get_temp_dir().'/trickle-maintenance-'.bin2hex(random_bytes(6));
mkdir($root.'/wp-includes',0700,true);mkdir($root.'/wp-admin',0700,true);mkdir($root.'/plugins/trickle',0700,true);
$files=['wp-admin/admin-ajax.php','wp-admin/tools.php','wp-admin/plugins.php','index.php'];
if(!str_starts_with($mode,'missing'))$files[]='plugins/trickle/trickle.php';
foreach($files as $f)file_put_contents($root.'/'.$f,'<?php');
if($core){
 if(!is_file($core.'/wp-includes/pluggable.php'))throw new RuntimeException('Pass a WordPress core directory.');
 file_put_contents($root.'/wp-includes/pluggable.php','<?php require '.var_export($core.'/wp-includes/pluggable.php',true).';');
}else file_put_contents($root.'/wp-includes/pluggable.php','<?php');
$files[]='wp-includes/pluggable.php';
define('ABSPATH',$root.'/');define('WPINC','wp-includes');define('WP_PLUGIN_DIR',$root.'/plugins');define('__CSM_PLUGIN__','trickle/trickle.php');
if($mode==='missing-cron')define('DOING_CRON',true);
$active=!str_starts_with($mode,'idle');$isolated=false;$status=null;$returned=false;$scheduled=false;$lock_calls=0;
function wp_parse_url($url,$component=-1){return parse_url($url,$component);}
function get_option($key,$default=false){
 global $active,$mode;
 if($key==='active_plugins')return $mode==='inactive'?['example/example.php']:['trickle/trickle.php','example/example.php'];
 if($key==='_csm_active_job')return $active?'fixture':false;
 if($key==='_csm_job_fixture')return ['status'=>'applying'];
 if($key==='_csm_maintenance')return $active?['id'=>'fixture','until'=>time()+($mode==='expired-protected'?-60:60)]:[];
 if($key==='_csm_recovery_blocked_fixture')return $mode==='blocked-recovery';
 return $default;
}
function wp_cookie_constants(){}
function current_user_can($cap){return true;}
function wp_verify_nonce($nonce,$action){return $nonce==='valid';}
function add_filter($hook,$callback,...$args){if($hook==='option_active_plugins')$GLOBALS['isolated']=true;}
function status_header($code){$GLOBALS['status']=$code;}
function wp_next_scheduled(...$args){return false;}
function wp_schedule_single_event(...$args){$GLOBALS['scheduled']=true;}
function is_ssl(){return true;}
function wp_die(...$args){
 // Reproduce the outage with WordPress's real auth parser when core is supplied.
 if(function_exists('wp_parse_auth_cookie'))wp_parse_auth_cookie();
 throw new RuntimeException('The early maintenance response must not call wp_die.');
}
class CSM_Support{static function runtime_lock($exclusive){$GLOBALS['lock_calls']++;return $GLOBALS['mode']!=='idle-busy';}}
$_SERVER['SCRIPT_FILENAME']=$root.'/wp-admin/plugins.php';$_SERVER['REQUEST_METHOD']='GET';$_GET=[];$_POST=[];$_REQUEST=[];
if(in_array($mode,['ajax','bad-nonce','idle-bad-nonce'],true)){
 define('DOING_AJAX',true);$_SERVER['SCRIPT_FILENAME']=$root.'/wp-admin/admin-ajax.php';$_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'csm_admin','op'=>'progress','nonce'=>$mode==='ajax'?'valid':'stale'];$_REQUEST=$_POST;
}elseif($mode==='control'){$_SERVER['SCRIPT_FILENAME']=$root.'/wp-admin/tools.php';$_GET=['page'=>'trickle'];}
elseif(in_array($mode,['frontend','rest','missing-signed'],true)){$_SERVER['SCRIPT_FILENAME']=$root.'/index.php';$_SERVER['REQUEST_URI']=$mode==='rest'?'/wp-json/':'/';}
if($mode==='missing-signed'){$_SERVER['REQUEST_METHOD']='POST';$_GET=['trickle'=>'version'];}
if($mode==='cached-missing'){
 $main=WP_PLUGIN_DIR.'/trickle/trickle.php';
 if(!function_exists('opcache_compile_file')||!ini_get('opcache.enable_file_override')||!opcache_compile_file($main))throw new RuntimeException('Enable CLI OPcache, file override and disable update protection.');
 unlink($main);$files=array_values(array_diff($files,['plugins/trickle/trickle.php']));
 if(!is_file($main))throw new RuntimeException('Fixture did not retain stale OPcache file existence.');
}
ob_start();
register_shutdown_function(static function()use($root,$files,&$returned,&$isolated,&$status,&$scheduled,&$lock_calls,$mode){
 $body=ob_get_clean();$failure=error_get_last();$error='';
 $expected=in_array($mode,['admin','frontend','rest','bad-nonce','idle-busy','expired-protected','blocked-recovery'],true);
 if($failure&&in_array($failure['type'],[E_ERROR,E_PARSE,E_COMPILE_ERROR,E_USER_ERROR],true))$error=$failure['message'];
 elseif($expected&&($returned||$status!==503||!str_contains($body,'A site update is being applied.')))$error='Missing safe 503 response';
 elseif(!$expected&&(!$returned||$status!==null||$body!==''))$error='Unexpected maintenance response';
 elseif($isolated!==in_array($mode,['control','ajax'],true))$error='Unexpected request isolation';
 elseif($expected&&defined('SECURE_AUTH_COOKIE'))$error='Maintenance initialized authentication';
 elseif($scheduled!==($expected&&$mode!=='idle-busy'&&$mode!=='blocked-recovery'))$error='Unexpected recovery scheduling';
 elseif((str_starts_with($mode,'missing')||in_array($mode,['cached-missing','inactive'],true))&&$lock_calls)$error='Disabled plugin still acquired runtime lock';
 foreach($files as $f)unlink($root.'/'.$f);
 foreach(['plugins/trickle','plugins','wp-includes','wp-admin','']as$d)rmdir($root.($d?'/'.$d:''));
 if($error){fwrite(STDERR,'FAIL loader maintenance '.$mode.': '.$error."\n");exit(1);}
 echo 'PASS loader maintenance: '.$mode."\n";
});
require __DIR__.'/../includes/loader.php';
$returned=true;
