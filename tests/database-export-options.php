<?php
// Run with php -d disable_functions=mysqli_thread_id; isolated native stream fixture.
define('ABSPATH','/fixture/');define('ARRAY_A','ARRAY_A');define('ARRAY_N','ARRAY_N');define('DB_NAME','fixture');define('CSM_FILE','/fixture/trickle/trickle.php');define('WP_CONTENT_DIR','/fixture/wp-content');
function mysqli_thread_id($connection){return 17;}
function site_url(){return 'https://source.test';}function home_url(){return site_url();}function plugin_basename($file){return 'trickle/trickle.php';}
class wpdb {
    public $prefix='wp_',$options='wp_options',$last_error='',$dbh=null,$offsets=[];
    function prepare($sql,...$args){return $sql;}
    function get_results($sql,$format){
        if(str_contains($sql,'information_schema.TABLES'))return array_map(fn($name)=>['TABLE_NAME'=>$name,'ENGINE'=>'InnoDB','TABLE_ROWS'=>253,'bytes'=>1],['wp_options','wp_custom']);
        if(str_starts_with($sql,'SHOW CREATE TABLE'))return [['table','CREATE TABLE `table` (`option_name` text, `option_value` text) ENGINE=InnoDB']];
        if(str_starts_with($sql,'SHOW COLUMNS'))return [['Field'=>'option_name','Type'=>'text','Extra'=>''],['Field'=>'option_value','Type'=>'text','Extra'=>'']];
        if(str_starts_with($sql,'SHOW INDEX'))return [];
        if(str_starts_with($sql,'SELECT ')){
            preg_match('/LIMIT (\d+),250$/',$sql,$m);$offset=(int)$m[1];$this->offsets[]=$offset;
            if($offset===0)return array_map(fn($i)=>['option_name'=>$i===0?'_csm_job_test':'wpmdb_state_'.dechex($i),'option_value'=>'malformed'],range(0,249));
            if($offset===250)return array_map(fn($name)=>['option_name'=>$name,'option_value'=>'preserved'],['wpmdb_settings','wpmdb_saved_migration','other_wpmdb_state_custom']);
        }
        throw new RuntimeException('Unexpected fixture query');
    }
}
class CSM_Support {static function json($v){return json_encode($v)."\n";}static function ident($v){return '`'.$v.'`';}static function query($sql){}static function check_source_budget(){}}
class CSM_Progress {static function update($v){}}
class CSM_Activation {static function current(){return [];}}
class CSM_Package {static function chain($hash,$line){return hash('sha256',$hash.$line);}}
require __DIR__.'/../includes/class-csm-database.php';
$wpdb=new wpdb();
foreach([false,true] as $chain){
    foreach(['wp_options'=>3,'wp_custom'=>253] as $table=>$expected){
        $wpdb->offsets=[];$records=[];$hash=$chain?'':hash_init('sha256');
        foreach(CSM_Database::stream(['tables'=>[$table]],$chain) as $line){
            $record=json_decode($line,true);$records[]=$record;
            if(!in_array($record['type'],['header','end'],true)){
                if($chain)$hash=CSM_Package::chain($hash,$line);else hash_update($hash,$line);
            }
        }
        $rows=array_values(array_filter($records,fn($r)=>$r['type']==='row'));$end=end($records);
        if(count($rows)!==$expected||$end['rows']!==$expected||$end['sha256']!==($chain?$hash:hash_final($hash)))throw new RuntimeException('Export count or checksum failed');
        if($wpdb->offsets!==[0,250])throw new RuntimeException('Skipped page must advance pagination');
        if($table==='wp_options'){
            $names=array_map(fn($r)=>base64_decode($r['values'][0]),$rows);
            if($names!==['wpmdb_settings','wpmdb_saved_migration','other_wpmdb_state_custom'])throw new RuntimeException('Normal settings or profiles lost');
        }
    }
}
echo "PASS Both stream formats omit only options job checkpoints, preserve settings/profiles/custom tables, and maintain pagination, row counts and checksums.\n";
