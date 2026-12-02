<?php
// Failure-only cell context is useful without copying source values into reports.
define('ABSPATH', '/fixture/');
$dir = sys_get_temp_dir().'/trickle-cell-log-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
function get_option($key, $default = '') { return $default; }
function wp_parse_url($url) { return parse_url($url); }
function wp_check_invalid_utf8($text, $strip = false) { return $text; }
function wp_strip_all_tags($text) { return strip_tags($text); }
class CSM_Support {
    static function private_dir() { return $GLOBALS['dir']; }
    static function json($value) { return json_encode($value)."\n"; }
    static function replace($value, $pairs) {
        if ($value === 'good') return 'replaced';
        throw $GLOBALS['original'];
    }
}
require __DIR__.'/../includes/class-csm-log.php';
require __DIR__.'/../includes/class-csm-database.php';
$replace = new ReflectionMethod(CSM_Database::class, 'replace_cell');
try {
    $columns = ['option_id', 'option_name', 'option_value', 'password'];
    $private = 'private source credential bytes';
    $values = array_map('base64_encode', ['42', 'legacy_settings', $private, 'never-log']);
    $args = [$private, ['source'=>'dest'], 'wp_options', 'option_value', $columns, $values, str_repeat('b',32), 123];
    $original = new RuntimeException('Invalid serialized string.');
    try { $replace->invokeArgs(null, $args); throw new LogicException('Accepted bad cell'); }
    catch (RuntimeException $error) { if ($error !== $original) throw new LogicException('Original failure lost'); }
    $entries = CSM_Log::entries();
    $context = $entries[0]['context'];
    foreach (['component'=>'wp_options', 'column'=>'option_value', 'record_id'=>'42', 'option_name'=>'legacy_settings', 'row_number'=>123, 'bytes'=>strlen($private), 'value_fingerprint'=>substr(hash('sha256',$private),0,16)] as $key=>$expected) {
        if (($context[$key]??null) !== $expected) throw new LogicException('Missing context '.$key);
    }
    $raw = file_get_contents($dir.'/diagnostics.log');
    foreach ([$private, base64_encode($private), 'never-log'] as $secret) {
        if (str_contains($raw,$secret)) throw new LogicException('Source contents leaked');
    }
    $args[0] = 'good';
    if ($replace->invokeArgs(null,$args)!=='replaced' || count(CSM_Log::entries())!==1) throw new LogicException('Success must not log');
    $args[0] = $private;
    $args[5] = [base64_encode('not numeric'),base64_encode('token=private'),base64_encode($private),null];
    try { $replace->invokeArgs(null,$args); } catch (RuntimeException $error) {}
    $entries = CSM_Log::entries();
    if (isset($entries[1]['context']['record_id']) || isset($entries[1]['context']['option_name'])) throw new LogicException('Unsafe locator accepted');
    echo "PASS failure context, private contents omitted, unsafe locators rejected, original error preserved, and no success logging.\n";
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
