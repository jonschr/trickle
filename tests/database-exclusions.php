<?php
// Inventory and stale-selection exclusion checks; no WordPress, SQL writes or network.
define('ABSPATH', '/fixture/');
define('DB_NAME', 'fixture');
define('ARRAY_A', 'ARRAY_A');
class wpdb {
 public string $prefix = 'wp_';
 public string $last_error = '';
 public function prepare($sql, ...$args) { return $sql; }
 public function get_results($sql, $format) {
  return array_map(static fn($name) => ['TABLE_NAME'=>$name,'ENGINE'=>'InnoDB','TABLE_ROWS'=>1,'bytes'=>100], [
   $this->prefix.'posts', $this->prefix.'wpmr_scanned_files',
   $this->prefix.'wpmr_checksums', $this->prefix.'wpmr_scanned_files_archive',
   'unrelated_table', '_csm_stage',
  ]);
 }
}
require __DIR__.'/../includes/class-csm-database.php';
$wpdb = new wpdb();
foreach (['wp_', 'custom_'] as $prefix) {
 $wpdb->prefix = $prefix;
 $expected = [$prefix.'posts', $prefix.'wpmr_checksums', $prefix.'wpmr_scanned_files_archive'];
 if (array_column(CSM_Database::inventory(), 'id') !== $expected) throw new RuntimeException('Inventory must exclude only the exact scanner index and ineligible tables.');
 if (CSM_Database::validate($expected) !== $expected) throw new RuntimeException('Other eligible tables must remain selectable.');
 $rejected = false;
 try { CSM_Database::validate([$prefix.'wpmr_scanned_files']); }
 catch (RuntimeException $e) { $rejected = $e->getMessage() === 'Unknown database table.'; }
 if (!$rejected) throw new RuntimeException('Stale or direct scanner-index selections must be rejected.');
 echo "PASS $prefix inventory and selection exclusions\n";
}
