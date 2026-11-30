<?php
if (!defined('ABSPATH')) { exit; }

/** A fail-closed HTTP client: resolve, validate and pin every hop. */
final class BLSF_HTTP {
    public static function public_ip($ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) { return false; }
        $packed = @inet_pton($ip);
        if ($packed === false) { return false; }
        if (strlen($packed) === 16) {
            // Only global unicast; mapped IPv4 and local IPv6 are never allowed.
            if ((ord($packed[0]) & 0xe0) !== 0x20 || substr($packed,0,2) === "\x20\x02" || (substr($packed,0,2) === "\x20\x01" && (ord($packed[2]) & 0xfe) === 0) || substr($packed, 0, 4) === "\x20\x01\x0d\xb8") { return false; }
            return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }
        $n = unpack('N', $packed)[1];
        // Reject special ranges including carrier-grade NAT and benchmarking networks.
        foreach (array(array('0.0.0.0',8),array('10.0.0.0',8),array('100.64.0.0',10),array('127.0.0.0',8),array('169.254.0.0',16),array('172.16.0.0',12),array('192.0.0.0',24),array('192.0.2.0',24),array('192.88.99.0',24),array('192.168.0.0',16),array('198.18.0.0',15),array('198.51.100.0',24),array('203.0.113.0',24),array('224.0.0.0',4),array('240.0.0.0',4)) as $range) {
            $base=unpack('N',inet_pton($range[0]))[1]; $mask=(0xffffffff << (32-$range[1])) & 0xffffffff;
            if (($n & $mask) === ($base & $mask)) { return false; }
        }
        return true;
    }
    public static function resolve($url) {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) { return false; }
        $parts=wp_parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) { return false; }
        $scheme=strtolower($parts['scheme']); $host=strtolower(trim($parts['host'],'[]'));
        if (!in_array($scheme,array('http','https'),true) || $host==='localhost' || str_ends_with($host,'.localhost') || str_ends_with($host,'.local')) { return false; }
        $port=isset($parts['port']) ? (int)$parts['port'] : ($scheme==='https'?443:80);
        // Avoid exposing arbitrary services on otherwise public IPs.
        if (!in_array($port,array(80,443),true)) { return false; }
        if (filter_var($host,FILTER_VALIDATE_IP)) { $ips=array($host); }
        else {
            if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.?$/D',$host)) { return false; }
            // Noncanonical numeric addresses must not be interpreted differently by cURL.
            if (preg_match('/^(?:[0-9.]+|0x[0-9a-f]+)$/i',$host)) { return false; }
            $records=@dns_get_record($host,DNS_A | DNS_AAAA); $ips=array();
            foreach ((array)$records as $record) { if (!empty($record['ip'])) { $ips[]=$record['ip']; } if (!empty($record['ipv6'])) { $ips[]=$record['ipv6']; } }
        }
        if (!$ips) { return false; }
        foreach ($ips as $ip) { if (!self::public_ip($ip)) { return false; } }
        return array('host'=>$host,'port'=>$port,'ip'=>$ips[0]);
    }
    private static function request($url,$resolved,$timeout,$method) {
        if (!function_exists('curl_init') || !defined('CURLOPT_RESOLVE')) { return array('error'=>'Secure URL checking requires the PHP cURL extension.'); }
        $ch=curl_init($url); $headers=array(); $body=''; $too_large=false;
        $address=str_contains($resolved['ip'],':') ? '['.$resolved['ip'].']' : $resolved['ip'];
        $options=array(CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>$timeout,CURLOPT_PROXY=>'',CURLOPT_USERAGENT=>'WordPress Link Scanner/'.BLSF_VERSION,CURLOPT_NOBODY=>$method==='HEAD',CURLOPT_HEADERFUNCTION=>function($ch,$line) use (&$headers) { $pos=strpos($line,':'); if ($pos!==false) { $headers[strtolower(trim(substr($line,0,$pos)))]=trim(substr($line,$pos+1)); } return strlen($line); });
        if (!filter_var($resolved['host'],FILTER_VALIDATE_IP)) { $options[CURLOPT_RESOLVE]=array($resolved['host'].':'.$resolved['port'].':'.$address); }
        // Discard response bodies, including when a server ignores Range.
        if ($method==='GET') { $options[CURLOPT_RANGE]='0-0'; $options[CURLOPT_WRITEFUNCTION]=function($ch,$data) { return 0; }; }
        if ($method==='PAGE') { $options[CURLOPT_WRITEFUNCTION]=function($ch,$data) use (&$body,&$too_large) { if (strlen($body)+strlen($data)>1048576) { $too_large=true; return 0; } $body.=$data; return strlen($data); }; }
        curl_setopt_array($ch,$options); $ok=curl_exec($ch); $error=curl_error($ch); $errno=curl_errno($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($method==='GET' && $errno===CURLE_WRITE_ERROR && $code>0) { $ok=true; }
        if ($too_large) { return array('error'=>'Page exceeds the 1 MB download limit.'); }
        return $ok===false ? array('error'=>$error ?: 'HTTP request failed') : array('code'=>$code,'headers'=>$headers,'body'=>$body);
    }
    /** Fetch one public HTML page, validating and pinning each same-origin redirect. */
    public static function fetch_page($url,$origin,$timeout) {
        $seen=array(); $current=$url; $deadline=microtime(true)+20;
        for ($hop=0;$hop<=5;$hop++) {
            if (isset($seen[$current])) { return array('error'=>'Redirect loop.'); } $seen[$current]=true;
            if (!BLSF_Discovery::crawlable($current,$origin)) { return array('error'=>'Page or redirect is outside the permitted crawl scope.'); }
            $resolved=self::resolve($current); if (!$resolved) { return array('error'=>'Blocked unsafe, unresolvable or unsupported destination.'); }
            $remaining=(int)floor($deadline-microtime(true)); if ($remaining<1) { return array('error'=>'Overall page fetch time limit exceeded.'); }
            $response=self::request($current,$resolved,min($timeout,$remaining),'PAGE');
            if (isset($response['error'])) { return $response; }
            $code=$response['code'];
            if (in_array($code,array(301,302,303,307,308),true)) {
                $location=$response['headers']['location'] ?? '';
                if (!$location || $hop===5) { return array('error'=>'Missing redirect destination or redirect limit exceeded.'); }
                $current=WP_Http::make_absolute_url($location,$current); continue;
            }
            if ($code<200 || $code>=300) { return array('error'=>'HTTP '.$code,'code'=>$code); }
            $type=strtolower($response['headers']['content-type'] ?? '');
            if (strpos($type,'text/html')===false && strpos($type,'application/xhtml+xml')===false) { return array('error'=>'Response is not HTML.','code'=>$code); }
            return array('body'=>$response['body'],'url'=>$current,'code'=>$code);
        }
        return array('error'=>'Redirect limit exceeded.');
    }
    public static function classify($code,$redirected=false) {
        if (in_array((int)$code,array(404,410),true)) { return 'broken'; }
        if ($code>=200 && $code<300) { return $redirected ? 'redirect' : 'working'; }
        return 'error';
    }
    public static function check($url,$timeout,$retries) {
        $result=array('status'=>'error','code'=>0,'final_url'=>'','checked'=>current_time('mysql',true),'error'=>''); $current=$url; $seen=array(); $redirected=false; $deadline=microtime(true)+20;
        for ($hop=0;$hop<=5;$hop++) {
            if (isset($seen[$current])) { $result['error']='Redirect loop'; return $result; } $seen[$current]=true;
            $resolved=self::resolve($current); if (!$resolved) { $result['error']='Blocked unsafe, unresolvable or unsupported destination'; return $result; }
            for ($attempt=0;$attempt<=$retries;$attempt++) {
                $remaining=(int)floor($deadline-microtime(true));
                if ($remaining<1) { $result['error']='Overall HTTP check time limit exceeded'; return $result; }
                $response=self::request($current,$resolved,min($timeout,$remaining),'HEAD');
                if (isset($response['code']) && in_array($response['code'],array(405,501),true)) {
                    $remaining=(int)floor($deadline-microtime(true));
                    if ($remaining<1) { $result['error']='Overall HTTP check time limit exceeded'; return $result; }
                    $response=self::request($current,$resolved,min($timeout,$remaining),'GET');
                }
                if (isset($response['code']) && !in_array($response['code'],array(429,500,502,503,504),true)) { break; }
            }
            if (isset($response['error'])) { $result['error']=$response['error']; return $result; }
            $code=$response['code']; $result['code']=$code; $result['final_url']=$current;
            if (in_array($code,array(301,302,303,307,308),true)) {
                $location=$response['headers']['location'] ?? '';
                if (!$location || $hop===5) { $result['error']='Missing redirect destination or redirect limit exceeded'; return $result; }
                $current=WP_Http::make_absolute_url($location,$current); $redirected=true; continue;
            }
            $result['status']=self::classify($code,$redirected); return $result;
        }
        return $result;
    }
}
