<?php
// Run with php -d disable_functions=mysqli_thread_id; isolated native stream fixture.
define('ABSPATH','/fixture/');define('ARRAY_A','ARRAY_A');define('ARRAY_N','ARRAY_N');define('DB_NAME','fixture');define('CSM_FILE','/fixture/trickle/trickle.php');define('WP_CONTENT_DIR','/fixture/wp-content');
function mysqli_thread_id($connection){return 17;}
function site_url(){return 'https://source.test';}function home_url(){return site_url();}function plugin_basename($file){return 'trickle/trickle.php';}
class wpdb {
    public $prefix='wp_',$options='wp_options',$last_error='',$dbh=null,$offsets=[],$limits=[],$keyed=false,$timeout=false,$fatal=false,$minimum=3,$bytes=1;
    function prepare($sql,...$args){foreach($args as $arg)$sql=preg_replace('/%s/',"'".addslashes((string)$arg)."'",$sql,1);return $sql;}
    function esc_like($value){return addcslashes($value,'_%\\');}
    function get_results($sql,$format){
        $this->last_error="";
        if(str_contains($sql,'information_schema.TABLES'))return array_map(fn($name)=>['TABLE_NAME'=>$name,'ENGINE'=>'InnoDB','TABLE_ROWS'=>253,'bytes'=>$this->bytes],['wp_options','wp_custom']);
        if(str_starts_with($sql,'SHOW CREATE TABLE'))return [['table','CREATE TABLE `table` (`option_name` text, `option_value` text) ENGINE=InnoDB']];
        if(str_starts_with($sql,'SHOW COLUMNS'))return [['Field'=>'option_name','Type'=>'text','Extra'=>''],['Field'=>'option_value','Type'=>'text','Extra'=>'']];
        if(str_starts_with($sql,'SHOW INDEX'))return $this->keyed?[['Seq_in_index'=>1,'Column_name'=>'option_name']]:[];
        if(str_starts_with($sql,'SELECT ')){
            $this->last_error='';
            preg_match('/LIMIT (?:(\d+),)?(\d+)$/',$sql,$m);$offset=($m[1]??'')!==''?(int)$m[1]:0;$limit=(int)$m[2];$this->offsets[]=$offset;$this->limits[]=$limit;
            if($this->fatal||($this->timeout&&$limit>$this->minimum)){$this->last_error=$this->fatal?'permission denied':'Query execution was interrupted (max_statement_time exceeded)';return null;}
            $rows=array_map(fn($i)=>['option_name'=>$i===0?'_csm_job_test':'wpmdb_state_'.dechex($i),'option_value'=>'malformed'],range(0,249));
            foreach(['wpmdb_settings','wpmdb_saved_migration','other_wpmdb_state_custom','_CSM_preserved','wpmdbXstate_preserved','xcsm_preserved','wpmdb_recent_migrations_archive','WPMDB_recent_migrations'] as $name)$rows[]=['option_name'=>$name,'option_value'=>'preserved'];
            $rows[]=['option_name'=>'wpmdb_recent_migrations','option_value'=>'a:1:{s:3:"url";s:999:"https://source.test";}'];
            usort($rows,fn($a,$b)=>strcmp($a['option_name'],$b['option_name']));
            if(str_contains($sql,'FROM `wp_options`')){
                if(!str_contains($sql,"BINARY `option_name` NOT LIKE '\\_csm\\_%'")||!str_contains($sql,"BINARY `option_name` NOT LIKE 'wpmdb\\_state\\_%'"))throw new RuntimeException('State must be excluded in SQL with literal prefixes');
                if(!str_contains($sql,"BINARY `option_name` <> 'wpmdb_recent_migrations'"))throw new RuntimeException('Recent history must be excluded by exact name in SQL');
                $rows=array_values(array_filter($rows,fn($r)=>!str_starts_with($r['option_name'],'_csm_')&&!str_starts_with($r['option_name'],'wpmdb_state_')&&$r['option_name']!=='wpmdb_recent_migrations'));
            }elseif(str_contains($sql,'NOT LIKE'))throw new RuntimeException('Custom tables must not be filtered');
            if($this->keyed&&preg_match("/`option_name` > '([^']+)'/",$sql,$last))$rows=array_values(array_filter($rows,fn($r)=>strcmp($r['option_name'],$last[1])>0));
            return array_slice($rows,$offset,$limit);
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
foreach([false,true] as $keyed)foreach([false,true] as $timeout)foreach([false,true] as $chain){
    $wpdb->keyed=$keyed;$wpdb->timeout=$timeout;
    foreach(['wp_options'=>8,'wp_custom'=>259] as $table=>$expected){
        $wpdb->offsets=[];$wpdb->limits=[];$records=[];$hash=$chain?'':hash_init('sha256');
        foreach(CSM_Database::stream(['tables'=>[$table]],$chain) as $line){
            $record=json_decode($line,true);$records[]=$record;
            if(!in_array($record['type'],['header','end'],true)){
                if($chain)$hash=CSM_Package::chain($hash,$line);else hash_update($hash,$line);
            }
        }
        $rows=array_values(array_filter($records,fn($r)=>$r['type']==='row'));$end=end($records);
        if(count($rows)!==$expected||$end['rows']!==$expected||$end['sha256']!==($chain?$hash:hash_final($hash)))throw new RuntimeException('Export count or checksum failed');
        if($timeout&&end($wpdb->limits)>3)throw new RuntimeException('Timeout must reduce subsequent batch sizes');
        if($table==='wp_options'&&$wpdb->limits[0]!==25)throw new RuntimeException('Options pages must start small');
        if($table==='wp_options'){
            $names=array_map(fn($r)=>base64_decode($r['values'][0]),$rows);
            if($names!==['WPMDB_recent_migrations','_CSM_preserved','other_wpmdb_state_custom','wpmdbXstate_preserved','wpmdb_recent_migrations_archive','wpmdb_saved_migration','wpmdb_settings','xcsm_preserved'])throw new RuntimeException('Normal settings or profiles lost');
        }
    }
}
$wpdb->fatal=true;$wpdb->limits=[];
try{foreach(CSM_Database::stream(['tables'=>['wp_options']]) as $line){}throw new RuntimeException('Expected read failure');}
catch(RuntimeException $e){if(!str_contains($e->getMessage(),'permission denied')||count($wpdb->limits)!==1)throw $e;}
$wpdb->fatal=false;$wpdb->timeout=true;$wpdb->minimum=0;$wpdb->limits=[];
try{foreach(CSM_Database::stream(['tables'=>['wp_options']]) as $line){}throw new RuntimeException('Expected terminal timeout');}
catch(RuntimeException $e){if(!str_contains($e->getMessage(),'max_statement_time exceeded')||$wpdb->limits!==[25,12,6,3,1])throw $e;}
$wpdb->timeout=false;$wpdb->bytes=253*524288;$wpdb->limits=[];
foreach(CSM_Database::stream(['tables'=>['wp_custom']]) as $line){}
if(array_unique($wpdb->limits)!==[2])throw new RuntimeException('Large average rows must lower initial page size');
echo "PASS SQL exclusions, literal case-sensitive prefixes, keyed/keyless pages, bounded timeout backoff, unrelated errors, both stream checksums and row counts.\n";
