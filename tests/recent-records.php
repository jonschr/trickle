<?php
// Actual history persistence with isolated option storage, no WordPress or transfers.
define('ABSPATH','/fixture/');$options=[];
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;}
class CSM_Transport {static function url($url){return $url;}}
require __DIR__.'/../includes/class-csm-controller.php';
$remember=new ReflectionMethod(CSM_Controller::class,'remember');
$control=['id'=>'fixture','peer'=>['url'=>'https://remote.test','name'=>'Remote'],'direction'=>'push','created'=>123,'selection'=>['tables'=>['wp_posts'],'plugins'=>['example'],'themes'=>[],'media'=>'all','git_overrides'=>['private'],'skip_paths'=>['private'],'follow_symlinks'=>['private']],'scope'=>['plugins'=>[['id'=>'example','name'=>'Example plugin','version'=>'1.2']]]];
$remember->invoke(null,$control,['status'=>'applied','applied'=>456,'tables'=>1,'files'=>12,'unchanged_files'=>8,'bytes'=>900,'rows'=>100,'transferred'=>['tables'=>['wp_posts'],'plugins'=>['example'=>['copied'=>12,'unchanged'=>8]]],'secret'=>'not history']);
$entry=$options['_csm_recents']['fixture'];
if($entry['result']!==['tables'=>1,'files'=>12,'unchanged_files'=>8,'bytes'=>900,'rows'=>100,'transferred'=>['tables'=>['wp_posts'],'plugins'=>['example'=>['copied'=>12,'unchanged'=>8]]]]||$entry['scope']!==$control['scope'])throw new RuntimeException('History lost outcome or component names');
foreach(['git_overrides','skip_paths','follow_symlinks']as$key)if(isset($entry['selection'][$key]))throw new RuntimeException('History replayed a private approval');
if(isset($entry['result']['secret']))throw new RuntimeException('Unexpected summary fields saved');
echo "PASS Recent records retain selected names and measured totals, without replaying approvals or extra summary fields.\n";
class CSM_Jobs {static function get($id){throw $GLOBALS['checkpoint_error'];}}
class CSM_Plugin {static function transferred($job){return null;}}
class CSM_Log {static function entries($id){return [];}}
$options['_csm_peers']=[$entry['remote_id']=>$control['peer']];
$options['_csm_recents']['fixture']['direction']='pull';
unset($options['_csm_recents']['fixture']['result']['transferred']);
foreach([new RuntimeException('Missing checkpoint'),new JsonException('Corrupt checkpoint')] as $checkpoint_error){
 $recent=CSM_Controller::recent('fixture');
 if($recent['result']['transferred']!==null || $recent['result']['files']!==12)throw new RuntimeException('Unavailable legacy checkpoint hid confirmed history totals');
}
echo "PASS Missing or malformed legacy checkpoint data preserves confirmed history totals.\n";
