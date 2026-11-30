<?php
if (!defined('ABSPATH')) { exit; }

/** Conservative, explainable lexical evidence for an administrator-reviewed suggestion. */
final class BLSF_Matcher {
    public static function words($text) {
        $text=rawurldecode(strtolower(substr((string)$text,0,20000)));
        $parts=preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        $stop=array('the','and','for','www','http','https','old','new','legacy','archive','page','html','php');
        return array_values(array_unique(array_filter($parts,function($word) use ($stop) { return strlen($word)>2 && !in_array($word,$stop,true); })));
    }
    private static function overlap($needles,$haystack) {
        return $needles ? count(array_intersect($needles,$haystack))/count($needles) : 0.0;
    }
    public static function url_score($broken,$candidate) {
        $path=(string)wp_parse_url($broken,PHP_URL_PATH); $other=(string)wp_parse_url($candidate,PHP_URL_PATH);
        if (!$path || !$other || $other==='/' || rtrim($path,'/')==='') { return 0; }
        $old=self::words($path); $new=self::words($other); if (!$old || !$new || !array_intersect($old,$new)) { return 0; }
        $old_slug=substr(implode('-',self::words(basename(rtrim($path,'/')))),0,256);
        $new_slug=substr(implode('-',self::words(basename(rtrim($other,'/')))),0,256);
        $similarity=0; if ($old_slug && $new_slug) { similar_text($old_slug,$new_slug,$similarity); }
        $coverage=self::overlap($old,$new); $precision=self::overlap($new,$old);
        return (int)round(100*(0.4*$coverage+0.2*$precision+0.4*$similarity/100));
    }
    public static function score($broken,$candidate,$title='',$content='') {
        $url=self::url_score($broken,$candidate); if ($url<35) { return null; }
        $path=(string)wp_parse_url($broken,PHP_URL_PATH); $keywords=self::words($path);
        $title_words=self::words($title); $title_match=self::overlap($keywords,$title_words);
        $body_match=self::overlap($keywords,self::words(substr($content,0,20000)));
        $has_evidence=trim($title)!=='';
        // A verified URL alone cannot establish page relevance.
        $score=$has_evidence ? (int)round($url*0.65+$title_match*25+$body_match*10) : min(59,(int)round($url*0.65));
        if ($has_evidence && $title_match===0.0) { $score=min($score,59); }
        if ($score<40) { return null; }
        return array('url'=>$candidate,'score'=>$score,'level'=>$score>=85?'High':($score>=60?'Medium':'Low'),'title_evidence'=>$has_evidence);
    }
    /** Restrict automatic edits to an unambiguous old/legacy suffix removal on the same origin. */
    public static function automatic_match($original,$candidate,$score,$threshold) {
        if (!$candidate || empty($candidate['title_evidence']) || (int)$score < max(85,(int)$threshold)) { return false; }
        $a=wp_parse_url($original); $b=wp_parse_url($candidate['url']);
        if (!$a || !$b || empty($a['scheme']) || empty($b['scheme']) || empty($a['host']) || empty($b['host']) || isset($a['query']) || isset($b['query']) || isset($a['fragment']) || isset($b['fragment'])) { return false; }
        $scheme=strtolower($a['scheme']);
        if ($scheme!==strtolower($b['scheme']) || strcasecmp($a['host'],$b['host'])!==0 || ($a['port'] ?? ($scheme==='https'?443:80)) != ($b['port'] ?? ($scheme==='https'?443:80))) { return false; }
        $old=rtrim($a['path'] ?? '', '/'); $new=rtrim($b['path'] ?? '', '/');
        $stripped=preg_replace('/(?:-old|-legacy|-deprecated|_old)$/i','',$old);
        return $old!==$stripped && $stripped!=='' && $stripped===$new;
    }

}
