<?php
// Real activation apply and final installed-state verification; no sites or network.
$fixture=sys_get_temp_dir().'/trickle-activation-verify-'.bin2hex(random_bytes(6));
mkdir($fixture.'/wp-admin/includes',0700,true);file_put_contents($fixture.'/wp-admin/includes/plugin.php','<?php');
define('ABSPATH',$fixture.'/');define('CSM_FILE',$fixture.'/trickle/trickle.php');
$options=[];
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value){$GLOBALS['options'][$key]=$value;return true;}
function plugin_basename($path){return 'trickle/trickle.php';}
function wp_clean_plugins_cache($clear){}
function get_plugins(){return array_fill_keys(['trickle/trickle.php','ordinary/main.php','linked/main.php'],[]);}
function add_filter(...$a){}function remove_filter(...$a){}
function validate_plugin_requirements($plugin){return true;}function is_wp_error($value){return false;}
class CSM_Support{static function check_cancel(){}static function due(){return false;}}
class CSM_Jobs{static function save($job){}}
class CSM_Progress{static function update(...$a){}}
class CSM_Log{static function write(...$a){}}
require __DIR__.'/../includes/class-csm-files.php';require __DIR__.'/../includes/class-csm-activation.php';require __DIR__.'/../includes/class-csm-plugin.php';
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$verify=new ReflectionMethod(CSM_Plugin::class,'verify_installed_step');
try{
 foreach(['linked/main.php','broken/main.php']as$linked)foreach([false,true]as$before)foreach([false,true]as$source){
  // Keep the linked source entry in the middle to reproduce the real order mismatch.
  $sourceList=array_merge(['ordinary/main.php'],$source?[$linked]:[],['trickle/trickle.php','missing/main.php']);
  $job=['id'=>str_repeat('a',32),'selection'=>['tables'=>['wp_options']],'active_plugins_before'=>array_merge(['trickle/trickle.php'],$before?[$linked]:[]),'source_active_plugins'=>$sourceList,'activation_preserved'=>[explode('/',$linked)[0]],'file_plan'=>['paths'=>[],'new'=>[]],'database'=>[]];
  CSM_Activation::apply($job);
  check(in_array($linked,$options['active_plugins'],true)===$before,'Apply preserves the local linked-plugin state');
  check($verify->invokeArgs(null,[&$job])&&$job['verification']['verified'],'Final verification accepts protected activation, source differences and stored order');
  check($job['activation_missing']===['missing/main.php'],'Ordinary missing plugins remain reported');
  $options['active_plugins'][]='unexpected/main.php';$failed=false;
  try{$verify->invokeArgs(null,[&$job]);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'Plugin activation changed');}
  check($failed,'Final verification still rejects unexpected activation changes');
  CSM_Activation::restore($job);check($options['active_plugins']===$job['active_plugins_before'],'Recovery retains the original local activation list');
 }
 $job=['id'=>str_repeat('b',32),'selection'=>['tables'=>['wp_options']],'active_plugins_before'=>['trickle/trickle.php'],'source_active_plugins'=>['ordinary/main.php','trickle/trickle.php'],'file_plan'=>['paths'=>[],'new'=>[]],'database'=>[]];
 CSM_Activation::apply($job);check($verify->invokeArgs(null,[&$job]),'Legacy jobs without preservation metadata still verify');
}finally{unlink($fixture.'/wp-admin/includes/plugin.php');rmdir($fixture.'/wp-admin/includes');rmdir($fixture.'/wp-admin');rmdir($fixture);}
