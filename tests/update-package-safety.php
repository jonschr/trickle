<?php
// Exercise the actual source-selection gate before the native updater may replace files.
define('ABSPATH','/fixture/');define('CSM_FILE',dirname(__DIR__).'/trickle.php');
preg_match("/define\\(\\s*'CSM_VERSION'\\s*,\\s*'([^']+)'\\s*\\)/",file_get_contents(CSM_FILE),$version);define('CSM_VERSION',$version[1]);
$root=sys_get_temp_dir().'/trickle-update-safety-'.bin2hex(random_bytes(6));$source=$root.'/trickle';
$filters=[];$options=['active_plugins'=>['ordinary/ordinary.php','trickle/trickle.php']];$replaced=false;$lock_calls=0;
function plugin_basename($file){return 'trickle/trickle.php';}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,...$args){$GLOBALS['options'][$key]=$value;}
function add_filter($key,$callback,...$args){$GLOBALS['filters'][$key]=$callback;}
function remove_filter($key,...$args){unset($GLOBALS['filters'][$key]);}
function is_wp_error($value){return $value instanceof WP_Error;}
function trailingslashit($value){return rtrim($value,'/').'/';}
function untrailingslashit($value){return rtrim($value,'/');}
function get_bloginfo(...$args){return '6.9';}
function get_file_data($file,$headers){$result=[];$text=file_get_contents($file);foreach($headers as$key=>$label){preg_match('/'.preg_quote($label,'/').': ([^\r\n]+)/',$text,$m);$result[$key]=$m[1]??'';}return $result;}
class WP_Error{function __construct(public string $code,private string $message){}function get_error_message(){return $this->message;}}
class CSM_Support{static function runtime_lock($exclusive){if(!$exclusive)throw new LogicException('Updater did not request exclusive lock');$GLOBALS['lock_calls']++;if($GLOBALS['mode']==='storage-error')throw new RuntimeException('Storage unavailable');return $GLOBALS['mode']!=='busy';}}
class CSM_Files{static function excluded($path){return false;}}
class CSM_Plugin{static function install_loader(){}}
class Automatic_Upgrader_Skin{public $result=null;}
class Plugin_Upgrader{
 function __construct(public $skin){}
 function upgrade($plugin){
  $gate=$GLOBALS['filters']['upgrader_source_selection'];
  $result=$gate($GLOBALS['source'],$GLOBALS['root'],$this,['plugin'=>$plugin]);
  if(is_wp_error($result))return $result;
  if($GLOBALS['lock_calls']!==1)throw new LogicException('Replacement began without exclusive runtime access');
  $GLOBALS['replaced']=true;return true;
 }
}
require __DIR__.'/../includes/class-csm-updates.php';
$apply=new ReflectionMethod(CSM_Updates::class,'apply_package');
try{
 foreach(['published-valid','published-parse','local-valid','local-parse','local-mismatch','missing-runtime','busy','storage-error']as$mode){
  foreach(['includes','assets','vendor']as$d)if(!is_dir($source.'/'.$d))mkdir($source.'/'.$d,0700,true);
  copy(CSM_FILE,$source.'/trickle.php');
  file_put_contents($source.'/includes/example.php','<?php function harmless_example() {}');
  if($mode==='missing-runtime')rmdir($source.'/vendor');
  $build=str_starts_with($mode,'local-')?CSM_Updates::fingerprint($source):null;
  if(str_ends_with($mode,'parse')){file_put_contents($source.'/includes/example.php','<?php function invalid( {');if($build)$build=CSM_Updates::fingerprint($source);}
  if($mode==='local-mismatch')file_put_contents($source.'/includes/example.php','<?php // altered after fingerprint');
  $replaced=false;$lock_calls=0;$error='';
  try{$apply->invoke(null,CSM_VERSION,'/fixture/package.zip',$build);}catch(RuntimeException $e){$error=$e->getMessage();}
  $valid=in_array($mode,['published-valid','local-valid'],true);
  if($replaced!==$valid||($valid&&$error)||(!$valid&&!$error))throw new RuntimeException('Incorrect publication decision: '.$mode.' '.$error);
  if(!$valid&&!in_array($mode,['busy','storage-error'],true)&&$lock_calls)throw new RuntimeException('Invalid package drained site requests');
  if($filters||get_option('active_plugins')!==['ordinary/ordinary.php','trickle/trickle.php'])throw new RuntimeException('Update leaked filters/activation changes');
  echo 'PASS package validation before replacement: '.$mode."\n";
 }
}finally{
 $remove=static function($path)use(&$remove){if(is_dir($path)){foreach(new FilesystemIterator($path)as$f)$remove($f->getPathname());rmdir($path);}else unlink($path);};$remove($root);
}
