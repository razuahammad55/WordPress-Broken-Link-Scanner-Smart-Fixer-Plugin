<?php
if (!defined('ABSPATH')) { exit; }

final class BLSF {
    const CAP = 'manage_options';
    const OPT = 'blsf_settings';
    private static function table($name) { global $wpdb; return $wpdb->prefix . 'blsf_' . $name; }
    public static function init() {
        add_action('init', array(__CLASS__, 'upgrade'));
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('wp_ajax_blsf_action', array(__CLASS__, 'ajax'));
        add_action('blsf_tick', array(__CLASS__, 'tick'));
        add_action('blsf_scheduled_scan', array(__CLASS__, 'scheduled_scan'));
        add_action('admin_post_blsf_export', array(__CLASS__, 'export'));
    }
    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        $s = self::table('scans'); $u = self::table('urls'); $o = self::table('occurrences'); $h = self::table('history'); $q = self::table('crawl');
        dbDelta("CREATE TABLE $s (id bigint unsigned NOT NULL AUTO_INCREMENT, started datetime NOT NULL, finished datetime NULL, status varchar(20) NOT NULL, cursor bigint unsigned NOT NULL DEFAULT 0, phase varchar(20) NOT NULL DEFAULT 'discover', PRIMARY KEY (id)) $c;");
        dbDelta("CREATE TABLE $u (id bigint unsigned NOT NULL AUTO_INCREMENT, scan_id bigint unsigned NOT NULL, url text NOT NULL, url_hash char(64) NOT NULL, internal tinyint NOT NULL DEFAULT 0, status varchar(20) NOT NULL DEFAULT 'pending', code smallint NOT NULL DEFAULT 0, final_url text NULL, checked datetime NULL, error text NULL, ignored tinyint NOT NULL DEFAULT 0, PRIMARY KEY (id), UNIQUE KEY scan_hash (scan_id,url_hash), KEY scan_status (scan_id,status)) $c;");
        dbDelta("CREATE TABLE $o (id bigint unsigned NOT NULL AUTO_INCREMENT, scan_id bigint unsigned NOT NULL, url_id bigint unsigned NOT NULL, post_id bigint unsigned NOT NULL, field varchar(32) NOT NULL, meta_id bigint unsigned NOT NULL DEFAULT 0, occurrences int unsigned NOT NULL DEFAULT 1, PRIMARY KEY (id), UNIQUE KEY source (url_id,post_id,field,meta_id), KEY scan_id (scan_id)) $c;");
        dbDelta("CREATE TABLE $h (id bigint unsigned NOT NULL AUTO_INCREMENT, created datetime NOT NULL, post_id bigint unsigned NOT NULL, field varchar(32) NOT NULL, original_url text NOT NULL, replacement_url text NOT NULL, before_content longtext NOT NULL, after_content longtext NOT NULL, state varchar(20) NOT NULL, PRIMARY KEY (id), KEY post_id (post_id)) $c;");
        dbDelta("CREATE TABLE $q (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            scan_id bigint unsigned NOT NULL,
            url text NOT NULL,
            url_hash char(64) NOT NULL,
            depth smallint unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            code smallint NOT NULL DEFAULT 0,
            error text NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY scan_hash (scan_id,url_hash),
            KEY scan_status (scan_id,status)
        ) $c;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($q))) === $q) { update_option('blsf_schema_version','2',false); }
        $settings=self::settings();
        if (in_array($settings['frequency'],array('twicedaily','daily','weekly'),true) && !wp_next_scheduled('blsf_scheduled_scan')) { wp_schedule_event(time()+60,$settings['frequency'],'blsf_scheduled_scan'); }
        $scan=self::latest(); if ($scan && $scan->status==='running') { self::schedule(); }
    }
    public static function upgrade() { if (get_option('blsf_schema_version') !== '2') { self::activate(); } }
    public static function deactivate() { wp_clear_scheduled_hook('blsf_tick'); wp_clear_scheduled_hook('blsf_scheduled_scan'); }
    private static function settings() { return wp_parse_args(get_option(self::OPT, array()), array('internal'=>1,'external'=>1,'timeout'=>8,'retries'=>1,'post_types'=>self::available_types(),'frequency'=>'off','notify_finish'=>0,'notify_broken'=>0,'crawl'=>0,'crawl_limit'=>250,'crawl_depth'=>3)); }
    private static function available_types() { $types=get_post_types(array('show_ui'=>true),'names'); foreach (array('nav_menu_item','wp_block','wp_template','wp_template_part','wp_navigation','attachment') as $name) { if (post_type_exists($name)) { $types[$name]=$name; } } return array_values($types); }
    public static function menu() { add_menu_page('Link Scanner', 'Link Scanner', self::CAP, 'blsf', array(__CLASS__, 'page'), 'dashicons-admin-links', 80); }
    public static function assets($hook) {
        if ($hook !== 'toplevel_page_blsf') { return; }
        wp_enqueue_style('blsf', plugins_url('assets/admin.css', BLSF_FILE), array(), BLSF_VERSION);
        wp_enqueue_script('blsf', plugins_url('assets/admin.js', BLSF_FILE), array(), BLSF_VERSION, true);
        wp_localize_script('blsf', 'blsfData', array('ajax'=>admin_url('admin-ajax.php'), 'nonce'=>wp_create_nonce('blsf_action')));
    }
    private static function latest() { global $wpdb; return $wpdb->get_row('SELECT * FROM ' . self::table('scans') . ' ORDER BY id DESC LIMIT 1'); }
    private static function json_error($message) { wp_send_json_error(array('message'=>$message)); }
    public static function ajax() {
        if (!current_user_can(self::CAP)) { wp_send_json_error(array('message'=>'Forbidden'), 403); }
        check_ajax_referer('blsf_action', 'nonce');
        $action = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        global $wpdb; $scans=self::table('scans'); $urls=self::table('urls'); $occ=self::table('occurrences'); $hist=self::table('history');
        $scan=self::latest();
        if ($action==='start') {
            $lock='blsf_start_' . substr(hash('sha256',$wpdb->prefix),0,32);
            if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock)) !== '1') { self::json_error('Another scan is starting. Try again.'); }
            try {
                $scan=self::latest();
                if ($scan && in_array($scan->status,array('running','paused'),true)) { $error='Finish or cancel the current scan first.'; }
                elseif (!$wpdb->insert($scans,array('started'=>current_time('mysql',true),'status'=>'running','phase'=>'discover','cursor'=>0))) { $error='Could not create the scan.'; }
            } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
            if (!empty($error)) { self::json_error($error); }
            self::schedule(); wp_send_json_success();
        }
        if (in_array($action,array('pause','resume','cancel'),true)) {
            if (!$scan || !in_array($scan->status,array('running','paused'),true)) { self::json_error('No active scan.'); }
            $status = $action==='pause' ? 'paused' : ($action==='resume' ? 'running' : 'cancelled');
            $data=array('status'=>$status); if ($status==='cancelled') { $data['finished']=current_time('mysql',true); }
            $wpdb->update($scans,$data,array('id'=>$scan->id)); if ($status==='running') { self::schedule(); } wp_send_json_success();
        }
        if ($action==='tick') { self::tick(); wp_send_json_success(self::progress()); }
        if ($action==='ignore' || $action==='recheck') {
            $id=absint($_POST['id'] ?? 0); $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $urls WHERE id=%d",$id));
            if (!$row) { self::json_error('URL not found.'); }
            if ($action==='ignore') { $wpdb->update($urls,array('ignored'=>1),array('id'=>$id)); }
            else { $result=self::check($row->url); $wpdb->update($urls,$result,array('id'=>$id)); }
            wp_send_json_success();
        }
        if ($action==='replace') {
            $id=absint($_POST['id'] ?? 0); $source=absint($_POST['source'] ?? 0);
            $new=esc_url_raw(trim(wp_unslash($_POST['replacement'] ?? '')),array('http','https'));
            $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $urls WHERE id=%d",$id));
            if (!$row || $row->status!=='broken' || !$new || $new===$row->url) { self::json_error('Choose a broken URL and a valid, different HTTP(S) replacement.'); }
            $check=self::check($new); if (!in_array($check['status'],array('working','redirect'),true)) { self::json_error('Replacement could not be verified as a successful response.'); }
            $query=$wpdb->prepare("SELECT * FROM $occ WHERE url_id=%d AND field IN ('post_content','post_excerpt')",$id);
            if ($source) { $query.=$wpdb->prepare(' AND id=%d',$source); }
            $locations=$wpdb->get_results($query); if (count($locations)>100) { self::json_error('Too many editable locations for one request. Select individual locations instead.'); } $count=0; $skipped=0;
            foreach ($locations as $location) {
                $post=get_post($location->post_id); $field=$location->field;
                if (!$post || !current_user_can('edit_post',$post->ID)) { $skipped++; continue; }
                $before=$post->$field; $n=0; $after=BLSF_Repair::replace_attributes($before,$row->url,$new,$n); if (!$n) { $skipped++; continue; }
                // Persist the backup before modifying the source.
                $ok=$wpdb->insert($hist,array('created'=>current_time('mysql',true),'post_id'=>$post->ID,'field'=>$field,'original_url'=>$row->url,'replacement_url'=>$new,'before_content'=>$before,'after_content'=>$after,'state'=>'prepared'));
                if (!$ok) { $skipped++; continue; } $history_id=$wpdb->insert_id;
                // Conditional write avoids clobbering edits made after the read.
                $changed=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET $field=%s WHERE ID=%d AND BINARY $field=BINARY %s",$after,$post->ID,$before));
                if ($changed===1) { clean_post_cache($post->ID); $wpdb->update($hist,array('state'=>'applied'),array('id'=>$history_id)); $count+=$n; }
                else { $wpdb->update($hist,array('state'=>'failed'),array('id'=>$history_id)); $skipped++; }
            }
            wp_send_json_success(array('message'=>sprintf('Updated %d occurrences. %d editable locations skipped. Only exact href/src attributes are modified. Metadata and other unsupported sources are not modified; rescan to refresh results.',$count,$skipped)));
        }
        if ($action==='undo') {
            $id=absint($_POST['id'] ?? 0); $entry=$wpdb->get_row($wpdb->prepare("SELECT * FROM $hist WHERE id=%d",$id));
            if (!$entry || $entry->state!=='applied' || !in_array($entry->field,array('post_content','post_excerpt'),true) || !current_user_can('edit_post',$entry->post_id)) { self::json_error('This edit cannot be undone.'); }
            $field=$entry->field;
            $changed=$wpdb->query($wpdb->prepare("UPDATE {$wpdb->posts} SET $field=%s WHERE ID=%d AND BINARY $field=BINARY %s",$entry->before_content,$entry->post_id,$entry->after_content));
            if ($changed!==1) { self::json_error('Source changed since the replacement; undo would overwrite newer edits.'); }
            clean_post_cache($entry->post_id); $wpdb->update($hist,array('state'=>'undone'),array('id'=>$id)); wp_send_json_success(array('message'=>'Replacement undone. Rescan to refresh results.'));
        }
        if ($action==='settings') {
            $available=self::available_types(); $selected=array_map('sanitize_key',(array) wp_unslash($_POST['post_types'] ?? array()));
            $frequency=sanitize_key(wp_unslash($_POST['frequency'] ?? 'off')); if (!in_array($frequency,array('off','twicedaily','daily','weekly'),true)) { $frequency='off'; }
            $previous=self::settings();
            update_option(self::OPT,array('internal'=>!empty($_POST['internal'])?1:0,'external'=>!empty($_POST['external'])?1:0,'timeout'=>max(2,min(30,absint($_POST['timeout'] ?? 8))),'retries'=>max(0,min(3,absint($_POST['retries'] ?? 1))),'post_types'=>array_values(array_intersect($selected,$available)),'frequency'=>$frequency,'notify_finish'=>!empty($_POST['notify_finish'])?1:0,'notify_broken'=>!empty($_POST['notify_broken'])?1:0,'crawl'=>!empty($_POST['crawl'])?1:0,'crawl_limit'=>max(1,min(5000,absint($_POST['crawl_limit'] ?? 250))),'crawl_depth'=>max(0,min(10,absint($_POST['crawl_depth'] ?? 3)))));
            if ($previous['frequency']!==$frequency || ($frequency!=='off' && !wp_next_scheduled('blsf_scheduled_scan'))) { wp_clear_scheduled_hook('blsf_scheduled_scan'); if ($frequency!=='off') { wp_schedule_event(time()+60,$frequency,'blsf_scheduled_scan'); } }
            wp_send_json_success(array('message'=>'Settings saved.'));
        }
        self::json_error('Unknown action.');
    }
    private static function progress() {
        global $wpdb; $scan=self::latest(); $values=array('working'=>0,'broken'=>0,'error'=>0,'redirect'=>0,'pending'=>0); $total=0;
        if ($scan) { $table=self::table('urls'); foreach ($wpdb->get_results($wpdb->prepare("SELECT status,COUNT(*) AS total FROM $table WHERE scan_id=%d GROUP BY status",$scan->id)) as $row) { if (array_key_exists($row->status,$values)) { $values[$row->status]=(int)$row->total; $total+=(int)$row->total; } } }
        $occurrences=$scan ? (int)$wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(occurrences),0) FROM '.self::table('occurrences').' WHERE scan_id=%d',$scan->id)) : 0;
        return array('status'=>$scan ? $scan->status : 'none','phase'=>$scan ? $scan->phase : '', 'total'=>$total,'occurrences'=>$occurrences,'counts'=>$values);
    }
    public static function export() {
        if (!current_user_can(self::CAP)) { wp_die('Forbidden', '', array('response'=>403)); }
        check_admin_referer('blsf_export');
        global $wpdb; $scan=self::latest(); $urls=self::table('urls'); $occ=self::table('occurrences');
        nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="link-scan.csv"');
        $out=fopen('php://output','w'); fputcsv($out,array('URL','Classification','HTTP status','Internal','Final URL','Last checked UTC','Occurrences','Error','Ignored'));
        $last=0;
        if ($scan) { do {
            $rows=$wpdb->get_results($wpdb->prepare("SELECT u.*, (SELECT COALESCE(SUM(o.occurrences),0) FROM $occ o WHERE o.url_id=u.id) AS total_occurrences FROM $urls u WHERE u.scan_id=%d AND u.id>%d ORDER BY u.id LIMIT 200",$scan->id,$last));
            foreach ($rows as $row) {
                $cells=array($row->url,$row->status,$row->code,$row->internal ? 'yes':'no',$row->final_url,$row->checked,$row->total_occurrences,$row->error,$row->ignored ? 'yes':'no');
                foreach ($cells as &$cell) { $cell=(string)$cell; if (preg_match('/^[\x00-\x20]*[=+@\-\t\r]/',$cell)) { $cell="'".$cell; } } unset($cell);
                fputcsv($out,$cells); $last=(int)$row->id;
            }
        } while (count($rows)===200); }
        fclose($out); exit;
    }
    public static function scheduled_scan() {
        global $wpdb; $lock='blsf_start_' . substr(hash('sha256',$wpdb->prefix),0,32);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock)) !== '1') { return; }
        try {
            $scan=self::latest();
            if (!$scan || !in_array($scan->status,array('running','paused'),true)) {
                if ($wpdb->insert(self::table('scans'),array('started'=>current_time('mysql',true),'status'=>'running','phase'=>'discover','cursor'=>0))) { self::schedule(); }
            }
        } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
    }
    private static function notify_completed($scan_id) {
        global $wpdb; $settings=self::settings(); $urls=self::table('urls');
        $broken=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $urls WHERE scan_id=%d AND status='broken'",$scan_id));
        if (empty($settings['notify_finish']) && (empty($settings['notify_broken']) || !$broken)) { return; }
        $email=get_option('admin_email');
        if (is_email($email)) { wp_mail($email,'Link scan completed',sprintf("The link scan has completed on %s. Confirmed broken URLs: %d.\n\nReview results: %s",wp_specialchars_decode(get_bloginfo('name'),ENT_QUOTES),$broken,admin_url('admin.php?page=blsf&tab=broken'))); }
    }
    private static function schedule() { if (!wp_next_scheduled('blsf_tick')) { wp_schedule_single_event(time()+10,'blsf_tick'); } }
    public static function tick() {
        global $wpdb; $scan=self::latest(); if (!$scan || $scan->status!=='running') { return; }
        // Advisory locks are connection-owned and released even after a worker crash.
        $lock='blsf_' . substr(hash('sha256',$wpdb->prefix),0,40);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)',$lock)) !== '1') { return; }
        try { $scan=self::latest(); if ($scan && $scan->status==='running') { self::batch($scan); } } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
        $scan=self::latest(); if ($scan && $scan->status==='running') { self::schedule(); }
    }
    private static function batch($scan) {
        global $wpdb; $s=self::table('scans'); $u=self::table('urls'); $o=self::table('occurrences'); $settings=self::settings();
        if ($scan->phase==='discover') {
            if (!empty($settings['crawl']) && (int)$scan->cursor===0) { self::enqueue_crawl($scan->id,array(home_url('/')),0,$settings); }
            $types=(array)$settings['post_types']; if (!$types) { $wpdb->update($s,array('phase'=>'comments','cursor'=>0),array('id'=>$scan->id)); return; }
            $marks=implode(',',array_fill(0,count($types),'%s'));
            $args=array_merge(array((int)$scan->cursor),$types);
            $posts=$wpdb->get_results($wpdb->prepare("SELECT ID,post_status,post_content,post_excerpt FROM {$wpdb->posts} WHERE ID>%d AND post_type IN ($marks) AND post_status IN ('publish','draft','private','future','inherit') ORDER BY ID LIMIT 20",$args));
            if (!$posts) { $wpdb->update($s,array('phase'=>'comments','cursor'=>0),array('id'=>$scan->id)); return; }
            foreach ($posts as $post) {
                $current=self::latest(); if (!$current || (int)$current->id !== (int)$scan->id || $current->status!=='running') { break; }
                self::discover($scan->id,$post->ID,'post_content',0,$post->post_content);
                self::discover($scan->id,$post->ID,'post_excerpt',0,$post->post_excerpt);
                $base=get_permalink($post->ID);
                if ($base && $post->post_status==='publish' && !empty($settings['crawl'])) { self::enqueue_crawl($scan->id,array($base),0,$settings); }
                if ($base) { self::store_urls($scan->id,$post->ID,'relative_content',0,BLSF_Discovery::relative_links($post->post_content,$base)); self::store_urls($scan->id,$post->ID,'relative_excerpt',0,BLSF_Discovery::relative_links($post->post_excerpt,$base)); }
                $meta=$wpdb->get_results($wpdb->prepare("SELECT meta_id,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d",$post->ID));
                foreach ($meta as $m) { self::discover($scan->id,$post->ID,'postmeta',$m->meta_id,$m->meta_value); }
                $wpdb->update($s,array('cursor'=>$post->ID),array('id'=>$scan->id));
            } return;
        }
        if ($scan->phase==='comments') {
            $rows=$wpdb->get_results($wpdb->prepare("SELECT comment_ID,comment_content FROM {$wpdb->comments} WHERE comment_ID>%d AND comment_approved='1' ORDER BY comment_ID LIMIT 50",$scan->cursor));
            if (!$rows) { $wpdb->update($s,array('phase'=>'terms','cursor'=>0),array('id'=>$scan->id)); return; }
            foreach ($rows as $row) { $current=self::latest(); if (!$current || $current->status!=='running' || (int)$current->id!==(int)$scan->id) { break; } self::discover($scan->id,$row->comment_ID,'comment_content',0,$row->comment_content); $wpdb->update($s,array('cursor'=>$row->comment_ID),array('id'=>$scan->id)); }
            return;
        }
        if ($scan->phase==='terms') {
            $rows=$wpdb->get_results($wpdb->prepare("SELECT term_taxonomy_id,description FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id>%d ORDER BY term_taxonomy_id LIMIT 50",$scan->cursor));
            if (!$rows) { $wpdb->update($s,array('phase'=>'options','cursor'=>0),array('id'=>$scan->id)); return; }
            foreach ($rows as $row) { $current=self::latest(); if (!$current || $current->status!=='running' || (int)$current->id!==(int)$scan->id) { break; } self::discover($scan->id,$row->term_taxonomy_id,'term_description',0,$row->description); $wpdb->update($s,array('cursor'=>$row->term_taxonomy_id),array('id'=>$scan->id)); }
            return;
        }
        if ($scan->phase==='options') {
            // Only known presentation settings: never scan arbitrary options that may contain secrets.
            $widget=$wpdb->esc_like('widget_').'%'; $theme=$wpdb->esc_like('theme_mods_').'%';
            $rows=$wpdb->get_results($wpdb->prepare("SELECT option_id,option_value FROM {$wpdb->options} WHERE option_id>%d AND (option_name LIKE %s OR option_name LIKE %s OR option_name='sidebars_widgets') ORDER BY option_id LIMIT 20",$scan->cursor,$widget,$theme));
            if (!$rows) { $wpdb->update($s,array('phase'=>empty($settings['crawl'])?'check':'crawl','cursor'=>0),array('id'=>$scan->id)); return; }
            foreach ($rows as $row) { $current=self::latest(); if (!$current || $current->status!=='running' || (int)$current->id!==(int)$scan->id) { break; } self::discover($scan->id,$row->option_id,'option_value',0,$row->option_value); $wpdb->update($s,array('cursor'=>$row->option_id),array('id'=>$scan->id)); }
            return;
        }
        if ($scan->phase==='crawl') {
            $queue=self::table('crawl');
            $page=$wpdb->get_row($wpdb->prepare("SELECT * FROM $queue WHERE scan_id=%d AND status='pending' ORDER BY id LIMIT 1",$scan->id));
            if (!$page || empty($settings['crawl'])) { $wpdb->update($s,array('phase'=>'check'),array('id'=>$scan->id)); return; }
            $response=BLSF_HTTP::fetch_page($page->url,home_url('/'),(int)$settings['timeout']);
            if (isset($response['error'])) { $wpdb->update($queue,array('status'=>'error','error'=>$response['error'],'code'=>$response['code'] ?? 0),array('id'=>$page->id)); return; }
            list($links,$anchors,$truncated)=BLSF_Discovery::rendered_links($response['body'],$response['url']);
            self::store_urls($scan->id,$page->id,'frontend',0,$links);
            if ((int)$page->depth < (int)$settings['crawl_depth']) { self::enqueue_crawl($scan->id,$anchors,(int)$page->depth+1,$settings); }
            $wpdb->update($queue,array('status'=>$truncated?'partial':'visited','error'=>$truncated?'Link limit reached; page may be incomplete.':'','code'=>$response['code']),array('id'=>$page->id));
            return;
        }
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $u WHERE scan_id=%d AND status='pending' ORDER BY id LIMIT 1",$scan->id));
        if (!$rows) { $changed=$wpdb->update($s,array('status'=>'completed','finished'=>current_time('mysql',true)),array('id'=>$scan->id,'status'=>'running')); if ($changed===1) { self::notify_completed($scan->id); } return; }
        foreach ($rows as $row) { $current=self::latest(); if (!$current || $current->status!=='running' || (int)$current->id!==(int)$scan->id) { break; } $wpdb->update($u,self::check($row->url),array('id'=>$row->id)); }
    }
    private static function enqueue_crawl($scan_id,$urls,$depth,$settings) {
        global $wpdb; $queue=self::table('crawl'); $limit=(int)$settings['crawl_limit'];
        $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $queue WHERE scan_id=%d",$scan_id));
        foreach ($urls as $url) {
            $url=preg_replace('/#.*$/','',$url);
            if ($count >= $limit) { break; }
            if (!BLSF_Discovery::crawlable($url,home_url('/'))) { continue; }
            $added=$wpdb->query($wpdb->prepare("INSERT IGNORE INTO $queue (scan_id,url,url_hash,depth,status) VALUES (%d,%s,%s,%d,'pending')",$scan_id,$url,hash('sha256',$url),$depth));
            if ($added===1) { $count++; }
        }
    }
    private static function discover($scan,$post,$field,$meta,$text) {
        global $wpdb; $u=self::table('urls'); $o=self::table('occurrences'); $settings=self::settings();
        // Unescape common JSON slash encoding for discovery only; never rewrite serialized metadata.
        $text=str_replace('\\/','/',(string)$text);
        preg_match_all('~https?://[^\s<>"\'\x00-\x20\\\\]+~iu',$text,$matches);
        $counts=array(); foreach ($matches[0] as $raw) { $url=html_entity_decode(rtrim($raw, '.,;)]}'),ENT_QUOTES | ENT_HTML5,'UTF-8'); $url=esc_url_raw($url,array('http','https')); if (!$url) { continue; } $counts[$url]=($counts[$url] ?? 0)+1; }
        self::store_urls($scan,$post,$field,$meta,$counts);
    }
    private static function store_urls($scan,$post,$field,$meta,$counts) {
        global $wpdb; $u=self::table('urls'); $o=self::table('occurrences'); $settings=self::settings();
        $home=wp_parse_url(home_url(),PHP_URL_HOST);
        foreach ($counts as $url=>$count) {
            $internal=strcasecmp((string)wp_parse_url($url,PHP_URL_HOST),(string)$home)===0;
            if (($internal && empty($settings['internal'])) || (!$internal && empty($settings['external']))) { continue; }
            $hash=hash('sha256',$url);
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $u (scan_id,url,url_hash,internal,status) VALUES (%d,%s,%s,%d,'pending')",$scan,$url,$hash,$internal?1:0));
            $id=$wpdb->get_var($wpdb->prepare("SELECT id FROM $u WHERE scan_id=%d AND url_hash=%s",$scan,$hash));
            if ($id) { $wpdb->query($wpdb->prepare("INSERT INTO $o (scan_id,url_id,post_id,field,meta_id,occurrences) VALUES (%d,%d,%d,%s,%d,%d) ON DUPLICATE KEY UPDATE occurrences=VALUES(occurrences)",$scan,$id,$post,$field,$meta,$count)); }
        }
    }
    private static function check($url) {
        $settings=self::settings();
        return BLSF_HTTP::check($url,(int)$settings['timeout'],(int)$settings['retries']);
    }
    private static function source_label($source) {
        if ($source->field==='frontend') { global $wpdb; $queue=self::table('crawl'); return 'Rendered page: '.($wpdb->get_var($wpdb->prepare("SELECT url FROM $queue WHERE id=%d",$source->post_id)) ?: '#'.$source->post_id); }
        if ($source->field==='comment_content') { return 'Comment #'.$source->post_id; }
        if ($source->field==='term_description') { return 'Term taxonomy #'.$source->post_id; }
        if ($source->field==='option_value') { return 'Widget or theme option #'.$source->post_id; }
        return get_the_title($source->post_id) ?: 'Post #'.$source->post_id;
    }
    private static function suggestion($url,$scan) {
        global $wpdb; $u=self::table('urls');
        // Limit candidate work for the interactive screen. A URL-only score is a review aid, not proof of relevance.
        $candidates=$wpdb->get_col($wpdb->prepare("SELECT url FROM $u WHERE scan_id=%d AND internal=1 AND status='working' LIMIT 1000",$scan));
        $path=(string)wp_parse_url($url,PHP_URL_PATH); $words=self::tokens($path); if (!$words) { return null; }
        $best=null; $score=0;
        foreach ($candidates as $candidate) {
            $other=(string)wp_parse_url($candidate,PHP_URL_PATH); $tokens=self::tokens($other); if (!$tokens || $other==='/') { continue; }
            $common=count(array_intersect($words,$tokens)); if (!$common) { continue; }
            $union=count(array_unique(array_merge($words,$tokens))); $overlap=$common/max(1,$union);
            similar_text(basename(rtrim($path,'/')),basename(rtrim($other,'/')),$similarity);
            $value=(int)round(100*(0.65*$overlap+0.35*$similarity/100));
            if ($value>$score) { $score=$value; $best=$candidate; }
        }
        return $score>=40 ? array('url'=>$best,'score'=>$score) : null;
    }
    private static function tokens($path) { $parts=preg_split('/[^a-z0-9]+/',strtolower(rawurldecode($path)),-1,PREG_SPLIT_NO_EMPTY); return array_values(array_unique(array_filter($parts,function($x){return strlen($x)>2;}))); }
    public static function page() {
        if (!current_user_can(self::CAP)) { return; }
        global $wpdb; $s=self::table('scans'); $u=self::table('urls'); $o=self::table('occurrences'); $h=self::table('history'); $scan=self::latest();
        $tab=sanitize_key(wp_unslash($_GET['tab'] ?? 'overview')); if (!in_array($tab,array('overview','scan','broken','smart','working','errors','history','settings'),true)) { $tab='overview'; }
        $base=admin_url('admin.php?page=blsf');
        echo '<div class="wrap blsf"><header><div><span class="eyebrow">SITE HEALTH / LINK MANAGEMENT</span><h1>Broken Link Scanner</h1><p>Discover, review and repair links with care.</p></div><a class="button button-primary" href="'.esc_url($base.'&tab=scan').'">Scan website</a></header><nav class="blsf-nav">';
        foreach (array('overview'=>'Overview','scan'=>'Scan Website','broken'=>'Broken Links','smart'=>'Smart Fixer','working'=>'Working Links','errors'=>'Other Errors','history'=>'History','settings'=>'Settings') as $key=>$label) { echo '<a class="'.($tab===$key?'active':'').'" href="'.esc_url($base.'&tab='.$key).'">'.esc_html($label).'</a>'; } echo '</nav><div id="blsf-notice" role="status"></div>';
        echo '<p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=blsf_export'),'blsf_export')).'">Export latest scan CSV</a></p>';
        $counts=array(); if ($scan) { $counts=$wpdb->get_results($wpdb->prepare("SELECT status,COUNT(*) n FROM $u WHERE scan_id=%d GROUP BY status",$scan->id),OBJECT_K); }
        $count=function($key) use($counts) { return isset($counts[$key]) ? (int)$counts[$key]->n : 0; };
        $total=array_sum(array_map(function($v){return (int)$v->n;},$counts));
        $occurrence_total=$scan ? (int)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(occurrences),0) FROM $o WHERE scan_id=%d",$scan->id)) : 0;
        $replaced_total=(int)$wpdb->get_var("SELECT COUNT(*) FROM $h WHERE state='applied'");
        if ($tab==='overview' || $tab==='scan') {
            echo '<div class="cards">'; foreach (array('occurrences'=>array('Links discovered',$occurrence_total),'replaced'=>array('Locations replaced',$replaced_total),'total'=>array('Unique URLs',$total),'working'=>array('Working',$count('working')),'broken'=>array('Confirmed broken',$count('broken')),'error'=>array('Other errors',$count('error')),'redirect'=>array('Redirected',$count('redirect')),'pending'=>array('Unverified',$count('pending'))) as $key=>$card) { echo '<div class="card"><span>'.esc_html($card[0]).'</span><strong data-count="'.esc_attr($key).'">'.esc_html($card[1]).'</strong></div>'; } echo '</div>';
            echo '<section class="panel"><h2>Scan status</h2><p id="blsf-status">'.($scan ? esc_html(ucfirst($scan->status).' · '.ucfirst($scan->phase).' · Started '.get_date_from_gmt($scan->started)) : 'No scan yet.').'</p><div id="blsf-progress" aria-live="polite"></div><div class="actions">';
            if (!$scan || !in_array($scan->status,array('running','paused'),true)) { echo '<button class="button button-primary" data-action="start">Start new scan</button>'; }
            else { echo '<button class="button" data-action="'.($scan->status==='running'?'pause':'resume').'">'.($scan->status==='running'?'Pause':'Resume').'</button> <button class="button" data-action="cancel" data-confirm="Cancel this scan?">Cancel</button>'; }
            echo ' <a class="button" href="'.esc_url($base.'&tab=broken').'">View broken links</a> <a class="button" href="'.esc_url($base.'&tab=smart').'">Review suggestions</a></div></section>';
            echo '<section class="panel"><h2>Coverage and limitations</h2><p>Scans selected post types, excerpts, metadata, approved comments, taxonomy descriptions, and selected widget/theme options. Optional frontend discovery is limited to public same-origin HTML. Relative links, frontend links, metadata, comments, taxonomy descriptions and options are discovery-only. JavaScript and authenticated pages are not crawled. Menu and builder coverage depends on stored content. External servers can block checks; errors are not necessarily broken links. Scans cannot guarantee complete coverage.</p>';
            if ($scan) {
                $queue=self::table('crawl'); $stats=$wpdb->get_results($wpdb->prepare("SELECT status,COUNT(*) n FROM $queue WHERE scan_id=%d GROUP BY status",$scan->id),OBJECT_K);
                $visited=isset($stats['visited'])?(int)$stats['visited']->n:0; $failed=isset($stats['error'])?(int)$stats['error']->n:0; $partial=isset($stats['partial'])?(int)$stats['partial']->n:0; $pending=isset($stats['pending'])?(int)$stats['pending']->n:0;
                echo '<p>Frontend pages: '.esc_html($visited).' visited, '.esc_html($failed).' inaccessible, '.esc_html($partial).' partial, '.esc_html($pending).' pending. The page and depth limits, excluded query URLs, private pages and dynamically generated links may reduce coverage.</p>';
                $inaccessible=$wpdb->get_results($wpdb->prepare("SELECT url,error FROM $queue WHERE scan_id=%d AND status IN ('error','partial') ORDER BY id LIMIT 50",$scan->id));
                if ($inaccessible) { echo '<details><summary>Inaccessible or partial pages (first 50)</summary><ul>'; foreach ($inaccessible as $entry) { echo '<li>'.esc_html($entry->url).' — '.esc_html($entry->error).'</li>'; } echo '</ul></details>'; }
            }
            echo '</section>';
            if ($scan && $scan->status==='running') { echo '<div id="blsf-running" data-running="1"></div>'; }
        }
        if (in_array($tab,array('broken','smart','working','errors'),true)) {
            $status=$tab==='working'?'working':($tab==='errors'?'error':'broken'); $search=sanitize_text_field(wp_unslash($_GET['q'] ?? '')); $filter=sanitize_key(wp_unslash($_GET['filter'] ?? 'all')); $sort=sanitize_key(wp_unslash($_GET['sort'] ?? 'recent')); $sorts=array('recent'=>'checked DESC, id DESC','oldest'=>'checked ASC, id ASC','url_asc'=>'url ASC, id ASC','url_desc'=>'url DESC, id DESC','status'=>'code ASC, id DESC'); if (!isset($sorts[$sort])) { $sort='recent'; } $page=max(1,absint($_GET['paged'] ?? 1)); $offset=($page-1)*20;
            echo '<section class="panel"><div class="section-head"><div><h2>'.esc_html($tab==='smart'?'Suggested replacements':($tab==='working'?'Working links':($tab==='errors'?'Inconclusive and other errors':'Confirmed broken links'))).'</h2><p>'.esc_html($tab==='smart'?'URL similarity is only a review aid. Every replacement requires human approval.':'Grouped by destination; expand a row to see its sources.').'</p></div></div>';
            echo '<form method="get" class="filters"><input type="hidden" name="page" value="blsf"><input type="hidden" name="tab" value="'.esc_attr($tab).'"><input name="q" value="'.esc_attr($search).'" placeholder="Search URLs"><select name="filter">';
            foreach (array('all'=>'All','internal'=>'Internal','external'=>'External','404'=>'404','410'=>'410') as $value=>$label) { echo '<option value="'.esc_attr($value).'" '.selected($filter,$value,false).'>'.esc_html($label).'</option>'; } echo '</select><select name="sort" aria-label="Sort results">'; foreach (array('recent'=>'Recently checked','oldest'=>'Oldest checked','url_asc'=>'URL A–Z','url_desc'=>'URL Z–A','status'=>'HTTP status') as $key=>$label) { echo '<option value="'.esc_attr($key).'" '.selected($sort,$key,false).'>'.esc_html($label).'</option>'; } echo '</select><button class="button">Filter</button></form>';
            $where=$wpdb->prepare('scan_id=%d AND status=%s AND ignored=0',(int)($scan->id ?? 0),$status); if ($search!=='') { $where.=$wpdb->prepare(' AND url LIKE %s','%'.$wpdb->esc_like($search).'%'); } if ($filter==='internal' || $filter==='external') { $where.=$wpdb->prepare(' AND internal=%d',$filter==='internal'?1:0); } if (in_array($filter,array('404','410'),true)) { $where.=$wpdb->prepare(' AND code=%d',(int)$filter); }
            $number=(int)$wpdb->get_var("SELECT COUNT(*) FROM $u WHERE $where"); $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $u WHERE $where ORDER BY {$sorts[$sort]} LIMIT 20 OFFSET %d",$offset));
            if (!$rows) { echo '<div class="empty">No matching links found. Run a scan or adjust your filters.</div>'; }
            foreach ($rows as $row) {
                $sources=$wpdb->get_results($wpdb->prepare("SELECT * FROM $o WHERE url_id=%d ORDER BY post_id LIMIT 100",$row->id)); $occurrences=(int)$wpdb->get_var($wpdb->prepare("SELECT SUM(occurrences) FROM $o WHERE url_id=%d",$row->id)); $suggest=in_array($tab,array('working','errors'),true)?null:self::suggestion($row->url,(int)$row->scan_id);
                echo '<article class="link-row"><div class="row-top"><div><span class="badge '.esc_attr($status).'">'.esc_html($row->code).'</span> <span class="muted">'.($row->internal?'Internal':'External').' · '.esc_html($occurrences).' occurrences · '.esc_html($row->checked ? get_date_from_gmt($row->checked) : 'Not checked').'</span><p class="url">'.esc_html($row->url).'</p></div></div>';
                if ($suggest) { echo '<p class="suggestion">Suggested: <strong>'.esc_html($suggest['url']).'</strong> <span class="badge">'.esc_html($suggest['score']).'% URL similarity</span></p>'; }
                echo '<details><summary>Source locations (first 100)</summary><ul>'; foreach ($sources as $source) { echo '<li>'.esc_html(self::source_label($source)).' — '.esc_html($source->field).' ('.esc_html($source->occurrences).')'; if (!in_array($source->field,array('post_content','post_excerpt'),true)) { echo ' · discovery only'; } echo '</li>'; } echo '</ul></details>';
                if ($status==='broken') {
                    echo '<details class="edit"><summary class="button">Manual edit</summary><form class="blsf-replace"><label>Original URL<input readonly value="'.esc_attr($row->url).'"></label><label>Replacement URL<input type="url" name="replacement" required value="'.esc_attr($suggest['url'] ?? '').'"></label><label>Scope<select name="source"><option value="0">All editable locations</option>'; foreach ($sources as $source) { if (in_array($source->field,array('post_content','post_excerpt'),true)) { echo '<option value="'.esc_attr($source->id).'">'.esc_html((get_the_title($source->post_id) ?: '#'.$source->post_id).' — '.$source->field).'</option>'; } } echo '</select></label><input type="hidden" name="id" value="'.esc_attr($row->id).'"><button class="button button-primary">Verify and replace</button></form></details> <button class="button" data-action="recheck" data-id="'.esc_attr($row->id).'">Recheck</button> <button class="button" data-action="ignore" data-id="'.esc_attr($row->id).'">Ignore</button>';
                } elseif ($status==='error') { echo '<p>'.esc_html($row->error ?: 'HTTP error; this does not necessarily mean the link is broken.').'</p><button class="button" data-action="recheck" data-id="'.esc_attr($row->id).'">Recheck</button>'; } echo '</article>';
            }
            $pages=(int)ceil($number/20); if ($pages>1) { echo '<div class="pagination">'; for ($i=1;$i<=$pages;$i++) { if ($i===1 || $i===$pages || abs($i-$page)<=2) { $link=add_query_arg(array('page'=>'blsf','tab'=>$tab,'q'=>$search,'filter'=>$filter,'sort'=>$sort,'paged'=>$i),admin_url('admin.php')); echo '<a class="button '.($i===$page?'button-primary':'').'" href="'.esc_url($link).'">'.esc_html($i).'</a> '; } } echo '</div>'; }
            echo '</section>';
        }
        if ($tab==='history') {
            echo '<section class="panel"><h2>Replacement history</h2><p>Undo is refused if the source has changed since the repair.</p>';
            $entries=$wpdb->get_results("SELECT * FROM $h ORDER BY id DESC LIMIT 100"); if (!$entries) { echo '<div class="empty">No replacements yet.</div>'; }
            foreach ($entries as $entry) { echo '<div class="history-row"><strong>'.esc_html($entry->original_url).'</strong> → '.esc_html($entry->replacement_url).'<br><span class="muted">'.esc_html(get_the_title($entry->post_id)).' · '.esc_html($entry->field).' · '.esc_html(get_date_from_gmt($entry->created)).' · '.esc_html($entry->state).'</span>'; if ($entry->state==='applied') { echo ' <button class="button" data-action="undo" data-id="'.esc_attr($entry->id).'" data-confirm="Undo this replacement?">Undo</button>'; } echo '</div>'; } echo '</section><section class="panel"><h2>Scan history</h2>';
            $scans=$wpdb->get_results("SELECT * FROM $s ORDER BY id DESC LIMIT 100"); $summary=array();
            if ($scans) { $ids=array_map(function($item){return (int)$item->id;},$scans); $in=implode(',',array_fill(0,count($ids),'%d'));
                foreach ($wpdb->get_results($wpdb->prepare("SELECT scan_id, COUNT(*) AS total, SUM(status='working') AS working, SUM(status='broken') AS broken, SUM(status='error') AS errors FROM $u WHERE scan_id IN ($in) GROUP BY scan_id",$ids)) as $row) { $summary[$row->scan_id]=$row; }
            }
            foreach ($scans as $item) { $totals=$summary[$item->id] ?? null; $duration=$item->finished ? max(0,strtotime($item->finished.' UTC')-strtotime($item->started.' UTC')) : null; echo '<div class="history-row">'.esc_html(get_date_from_gmt($item->started)).' · '.esc_html($item->status).' · '.esc_html($item->phase).' · '.esc_html($totals ? $totals->total : 0).' URLs · '.esc_html($totals ? $totals->working : 0).' working · '.esc_html($totals ? $totals->broken : 0).' broken · '.esc_html($totals ? $totals->errors : 0).' other errors'.($duration!==null?' · '.esc_html($duration).' seconds':'').'</div>'; } echo '</section>';
        }
        if ($tab==='settings') { $settings=self::settings(); echo '<section class="panel"><h2>Scan settings</h2><form id="blsf-settings"><label><input type="checkbox" name="internal" value="1" '.checked($settings['internal'],1,false).'> Scan internal links</label><label><input type="checkbox" name="external" value="1" '.checked($settings['external'],1,false).'> Scan external links</label><h3>Post types</h3>'; foreach (array_filter(array_map('get_post_type_object',self::available_types())) as $type) { echo '<label><input type="checkbox" name="post_types[]" value="'.esc_attr($type->name).'" '.checked(in_array($type->name,(array)$settings['post_types'],true),true,false).'> '.esc_html($type->labels->name).'</label>'; } echo '<label>Timeout (2–30 seconds)<input type="number" name="timeout" min="2" max="30" value="'.esc_attr($settings['timeout']).'"></label><label>Retries (0–3)<input type="number" name="retries" min="0" max="3" value="'.esc_attr($settings['retries']).'"></label><h3>Public frontend crawl</h3><label><input type="checkbox" name="crawl" value="1" '.checked($settings['crawl'],1,false).'> Enable public frontend crawling (GET requests can trigger site actions)</label><label>Maximum pages (1–5000)<input type="number" name="crawl_limit" min="1" max="5000" value="'.esc_attr($settings['crawl_limit']).'"></label><label>Maximum link depth (0–10)<input type="number" name="crawl_depth" min="0" max="10" value="'.esc_attr($settings['crawl_depth']).'"></label><p>Only same-origin public HTML pages without query strings are crawled. Administrative and common transactional paths are skipped. JavaScript is not executed.</p><label>Scheduled scans<select name="frequency"><option value="off" '.selected($settings['frequency'],'off',false).'>Off</option><option value="twicedaily" '.selected($settings['frequency'],'twicedaily',false).'>Twice daily</option><option value="daily" '.selected($settings['frequency'],'daily',false).'>Daily</option><option value="weekly" '.selected($settings['frequency'],'weekly',false).'>Weekly</option></select></label><label><input type="checkbox" name="notify_finish" value="1" '.checked($settings['notify_finish'],1,false).'> Email the administrator when a scan finishes</label><label><input type="checkbox" name="notify_broken" value="1" '.checked($settings['notify_broken'],1,false).'> Email the administrator when a scan finds confirmed broken links</label><p>Checks run sequentially, one URL per batch. Background progress and scheduled scans depend on WP-Cron traffic or a real cron runner. Notifications use WordPress mail delivery.</p><button class="button button-primary">Save settings</button></form></section>'; }
        echo '</div>';
    }
}
