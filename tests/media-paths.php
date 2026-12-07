<?php
// Portable allocation and reference round trips; no site or network writes.
define('ABSPATH','/fixture/');
$base=sys_get_temp_dir().'/trickle-media-paths-'.bin2hex(random_bytes(6));mkdir($base,0700);
$options=[];$insensitive=true;$woke=false;
if(!function_exists('is_file')){function is_file($p){$names=is_dir(dirname($p))?scandir(dirname($p)):[];if($GLOBALS['insensitive'])return in_array(strtolower(basename($p)),array_map('strtolower',$names),true);return in_array(basename($p),$names,true);}}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,...$args){$changed=get_option($key)!==$value;$GLOBALS['options'][$key]=$value;return $changed;}
function wp_upload_dir(...$args){return ['baseurl'=>'https://destination.test/wp-content/uploads','basedir'=>'/destination/uploads','error'=>false];}
function wp_parse_url($url,$part=-1){return parse_url($url,$part);}
function is_serialized($text){return (bool)preg_match('/^(a|s|O|b|i|d|C):|^N;/',$text);}
function wp_unique_filename($dir,$filename){$stem=pathinfo($filename,PATHINFO_FILENAME);$ext=pathinfo($filename,PATHINFO_EXTENSION);$n=0;while(file_exists($dir.'/'.$filename)){$filename=$stem.'-'.(++$n).($ext!==''?'.'.$ext:'');}return $filename;}
class CSM_Files{
 static function excluded($p){return str_contains($p,'.git');}
 static function destination($p,$s,$git=false){if(!str_starts_with($p,'uploads/')||str_contains($p,'..')||str_contains($p,'\\')||preg_match('/\.(php|phtml|phar)$/i',$p))throw new RuntimeException('Unsafe fixture path');return $GLOBALS['base'].'/'.$p;}
}
require __DIR__.'/../includes/class-csm-support.php';
require __DIR__.'/../includes/class-csm-media-paths.php';
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
function rejected($fn){try{$fn();}catch(Throwable $e){return true;}return false;}
$source=['names'=>['uploads/HJG-DATA-2-pdf.jpg','uploads/HJG-Data-2-pdf.jpg','uploads/HJG-DATA-2.pdf','uploads/HJG-Data-2.pdf','uploads/2026/Other.jpg'],'aliases'=>[],'attached'=>[7=>'HJG-Data-2.pdf',8=>'2026/Other.jpg'],'url'=>'https://source.test/wp-content/uploads','root'=>'/srv/wp/wp-content/uploads'];
function cell($value,$selection,$key='',$id=7){return CSM_Media_Paths::replace_cell($value,$selection,'meta_value',['post_id','meta_key','meta_value'],array_map('base64_encode',[(string)$id,$key,$value]));}
try{
 $plan=CSM_Media_Paths::plan($source);
 check($plan['paths']===['uploads/HJG-Data-2-pdf.jpg'=>'uploads/HJG-Data-2-pdf-1.jpg','uploads/HJG-Data-2.pdf'=>'uploads/HJG-Data-2-1.pdf'],'Case-only JPG and PDF conflicts receive distinct WordPress-style names');
 check($options===[],'Planning never publishes the registry');
 $packed=['url'=>$source['url'],'root'=>$source['root'],'inventory'=>base64_encode(gzencode(json_encode(array_intersect_key($source,array_flip(['names','aliases','attached'])))))];
 check(CSM_Media_Paths::plan($packed)['paths']===$plan['paths'],'Compressed native inventories produce the same filename mapping');
 check(rejected(fn()=>CSM_Media_Paths::plan(['url'=>'x','root'=>'x','inventory'=>'not a gzip inventory'])),'Malformed compressed inventories fail before staging');
 $selection=['media_source'=>$source,'media_paths'=>$plan['paths']];
 $meta=serialize(['file'=>'HJG-Data-2.pdf','sizes'=>['full'=>['file'=>'HJG-Data-2-pdf.jpg']],'original_image'=>'HJG-Data-2.pdf']);
 $converted=cell($meta,$selection,'_wp_attachment_metadata');$actual=unserialize($converted,['allowed_classes'=>false]);
 check($actual['file']==='HJG-Data-2-1.pdf'&&$actual['sizes']['full']['file']==='HJG-Data-2-pdf-1.jpg'&&$actual['original_image']==='HJG-Data-2-1.pdf','Originals and PDF preview metadata retain valid serialization and distinct filenames');
 check(cell('HJG-Data-2.pdf',$selection,'_wp_attached_file')==='HJG-Data-2-1.pdf','Attached file metadata follows publication naming');
 $backup=serialize(['full-orig'=>['file'=>'HJG-Data-2-pdf.jpg']]);check(str_contains(cell($backup,$selection,'_wp_attachment_backup_sizes'),'HJG-Data-2-pdf-1.jpg'),'Backup image sizes follow the attachment directory');
 $other=serialize(['file'=>'2026/Other.jpg','note'=>'HJG-Data-2.pdf']);check(cell($other,$selection,'_wp_attachment_metadata',8)===$other,'A basename in another attachment directory is not rewritten');
 $html='<img src="https://source.test/wp-content/uploads/HJG-Data-2-pdf.jpg"> /wp-content/uploads/HJG-Data-2.pdf';$convertedHtml=cell($html,$selection);
 check(str_contains($convertedHtml,'HJG-Data-2-pdf-1.jpg')&&str_contains($convertedHtml,'HJG-Data-2-1.pdf'),'Embedded absolute and root-relative URLs follow the same mapping');
 check(cell($source['url'].'/HJG-Data-2.pdf.webp',$selection)===$source['url'].'/HJG-Data-2.pdf.webp','A filename prefix cannot rename a different optimizer-generated file');
 check(cell('https://other.test/wp-content/uploads/HJG-Data-2.pdf',$selection)==='https://other.test/wp-content/uploads/HJG-Data-2.pdf','Matching upload paths on unrelated hosts are preserved');
 check(cell('/srv/wp/wp-content/uploads/HJG-Data-2.pdf',$selection)==='/destination/uploads/HJG-Data-2-1.pdf','Custom absolute upload roots translate to the destination volume');
 $json=json_encode(['url'=>$source['url'].'/HJG-Data-2.pdf']);check(json_decode(cell($json,$selection),true)['url']==='https://destination.test/wp-content/uploads/HJG-Data-2-1.pdf','JSON-escaped URLs preserve their encoding');
 $job=['media_paths_before'=>$plan['before'],'media_paths_after'=>$plan['after']];CSM_Media_Paths::publish($job);
 mkdir($base.'/uploads');foreach($source['names']as$p){$p=$plan['paths'][$p]??$p;if(!is_dir(dirname($base.'/'.$p)))mkdir(dirname($base.'/'.$p),0700,true);file_put_contents($base.'/'.$p,$p);}
 $repeat=CSM_Media_Paths::plan($source);check($repeat['paths']===$plan['paths']&&$repeat['after']===$plan['after'],'A repeat pull reuses exactly the same aliases despite installed destination files');
 $local=$source;$local['names']=array_map(fn($p)=>$plan['paths'][$p]??$p,$source['names']);$local['aliases']=$plan['after'];$local['attached'][7]='HJG-Data-2-1.pdf';$local['url']='https://local.test/wp-content/uploads';
 $insensitive=false;$options=[];$return=CSM_Media_Paths::plan($local);
 check($return['paths']===array_flip($plan['paths'])&&$return['after']===[],'A push to a case-sensitive filesystem restores original case-sensitive names');
 $backSelection=['media_source'=>$local,'media_paths'=>$return['paths']];check(cell($converted,$backSelection,'_wp_attachment_metadata')===$meta,'Attachment metadata makes an exact pull/push round trip');
 check(cell('HJG-Data-2-1.pdf',$backSelection,'_wp_attached_file')==='HJG-Data-2.pdf','Attached paths recover their original source identity');
 CSM_Media_Paths::publish($job);CSM_Media_Paths::publish($job,true);check(get_option('_csm_media_paths')===[],'Recovery restores the registry snapshot');
 $options=[];$sensitive=CSM_Media_Paths::plan($source);check($sensitive['paths']===[],'Case-sensitive destinations keep distinct original filenames');
 $insensitive=true;$reserved=$source;$reserved['names'][]='uploads/HJG-Data-2-1.pdf';$reservedPlan=CSM_Media_Paths::plan($reserved);check(!in_array($reservedPlan['paths']['uploads/HJG-Data-2.pdf'],$reserved['names'],true),'Aliases cannot steal another incoming file name');
 check(rejected(fn()=>CSM_Media_Paths::validate(['uploads/a.jpg'=>'uploads/../../wp-config.php'])),'Traversal cannot enter a filename map');
 check(rejected(fn()=>CSM_Media_Paths::validate(['uploads/a.jpg'=>'uploads/a.php'])),'Mapped executable media remains blocked');
 check(rejected(fn()=>CSM_Media_Paths::validate(['uploads/a.jpg'=>'uploads/same.jpg','uploads/b.jpg'=>'uploads/same.jpg'])),'Two identities cannot be mapped to one destination file');
 check(!glob($base.'/.trickle-*.part'),'Filename probes leave no artifacts');
}finally{CSM_Support::remove_tree($base);}
