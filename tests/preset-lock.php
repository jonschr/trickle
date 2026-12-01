<?php
// Read-only preset resolution must not compete for the transfer mutation lock.
define('ABSPATH','/fixture/');
$options=['siteurl'=>'https://local.test','home'=>'https://local.test'];$lockCalls=0;
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option(...$args){throw new LogicException('Preset resolution must not modify saved state.');}
function wp_cache_delete(...$args){}
function wp_parse_url($value){return parse_url($value);}
function site_url(){return 'https://local.test';}function home_url(){return site_url();}
class CSM_Support {
 static function long_request(){}
 static function lock(){$GLOBALS['lockCalls']++;throw new RuntimeException('Another transfer is running on this site.');}
 static function unlock(){throw new LogicException('Read-only preset cannot release another operation’s lock.');}
}
class CSM_Log {static function write(...$args){}}
class CSM_Plugin {static function supported(){}static function manifest($refresh=false){return ['url'=>site_url(),'plugins'=>[],'themes'=>[],'tables'=>[]];}}
class CSM_Transport {
 static function url($value){return $value;}
 static function request($peer,$action,$data){if($action!=='manifest')throw new LogicException('Preset made a write request.');return ['url'=>$peer['url'],'plugins'=>[],'themes'=>[],'tables'=>[]];}
}
class CSM_Presets {
 static function catalog(){return ['push-git'=>['direction'=>'push']];}
 static function resolve($name,$inventory){return ['plugins'=>'fixture','themes'=>'','tables'=>''];}
}
require __DIR__.'/../includes/class-csm-controller.php';
$id=CSM_Controller::site_id('https://remote.test');$options['_csm_peers']=[$id=>['id'=>$id,'url'=>'https://remote.test','name'=>'Remote']];$before=$options;
for($i=0;$i<2;$i++){
 $result=CSM_Controller::execute('preset',['preset'=>'push-git','site'=>$id]);
 if($result['selection']['plugins']!==['fixture']||$result['direction']!=='push'||$options!==$before||$lockCalls!==0)throw new LogicException('Preset changed state or competed for the held lock.');
}
foreach(['prepare','select','commit','rollback','recover_destination','update_remote','restore_backup']as$action){
 $beforeCalls=$lockCalls;
 try{CSM_Controller::execute($action);throw new LogicException('Write operation bypassed the lock.');}
 catch(RuntimeException $e){if($e->getMessage()!=='Another transfer is running on this site.')throw $e;}
 if($lockCalls!==$beforeCalls+1)throw new LogicException('Write operation failed to require the lock.');
}
echo "PASS Repeated read-only preset resolution avoids mutation locks and state changes; preparation, selection, apply, recovery and updates retain lock enforcement.\n";
