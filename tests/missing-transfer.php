<?php
// Missing destination jobs must release only explicitly cancelled, orphaned controller sessions.
define('ABSPATH','/fixture/');$options=[];$calls=[];$mode='missing';$cleaned=[];$cancelled=[];
function get_option($k,$d=false){return $GLOBALS['options'][$k]??$d;}
function update_option($k,$v,...$a){$GLOBALS['options'][$k]=$v;}
function delete_option($k){unset($GLOBALS['options'][$k]);}
function add_option($k,$v,...$a){if(!isset($GLOBALS['options'][$k]))$GLOBALS['options'][$k]=$v;}
function wp_next_scheduled(...$a){return false;}function wp_schedule_single_event(...$a){}
function wp_cache_delete(...$a){} function wp_clear_scheduled_hook(...$a){}
function wp_parse_url($u){return parse_url($u);}function site_url(){return 'https://local.test';}function home_url(){return site_url();}function wp_salt($s){return 'fixture';}
class CSM_Support {static function cancel($id){$GLOBALS['cancelled'][$id]=true;}static function is_cancelled($id){return isset($GLOBALS['cancelled'][$id]);}static function work(...$a){}}
class CSM_Progress {static function remove($id){}}
class CSM_Segments {static function cleanup($id){$GLOBALS['cleaned'][]=$id;}}
class CSM_Transport {static function url($u){return $u;}static function request($p,$op,$data,...$a){$GLOBALS['calls'][]=$op;if($op==='cancel')return [];if($op!=='status')throw new LogicException('Unexpected destination write: '.$op);if($GLOBALS['mode']==='missing')throw new RuntimeException('Transfer not found.');if($GLOBALS['mode']==='network')throw new CSM_Network_Error('Connection failed');if($GLOBALS['mode']==='denied')throw new RuntimeException('Authentication failed.');return ['status'=>'restoring'];}}
class CSM_Plugin {static function summary($job){return $job;}}
class CSM_Jobs {static function get($id){throw new RuntimeException('Transfer not found.');}}
require __DIR__.'/../includes/class-csm-network-error.php';require __DIR__.'/../includes/class-csm-controller.php';
$operate=new ReflectionMethod(CSM_Controller::class,'operate');$id=str_repeat('a',32);$peer=['url'=>'https://remote.test'];
$control=['id'=>$id,'peer'=>$peer,'direction'=>'push','segmented'=>true,'selection'=>[],'created'=>time()];
function check($ok,$msg){if(!$ok)throw new LogicException($msg);echo "PASS $msg\n";}
foreach(['push','pull']as$direction){$options=['_csm_control'=>array_replace($control,['direction'=>$direction])];$calls=[];$cleaned=[];$mode='missing';
 $r=$operate->invoke(null,'recover',['id'=>$id,'cancel'=>true]);
 check($r['status']==='cancelled'&&!get_option('_csm_control')&&$r['state']['session']===null,"Missing $direction destination releases the cancelled session");
 check(str_contains($r['notice'],'not verified'),'Missing destination does not claim verified restoration');
 check($direction==='push'?$cleaned===[$id]:isset($options['_csm_cleanup_'.$id]),'Source cleanup remains local or deferred without destination writes');
 check($options['_csm_recents'][$id]['status']==='cancelled','Recent history no longer reports a running session');
}
foreach(['network','denied']as$mode){$options=['_csm_control'=>$control];try{$operate->invoke(null,'recover',['id'=>$id,'cancel'=>true]);throw new LogicException('Failure silently cleared');}catch(RuntimeException $e){check((bool)get_option('_csm_control'),'Uncertain or denied destination preserves recovery state');}}
$mode='missing';foreach([['_csm_active_job'=>$id],['_csm_maintenance'=>['id'=>$id]]]as$guard){$options=['_csm_control'=>array_replace($control,['direction'=>'pull'])]+$guard;try{$operate->invoke(null,'recover',['id'=>$id,'cancel'=>true]);throw new LogicException('Protection bypassed');}catch(RuntimeException $e){check((bool)get_option('_csm_control'),'Local recovery protection blocks orphan cleanup');}}
$options=['_csm_control'=>$control];try{$operate->invoke(null,'recover',['id'=>$id]);throw new LogicException('Missing job auto-cleared');}catch(RuntimeException $e){check((bool)get_option('_csm_control'),'Viewing a missing job alone never clears the session');}
