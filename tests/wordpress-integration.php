<?php
/**
 * Limited WordPress Playground/SQLite integration probe.
 * Not a replacement for MySQL, HTTP, concurrency or full browser testing.
 * Mount the plugin, this directory and an output directory as described in docs/TESTING.md.
 */
require '/wordpress/wp-load.php';
global $wpdb;
$checks=array();
function blsf_test_check($name,$value) { global $checks; $checks[$name]=(bool)$value; }
wp_set_current_user(1);
blsf_test_check('plugin_active',class_exists('BLSF'));
blsf_test_check('schema_installed',get_option('blsf_schema_version')==='4');
$settings=get_option('blsf_settings',array());
$settings=array_merge($settings,array('post_types'=>array('post'),'internal'=>1,'external'=>1,'crawl'=>0,'retries'=>0));
update_option('blsf_settings',$settings);
$post_id=wp_insert_post(array('post_title'=>'BLSF integration fixture','post_status'=>'publish','post_type'=>'post','post_content'=>'<a href="https://example.com/old">One</a><a href="https://example.com/old">Two</a>'));
blsf_test_check('post_created',!is_wp_error($post_id) && $post_id>0);
add_post_meta($post_id,'blsf_test_json','{"url":"https:\\/\\/example.com\\/old"}');
$scan_table=$wpdb->prefix.'blsf_scans'; $url_table=$wpdb->prefix.'blsf_urls'; $occ_table=$wpdb->prefix.'blsf_occurrences';
$insert=$wpdb->insert($scan_table,array('started'=>current_time('mysql',true),'status'=>'running','phase'=>'discover','cursor'=>0));
$scan_id=$wpdb->insert_id;
blsf_test_check('scan_created',$insert===1 && $scan_id>0);
// Test the normal worker first. Some SQLite adapters do not support MySQL advisory locks.
BLSF::tick();
$first=$wpdb->get_row($wpdb->prepare("SELECT * FROM $scan_table WHERE id=%d",$scan_id));
$worker_supported=$first && ((int)$first->cursor>0 || $first->phase!=='discover');
$batch=new ReflectionMethod('BLSF','batch');
for ($i=0;$i<15;$i++) {
    $scan=$wpdb->get_row($wpdb->prepare("SELECT * FROM $scan_table WHERE id=%d",$scan_id));
    if (!$scan || $scan->phase==='check') { break; }
    $batch->invoke(null,$scan);
}
$scan=$wpdb->get_row($wpdb->prepare("SELECT * FROM $scan_table WHERE id=%d",$scan_id));
blsf_test_check('discovery_finished',$scan && $scan->phase==='check');
$url=$wpdb->get_row($wpdb->prepare("SELECT * FROM $url_table WHERE scan_id=%d AND url=%s",$scan_id,'https://example.com/old'));
blsf_test_check('unique_destination_discovered',(bool)$url);
$locations=$url ? $wpdb->get_results($wpdb->prepare("SELECT field,occurrences FROM $occ_table WHERE url_id=%d AND post_id=%d",$url->id,$post_id),OBJECT_K) : array();
blsf_test_check('duplicate_content_count',isset($locations['post_content']) && (int)$locations['post_content']->occurrences===2);
blsf_test_check('json_metadata_discovered',isset($locations['postmeta']) && (int)$locations['postmeta']->occurrences===1);
$count=0; $raw=get_post_meta($post_id,'blsf_test_json',true); $after=BLSF_Repair::replace_metadata($raw,'https://example.com/old','https://example.com/new',$count);
blsf_test_check('metadata_json_repair',$count===1 && json_decode($after,true)['url']==='https://example.com/new');
$serialized=serialize(array('link'=>'https://example.com/old','nested'=>array('value'=>123)));
$count=0; $updated=BLSF_Repair::replace_metadata($serialized,'https://example.com/old','https://example.com/new',$count);
$decoded=unserialize($updated,array('allowed_classes'=>false));
blsf_test_check('serialized_metadata_repair',$count===1 && $decoded['link']==='https://example.com/new' && $decoded['nested']['value']===123);
$object=serialize(array('link'=>'https://example.com/old','object'=>(object)array('foo'=>'bar')));
$count=0; $unchanged=BLSF_Repair::replace_metadata($object,'https://example.com/old','https://example.com/new',$count);
blsf_test_check('unsafe_object_refused',$count===0 && $unchanged===$object);
$meta_id=$wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s",$post_id,'blsf_test_json'));
$changed=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value=%s WHERE meta_id=%d AND post_id=%d AND BINARY meta_value=BINARY %s",$after,$meta_id,$post_id,$raw));
$cas_supported=$changed===1;
$cas_error=$wpdb->last_error;
if ($cas_supported) {
    $conflict=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value=%s WHERE meta_id=%d AND post_id=%d AND BINARY meta_value=BINARY %s",$after,$meta_id,$post_id,$raw));
    blsf_test_check('compare_and_swap_conflict',$conflict===0);
    $undo=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value=%s WHERE meta_id=%d AND post_id=%d AND BINARY meta_value=BINARY %s",$raw,$meta_id,$post_id,$after));
    blsf_test_check('compare_and_swap_undo',$undo===1);
}
// Migration is exercised only on this disposable Playground site.
$history_table=$wpdb->prefix.'blsf_history';
$wpdb->query("DROP TABLE $history_table");
require_once ABSPATH.'wp-admin/includes/upgrade.php';
$charset=$wpdb->get_charset_collate();
dbDelta("CREATE TABLE $history_table (
    id bigint unsigned NOT NULL AUTO_INCREMENT,
    created datetime NOT NULL,
    post_id bigint unsigned NOT NULL,
    field varchar(32) NOT NULL,
    original_url text NOT NULL,
    replacement_url text NOT NULL,
    before_content longtext NOT NULL,
    after_content longtext NOT NULL,
    state varchar(20) NOT NULL,
    PRIMARY KEY  (id),
    KEY post_id (post_id)
) $charset;");
$wpdb->insert($history_table,array('created'=>current_time('mysql',true),'post_id'=>$post_id,'field'=>'post_content','original_url'=>'https://example.com/old','replacement_url'=>'https://example.com/new','before_content'=>'before','after_content'=>'after','state'=>'applied'));
update_option('blsf_schema_version','2'); BLSF::activate();
$old_history=$wpdb->get_row("SELECT * FROM $history_table ORDER BY id DESC LIMIT 1");
blsf_test_check('schema_upgrade_preserves_history',get_option('blsf_schema_version')==='4' && $old_history && $old_history->before_content==='before' && isset($old_history->source_id));
foreach (array('overview'=>'Scan status','settings'=>'Public frontend crawl','broken'=>'Confirmed broken links','smart'=>'Suggested replacements','working'=>'Working links','history'=>'Replacement history') as $tab=>$label) {
    $_GET['tab']=$tab; ob_start(); BLSF::page(); $output=ob_get_clean();
    blsf_test_check('render_'.$tab,str_contains($output,$label));
}
file_put_contents('/results/blsf-integration.json',wp_json_encode(array('checks'=>$checks,'native_worker_supported'=>$worker_supported,'compare_and_swap_supported'=>$cas_supported,'compare_and_swap_error'=>$cas_error,'db_error'=>$wpdb->last_error)));
