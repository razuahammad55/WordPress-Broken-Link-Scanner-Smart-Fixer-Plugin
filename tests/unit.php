<?php
// Focused unit tests with minimal WordPress stubs, runnable without WordPress.
define('ABSPATH', rtrim(getenv('BLSF_WP_CORE') ?: __DIR__, '/') . '/');
define('WPINC', 'wp-includes');
define('BLSF_VERSION', 'test');
function is_serialized($value) { return is_string($value) && preg_match('/^(?:a|s|O|C|i|d|b):/', $value) === 1; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_kses_uri_attributes() { return array('href','src'); }
function esc_url($url) { return htmlspecialchars($url,ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,'UTF-8',false); }
function esc_url_raw($value, $protocols = null) { return $value; }
function esc_attr($value) { return htmlspecialchars($value,ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,'UTF-8',false); }
$core=getenv('BLSF_WP_CORE');
if (!$core) { fwrite(STDERR, "Set BLSF_WP_CORE to a WordPress checkout.\n"); exit(1); }
require $core.'/wp-includes/class-wp-http.php';
require $core.'/wp-includes/class-wp-token-map.php';
require $core.'/wp-includes/html-api/html5-named-character-references.php';
foreach (array('class-wp-html-attribute-token.php','class-wp-html-text-replacement.php','class-wp-html-decoder.php','class-wp-html-tag-processor.php') as $file) { require $core.'/wp-includes/html-api/'.$file; }

require __DIR__ . '/../broken-link-smart-fixer/includes/class-blsf-http.php';
require __DIR__ . '/../broken-link-smart-fixer/includes/class-blsf-repair.php';
require __DIR__ . '/../broken-link-smart-fixer/includes/class-blsf-discovery.php';
require __DIR__ . '/../broken-link-smart-fixer/includes/class-blsf-matcher.php';
function expect($condition,$message) { if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } echo "PASS: $message\n"; }
foreach (array('127.0.0.1','10.1.2.3','169.254.169.254','100.64.0.1','192.168.1.1','198.18.0.1','203.0.113.2','::1','fc00::1','::ffff:127.0.0.1','2001:db8::1') as $ip) { expect(!BLSF_HTTP::public_ip($ip),"block $ip"); }
foreach (array('8.8.8.8','1.1.1.1','2606:4700:4700::1111') as $ip) { expect(BLSF_HTTP::public_ip($ip),"allow public $ip"); }
foreach (array('http://127.0.0.1/','http://localhost/','http://169.254.169.254/','http://user:pass@8.8.8.8/','http://8.8.8.8:8080/','file:///etc/passwd','http://2130706433/') as $url) { expect(BLSF_HTTP::resolve($url)===false,"reject $url"); }
expect(BLSF_HTTP::resolve('https://8.8.8.8/')!==false,'accept public IP URL');
$old='https://example.com/old?a=1&b=2'; $new='https://example.com/new?a=3&b=4';
$html='<a class="x" href="https://example.com/old?a=1&amp;b=2">link</a><img src="https://example.com/old?a=1&amp;b=2"><a href="https://example.com/old?a=1&amp;b=2-more">other</a><div data-href="https://example.com/old?a=1&amp;b=2">text https://example.com/old?a=1&amp;b=2</div>';
$count=0; $actual=BLSF_Repair::replace_attributes($html,$old,$new,$count);
expect($count===2,'replace exact href and src only');
expect(str_contains($actual,'href="https://example.com/new?a=3&amp;b=4"'),'escape replacement for HTML');
expect(str_contains($actual,'href="https://example.com/old?a=1&amp;b=2-more"'),'do not change URL prefixes');
expect(str_contains($actual,'data-href="https://example.com/old?a=1&amp;b=2"'),'do not change unrelated attributes');
expect(str_contains($actual,'text https://example.com/old?a=1&amp;b=2'),'do not change plain text');

$script='<script>const x = `href="https://example.com/old?a=1&b=2"`;</script><a href="https://example.com/old?a=1&amp;b=2">real</a>';
$count=0; $actual=BLSF_Repair::replace_attributes($script,$old,$new,$count);
expect($count===1 && str_contains($actual,'const x ='), 'do not edit JavaScript text');

$relative='<a href="/services">one</a><a href="/services">two</a><img src="../image.jpg"><a href="#section">anchor</a><a href="mailto:test@example.com">mail</a><a href="https://example.com/absolute">absolute</a><script>const a = `<a href="/fake">`;</script>';
$found=BLSF_Discovery::relative_links($relative,'https://example.com/path/page/');
expect(($found['https://example.com/services'] ?? 0)===2,'discover and count root-relative links');
expect(($found['https://example.com/path/image.jpg'] ?? 0)===1,'resolve parent-relative image');
expect(count($found)===2,'ignore anchors, non-http schemes, absolute URLs and scripts');

foreach (array(200=>'working',201=>'working',204=>'working',404=>'broken',410=>'broken',400=>'error',401=>'error',403=>'error',429=>'error',500=>'error',502=>'error',503=>'error') as $code=>$classification) { expect(BLSF_HTTP::classify($code)===$classification, "classify HTTP $code"); }
expect(BLSF_HTTP::classify(200,true)==='redirect', 'classify successful redirect separately');
expect(BLSF_HTTP::classify(404,true)==='broken', 'classify final 404 after redirect as broken');
expect(BLSF_HTTP::resolve('http://8.8.8.8\\@127.0.0.1/')===false, 'reject backslash URL ambiguity');
expect(BLSF_HTTP::resolve('https://8.8.8.8/foo\\bar')===false, 'reject backslashes even with a public host');

$origin='https://example.com/';
expect(BLSF_Discovery::crawlable('https://example.com/about/',$origin), 'crawl same-origin page');
foreach (array('https://other.example/about/','http://example.com/about/','https://example.com/wp-admin/','https://example.com/%77p-admin/','https://example.com/checkout/','https://example.com/a?delete=1','https://example.com/file.pdf','https://user@example.com/') as $page) { expect(!BLSF_Discovery::crawlable($page,$origin),'exclude unsafe crawl URL '.$page); }
$rendered='<base href="https://example.com/dir/"><a href="child/">child</a><img src="/image.jpg"><a href="https://other.example/page">external</a><a href="mailto:a@example.com">email</a><script>const fake = `<a href="/hidden">`;</script>';
list($found,$anchors,$partial)=BLSF_Discovery::rendered_links($rendered,$origin);
expect(isset($found['https://example.com/dir/child/']),'resolve rendered links against base href');
expect(isset($found['https://example.com/image.jpg']),'discover rendered image source');
expect(in_array('https://other.example/page',$anchors,true),'record external anchor without widening crawl scope');
expect(!isset($found['https://example.com/hidden']) && !$partial,'do not execute or parse JavaScript as HTML');
$many=''; for ($i=0;$i<2001;$i++) { $many.='<a href="/page-'.$i.'">x</a>'; }
list($found,$anchors,$partial)=BLSF_Discovery::rendered_links($many,$origin);
expect($partial && count($found)===2000,'limit rendered links per page');

expect(!BLSF_HTTP::public_ip('2002:7f00:1::1'), 'block IPv6 6to4 tunnel addresses');
expect(!BLSF_HTTP::public_ip('2001:0::1'), 'block IPv6 Teredo special addresses');
expect(!BLSF_HTTP::public_ip('192.88.99.1'), 'block deprecated 6to4 relay range');
expect(!BLSF_Discovery::crawlable('https://example.com/outside/','https://example.com/blog/'),'confine crawl to home subdirectory');
expect(BLSF_Discovery::crawlable('https://example.com/blog/page/','https://example.com/blog/'),'crawl within home subdirectory');

$old='https://example.com/old'; $new='https://example.com/new';
$count=0; $out=BLSF_Repair::replace_metadata($old,$old,$new,$count);
expect($count===1 && $out===$new,'repair a complete scalar metadata URL');
$raw='{"url":"https:\/\/example.com\/old","https://example.com/old":"key must stay", "other":"https://example.com/old-more", "html":"<a href=\"https://example.com/old\">x</a>"}';
$count=0; $out=BLSF_Repair::replace_metadata($raw,$old,$new,$count); $decoded=json_decode($out,true);
expect($count===2 && $decoded['url']===$new,'repair escaped Elementor-style JSON URLs');
expect(isset($decoded[$old]) && $decoded['other']===$old.'-more','preserve JSON keys and URL prefixes');
expect(str_contains($decoded['html'],'href="'.$new.'"'),'repair exact HTML attributes in JSON values');
$raw=serialize(array('url'=>$old,'nested'=>array('html'=>'<a href="'.$old.'">x</a>','number'=>42)));
$count=0; $out=BLSF_Repair::replace_metadata($raw,$old,$new,$count); $decoded=unserialize($out,array('allowed_classes'=>false));
expect($count===2 && $decoded['url']===$new && $decoded['nested']['number']===42,'repair serialized arrays with valid string lengths');
$raw=serialize(array('url'=>$old,'object'=>(object)array('url'=>$old)));
$count=0; $out=BLSF_Repair::replace_metadata($raw,$old,$new,$count);
expect($count===0 && $out===$raw,'refuse serialized objects');
$ref=$old; $raw=serialize(array('url'=>&$ref,'again'=>&$ref));
$count=0; $out=BLSF_Repair::replace_metadata($raw,$old,$new,$count);
expect($count===0 && $out===$raw,'refuse serialized references');
$raw='{"broken": <a href="'.$old.'">'; $count=0;
expect(BLSF_Repair::replace_metadata($raw,$old,$new,$count)===$raw && $count===0,'leave malformed JSON untouched');

$broken='https://example.com/services/web-design-old/';
$matching='https://example.com/services/web-design/';
$unrelated='https://example.com/services/roof-repair/';
$score=BLSF_Matcher::score($broken,$matching,'Web Design Services','Our web design services include website design and development.');
expect($score!==null && $score['score']>=60,'rank relevant URL with title and content evidence');
expect(BLSF_Matcher::score($broken,'https://example.com/','Home','Welcome')===null,'never suggest homepage');
expect(BLSF_Matcher::score($broken,'https://example.com/roof-repair/','Roof Repair','Roofing')===null,'reject unrelated URL tokens');
$weak=BLSF_Matcher::score($broken,$matching,'','');
expect($weak!==null && $weak['score']<60,'cap URL-only confidence without title evidence');
