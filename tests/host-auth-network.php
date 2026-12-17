<?php
// Native cURL only against host-auth-network.py's temporary TLS/plaintext loopback servers.
define('ABSPATH','/fixture/');define('WPINC','wp-includes');define('CSM_VERSION','fixture');
$options=[];$ca=$argv[2];$storage=$argv[3];
function wp_json_encode($value,$flags=0,$depth=512){return json_encode($value,$flags,$depth);}
function apply_filters($name,$value,...$args){return $name==='csm_ca_bundle'?$GLOBALS['ca']:($name==='csm_request_interval'?.001:($name==='csm_setup_request_interval'?0:$value));}
function wp_parse_url($url,$component=-1){return parse_url($url,$component);}
function add_query_arg($key,$value,$url){return $url.'?'.urlencode($key).'='.urlencode($value);}
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;}
function delete_option($key){unset($GLOBALS['options'][$key]);}
function do_action(...$args){}
function wp_check_invalid_utf8($text,$strip=false){return $text;}
function wp_strip_all_tags($text){return strip_tags($text);}
class CSM_Support{static function private_dir(){return $GLOBALS['storage'];}static function json($value){return json_encode($value);}static function check_cancel(){}}
class CSM_Progress{static function update(...$args){}}
class CSM_Access{static function id($key){return substr(hash('sha256',$key),0,24);}}
require __DIR__.'/../includes/class-csm-log.php';require __DIR__.'/../includes/class-csm-transport.php';
$peer=['url'=>$argv[1],'key'=>str_repeat('a',64),'http_auth'=>['username'=>'fixture','password'=>'basic-secret']];
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$result=CSM_Transport::request($peer,'manifest');
check(!isset($result['platform_auth'])&&CSM_Host_Auth::options($peer)!==[],'Handshake learns host authentication without exposing it in returned inventory');
$upload=static function(){yield 'synthetic body';};
check(CSM_Transport::request($peer,'live_receive',[],$upload())['received']===14,'Streamed transfer carries the host cookie');
$body='synthetic ZIP';
check(CSM_Transport::request($peer,'update_trickle_zip',['size'=>strlen($body),'sha256'=>hash('sha256',$body)],(static function()use($body){yield $body;})())['received']===strlen($body),'Binary update body carries the same host authentication');
$download='';CSM_Transport::request($peer,'live_files',[],null,static function($chunk)use(&$download){$download.=$chunk;});
check($download==='verified download','Streamed download preserves its body and host authentication');
$other=$peer;$other['key']=str_repeat('c',64);CSM_Transport::request($other,'observe');
foreach($options as$key=>&$value)if(str_starts_with($key,'_csm_host_auth_'))$value['expires']=time()-1;unset($value);
check(CSM_Transport::request($peer,'live_receive',[],$upload())['received']===14,'Expired credential refreshes through a signed version request before taking the scheduler lock');
$redirect=$peer;$redirect['url'].='/redirect';$data=['platform_auth'=>['provider'=>'wpengine','cookie'=>'redirect-fixture-token-1234567890']];CSM_Host_Auth::consume($redirect,'manifest',$data);
$failed=false;try{CSM_Transport::request($redirect,'observe');}catch(RuntimeException $error){$failed=str_contains($error->getMessage(),'HTTP 302');}
check($failed,'Authenticated redirects cannot forward the host cookie');
$http=$peer;$http['url']=$argv[4];$data=['platform_auth'=>['provider'=>'wpengine','cookie'=>'plaintext-fixture-token-1234567890']];CSM_Host_Auth::consume($http,'manifest',$data);CSM_Transport::request($http,'observe');
$ca='';$failed=false;try{CSM_Transport::request($peer,'observe');}catch(RuntimeException $error){$failed=str_contains($error->getMessage(),'certificate');}finally{$ca=$argv[2];}
check($failed,'TLS verification remains mandatory for host-authenticated requests');
CSM_Transport::request($peer,'manifest');check(CSM_Host_Auth::options($peer)===[],'Host withdrawal clears cached credentials');CSM_Transport::request($peer,'observe');
$logs=file_get_contents($storage.'/diagnostics.log');
foreach(['host-fixture-token-one','host-fixture-token-two','redirect-fixture-token','plaintext-fixture-token','basic-secret']as$secret)check(!str_contains($logs,$secret),'Retained diagnostics do not expose '.$secret);
