<?php
// Real probe creation and cleanup; emulate both volume policies for portable CI.
define('ABSPATH','/fixture/');
$base=sys_get_temp_dir().'/trickle-case-'.bin2hex(random_bytes(6));mkdir($base,0700);
$insensitive=($argv[1]??'')==='insensitive';
if(!function_exists('is_file')){
 function is_file($path){
  $names=is_dir(dirname($path))?scandir(dirname($path)):[];
  if($GLOBALS['insensitive'])return in_array(strtolower(basename($path)),array_map('strtolower',$names),true);
  return in_array(basename($path),$names,true);
 }
}
class CSM_Files {static function destination($relative,$selection){return $GLOBALS['base'].'/'.$relative;}}
class CSM_Support {static function step(...$args){throw new LogicException('preview reached');}}
require __DIR__.'/../includes/class-csm-plugin.php';
$check=new ReflectionMethod(CSM_Plugin::class,'assert_distinct_destinations');
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function inspect($paths){$job=['files'=>array_map(fn($p)=>['path'=>$p],$paths),'selection'=>[]];try{$GLOBALS['check']->invoke(null,$job);return '';}catch(RuntimeException $e){return $e->getMessage();}}
try{
 file_put_contents($base.'/original.txt','original');
 $paths=['uploads/HJG-DATA-2-pdf.jpg','uploads/HJG-Data-2-pdf.jpg'];
 $error=inspect($paths);
 check($insensitive?str_contains($error,'cannot store both')&&str_contains($error,$paths[0])&&str_contains($error,$paths[1]):$error==='','Different source files are rejected only when the destination aliases their names');
 check(inspect(['uploads/same.jpg','uploads/same.jpg'])==='','An identical path is not a capitalization conflict');
 check(inspect(['uploads/first.jpg','uploads/second.jpg'])==='','Distinct destination names are accepted');
 check(inspect(['uploads/FOLDER/image.jpg','uploads/folder/IMAGE.jpg'])===($insensitive?'Destination filesystem cannot store both "uploads/FOLDER/image.jpg" and "uploads/folder/IMAGE.jpg" because their names differ only by capitalization. Rename the conflicting source files and update their references, or use a case-sensitive destination. No destination files have been replaced.':''),'Nested paths use the existing destination ancestor volume');
 foreach(['plugins','themes']as$kind)check(($insensitive?str_contains(inspect([$kind.'/fixture/A.php',$kind.'/fixture/a.php']),'cannot store both'):inspect([$kind.'/fixture/A.php',$kind.'/fixture/a.php'])===''),'The same policy protects '.$kind);
 if($insensitive){
  $job=['files'=>array_map(fn($p)=>['path'=>$p],$paths),'selection'=>[]];
  foreach(['preview_step','changes']as$method){try{CSM_Plugin::$method($job);throw new LogicException('Conflict was accepted');}catch(RuntimeException $e){check(str_contains($e->getMessage(),'cannot store both'),'Conflict is rejected before '.$method.' can publish or verify files');}}
 }
 check(scandir($base)===['.','..','original.txt']&&file_get_contents($base.'/original.txt')==='original','Probes are removed and destination content remains unchanged');
}finally{foreach(new FilesystemIterator($base)as$file)unlink($file->getPathname());rmdir($base);}
