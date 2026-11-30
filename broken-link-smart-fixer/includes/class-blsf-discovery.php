<?php
if (!defined('ABSPATH')) { exit; }

/** Discover relative URLs in HTML without running shortcodes or scripts. */
final class BLSF_Discovery {
    public static function relative_links($content, $base) {
        if (!class_exists('WP_HTML_Tag_Processor') || !$base) { return array(); }
        $processor=new WP_HTML_Tag_Processor($content); $links=array();
        while ($processor->next_tag()) {
            foreach (array('href','src') as $attribute) {
                $value=$processor->get_attribute($attribute);
                if (!is_string($value)) { continue; }
                $value=trim($value);
                if ($value==='' || $value[0]==='#' || preg_match('~^[a-z][a-z0-9+.-]*:~i',$value)) { continue; }
                $absolute=WP_Http::make_absolute_url($value,$base);
                $absolute=esc_url_raw($absolute,array('http','https'));
                if ($absolute && preg_match('~^https?://~i',$absolute)) { $links[$absolute]=($links[$absolute] ?? 0)+1; }
            }
        }
        return $links;
    }
    /** Conservative navigation policy: no query strings, authenticated endpoints or side-effect paths. */
    public static function crawlable($url,$origin) {
        if (strlen($url)>2048 || preg_match('/[\x00-\x20\x7f\\\\]/',$url)) { return false; }
        $a=wp_parse_url($url); $b=wp_parse_url($origin);
        if (!$a || !$b || empty($a['scheme']) || empty($a['host']) || empty($b['scheme']) || empty($b['host']) || isset($a['user']) || isset($a['pass']) || isset($a['query'])) { return false; }
        $as=strtolower($a['scheme']); $bs=strtolower($b['scheme']);
        $ap=$a['port'] ?? ($as==='https'?443:80); $bp=$b['port'] ?? ($bs==='https'?443:80);
        if (!in_array($as,array('http','https'),true) || $as!==$bs || strcasecmp($a['host'],$b['host'])!==0 || $ap!=$bp) { return false; }
        $path=rawurldecode(rawurldecode($a['path'] ?? '/'));
        $home_path=rtrim(rawurldecode(rawurldecode($b['path'] ?? '/')),'/');
        if ($home_path!=='' && $path!==$home_path && !str_starts_with($path,$home_path.'/')) { return false; }
        if (str_contains($path,'\\') || str_contains($path,'..') || preg_match('~/(?:wp-admin|wp-login\.php|wp-json|xmlrpc\.php|logout|log-out|cart|checkout|my-account)(?:/|$)~i',$path)) { return false; }
        if (preg_match('~\.(?:pdf|zip|gz|jpe?g|png|gif|webp|svg|mp[34]|css|js|xml|json|docx?|xlsx?)$~i',$path)) { return false; }
        return true;
    }
    /** Returns all HTTP destinations and navigational anchors from rendered HTML. */
    public static function rendered_links($content,$base) {
        $links=array(); $anchors=array(); $truncated=false;
        if (!class_exists('WP_HTML_Tag_Processor')) { return array($links,$anchors,$truncated); }
        $p=new WP_HTML_Tag_Processor($content);
        // The first base href affects relative links but never widens the crawl origin.
        if ($p->next_tag('base')) {
            $href=$p->get_attribute('href');
            if (is_string($href) && $href!=='') { $candidate=WP_Http::make_absolute_url($href,$base); if (preg_match('~^https?://~i',$candidate)) { $base=$candidate; } }
        }
        $p=new WP_HTML_Tag_Processor($content);
        while ($p->next_tag()) {
            $tag=$p->get_tag();
            foreach (array('href','src') as $attribute) {
                $value=$p->get_attribute($attribute); if (!is_string($value)) { continue; } $value=trim($value);
                if ($value==='' || $value[0]==='#' || (preg_match('~^[a-z][a-z0-9+.-]*:~i',$value) && !preg_match('~^https?://~i',$value))) { continue; }
                $url=WP_Http::make_absolute_url($value,$base); $url=esc_url_raw($url,array('http','https'));
                if (!$url || !preg_match('~^https?://~i',$url)) { continue; }
                $links[$url]=($links[$url] ?? 0)+1;
                if ($tag==='A' && $attribute==='href') { $anchors[$url]=true; }
                if (count($links)>=2000) { $truncated=true; break 2; }
            }
        }
        return array($links,array_keys($anchors),$truncated);
    }

}
