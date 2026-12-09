<?php
// WP-CLI eval-file on an idle test-prefixed Cove site; synthetic table only.
global $wpdb;
if (!str_starts_with((string)wp_parse_url(home_url(),PHP_URL_HOST),'test-') || get_option('_csm_control') || get_option('_csm_active_job') || get_option('_csm_backup_restore')) throw new RuntimeException('Idle disposable test site required');
$table=$wpdb->prefix.'csm_gentle_fixture';$original=$wpdb->options;$queries=[];
if(CSM_Database::table_exists($table))throw new RuntimeException('Fixture already exists');
$capture=static function($sql)use(&$queries,$table){if(str_starts_with($sql,'SELECT `')&&str_contains($sql,' FROM `'.$table.'`'))$queries[]=$sql;return $sql;};
try{
 CSM_Support::query('CREATE TABLE '.CSM_Support::ident($table).' (option_id bigint unsigned NOT NULL AUTO_INCREMENT,option_name varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,option_value longtext NOT NULL,autoload varchar(20) NOT NULL DEFAULT \'off\',PRIMARY KEY(option_id),UNIQUE KEY(option_name)) ENGINE=InnoDB');
 $expected=[];
 for($i=0;$i<77;$i++){
  $name=['wpmdb_settings','wpmdb_saved_migration','other_wpmdb_state_custom','wpmdbXstate_custom','_CSM_case_sensitive','xcsm_custom','wpmdb_recent_migrations_archive','WPMDB_recent_migrations'][$i]??'content_'.$i;
  $value='value-'.$i;$expected[$name]=$value;
  CSM_Support::query($wpdb->prepare('INSERT INTO '.CSM_Support::ident($table).' (option_name,option_value) VALUES (%s,%s)',$name,$value));
 }
 foreach(['_csm_job_large','wpmdb_state_large']as$name)CSM_Support::query($wpdb->prepare('INSERT INTO '.CSM_Support::ident($table).' (option_name,option_value) VALUES (%s,REPEAT(%s,1048576))',$name,'x'));
 CSM_Support::query($wpdb->prepare('INSERT INTO '.CSM_Support::ident($table).' (option_name,option_value) VALUES (%s,%s)','wpmdb_recent_migrations','a:1:{s:3:"url";s:999:"https://source.test";}'));
 add_filter('query',$capture);$wpdb->options=$table;
 foreach([false,true]as$chain){
  $actual=[];$hash=$chain?'':hash_init('sha256');$end=null;
  foreach(CSM_Database::stream(['tables'=>[$table]],$chain)as$line){
   $record=json_decode($line,true,512,JSON_THROW_ON_ERROR);
   if($record['type']==='end'){$end=$record;continue;}
   if($record['type']!=='header'){$hash=$chain?CSM_Package::chain($hash,$line):$hash;if(!$chain)hash_update($hash,$line);}
   if($record['type']==='row'){$v=array_map(static fn($v)=>null===$v?null:base64_decode($v,true),$record['values']);$actual[$v[1]]=$v[2];}
  }
  if($actual!==$expected||$end['rows']!==77||$end['sha256']!==($chain?$hash:hash_final($hash)))throw new RuntimeException('Row contents/count/checksum mismatch');
 }
 foreach($queries as$sql)if(!str_contains($sql,'BINARY `option_name` NOT LIKE')||!preg_match('/ LIMIT ([0-9]+)$/',$sql,$m)||(int)$m[1]>25)throw new RuntimeException('Unbounded or unfiltered options read');
 echo wp_json_encode(['verified_rows'=>77,'excluded_large_state_bytes'=>2097152,'formats'=>2,'read_queries'=>count($queries)])."\n";
}finally{$wpdb->options=$original;remove_filter('query',$capture);CSM_Support::query('DROP TABLE IF EXISTS '.CSM_Support::ident($table));}
