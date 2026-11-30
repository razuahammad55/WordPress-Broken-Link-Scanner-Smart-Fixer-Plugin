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
}
