<?php
// Real checkpoint storage; no WordPress, network or live site writes.
define('ABSPATH', '/fixture/');
$root = sys_get_temp_dir() . '/trickle-checkpoint-memory-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
$options = []; $fault = ''; $checks = 0; $largest_write = 0;
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, ...$args) {
    if ($GLOBALS['fault'] === 'write') return false;
    $GLOBALS['options'][$key] = $GLOBALS['fault'] === 'reference' ? ['status'=>'wrong'] : $value;
    return true;
}
function delete_option($key) { if ($GLOBALS['fault'] !== 'cursor') unset($GLOBALS['options'][$key]); }
function wp_cache_delete(...$args) {}
function maybe_serialize($value) { return serialize($value); }
function maybe_unserialize($value) { return unserialize($value); }
class CSM_Support {
    static function private_dir() { return $GLOBALS['root']; }
    static function public_path($path) { return false; }
    static function json($value) { return json_encode($value, JSON_THROW_ON_ERROR) . "\n"; }
    static function atomic_bytes($path, $bytes) { file_put_contents($path, $bytes); }
    static function write($fp, $bytes) { $GLOBALS['largest_write']=max($GLOBALS['largest_write'],strlen($bytes)); if ($GLOBALS["fault"] === "stream") throw new RuntimeException("Injected checkpoint write failure"); if (fwrite($fp,$bytes)!==strlen($bytes)) throw new RuntimeException("Write failed"); }
    static function ident($value) { return $value; }
}
class CheckpointDatabase {
    public $last_error = ''; public $options = 'wp_options';
    function prepare($sql, $key) { return $key; }
    function get_var($key) { return isset($GLOBALS['options'][$key]) ? serialize($GLOBALS['options'][$key]) : null; }
}
$wpdb = new CheckpointDatabase();
require __DIR__ . '/../includes/class-csm-jobs.php';
require __DIR__ . '/../includes/class-csm-plugin.php';
function check($ok, $label) { if (!$ok) throw new RuntimeException($label); ++$GLOBALS['checks']; echo "PASS $label\n"; }
function rejects($fn, $message) { try { $fn(); } catch (RuntimeException $e) { return str_contains($e->getMessage(), $message); } return false; }
try {
    $job = ['id'=>str_repeat('a',32), 'status'=>'applying', 'files'=>[]];
    CSM_Jobs::save($job, true);
    check(CSM_Jobs::get($job['id']) === $job, 'Small inline checkpoint round-trips exactly');
    $job['files'] = array_fill(0, 1000, ['path'=>str_repeat('nested/',40).'file.txt','sha256'=>str_repeat('b',64)]);
    CSM_Jobs::save($job, true);
    check(CSM_Jobs::get($job['id']) === $job, 'Verified file-backed checkpoint round-trips exactly');
    $record = get_option('_csm_job_'.$job['id']);
    $path = $record['_csm_blob_dir'].'/'.$record['_csm_blob'].'.json.gz';
    $bytes = file_get_contents($path);
    file_put_contents($path, 'corrupt');
    check(rejects(fn()=>CSM_Jobs::save($job, true), 'missing or changed'), 'Corrupt pre-existing checkpoint is rejected before mutation');
    unlink($path);
    CSM_Jobs::save($job, true);
    check(hash_file('sha256',$path) === $record['_csm_blob'], 'Missing checkpoint is recreated and verified');
    $fault = 'reference';
    check(rejects(fn()=>CSM_Jobs::save($job, true), 'recovery state'), 'Incorrect database reference is rejected after a reported successful write');
    $fault = ''; CSM_Jobs::save($job, true);
    $fault = 'write'; $job['created'] = 123;
    check(rejects(fn()=>CSM_Jobs::save($job, true), 'Could not persist'), 'Rejected database write cannot acknowledge the new checkpoint');
    unset($job['created']); $fault = 'cursor'; $job['status']='staging';
    $options['_csm_cursor_'.$job['id']] = ['status'=>'staging', 'rows'=>999];
    check(rejects(fn()=>CSM_Jobs::save($job, true), 'recovery state'), 'Stale transactional cursor cannot override a verified save');
    $fault=''; CSM_Jobs::save($job, true);
    check(CSM_Jobs::get($job['id']) === $job, 'Verified save removes superseded cursors');
    $legacy = $job;
    $legacy[0] = 'numeric root key';
    $legacy["quoted\"\nkey"] = 'escaped root key';
    $legacy['values'] = ['empty'=>[], 'sparse'=>[2=>'two',7=>'seven'], 'unicode'=>"café\nquoted \"value\"", 'types'=>[true,false,null,1,1.25]];
    $raw = gzencode(CSM_Support::json($legacy),3); $hash=hash('sha256',$raw);
    $legacyPath=$record['_csm_blob_dir'].'/'.$hash.'.json.gz';file_put_contents($legacyPath,$raw);
    $options['_csm_job_'.$job['id']] = ['id'=>$job['id'],'status'=>$job['status'],'_csm_blob'=>$hash,'_csm_blob_dir'=>$record['_csm_blob_dir']];
    check(CSM_Jobs::get($job['id'])===$legacy,'Existing gzip checkpoints retain their original JSON value semantics');
    CSM_Jobs::save($legacy,true);
    check(CSM_Jobs::get($job['id'])===$legacy,'Streamed checkpoint preserves sparse keys, Unicode, empty arrays and scalar types');
    $streamedRecord=get_option('_csm_job_'.$job['id']);
    $streamedPath=$streamedRecord['_csm_blob_dir'].'/'.$streamedRecord['_csm_blob'].'.json.gz';
    check(json_decode(gzdecode(file_get_contents($streamedPath)),true,512,JSON_THROW_ON_ERROR)===$legacy,'New checkpoints remain valid gzip JSON for older readers');
    $identity='"id":'.json_encode($job['id']).",\n".'"status":'.json_encode($job['status']);
    foreach(["[]\n", "{\n".$identity."\n", "{\n".$identity.",\n\"id\":".json_encode($job['id'])."\n}\n", "{\n".$identity."\n}\nextra\n", "{\n".$identity.",\n}\n", "{\n".$identity."\n\"extra\":true\n}\n", "{\n".$identity.",,\n\"extra\":true\n}\n"] as $badJson) {
        $badRaw=gzencode($badJson,3);$badDigest=hash('sha256',$badRaw);file_put_contents($streamedRecord['_csm_blob_dir'].'/'.$badDigest.'.json.gz',$badRaw);
        $badRecord=$streamedRecord;$badRecord['_csm_blob']=$badDigest;$options['_csm_job_'.$job['id']]=$badRecord;$caught=false;
        try{CSM_Jobs::get($job['id']);}catch(RuntimeException|JsonException $e){$caught=true;}
        check($caught,'Section reader rejects malformed framing, missing terminators, duplicate fields or trailing data');
    }
    $options['_csm_job_'.$job['id']]=$streamedRecord;
    $before=get_option('_csm_job_'.$job['id']);$fault='stream';$legacy['different']='new';
    check(rejects(fn()=>CSM_Jobs::save($legacy,true),'Injected checkpoint write failure'),'Interrupted checkpoint output raises a controlled error');
    $fault='';check(get_option('_csm_job_'.$job['id'])===$before && glob($record['_csm_blob_dir'].'/*.tmp')===[],'Failed output leaves the acknowledged checkpoint intact and removes its temporary file');
    $deep=$legacy; $nested=null;for($i=0;$i<513;$i++)$nested=[$nested];$deep['nested']=$nested;$caught=false;
    try{CSM_Jobs::save($deep,true);}catch(JsonException $e){$caught=true;}
    check($caught && get_option('_csm_job_'.$job['id'])===$before && glob($record['_csm_blob_dir'].'/*.tmp')===[],'Excessive JSON nesting fails before publication and leaves no partial checkpoint');
    if (($argv[1] ?? '') === 'large') {
        $job = ['id'=>str_repeat('c',32),'status'=>'staging','files'=>[],'file_plan'=>['new'=>[],'paths'=>[],'signature'=>[]],'backup_dir'=>$root.'/backup','apply_work'=>['ops'=>[],'directories'=>['ops'=>[]]]];
        mkdir($job['backup_dir'],0700); $incoming=[]; $manifest=[];
        for($i=0;$i<10000;$i++) {
            $path='themes/memory-fixture/'.str_repeat('nested/',8).$i.'.txt';
            $file=['path'=>$path,'stage'=>$root.'/incoming/'.$path,'size'=>100,'mtime'=>1700000000,'sha256'=>hash('sha256',(string)$i),'mode'=>0644];
            $job['files'][]=$file; $job['file_plan']['new'][$path]=$file; $job['file_plan']['paths'][$path]='/fixture/'.$path; $job['file_plan']['signature'][$path]=['replace',hash('sha256','old'.$i),null];
            $incoming[$path]=['size'=>100,'mtime'=>1700000000,'mode'=>0644,'sha256'=>$file['sha256']];
            $manifest[$path]=['size'=>100,'mtime'=>1700000000,'mode'=>0644,'sha256'=>hash('sha256','old'.$i)];
        }
        $job['apply_work']['directories']['ops'][]=['path'=>'themes/memory-fixture','directory'=>true,'copy_backend'=>true,'stage'=>$root.'/copy-stage','manifest'=>$manifest,'incoming'=>$incoming];
        unset($incoming,$manifest,$file);
        $background=str_repeat('w',24*1024*1024);
        $largest_write=0;
        (new ReflectionMethod(CSM_Plugin::class,'save_recovery_plan'))->invokeArgs(null,[&$job,$job['backup_dir']]);
        check($job['status']==='applying','10,000-file recovery plan verifies under a 128 MiB process limit');
        check($job['component_cleanup']===[$root.'/copy-stage'],'Recovery checkpoint records only the copy stages needed for bounded cleanup');
        check($largest_write<=131072,'Large sections reach gzip in bounded writes instead of allocating section-sized compression buffers');
        unset($background,$job);
        $loaded=CSM_Jobs::get(str_repeat('c',32));
        check(count($loaded['files'])===10000,'A fresh reader recovers all 10,000 file records');
        echo json_encode(['peak_bytes'=>memory_get_peak_usage(true),'memory_limit'=>ini_get('memory_limit')])."\n";
    }
} finally {
    $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($walk as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($root);
}
