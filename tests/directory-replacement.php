<?php
// Real component replacement and recovery against isolated temporary files; no WordPress or network.
define('ABSPATH', '/fixture/'); define('CSM_FILE','/fixture/trickle/trickle.php');
$base=sys_get_temp_dir().'/trickle-directories-'.bin2hex(random_bytes(6));mkdir($base,0700);
define('WP_PLUGIN_DIR',$base.'/plugins');define('WP_CONTENT_DIR',$base);mkdir(WP_PLUGIN_DIR);
$checks=0;$ticks=0;$budget=PHP_INT_MAX;$jobs=[];
class CSM_Support {
 static function private_dir(){return $GLOBALS['base'];}static function public_path($path){return str_starts_with($path,WP_PLUGIN_DIR.'/');}
 static function check_cancel(){} static function check_source_budget(){} static function due(){if(is_callable($GLOBALS['during_due']??null))($GLOBALS['during_due'])();return ++$GLOBALS['ticks']>=$GLOBALS['budget'];}
 static function write($fp,$bytes){fwrite($fp,$bytes);}static function hash_file($p){return hash_file('sha256',$p);}
 static function json($v){return json_encode($v)."\n";}static function atomic_json($p,$v){self::atomic_bytes($p,self::json($v));}
 static function atomic_bytes($p,$bytes,$mode=0600){$tmp=$p.'.tmp';file_put_contents($tmp,$bytes);chmod($tmp,$mode);rename($tmp,$p);}
 static function remove_tree($path){if(is_link($path)||is_file($path)){unlink($path);return;}if(!is_dir($path))return;foreach(new FilesystemIterator($path)as$f)self::remove_tree($f->getPathname());rmdir($path);}
}
class CSM_Jobs {static function save($job){$GLOBALS['save_count']=($GLOBALS['save_count']??0)+1;$GLOBALS['jobs'][$job['id']]=unserialize(serialize($job));}}
class CSM_Progress {static function update(...$args){}}
// WordPress inherits the closest existing ancestor's mode, including private staging.
function wp_mkdir_p($p){
 $parent=dirname($p);
 return is_dir($p)||(wp_mkdir_p($parent)&&mkdir($p,fileperms($parent)&0777));
}
function wp_get_theme($name){return new class{function exists(){return false;}};}
require __DIR__.'/../includes/class-csm-files.php';require __DIR__.'/../includes/class-csm-plugin.php';
function check($ok,$label){if(!$ok)throw new RuntimeException($label);++$GLOBALS['checks'];echo "PASS $label\n";}
function put($path,$bytes){wp_mkdir_p(dirname($path));file_put_contents($path,$bytes);}
function make_job($component='demo',$exists=true){
 $id=bin2hex(random_bytes(16));$target=WP_PLUGIN_DIR.'/'.$component;$store=$GLOBALS['base'].'/'.$id;mkdir($store);
 if($exists){put($target.'/same.txt','same');put($target.'/obsolete.php','old');put($target.'/.env','destination secret');put($target.'/keep/data.txt','retained');put($target.'/empty/.git/config','git');put($target.'/empty/code.php','protected repo');mkdir($target.'/obsolete-empty');}
 $files=[];$paths=[];
 foreach(['same.txt'=>'same','new.php'=>'new']as$name=>$bytes){$relative='plugins/'.$component.'/'.$name;$stage=$store.'/'.$name;put($stage,$bytes);$file=['path'=>$relative,'stage'=>$stage,'sha256'=>hash('sha256',$bytes),'size'=>strlen($bytes),'mtime'=>1700000000,'mode'=>0644];if($name==='same.txt'&&$exists)$file['unchanged']=true;else $paths[$relative]=$target.'/'.$name;$files[$relative]=$file;}
 if($exists)$paths['plugins/'.$component.'/obsolete.php']=$target.'/obsolete.php';
 return ['id'=>$id,'backup_dir'=>$store,'selection'=>['plugins'=>[$component],'themes'=>[],'skip_paths'=>['plugins/'.$component.'/keep']],'file_plan'=>['new'=>$files,'paths'=>$paths],'apply_work'=>['ops'=>[]]];
}
function prepare(&$job,$budget=PHP_INT_MAX){$GLOBALS['budget']=$budget;$calls=0;do{$GLOBALS['ticks']=0;$done=CSM_Directories::prepare($job);if(!$done)$job=$GLOBALS['jobs'][$job['id']];if(++$calls>100)throw new RuntimeException('Did not finish');}while(!$done);$GLOBALS['budget']=PHP_INT_MAX;return $calls;}
function restore(&$job,$op){$GLOBALS['budget']=4;$calls=0;do{$GLOBALS['ticks']=0;$done=CSM_Directories::restore($job,$op,1);if(!$done)$job=$GLOBALS['jobs'][$job['id']];if(++$calls>100)throw new RuntimeException('Restore did not finish');}while(!$done);$GLOBALS['budget']=PHP_INT_MAX;}
function force_copy(&$job,$relative=null){
 $relative??='plugins/'.$job['selection']['plugins'][0];$dir=$job['backup_dir'].'/component-0';mkdir($dir,0700);
 $job['apply_work']['directories']=['roots'=>[$relative],'ops'=>[],'index'=>0,'building'=>['path'=>$relative,'directory'=>true,'backup'=>$dir.'/original','stage'=>$dir.'/incoming','journal'=>$dir.'/swap.json','existed'=>file_exists(WP_CONTENT_DIR.'/'.$relative),'copy_backend'=>true,'manifest'=>[],'incoming'=>[]]];
}
function replace_bounded($op,$selection){$GLOBALS['budget']=4;for($i=0;$i<100;$i++){$GLOBALS['ticks']=0;if(CSM_Directories::replace($op,$selection)){$GLOBALS['budget']=PHP_INT_MAX;return;}}throw new RuntimeException('Copy replacement did not finish');}
function force_copy_restore(&$job,$op){$target=CSM_Files::destination($op['path'],$job['selection']);$dir=dirname($op['backup']).'/restore-'.$job['id'].'-1';mkdir($dir,0700);$job['directory_restore']=['op'=>['path'=>$op['path'],'directory'=>true,'backup'=>$dir.'/original','stage'=>$dir.'/incoming','journal'=>$dir.'/swap.json','existed'=>file_exists($target),'copy_backend'=>true,'manifest'=>[],'incoming'=>[]],'build'=>null];}
try{
 mkdir(WP_CONTENT_DIR.'/themes',0755);
 foreach([false,true] as $copy){
  $name=$copy?'copy-theme':'rename-theme';
  $root='themes/'.$name;$live=WP_CONTENT_DIR.'/'.$root;
  $job=make_job($name,false);$job['selection']=['plugins'=>[],'themes'=>[$name]];
  $job['file_plan']=['new'=>[],'paths'=>[]];
  chmod($job['backup_dir'],0700);clearstatcache();$tree=$job['backup_dir'].'/components/'.$root;
  $job['component_staging'][$root]=$tree;
  foreach(['style.css','assets/js/map.js'] as $file){
   $path=$root.'/'.$file;put($tree.'/'.$file,'asset');
   $job['file_plan']['new'][$path]=['stage'=>$tree.'/'.$file,'sha256'=>hash('sha256','asset'),'size'=>5,'mtime'=>1700000000,'mode'=>0644];
   $job['file_plan']['paths'][$path]=$live.'/'.$file;
  }
  put($live.'/old.css','old');chmod($live,0750);
  put($live.'/keep/private.txt','secret');chmod($live.'/keep',0700);
  $job['selection']['skip_paths']=[$root.'/keep'];
  if($copy)force_copy($job,$root);
  prepare($job,2);$op=$job['apply_work']['directories']['ops'][0];
  replace_bounded($op,$job['selection']);clearstatcache();
  foreach(['','/assets','/assets/js'] as $dir)check((fileperms($live.$dir)&0777)===0755,"Published $root$dir is traversable");
  check((fileperms($live.'/assets/js/map.js')&0777)===0644,'Published asset remains readable');
  check((fileperms($live.'/keep')&0777)===0700,'Excluded directory stays private');
  check((fileperms(dirname($tree))&0777)===0700,'Staging ancestor stays private');
  if($copy)force_copy_restore($job,$op);
  restore($job,$op);clearstatcache();
  check((fileperms($live)&0777)===0750&&file_get_contents($live.'/old.css')==='old','Rollback keeps the original directory mode and files');
 }
 $batch=make_job('batch-one');$second=make_job('batch-two');
 foreach(['new','paths']as$key)$batch['file_plan'][$key]+=$second['file_plan'][$key];
 foreach(['plugins','skip_paths']as$key)$batch['selection'][$key]=array_merge($batch['selection'][$key],$second['selection'][$key]);
 $original=unserialize(serialize($batch));$GLOBALS['save_count']=0;
 $GLOBALS['during_due']=static function()use(&$batch){if(($batch['apply_work']['directories']['index']??0)===1)throw new RuntimeException('Simulated request loss');};
 try{prepare($batch);throw new LogicException('Request loss did not fire');}catch(RuntimeException$e){check($e->getMessage()==='Simulated request loss'&&$GLOBALS['save_count']===0,'A lost private-preparation request has no acknowledged partial checkpoint');}
 $GLOBALS['during_due']=null;
 check(file_get_contents(WP_PLUGIN_DIR.'/batch-one/obsolete.php')==='old'&&file_get_contents(WP_PLUGIN_DIR.'/batch-two/obsolete.php')==='old','Request loss during private preparation leaves both live components unchanged');
 $batch=$original;prepare($batch);
 check($GLOBALS['save_count']===1&&count($GLOBALS['jobs'][$batch['id']]['apply_work']['directories']['ops'])===2,'Rebuilding private trees persists the complete batch in one full-job save');
 foreach($batch['apply_work']['directories']['ops']as$op){CSM_Directories::replace($op,$batch['selection']);CSM_Directories::replace($op,$batch['selection']);}
 check(file_get_contents(WP_PLUGIN_DIR.'/batch-one/new.php')==='new'&&file_get_contents(WP_PLUGIN_DIR.'/batch-two/new.php')==='new','Completed directory journals replay safely before the outer cursor is saved');
 if (in_array('opcache', $argv ?? [], true) && function_exists('opcache_compile_file')) {
  check((bool)ini_get('opcache.enable_file_override'), 'OPcache file override is enabled for the regression');
  foreach([false,true]as$copy){
   $replacement=make_job($copy?'cached-copy':'cached-rename');$relative='plugins/'.$replacement['selection']['plugins'][0].'/new.php';$path=$replacement['file_plan']['paths'][$relative];$fresh='<?php return "fresh snapshot";';put($path,'<?php return "stale snapshot";');check(opcache_compile_file($path),'Prior component code enters OPcache');put($replacement['file_plan']['new'][$relative]['stage'],$fresh);$replacement['file_plan']['new'][$relative]['sha256']=hash('sha256',$fresh);$replacement['file_plan']['new'][$relative]['size']=strlen($fresh);
   if($copy)force_copy($replacement);prepare($replacement);$replacementOp=$replacement['apply_work']['directories']['ops'][0];replace_bounded($replacementOp,$replacement['selection']);check((include $path)==='fresh snapshot','Both copy and rename backends invalidate previously compiled replacement code');
  }
  $cached=make_job('cached-obsolete');$obsolete='plugins/cached-obsolete/lib/licensing.php';
  mkdir(WP_PLUGIN_DIR.'/cached-obsolete/lib');rename(WP_PLUGIN_DIR.'/cached-obsolete/obsolete.php',WP_PLUGIN_DIR.'/cached-obsolete/lib/licensing.php');
  unset($cached['file_plan']['paths']['plugins/cached-obsolete/obsolete.php']);$cached['file_plan']['paths'][$obsolete]=WP_PLUGIN_DIR.'/cached-obsolete/lib/licensing.php';
  check(opcache_compile_file(WP_PLUGIN_DIR.'/cached-obsolete/lib/licensing.php'), 'Old licensing file enters OPcache before replacement');
  prepare($cached);$cachedOp=$cached['apply_work']['directories']['ops'][0];CSM_Directories::replace($cachedOp,$cached['selection']);
  check(!opcache_is_script_cached(WP_PLUGIN_DIR.'/cached-obsolete/lib/licensing.php'),'Removed code leaves OPcache even when its old parent directory no longer exists');
  check(!in_array('licensing.php',is_dir(WP_PLUGIN_DIR.'/cached-obsolete/lib')?scandir(WP_PLUGIN_DIR.'/cached-obsolete/lib'):[],true),'Whole-directory swap physically removes the obsolete PHP file');
  $cached['apply_work']['whole_components']=true;$cached['database']=[];
  $verify=new ReflectionMethod(CSM_Plugin::class,'verify_installed_step');
  check($verify->invokeArgs(null,[&$cached]), 'Installed verification rejects stale OPcache existence results');
  put(WP_PLUGIN_DIR.'/cached-obsolete/lib/licensing.php','actual leftover');unset($cached['verification_work']);
  $rejected=false;try{$verify->invokeArgs(null,[&$cached]);}catch(RuntimeException $error){$rejected=str_contains($error->getMessage(),'Obsolete file remains');}
  check($rejected,'A genuinely remaining obsolete PHP file still fails verification');
 }
 $job=make_job();$inode=fileinode(WP_PLUGIN_DIR.'/demo');$calls=prepare($job,4);$op=$job['apply_work']['directories']['ops'][0];
 check($calls>1&&file_exists(WP_PLUGIN_DIR.'/demo/obsolete.php'),'Resumable staging does not mutate the live component');
 check(file_get_contents($op['stage'].'/same.txt')==='same','Unchanged source files enter the complete staged component');
 CSM_Directories::replace($op,$job['selection']);clearstatcache();
 check(fileinode(WP_PLUGIN_DIR.'/demo')!==$inode&&!file_exists(WP_PLUGIN_DIR.'/demo/obsolete.php')&&!file_exists(WP_PLUGIN_DIR.'/demo/obsolete-empty'),'Replacement swaps the whole directory and removes obsolete files and folders');
 check(file_get_contents($op['backup'].'/obsolete.php')==='old'&&fileinode($op['backup'])===$inode,'The complete original directory becomes the rollback backup');
 check(file_get_contents(WP_PLUGIN_DIR.'/demo/.env')==='destination secret'&&file_get_contents(WP_PLUGIN_DIR.'/demo/keep/data.txt')==='retained'&&file_get_contents(WP_PLUGIN_DIR.'/demo/empty/code.php')==='protected repo','Excluded secrets, skipped paths and nested Git folders survive replacement');
 check(filemtime(WP_PLUGIN_DIR.'/demo/new.php')===1700000000,'Staged source metadata survives the directory swap');
 CSM_Directories::replace($op,$job['selection']);check(file_get_contents(WP_PLUGIN_DIR.'/demo/new.php')==='new','Replaying a completed directory rename is harmless');
 put(WP_PLUGIN_DIR.'/demo/later.php','later');put(WP_PLUGIN_DIR.'/demo/.env','new secret');$job['id']=bin2hex(random_bytes(16));restore($job,$op);
 check(is_dir(WP_PLUGIN_DIR.'/demo/obsolete-empty')&&file_get_contents(WP_PLUGIN_DIR.'/demo/obsolete.php')==='old'&&!file_exists(WP_PLUGIN_DIR.'/demo/new.php')&&!file_exists(WP_PLUGIN_DIR.'/demo/later.php'),'Bounded saved restore replaces the entire component snapshot');
 check(file_get_contents(WP_PLUGIN_DIR.'/demo/.env')==='new secret'&&file_exists($op['backup'].'/obsolete.php'),'Restore preserves current excluded files and leaves its original backup reusable');
 $job['id']=bin2hex(random_bytes(16));put(WP_PLUGIN_DIR.'/demo/later.php','again');restore($job,$op);check(!file_exists(WP_PLUGIN_DIR.'/demo/later.php'),'Saved component backups can be restored repeatedly');
 $fresh=make_job('fresh',false);prepare($fresh);$freshOp=$fresh['apply_work']['directories']['ops'][0];CSM_Directories::replace($freshOp,$fresh['selection']);restore($fresh,$freshOp);check(!file_exists(WP_PLUGIN_DIR.'/fresh'),'Rollback removes a newly introduced component directory');
 $interrupted=make_job('interrupted');prepare($interrupted);$interruptOp=$interrupted['apply_work']['directories']['ops'][0];CSM_Support::atomic_json($interruptOp['journal'],['phase'=>'moving']);rename(WP_PLUGIN_DIR.'/interrupted',$interruptOp['backup']);restore($interrupted,$interruptOp);check(file_exists(WP_PLUGIN_DIR.'/interrupted/obsolete.php'),'Recovery handles a hard exit between moving the old directory and installing the new one');
 $resume=make_job('resume');prepare($resume);$resumeOp=$resume['apply_work']['directories']['ops'][0];CSM_Support::atomic_json($resumeOp['journal'],['phase'=>'moving']);rename(WP_PLUGIN_DIR.'/resume',$resumeOp['backup']);CSM_Directories::replace($resumeOp,$resume['selection']);check(file_exists(WP_PLUGIN_DIR.'/resume/new.php')&&!file_exists(WP_PLUGIN_DIR.'/resume/obsolete.php'),'Apply resumes safely between the two renames');
 // New imports stage directly in the replacement tree, without copying their bytes again.
 $direct=make_job('direct');$component='plugins/direct';$tree=$direct['backup_dir'].'/components/'.$component;
 wp_mkdir_p($tree);$source=$direct['file_plan']['new'][$component.'/new.php']['stage'];$directStage=$tree.'/new.php';rename($source,$directStage);$inode=fileinode($directStage);
 $direct['file_plan']['new'][$component.'/new.php']['stage']=$directStage;$direct['component_staging'][$component]=$tree;
 prepare($direct,4);$directOp=$direct['apply_work']['directories']['ops'][0];
 check($directOp['stage']===$tree&&fileinode($tree.'/new.php')===$inode,'Direct component staging keeps the imported inode instead of recopying it');
 check(file_get_contents($tree.'/same.txt')==='same'&&file_get_contents($tree.'/.env')==='destination secret','Direct staging fills unchanged files and preserves exclusions');
 CSM_Directories::replace($directOp,$direct['selection']);check(fileinode(WP_PLUGIN_DIR.'/direct/new.php')===$inode,'Whole-directory swap installs the directly imported file');
 restore($direct,$directOp);check(file_get_contents(WP_PLUGIN_DIR.'/direct/obsolete.php')==='old'&&!file_exists(WP_PLUGIN_DIR.'/direct/new.php'),'Direct staging retains complete rollback behavior');

 $link=make_job('linked');symlink($base,WP_PLUGIN_DIR.'/linked/alias');$failed=false;try{prepare($link);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'symbolic link');}check($failed&&file_exists(WP_PLUGIN_DIR.'/linked/obsolete.php'),'Nested destination symlinks block the swap before mutation');unlink(WP_PLUGIN_DIR.'/linked/alias');
 $same=make_job('same');$same['file_plan']['paths']=[];prepare($same);check($same['apply_work']['directories']['ops']===[],'Entirely matched components allocate no component backup');

 $changed=make_job('changed');$key='plugins/changed/obsolete.php';$changed['file_plan']['signature']=[$key=>['delete',hash('sha256','old'),null]];put(WP_PLUGIN_DIR.'/changed/obsolete.php','edited after preview');$failed=false;try{prepare($changed);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'changed while staging');}check($failed&&file_get_contents(WP_PLUGIN_DIR.'/changed/obsolete.php')==='edited after preview','Destination edits after preview block component replacement');
 $missing=make_job('missing');$key='plugins/missing/obsolete.php';$missing['file_plan']['signature']=[$key=>['delete',hash('sha256','old'),null]];unlink(WP_PLUGIN_DIR.'/missing/obsolete.php');$failed=false;try{prepare($missing);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'disappeared');}check($failed&&file_exists(WP_PLUGIN_DIR.'/missing/same.txt'),'Destination deletions after preview block component replacement');
 $corrupt=make_job('corrupt');prepare($corrupt);$corruptOp=$corrupt['apply_work']['directories']['ops'][0];CSM_Directories::replace($corruptOp,$corrupt['selection']);put($corruptOp['backup'].'/obsolete.php','corrupted backup');$failed=false;try{restore($corrupt,$corruptOp);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'checksum failed');}check($failed&&file_exists(WP_PLUGIN_DIR.'/corrupt/new.php'),'A corrupt saved component backup is rejected before live replacement');

 $git=make_job('new-git');prepare($git);$gitOp=$git['apply_work']['directories']['ops'][0];CSM_Directories::replace($gitOp,$git['selection']);put(WP_PLUGIN_DIR.'/new-git/.git/config','new repository');$failed=false;try{restore($git,$gitOp);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'Git working directory protected');}check($failed&&file_exists(WP_PLUGIN_DIR.'/new-git/new.php'),'A Git repository created after migration blocks backup restoration');

 $excluded=make_job('new-excluded',false);prepare($excluded);$excludedOp=$excluded['apply_work']['directories']['ops'][0];CSM_Directories::replace($excludedOp,$excluded['selection']);put(WP_PLUGIN_DIR.'/new-excluded/.env','created after migration');restore($excluded,$excludedOp);check(file_get_contents(WP_PLUGIN_DIR.'/new-excluded/.env')==='created after migration'&&!file_exists(WP_PLUGIN_DIR.'/new-excluded/new.php'),'Removing a newly installed component retains destination exclusions created afterward');

 $journal=make_job('lost-journal');prepare($journal);$journalOp=$journal['apply_work']['directories']['ops'][0];CSM_Directories::replace($journalOp,$journal['selection']);unlink($journalOp['journal']);$failed=false;try{restore($journal,$journalOp);}catch(RuntimeException$e){$failed=str_contains($e->getMessage(),'journal is missing');}check($failed&&file_exists(WP_PLUGIN_DIR.'/lost-journal/new.php'),'A missing recovery journal cannot silently report a successful restore');

 $denied=make_job('denied-prepare');force_copy($denied);$deniedTarget=WP_PLUGIN_DIR.'/denied-prepare';chmod($deniedTarget,0555);clearstatcache();
 if(!is_writable($deniedTarget)){
  $failed=false;
  set_error_handler(static fn()=>true);
  try{prepare($denied);}catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'Destination folder is not writable: plugins/denied-prepare');}
  finally{restore_error_handler();chmod($deniedTarget,0755);$original=$denied['backup_dir'].'/component-0/original';if(is_dir($original))chmod($original,0755);}
  check($failed&&file_get_contents($deniedTarget.'/obsolete.php')==='old'&&!file_exists($deniedTarget.'/new.php'),'Copy preparation rejects a non-writable component before publishing or removing original files');
 }else chmod($deniedTarget,0755);
 $deniedSwap=make_job('denied-swap');force_copy($deniedSwap);prepare($deniedSwap);$deniedSwapOp=$deniedSwap['apply_work']['directories']['ops'][0];$deniedTarget=WP_PLUGIN_DIR.'/denied-swap';chmod($deniedTarget,0555);clearstatcache();
 if(!is_writable($deniedTarget)){
  $failed=false;set_error_handler(static fn()=>true);
  try{CSM_Directories::replace($deniedSwapOp,$deniedSwap['selection']);}catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'Destination folder is not writable: plugins/denied-swap');}
  finally{restore_error_handler();chmod($deniedTarget,0755);}
  check($failed&&json_decode(file_get_contents($deniedSwapOp['journal']),true)['phase']==='ready'&&file_get_contents($deniedTarget.'/obsolete.php')==='old','Publication rechecks folder access before marking any live mutation');
  restore($deniedSwap,$deniedSwapOp);check(file_get_contents($deniedTarget.'/obsolete.php')==='old'&&!file_exists($deniedTarget.'/new.php'),'A rejected pre-mutation replacement needs no destructive rollback');
  replace_bounded($deniedSwapOp,$deniedSwap['selection']);check(file_get_contents($deniedTarget.'/new.php')==='new','Corrected folder access permits the checked replacement');
 }else chmod($deniedTarget,0755);
 $readOnly=make_job('readonly-file');chmod(WP_PLUGIN_DIR.'/readonly-file/obsolete.php',0444);force_copy($readOnly);prepare($readOnly);replace_bounded($readOnly['apply_work']['directories']['ops'][0],$readOnly['selection']);check(!file_exists(WP_PLUGIN_DIR.'/readonly-file/obsolete.php'),'A read-only file in a writable folder remains replaceable');

 $unstarted=make_job('unstarted-copy');force_copy($unstarted);prepare($unstarted);$unstartedOp=$unstarted['apply_work']['directories']['ops'][0];
 restore($unstarted,$unstartedOp);check(file_get_contents(WP_PLUGIN_DIR.'/unstarted-copy/obsolete.php')==='old'&&!file_exists(WP_PLUGIN_DIR.'/unstarted-copy/new.php'),'Rollback of a prepared cross-mount component leaves the untouched original in place');

 $cross=make_job('crossmount');force_copy($cross);prepare($cross,4);$crossOp=$cross['apply_work']['directories']['ops'][0];check(file_get_contents($crossOp['backup'].'/obsolete.php')==='old'&&file_get_contents(WP_PLUGIN_DIR.'/crossmount/obsolete.php')==='old','Cross-mount preparation backs up the complete original before mutation');replace_bounded($crossOp,$cross['selection']);check(!file_exists(WP_PLUGIN_DIR.'/crossmount/obsolete.php')&&file_get_contents(WP_PLUGIN_DIR.'/crossmount/new.php')==='new'&&file_get_contents(WP_PLUGIN_DIR.'/crossmount/.env')==='destination secret','Cross-mount replacement rebuilds a fresh component and retains exclusions');force_copy_restore($cross,$crossOp);restore($cross,$crossOp);check(file_get_contents(WP_PLUGIN_DIR.'/crossmount/obsolete.php')==='old'&&!file_exists(WP_PLUGIN_DIR.'/crossmount/new.php')&&is_dir(WP_PLUGIN_DIR.'/crossmount/obsolete-empty'),'Cross-mount restoration resumes complete snapshot copies including empty folders');
 $partial=make_job('partial-copy');force_copy($partial);prepare($partial);$partialOp=$partial['apply_work']['directories']['ops'][0];$budget=1;$ticks=0;check(!CSM_Directories::replace($partialOp,$partial['selection']),'Cross-mount removal checkpoints before deleting the whole old tree');$budget=PHP_INT_MAX;force_copy_restore($partial,$partialOp);restore($partial,$partialOp);check(file_get_contents(WP_PLUGIN_DIR.'/partial-copy/obsolete.php')==='old'&&file_get_contents(WP_PLUGIN_DIR.'/partial-copy/same.txt')==='same','An interrupted whole-directory removal recovers the full original snapshot');
 $crossNew=make_job('cross-new',false);force_copy($crossNew);prepare($crossNew);$crossNewOp=$crossNew['apply_work']['directories']['ops'][0];replace_bounded($crossNewOp,$crossNew['selection']);force_copy_restore($crossNew,$crossNewOp);restore($crossNew,$crossNewOp);check(!file_exists(WP_PLUGIN_DIR.'/cross-new'),'Cross-mount rollback completely removes a new component');

 $interruptedCopy=make_job('interrupted-file');$key='plugins/interrupted-file/big.bin';$payload=str_repeat('payload',120000);$stage=$interruptedCopy['backup_dir'].'/big.bin';put($stage,$payload);$interruptedCopy['file_plan']['new'][$key]=['path'=>$key,'stage'=>$stage,'sha256'=>hash('sha256',$payload),'size'=>strlen($payload),'mtime'=>1700000000,'mode'=>0644];$interruptedCopy['file_plan']['paths'][$key]=WP_PLUGIN_DIR.'/interrupted-file/big.bin';force_copy($interruptedCopy);prepare($interruptedCopy);$interruptedCopyOp=$interruptedCopy['apply_work']['directories']['ops'][0];$budget=1;$temp=null;for($n=0;$n<100;$n++){$ticks=0;CSM_Directories::replace($interruptedCopyOp,$interruptedCopy['selection']);$j=json_decode(file_get_contents($interruptedCopyOp['journal']),true);$temp=$j['copy']['file']['temp']??null;if($temp)break;}check($temp&&is_file($temp)&&(fileperms($temp)&0777)===0,'Cross-mount installation journals an unreadable partial file');$budget=PHP_INT_MAX;force_copy_restore($interruptedCopy,$interruptedCopyOp);restore($interruptedCopy,$interruptedCopyOp);check(!file_exists($temp)&&file_get_contents(WP_PLUGIN_DIR.'/interrupted-file/obsolete.php')==='old'&&!file_exists(WP_PLUGIN_DIR.'/interrupted-file/big.bin'),'Rollback removes a partial sealed copy and restores the complete original');
 // A failed unlink must identify its path and keep the recovery cursor on that file.
 $blocked=WP_PLUGIN_DIR.'/blocked-delete';put($blocked.'/file.php','retained original');chmod($blocked,0555);clearstatcache();
 if(!is_writable($blocked)){
  $remove=new ReflectionMethod(CSM_Directories::class,'remove_tree');$state=[];
  $blockedOp=['path'=>'plugins/blocked-delete','journal'=>$base.'/blocked-delete.json','manifest'=>['plugins/blocked-delete'=>['dir'=>true],'plugins/blocked-delete/file.php'=>[]]];
  set_error_handler(static fn()=>true);
  try{
   $failed=false;
   try{$remove->invokeArgs(null,[$blockedOp,$blocked,&$state]);}catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'Cannot remove old component file: plugins/blocked-delete/file.php');}
   check($failed&&($state['remove_cursor']??null)===0&&file_get_contents($blocked.'/file.php')==='retained original','Failed removal identifies the blocked path and retains its recovery cursor');
  }finally{restore_error_handler();chmod($blocked,0755);}
  check($remove->invokeArgs(null,[$blockedOp,$blocked,&$state])&&!file_exists($blocked),'The same removal journal resumes after folder access is restored');
 }else{chmod($blocked,0755);echo "SKIP unlink denial: process can write a read-only folder\n";}
 echo "$checks directory replacement checks passed.\n";
}finally{CSM_Support::remove_tree($base);}
