<?php
// Retention must verify recovery bytes without loading large component manifests again.
define('ABSPATH', '/fixture/');
$root = sys_get_temp_dir().'/trickle-cleanup-'.bin2hex(random_bytes(6));
mkdir($root,0700);
$options=[]; $removed=[]; $errors=[]; $reads=0;
function get_option($key,$default=false) { return $GLOBALS['options'][$key]??$default; }
function update_option($key,$value,...$unused) { $GLOBALS['options'][$key]=$value; }
function delete_option($key) { unset($GLOBALS['options'][$key]); }
class CSM_Support {
    static function private_dir() { return $GLOBALS['root']; }
    static function remove_tree($path) { $GLOBALS['removed'][]=$path; }
}
class CSM_Files { static function cleanup_media_parts($job) {} }
class CSM_Segments { static function cleanup($id) {} }
class CSM_Log { static function write($level,$message,$context) { $GLOBALS['errors'][]=$context['error']; } }
class CSM_Plugin {
    static function recovery_operations($job) {
        ++$GLOBALS['reads'];
        return [['directory'=>true,'copy_backend'=>true,'stage'=>$GLOBALS['root'].'/legacy-stage']];
    }
}
require __DIR__.'/../includes/class-csm-backups.php';
function check($ok,$message) { if(!$ok)throw new RuntimeException($message); echo "PASS $message\n"; }
try {
    $id=str_repeat('a',32); $plan=$root.'/operations.json';
    file_put_contents($plan,'["verified recovery operations"]');
    $job=['id'=>$id,'backup_dir'=>$root,'ops_hash'=>hash_file('sha256',$plan),'component_cleanup'=>[$root.'/copy-stage']];
    $options['_csm_active_job']=$id;
    CSM_Backups::retain($job);
    check($reads===0 && $errors===[] && $removed===[$root.'/copy-stage',$root.'/'.$id], 'New backups clean recorded copy stages without decoding recovery manifests');
    check(get_option('_csm_backups')===[$id] && !get_option('_csm_active_job'), 'Completed backup remains available and releases the active transfer');
    $removed=[]; file_put_contents($plan,'changed');
    CSM_Backups::retain($job);
    check($removed===[] && count($errors)===1 && str_contains($errors[0],'missing or changed'), 'Corrupt recovery bytes prevent cleanup and produce a diagnostic');
    unlink($plan); $errors=[];
    CSM_Backups::retain($job);
    check($removed===[] && count($errors)===1, 'Missing recovery plan prevents cleanup');
    unset($job['component_cleanup']); $errors=[];
    CSM_Backups::retain($job);
    check($reads===1 && $errors===[] && $removed===[$root.'/legacy-stage',$root.'/'.$id], 'Existing backups retain their original verified recovery-operation cleanup path');
} finally {
    if(is_file($root.'/operations.json'))unlink($root.'/operations.json');
    rmdir($root);
}
