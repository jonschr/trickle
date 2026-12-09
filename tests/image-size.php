<?php
// WP-CLI eval-file on an idle test-prefixed Cove site. Sparse synthetic media only.
if(!str_starts_with((string)get_option('blogname'),'test')||!str_starts_with((string)wp_parse_url(home_url(),PHP_URL_HOST),'test-')||get_option('_csm_control')||get_option('_csm_active_job')||get_option('_csm_backup_restore'))throw new RuntimeException('Idle disposable test site required');
$upload=wp_upload_dir();$relative='test-trickle-image-warning';$dir=$upload['basedir'].'/'.$relative;$ids=[];$checks=0;
if(file_exists($dir))throw new RuntimeException('Fixture already exists');wp_mkdir_p($dir);
$size=static function($name,$bytes)use($dir){$fp=fopen($dir.'/'.$name,'c+b');if(!$fp||!ftruncate($fp,$bytes))throw new RuntimeException('Cannot create sparse media');fclose($fp);clearstatcache();};
$check=static function($ok)use(&$checks){if(!$ok)throw new RuntimeException('Image size assertion failed');$checks++;};
try{
 $size('original.jpg',60000000);$size('thumb.jpg',40000000);$size('document.pdf',200000000);
 foreach(['original.jpg'=>'image/jpeg','document.pdf'=>'application/pdf']as$file=>$mime){$id=wp_insert_attachment(['post_title'=>'test Image confirmation','post_status'=>'inherit','post_mime_type'=>$mime,'post_date'=>'2001-02-03 12:00:00','post_date_gmt'=>'2001-02-03 12:00:00'],$dir.'/'.$file,0,true);if(is_wp_error($id))throw new RuntimeException($id->get_error_message());$ids[]=$id;}
 wp_update_attachment_metadata($ids[0],['file'=>$relative.'/original.jpg','width'=>1,'height'=>1,'sizes'=>['test'=>['file'=>'thumb.jpg','width'=>1,'height'=>1,'mime-type'=>'image/jpeg']]]);
 $selection=['plugins'=>[],'themes'=>[],'media'=>'selected','media_ids'=>[$ids[0],$ids[0],$ids[1]]];
 $check(CSM_Files::image_bytes($selection)===100000000);
 $size('thumb.jpg',40000001);$check(CSM_Files::image_bytes($selection)>100000000);
 $check(CSM_Files::image_bytes(array_replace($selection,['media_ids'=>[$ids[1]]]))===0);
 $check(CSM_Files::image_bytes(['media'=>'none'])===0);
 $size('thumb.jpg',39999999);$check(CSM_Files::image_bytes($selection)===99999999);
 $check(CSM_Files::image_bytes(array_replace($selection,['media'=>'uploaded','media_after'=>'2001-02-03','media_before'=>'2001-02-03']))===99999999);
 echo wp_json_encode(['image_size_checks'=>$checks,'threshold_bytes'=>100000000,'generated_sizes_counted'=>true,'non_images_ignored'=>true])."\n";
}finally{foreach($ids as$id)wp_delete_attachment($id,true);foreach(glob($dir.'/*')as$file)unlink($file);rmdir($dir);}
