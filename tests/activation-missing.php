<?php
// Isolated activation and real diagnostic logging; no sites, databases or network.
$fixture=sys_get_temp_dir().'/trickle-activation-'.bin2hex(random_bytes(6));
mkdir($fixture.'/wp-admin/includes',0700,true);file_put_contents($fixture.'/wp-admin/includes/plugin.php','<?php');
define('ABSPATH',$fixture.'/');define('CSM_FILE',$fixture.'/trickle/trickle.php');
$options=['active_plugins'=>['trickle/trickle.php']];
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value){$GLOBALS['writes'][]=$key;$GLOBALS['options'][$key]=$value;return true;}
function plugin_basename($file){return 'trickle/trickle.php';}
function wp_clean_plugins_cache($clear){}
function get_plugins(){return ['trickle/trickle.php'=>[], 'present/plugin.php'=>[]];}
function validate_plugin_requirements($plugin){return true;}
function is_wp_error($value){return false;}
function add_filter(...$args){}
function remove_filter(...$args){}
function wp_parse_url($text){return parse_url($text);}
function wp_strip_all_tags($text){return strip_tags($text);}
function wp_check_invalid_utf8($text,$strip){return $text;}
class CSM_Support {static function private_dir(){return $GLOBALS['fixture'];}static function json($v){return json_encode($v)."\n";}}
class CSM_Jobs {static function save($job){$GLOBALS['saved']=$job;}}
class CSM_Progress {static function update(...$args){}}
class CSM_Controller {static function session(){return null;}static function execute(...$args){return ['git_folders'=>[],'skip_paths'=>[],'git_overrides'=>[]];}}
class CSM_Plugin {static function kinds($selection){return $selection['tables']||$selection['plugins']||$selection['themes']?['selected']:[];}}
require __DIR__.'/../includes/class-csm-files.php';require __DIR__.'/../includes/class-csm-log.php';require __DIR__.'/../includes/class-csm-activation.php';
require __DIR__.'/../includes/class-csm-presets.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);echo "PASS $message\n";}
try{
    foreach ([['plugins'=>['example']],['themes'=>['example']],['media'=>'all'],['plugins'=>['example'],'themes'=>['example'],'tables'=>[]]] as $scope) {
        foreach ([null,true,false] as $flag) {
            $selection=$scope;if($flag!==null)$selection['sync_active_plugins']=$flag;
            check(CSM_Activation::selection($selection)['sync_active_plugins']===false,'Selections without database tables disable activation synchronization');
        }
        $job=['id'=>str_repeat('b',32),'selection'=>$scope+['sync_active_plugins'=>true],'active_plugins_before'=>['stale/plugin.php'],'source_active_plugins'=>['present/plugin.php']];
        $before=$options['active_plugins'];$writes=[];
        CSM_Activation::source($job,['active_plugins'=>['../invalid.php']]);
        CSM_Activation::capture($job);CSM_Activation::apply($job);
        check($options['active_plugins']===$before && !$writes && $job['source_active_plugins']===['present/plugin.php'],'File-only legacy jobs neither read source activation nor write destination activation');
    }
    check(CSM_Activation::selection(['tables'=>['wp_posts']])['sync_active_plugins']===true,'Database selection defaults to source activation');
    check(CSM_Activation::selection(['tables'=>['wp_posts'],'sync_active_plugins'=>false])['sync_active_plugins']===false,'Database selection retains explicit opt-out');
    $job=['selection'=>['tables'=>['wp_options'],'sync_active_plugins'=>false]];$writes=[];
    CSM_Activation::source($job,['active_plugins'=>['present/plugin.php']]);CSM_Activation::capture($job);CSM_Activation::apply($job);
    check(!$writes && !isset($job['active_plugins_before'],$job['source_active_plugins']),'Database opt-out never captures or writes activation');
    $job=['selection'=>CSM_Activation::selection(['tables'=>['wp_posts']])];
    CSM_Activation::source($job,['active_plugins'=>['present/plugin.php']]);CSM_Activation::capture($job);
    check($job['source_active_plugins']===['present/plugin.php','trickle/trickle.php'] && $job['active_plugins_before']===$options['active_plugins'],'Database transfer captures source and destination activation');
    $site=['url'=>'https://fixture.test','plugin_version'=>'1','can_receive'=>true,'prefix'=>'wp_','tables'=>[['id'=>'wp_posts','bytes'=>10,'engine'=>'InnoDB']],'themes'=>[['id'=>'theme','parent'=>'']],'plugins'=>[['id'=>'present']],'installed_plugins'=>['present/plugin.php','trickle/trickle.php'],'trickle_plugin'=>'trickle/trickle.php'];
    $inventory=['local'=>$site+['active_plugins'=>['present/plugin.php','trickle/trickle.php']],'remote'=>$site+['active_plugins'=>['trickle/trickle.php']]];
    foreach(['push-git','pull-db'] as $preset){
        foreach([['tables'=>[],'plugins'=>['present'],'themes'=>[]],['tables'=>[],'plugins'=>[],'themes'=>['theme']],['tables'=>['wp_posts'],'plugins'=>[],'themes'=>[]]] as $scope){
            $selection=$scope+['media'=>'none','sync_active_plugins'=>true];
            $plan=CSM_Presets::plan($preset,['id'=>'peer'],$inventory,$selection,[]);
            check($plan['activation']['mode']===($scope['tables']?'source_full_list':'keep_destination'),'Push/pull plans report activation only for database transfers');
            check($scope['tables'] || (!$plan['activation']['activate']&&!$plan['activation']['deactivate']&&!$plan['activation']['missing']),'File-only plan never proposes activation changes');
        }
    }
    $missing=['missing-one/plugin.php','missing-two/plugin.php'];
    $job=['id'=>str_repeat('a',32),'selection'=>['tables'=>['wp_options'],'sync_active_plugins'=>true],'active_plugins_before'=>['trickle/trickle.php'],'source_active_plugins'=>array_merge(['present/plugin.php','trickle/trickle.php'],$missing)];
    CSM_Activation::apply($job);
    check($job['activation_missing']===$missing&&$GLOBALS['saved']['activation_missing']===$missing,'Missing filenames persist in the transfer result');
    check(get_option('active_plugins')===['present/plugin.php','trickle/trickle.php'],'Only installed source plugins are activated');
    $logs=CSM_Log::entries();
    check(array_column(array_column($logs,'context'),'component')===$missing,'Every missing filename survives diagnostic filtering');
    check(count(array_filter($logs,static fn($e)=>$e['context']['transfer_id']===$job['id']))===2,'Missing-plugin diagnostics identify the transfer');
}finally{
    foreach(glob($fixture.'/*')as$file){if(is_file($file))unlink($file);}
    unlink($fixture.'/wp-admin/includes/plugin.php');rmdir($fixture.'/wp-admin/includes');rmdir($fixture.'/wp-admin');rmdir($fixture);
}
