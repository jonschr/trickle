<?php
// Isolated CGI authentication receiver for host-auth-network.py; never boots WordPress.
define('ABSPATH','/fixture/');define('CSM_VERSION','fixture');
function get_option($key,$default=false){
 if($key==='_csm_key')return str_repeat('a',64);
 if($key==='_csm_tokens')return [substr(hash('sha256',str_repeat('b',64)),0,24)=>['key'=>str_repeat('b',64),'read'=>true,'write'=>false,'expires'=>time()+60]];
 return $default;
}
function add_option(...$args){return true;}
function is_ssl(){return ($_SERVER['HTTPS']??'')==='on';}
class CSM_Log{static function secret($value){}}
class CSM_Support{static function json($value){return json_encode($value);}}
class WpeCommon{static int $calls=0;static function get_wpe_auth_cookie_value(){self::$calls++;return 'isolated-host-cookie-1234567890';}}
require __DIR__.'/../includes/class-csm-access.php';require __DIR__.'/../includes/class-csm-transport.php';
try{
 $data=CSM_Transport::authenticate('version');
 $auth=CSM_Host_Auth::discovery(($data['host_auth']??'')==='wpengine-v1');
 header('Content-Type: application/json');echo json_encode(['offered'=>isset($auth['platform_auth']),'api_calls'=>WpeCommon::$calls]);
}catch(Throwable $error){http_response_code(403);echo json_encode(['offered'=>false,'api_calls'=>WpeCommon::$calls,'rejected'=>true]);}
