<?php
// Host API availability, connection scope and redaction; no WordPress boot or network.
$mode=$argv[1]??'all';
if($mode==='all'){
 foreach(['absent','readonly','insecure','throw','invalid','cache']as$case){passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$case,$status);if($status)exit($status);}
 exit;
}
define('ABSPATH','/fixture/');
$options=[];$autoload=[];$ssl=$mode!=='insecure';$value=str_repeat('b',32);
$GLOBALS['_csm_credential']=['write'=>$mode!=='readonly'];
function get_option($key,$default=false){return $GLOBALS['options'][$key]??$default;}
function update_option($key,$value,$autoload=false){$GLOBALS['options'][$key]=$value;$GLOBALS['autoload'][$key]=$autoload;}
function delete_option($key){unset($GLOBALS['options'][$key]);}
function wp_parse_url($url,$component=-1){return parse_url($url,$component);}
function wp_check_invalid_utf8($text,$strip=false){return $text;}
function wp_strip_all_tags($text){return strip_tags($text);}
function is_ssl(){return $GLOBALS['ssl'];}
if($mode!=='absent'){
 class WpeCommon{static function get_wpe_auth_cookie_value(){if($GLOBALS['mode']==='throw')throw new RuntimeException('Private host API error');return $GLOBALS['value'];}}
}
require __DIR__.'/../includes/class-csm-log.php';require __DIR__.'/../includes/class-csm-transport.php';
function check($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
if($mode!=='cache'&&$mode!=='invalid'){
 check(CSM_Host_Auth::discovery(true)===[],'Host discovery fails closed: '.$mode);exit;
}
$peer=['url'=>'https://peer.example/site','key'=>str_repeat('a',64)];
if($mode==='invalid'){
 foreach(['short',str_repeat('b',513),str_repeat('b',32).'; other=secret',str_repeat('b',32)."\r\nX-Leak: secret",['not-a-string']]as$value){
  check(CSM_Host_Auth::discovery(true)===[],'Reject malformed host cookie');
  $data=['platform_auth'=>['provider'=>'wpengine','cookie'=>$value]];CSM_Host_Auth::consume($peer,'manifest',$data);
  check($data===[]&&CSM_Host_Auth::options($peer)===[],'Malformed response cannot inject Cookie headers');
 }exit;
}
check(CSM_Host_Auth::discovery()===[],'Older controllers and ordinary callers receive no host credential without opt-in');
$data=CSM_Host_Auth::discovery(true)+['visible'=>'safe'];
check(($data['platform_auth']['cookie']??'')===$value,'Write-capable HTTPS discovery calls the host-provided API');
CSM_Host_Auth::consume($peer,'manifest',$data);
check($data===['visible'=>'safe'],'Private cookie is removed before inventory/UI/transfer results');
check(CSM_Host_Auth::options($peer)===[CURLOPT_COOKIE=>'wpe-auth='.$value],'Native cURL receives exactly one host cookie');
check(count($options)===1&&!reset($autoload),'Host credential uses non-autoloaded private state');
check(!str_contains(CSM_Log::clean('Host diagnostic '.$value),$value),'Host cookie is redacted from diagnostic text');
foreach([
 ['url'=>'https://other.example/site'],['url'=>'https://peer.example/other'],['url'=>'https://peer.example:444/site'],
 ['url'=>'http://127.0.0.1'],['key'=>str_repeat('c',64)]
]as$change)check(CSM_Host_Auth::options(array_replace($peer,$change))===[],'Cookie cannot cross URL, scheme, port, path or key boundaries');
$key=array_key_first($options);$options[$key]['expires']=time()-1;
check(CSM_Host_Auth::refresh_needed($peer)&&CSM_Host_Auth::options($peer)===[],'Expired cookie requires renewal and is never sent');
$data=CSM_Host_Auth::discovery(true);CSM_Host_Auth::consume($peer,'version',$data);
check(!CSM_Host_Auth::refresh_needed($peer)&&CSM_Host_Auth::options($peer)!==[],'Fresh signed version response renews host authentication');
$data=['platform_auth'=>['provider'=>'unrecognized','cookie'=>$value]];CSM_Host_Auth::consume($peer,'status',$data);
check($data===[]&&CSM_Host_Auth::options($peer)!==[],'Other actions strip metadata without accepting new host credentials');
$data=['visible'=>'safe'];CSM_Host_Auth::consume($peer,'manifest',$data);
check(CSM_Host_Auth::options($peer)===[]&&$options===[],'A handshake withdrawing host auth clears the old credential');
$data=CSM_Host_Auth::discovery(true);CSM_Host_Auth::consume($peer,'version',$data);
$GLOBALS['_csm_credential']=['read'=>true,'write'=>false];$data=CSM_Host_Auth::discovery(true);CSM_Host_Auth::consume($peer,'version',$data);
check($data===[]&&$options===[],'Read-only scope cannot negotiate or retain the write-capable host credential');
