<?php
if (!defined('ABSPATH')) { exit; }

/** Edit complete HTML attribute values with WordPress's HTML parser. */
final class BLSF_Repair {
    public static function replace_attributes($content,$original,$replacement,&$count) {
        $count=0;
        if (!class_exists('WP_HTML_Tag_Processor')) { return $content; }
        $processor=new WP_HTML_Tag_Processor($content);
        while ($processor->next_tag()) {
            foreach (array('href','src') as $attribute) {
                if ($processor->get_attribute($attribute) === $original && $processor->set_attribute($attribute,$replacement)) { $count++; }
            }
        }
        return $processor->get_updated_html();
    }
    /** Replace only complete URL values in scalar/array metadata and validated JSON.
     * Reject objects and references rather than instantiating or rewriting them.
     */
    public static function replace_metadata($raw,$original,$replacement,&$count) {
        $count=0;
        if (!is_string($raw) || strlen($raw)>5242880) { return $raw; }
        if (is_serialized($raw)) {
            $data=@unserialize($raw,array('allowed_classes'=>false));
            if (!self::safe_tree($data,0)) { return $raw; }
            $changed=self::walk($data,$original,$replacement,$count,0);
            return $count ? serialize($changed) : $raw;
        }
        return self::replace_value($raw,$original,$replacement,$count,0);
    }
    private static function safe_tree($value,$depth) {
        if ($depth>32 || is_object($value) || is_resource($value)) { return false; }
        if (is_array($value)) {
            foreach ($value as $key=>$item) {
                if (ReflectionReference::fromArrayElement($value,$key) !== null || !self::safe_tree($item,$depth+1)) { return false; }
            }
        }
        return true;
    }
    private static function walk($value,$original,$replacement,&$count,$depth) {
        if ($depth>32) { return $value; }
        if (is_array($value)) { foreach ($value as $key=>$item) { $value[$key]=self::walk($item,$original,$replacement,$count,$depth+1); } return $value; }
        return is_string($value) ? self::replace_value($value,$original,$replacement,$count,$depth) : $value;
    }
    private static function replace_value($value,$original,$replacement,&$count,$depth) {
        if ($value===$original) { $count++; return $replacement; }
        if ($depth>32) { return $value; }
        $trimmed=ltrim($value);
        if ($trimmed!=='' && ($trimmed[0]==='{' || $trimmed[0]==='[')) {
            json_decode($value);
            if (json_last_error()===JSON_ERROR_NONE) {
                $matched=preg_match_all('~"(?:\\\\.|[^"\\\\])*"~s',$value,$matches,PREG_OFFSET_CAPTURE);
                if ($matched===false || $matched>50000) { return $value; }
                $result=$value; $added=0;
                foreach (array_reverse($matches[0]) as $entry) {
                    list($token,$offset)=$entry; $next=$offset+strlen($token);
                    while ($next<strlen($value) && strpos(" \t\r\n",$value[$next])!==false) { $next++; }
                    if ($next<strlen($value) && $value[$next]===':') { continue; }
                    $decoded=json_decode($token); if (!is_string($decoded)) { continue; }
                    $local=0; $new=self::replace_value($decoded,$original,$replacement,$local,$depth+1);
                    if (!$local) { continue; }
                    $encoded=json_encode($new,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if ($encoded===false) { continue; }
                    $result=substr_replace($result,$encoded,$offset,strlen($token)); $added+=$local;
                }
                json_decode($result); if (json_last_error()!==JSON_ERROR_NONE) { return $value; }
                $count+=$added; return $result;
            }
            return $value; // Never rewrite malformed JSON as HTML.
        }
        $local=0; $result=self::replace_attributes($value,$original,$replacement,$local); $count+=$local; return $result;
    }

}
