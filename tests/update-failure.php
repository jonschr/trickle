<?php
// Native upgrader failure shapes must preserve feedback and restore activation/isolation.
define('ABSPATH','/fixture/');define('CSM_FILE',dirname(__DIR__).'/trickle.php');
preg_match("/define\\(\\s*'CSM_VERSION'\\s*,\\s*'([^']+)'\\s*\\)/",file_get_contents(CSM_FILE),$version);define('CSM_VERSION',$version[1]);
define('CSM_ORIGINAL_ACTIVE_PLUGINS',['ordinary/ordinary.php','trickle/trickle.php']);
$active=CSM_ORIGINAL_ACTIVE_PLUGINS;$filters=[];$installs=0;
function get_option($name,$default=false){return $name==='active_plugins'?$GLOBALS['active']:$default;}
function update_option($name,$value){if($name==='active_plugins')$GLOBALS['active']=$value;}
function plugin_basename($file){return 'trickle/trickle.php';}
function add_filter($name,$callback,...$args){$GLOBALS['filters'][$name]=$callback;}
function remove_filter($name,$callback,...$args){unset($GLOBALS['filters'][$name]);}
function is_wp_error($value){return $value instanceof WP_Error;}
function get_file_data(...$args){return ['version'=>$GLOBALS['mode']==='mismatch'?'0.0.0':CSM_VERSION];}
class WP_Error{function __construct(private string $message){}function get_error_message(){return $this->message;}}
class CSM_Plugin{static function install_loader(){$GLOBALS['installs']++;}}
class CSM_Log{static function clean($value){return strip_tags($value);}}
class Automatic_Upgrader_Skin{
 public $result=null;
 function get_upgrade_messages(){return $GLOBALS['mode']==='feedback'?['Downloading package.','<strong>Could not create directory: wp-content/upgrade.</strong>']:[];}
}
class Plugin_Upgrader{
 function __construct(public $skin){}
 function upgrade($plugin){
  $GLOBALS['active']=[];
  if($GLOBALS['mode']==='throw')throw new RuntimeException('Native upgrader exception');
  if($GLOBALS['mode']==='error')return new WP_Error('Native filesystem failure');
  if($GLOBALS['mode']==='skin'){$this->skin->result=new WP_Error('Skin filesystem failure');return false;}
  return in_array($GLOBALS['mode'],['success','mismatch'],true);
 }
}
$isolation=static fn($plugins)=>['trickle/trickle.php'];$GLOBALS['_csm_active_plugins_filter']=$isolation;
require __DIR__.'/../includes/class-csm-updates.php';
$apply=new ReflectionMethod(CSM_Updates::class,'apply_package');
foreach(['feedback','empty','error','skin','throw','mismatch','success']as$mode){
 $filters=['option_active_plugins'=>$isolation];$installs=0;$error='';$result=null;
 try{$result=$apply->invoke(null,CSM_VERSION,'/fixture/package.zip');}catch(RuntimeException $e){$error=$e->getMessage();}
 if($active!==CSM_ORIGINAL_ACTIVE_PLUGINS||$filters!==['option_active_plugins'=>$isolation])throw new RuntimeException('Failed to restore activation or filters: '.$mode);
 $expected=['feedback'=>'Could not create directory: wp-content/upgrade.','empty'=>'WordPress could not install','error'=>'Native filesystem failure','skin'=>'Skin filesystem failure','throw'=>'Native upgrader exception','mismatch'=>'does not match'];
 if($mode==='success'){
  if($error||$installs!==1||!$result['updated'])throw new RuntimeException('Successful update did not refresh loader');
 }elseif($installs||!str_contains($error,$expected[$mode])||str_contains($error,'<strong>'))throw new RuntimeException('Lost failure details: '.$mode);
 echo 'PASS update failure cleanup and feedback: '.$mode."\n";
}
