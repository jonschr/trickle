<?php
// Completed outcomes are derived from the destination record, never selected scope.
define('ABSPATH', '/fixture/');
require __DIR__ . '/../includes/class-csm-plugin.php';
$job = array('status'=>'applied', 'database'=>array(array('target'=>'wp_posts')), 'files'=>array(array('path'=>'plugins/example/main.php'),array('path'=>'plugins/example/readme.txt','unchanged'=>true),array('path'=>'themes/child/style.css'),array('path'=>'uploads/2026/photo.jpg')));
$items=CSM_Plugin::transferred($job);
if ($items['tables']!==array('wp_posts') || $items['plugins']['example']!==array('copied'=>1,'unchanged'=>1) || $items['themes']['child']['copied']!==1 || $items['media']['copied']!==1) throw new RuntimeException('Incorrect completed item grouping');
foreach(array('staging','applying','failed','cancelled','restored') as $status) {
 $job['status']=$status;
 if(CSM_Plugin::transferred($job)!==null) throw new RuntimeException('Incomplete work presented as completed');
}
echo "PASS Completed destination items group tables, plugins, themes and media with copied/unchanged counts; unfinished work has no confirmed list.\n";
