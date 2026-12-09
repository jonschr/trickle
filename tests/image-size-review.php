<?php
// Isolated controller routing: only the source sizes images, and only when requested.
define('ABSPATH',__DIR__);
class CSM_Files {
 static $measured=[];
 static function git_folders($selection,$source=false){return [];}
 static function image_bytes($selection){self::$measured[]=$selection;return 123;}
}
class CSM_Transport {
 static $requests=[];
 static function request($peer,$action,$data){self::$requests[]=$data;return ['git_folders'=>[]]+(!empty($data['source'])&&!empty($data['measure_images'])?['image_bytes'=>456]:[]);}
}
require __DIR__.'/../includes/class-csm-controller.php';
$review=new ReflectionMethod(CSM_Controller::class,'review');$selection=['media'=>'selected','media_ids'=>[2]];
$r=$review->invoke(null,[],true,$selection,[],null,true);if($r['image_bytes']!==456||CSM_Files::$measured||!CSM_Transport::$requests[0]['measure_images'])throw new RuntimeException('Pull measured the wrong source');
$r=$review->invoke(null,[],false,$selection,[],null,true);if($r['image_bytes']!==123||count(CSM_Files::$measured)!==1||CSM_Transport::$requests[1]['measure_images'])throw new RuntimeException('Push measured the wrong source');
$r=$review->invoke(null,[],false,$selection);if(isset($r['image_bytes'])||count(CSM_Files::$measured)!==1)throw new RuntimeException('Ordinary preparation must not repeat measurement');
echo "PASS Image-size review uses only the source, forwards the media selection, and is opt-in.\n";
