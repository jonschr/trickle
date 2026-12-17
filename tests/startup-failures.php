<?php
// Real loader/bootstrap/dependencies; only WordPress APIs and optional update checker are stubbed.
$modes=['healthy','storage-idle','storage-protected','lock-file','missing-support','parse-support','missing-jobs','parse-jobs','missing-vendor','missing-loader','incomplete-loader','parse-loader','boot-error','isolated-missing-jobs','protected-missing-jobs','bootstrap-protected-missing-jobs'];
$mode=$argv[1]??'all';
if($mode==='all'){foreach($modes as$m){passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$m,$status);if($status)exit($status);}exit;}
if(!in_array($mode,$modes,true))throw new RuntimeException('Unknown mode');
$root=sys_get_temp_dir().'/trickle-startup-'.bin2hex(random_bytes(6));
$plugin=$root.'/plugins/trickle';
foreach(['plugins/trickle/includes','plugins/trickle/vendor/plugin-update-checker','wp-includes','wp-admin']as$d)mkdir($root.'/'.$d,0700,true);
foreach(glob(__DIR__.'/../includes/*.php')as$f)copy($f,$plugin.'/includes/'.basename($f));
copy(__DIR__.'/../trickle.php',$plugin.'/trickle.php');
file_put_contents($root.'/wp-includes/pluggable.php','<?php');file_put_contents($root.'/wp-admin/tools.php','<?php');
file_put_contents($plugin.'/vendor/plugin-update-checker/plugin-update-checker.php','<?php namespace YahnisElsts\\PluginUpdateChecker\\v5; class PucFactory { static function buildUpdateChecker(...$args){return new \\stdClass();} }');
mkdir($root.'/mu-plugins',0700);define('WPMU_PLUGIN_DIR',$root.'/mu-plugins');file_put_contents(WPMU_PLUGIN_DIR.'/0-trickle-loader.php','<?php // TRICKLE_LOADER preserved');
define('ABSPATH',$root.'/');define('WPINC','wp-includes');define('WP_PLUGIN_DIR',$root.'/plugins');define('__CSM_PLUGIN__','trickle/trickle.php');
$status=null;$actions=[];$filters=[];$continued=false;$booted=false;
function get_option($key,$default=false){
 if($key==='active_plugins')return ['trickle/trickle.php','example/example.php'];
 if($key==='_csm_active_job'&&$GLOBALS['mode']==='storage-protected')return 'fixture';
 if($key==='_csm_job_fixture')return ['status'=>'applying'];
 if($key==='_csm_maintenance'&&str_ends_with($GLOBALS['mode'],'protected-missing-jobs'))return ['id'=>'fixture','until'=>time()+60];
 if($key==='_csm_key')return 'test';
 if($key==='_csm_loader_version'&&defined('CSM_VERSION'))return CSM_VERSION;
 return $default;
}
function wp_parse_url($url,$part=-1){return parse_url($url,$part);}
function plugin_basename($file){return 'trickle/trickle.php';}
function wp_salt(...$args){return 'isolated-test-only';}
function wp_cookie_constants(){}
function wp_mkdir_p($path){return is_dir($path)||mkdir($path,0700,true);}
function current_user_can(...$args){return true;}
function wp_is_file_mod_allowed(...$args){if($GLOBALS['mode']==='boot-error')throw new RuntimeException('Simulated boot failure');return false;}
function add_action($hook,$callback,...$args){$GLOBALS['actions'][$hook][]=$callback;}
function add_filter($hook,$callback,...$args){$GLOBALS['filters'][$hook][]=$callback;}
function wp_next_scheduled(...$args){return true;}
function wp_schedule_single_event(...$args){}
function status_header($code){$GLOBALS['status']=$code;}
function register_activation_hook(...$args){}
function esc_html($value){return htmlspecialchars($value,ENT_QUOTES);}
$storage=sys_get_temp_dir().'/trickle-'.substr(hash_hmac('sha256',ABSPATH,wp_salt('auth')),0,24);
if(str_starts_with($mode,'storage-'))file_put_contents($storage,'Storage path is obstructed');
if($mode==='lock-file'){mkdir($storage,0700);mkdir($storage.'/runtime.lock',0700);}
foreach(['support','jobs']as$part){
 if(str_contains($mode,'missing-'.$part))unlink($plugin.'/includes/class-csm-'.$part.'.php');
 if($mode==='parse-'.$part)file_put_contents($plugin.'/includes/class-csm-'.$part.'.php','<?php class Invalid { syntax error');
}
if($mode==='missing-loader')unlink($plugin.'/includes/loader.php');
if($mode==='parse-loader')file_put_contents($plugin.'/includes/loader.php',"<?php // TRICKLE_LOADER\n\$csm_plugin = __CSM_PLUGIN__; if (");
if($mode==='incomplete-loader')file_put_contents($plugin.'/includes/loader.php','<?php // truncated');
if($mode==='missing-vendor')unlink($plugin.'/vendor/plugin-update-checker/plugin-update-checker.php');
$_SERVER['REQUEST_METHOD']='GET';$_SERVER['SCRIPT_FILENAME']=$root.'/index.php';$_SERVER['REQUEST_URI']='/';$_GET=[];
if($mode==='isolated-missing-jobs'){$_SERVER['SCRIPT_FILENAME']=$root.'/wp-admin/tools.php';$_GET=['page'=>'trickle'];}
ini_set('error_log',$root.'/errors.log');ini_set('display_errors','1');ob_start();
register_shutdown_function(static function()use($root,$storage,$mode,&$continued,&$status,&$actions,&$booted){
 $output=ob_get_clean();$last=error_get_last();$error='';$protected=in_array($mode,['storage-protected','isolated-missing-jobs','protected-missing-jobs','bootstrap-protected-missing-jobs'],true);
 if($last&&in_array($last['type'],[E_ERROR,E_PARSE,E_COMPILE_ERROR],true))$error=$last['message'];
 elseif($protected&&($status!==503||$continued||!str_contains($output,'Site update')))$error='Lost protective 503';
 elseif(!$protected&&(!$continued||$status!==null||$output!==''))$error='Ordinary site request did not survive cleanly: '.$output;
 elseif(!$protected&&$mode!=='healthy'&&empty($actions['admin_notices']))$error='Administrator failure notice missing';
 elseif($mode==='healthy'&&(!$booted||!empty($actions['admin_notices'])))$error='Healthy boot changed';
 $remove=static function($path)use(&$remove){if(is_dir($path)&&!is_link($path)){foreach(new FilesystemIterator($path)as$f)$remove($f->getPathname());rmdir($path);}elseif(file_exists($path))unlink($path);};
 $remove($storage);$remove($root);
 if($error){fwrite(STDERR,'FAIL startup '.$mode.': '.$error."\n");exit(1);}echo 'PASS startup survival/protection: '.$mode."\n";
});
if($mode!=='bootstrap-protected-missing-jobs')require __DIR__.'/../includes/loader.php';
require $plugin.'/trickle.php';
foreach($actions['plugins_loaded']??[]as$callback)$callback();
if(in_array($mode,['missing-loader','incomplete-loader','parse-loader'],true)){
 try{CSM_Plugin::install_loader();throw new LogicException('Damaged recovery source was installed');}catch(RuntimeException $e){if(!str_contains($e->getMessage(),'missing or incomplete')&&!str_contains($e->getMessage(),'invalid PHP'))throw $e;}
 if(file_get_contents(WPMU_PLUGIN_DIR.'/0-trickle-loader.php')!=='<?php // TRICKLE_LOADER preserved')throw new RuntimeException('Damaged source replaced the recovery loader');
}
$booted=!empty($actions['admin_menu']);
$continued=true; // Represents the next unrelated plugin and theme rendering normally.
