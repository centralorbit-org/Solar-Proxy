<?php
/**
 * Crimson Proxy — single-file PHP web proxy
 *
 * Features:
 *  - cURL-based fetching with gzip, redirects, custom UA
 *  - Forwards GET / POST (incl. multipart) + cookies (per-origin jar)
 *  - Strips X-Frame-Options / CSP / frame-ancestors so it renders in iframe
 *  - Rewrites href, src, action, srcset, url(...) in CSS, and <meta refresh>
 *  - Rewrites Location: redirects through the proxy
 *  - Streams binary content (images, video, fonts) transparently
 *
 * Drop this file next to index.html on any PHP 7.4+ server with cURL.
 */

@set_time_limit(60);
@ini_set('default_socket_timeout', 30);
ini_set('display_errors', 0);

// ---------- Config ----------
const PROXY_SCRIPT = 'proxy.php';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
$COOKIE_DIR = sys_get_temp_dir() . '/crimson_proxy_cookies';
if (!is_dir($COOKIE_DIR)) @mkdir($COOKIE_DIR, 0700, true);

// ---------- Input ----------
$target = isset($_GET['url']) ? $_GET['url'] : '';
if ($target === '') { http_response_code(400); exit('Missing ?url='); }
// Allow bare domains
if (!preg_match('~^https?://~i', $target)) $target = 'https://' . ltrim($target, '/');

$parts = parse_url($target);
if (!$parts || empty($parts['host'])) { http_response_code(400); exit('Bad URL'); }
$origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

// Per-host cookie jar
$jar = $COOKIE_DIR . '/' . md5($parts['host']) . '.txt';

// ---------- Build request ----------
$ch = curl_init();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Forward request headers (whitelist)
$fwd = [];
$headersIn = function_exists('getallheaders') ? getallheaders() : [];
$allow = ['accept','accept-language','content-type','cache-control','pragma','range'];
foreach ($headersIn as $k => $v) {
    if (in_array(strtolower($k), $allow, true)) $fwd[] = "$k: $v";
}
$fwd[] = 'Accept-Encoding: gzip, deflate';
$fwd[] = 'Referer: ' . $origin . '/';
$fwd[] = 'Origin: ' . $origin;

curl_setopt_array($ch, [
    CURLOPT_URL            => $target,
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => $fwd,
    CURLOPT_USERAGENT      => UA,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_FOLLOWLOCATION => false, // we rewrite Location ourselves
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
    CURLOPT_ENCODING       => '',
    CURLOPT_TIMEOUT        => 45,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_COOKIEJAR      => $jar,
    CURLOPT_COOKIEFILE     => $jar,
]);

// Body forwarding
if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH' || $method === 'DELETE') {
    if (!empty($_FILES) || (isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'multipart/form-data') === 0)) {
        $post = [];
        foreach ($_POST as $k => $v) $post[$k] = $v;
        foreach ($_FILES as $k => $f) {
            if (is_uploaded_file($f['tmp_name'])) {
                $post[$k] = new CURLFile($f['tmp_name'], $f['type'], $f['name']);
            }
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    } else {
        $raw = file_get_contents('php://input');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw !== '' ? $raw : http_build_query($_POST));
    }
}

// ---------- Execute ----------
$response = curl_exec($ch);
if ($response === false) {
    $err = curl_error($ch);
    curl_close($ch);
    http_response_code(502);
    header('Content-Type: text/html; charset=utf-8');
    exit("<div style='font-family:monospace;background:#000;color:#ef2b3b;padding:24px'>Proxy error: " . htmlspecialchars($err) . "</div>");
}
$status      = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
$finalUrl    = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
curl_close($ch);

$rawHeaders = substr($response, 0, $headerSize);
$body       = substr($response, $headerSize);

// ---------- URL helpers ----------
function proxify($url, $base) {
    $url = trim($url);
    if ($url === '' || $url[0] === '#') return $url;
    if (preg_match('~^(data:|javascript:|mailto:|tel:|blob:|about:)~i', $url)) return $url;
    $abs = absolutize($url, $base);
    if (!$abs) return $url;
    return PROXY_SCRIPT . '?url=' . urlencode($abs);
}
function absolutize($rel, $base) {
    if (parse_url($rel, PHP_URL_SCHEME)) return $rel;
    $bp = parse_url($base);
    if (!$bp || empty($bp['host'])) return false;
    $scheme = $bp['scheme'] ?? 'https';
    $host   = $bp['host'];
    $port   = isset($bp['port']) ? ':' . $bp['port'] : '';
    if (strpos($rel, '//') === 0) return $scheme . ':' . $rel;
    if ($rel[0] === '/') return $scheme . '://' . $host . $port . $rel;
    $path = $bp['path'] ?? '/';
    $path = substr($path, 0, strrpos($path, '/') + 1);
    if ($path === '') $path = '/';
    // Resolve ../ and ./
    $full = $scheme . '://' . $host . $port . $path . $rel;
    $u = parse_url($full);
    $segs = [];
    foreach (explode('/', $u['path']) as $s) {
        if ($s === '' || $s === '.') continue;
        if ($s === '..') array_pop($segs);
        else $segs[] = $s;
    }
    $resolved = $scheme . '://' . $host . $port . '/' . implode('/', $segs);
    if (!empty($u['query'])) $resolved .= '?' . $u['query'];
    if (!empty($u['fragment'])) $resolved .= '#' . $u['fragment'];
    return $resolved;
}

// ---------- Pass through response headers ----------
$lastHeaderBlock = '';
foreach (preg_split("/\r\n\r\n/", trim($rawHeaders)) as $block) {
    if (stripos($block, 'HTTP/') === 0) $lastHeaderBlock = $block;
}
$passthrough = ['content-type','content-disposition','content-language','cache-control','expires','last-modified','etag','pragma','date'];
foreach (explode("\r\n", $lastHeaderBlock) as $line) {
    if (stripos($line, 'HTTP/') === 0) continue;
    $pos = strpos($line, ':');
    if ($pos === false) continue;
    $name = strtolower(trim(substr($line, 0, $pos)));
    $val  = trim(substr($line, $pos + 1));
    // Strip framing / security headers that block embedding
    if (in_array($name, ['x-frame-options','content-security-policy','content-security-policy-report-only','strict-transport-security','x-content-security-policy','x-webkit-csp','permissions-policy','cross-origin-opener-policy','cross-origin-embedder-policy','cross-origin-resource-policy'], true)) continue;
    // Rewrite Location
    if ($name === 'location') {
        $abs = absolutize($val, $finalUrl);
        header('Location: ' . PROXY_SCRIPT . '?url=' . urlencode($abs), true, $status);
        exit;
    }
    if (in_array($name, $passthrough, true)) header($line, false);
}
http_response_code($status);

// ---------- Body rewriting ----------
$ct = strtolower($contentType);

// HTML
if (strpos($ct, 'text/html') !== false) {
    $body = rewriteHtml($body, $finalUrl);
    echo $body;
    exit;
}
// CSS
if (strpos($ct, 'text/css') !== false) {
    echo rewriteCss($body, $finalUrl);
    exit;
}
// Everything else (JS, images, fonts, video, json) — pass through binary-safe
echo $body;
exit;

// ---------- Rewriters ----------
function rewriteCss($css, $base) {
    return preg_replace_callback('~url\(\s*([\'"]?)([^\'")]+)\1\s*\)~i', function($m) use ($base) {
        return 'url(' . $m[1] . proxify($m[2], $base) . $m[1] . ')';
    }, $css);
}

function rewriteHtml($html, $base) {
    // <base href> — capture, then strip
    if (preg_match('~<base[^>]+href=[\'"]([^\'"]+)[\'"]~i', $html, $bm)) {
        $base = absolutize($bm[1], $base) ?: $base;
    }
    $html = preg_replace('~<base[^>]*>~i', '', $html);

    $attrs = ['href','src','action','poster','data-src','data-href','formaction'];
    foreach ($attrs as $a) {
        $html = preg_replace_callback(
            '~(\s' . $a . '\s*=\s*)([\'"])(.*?)\2~i',
            function($m) use ($base) { return $m[1] . $m[2] . proxify($m[3], $base) . $m[2]; },
            $html
        );
    }

    // srcset
    $html = preg_replace_callback('~(\ssrcset\s*=\s*)([\'"])(.*?)\2~i', function($m) use ($base) {
        $parts = array_map('trim', explode(',', $m[3]));
        $out = [];
        foreach ($parts as $p) {
            $bits = preg_split('/\s+/', $p, 2);
            $u = proxify($bits[0], $base);
            $out[] = isset($bits[1]) ? "$u {$bits[1]}" : $u;
        }
        return $m[1] . $m[2] . implode(', ', $out) . $m[2];
    }, $html);

    // <meta http-equiv="refresh" content="0;url=...">
    $html = preg_replace_callback('~(<meta[^>]+http-equiv\s*=\s*[\'"]refresh[\'"][^>]+content\s*=\s*[\'"][^\'"]*url=)([^\'"]+)([\'"][^>]*>)~i',
        function($m) use ($base) { return $m[1] . proxify($m[2], $base) . $m[3]; }, $html);

    // inline <style>
    $html = preg_replace_callback('~(<style[^>]*>)(.*?)(</style>)~is',
        function($m) use ($base) { return $m[1] . rewriteCss($m[2], $base) . $m[3]; }, $html);

    // Inject a shim so JS-built URLs, form submissions and window.open keep going through the proxy
    $shim = '<script>(function(){try{
        var P="' . PROXY_SCRIPT . '?url=";
        var base="' . addslashes($base) . '";
        function abs(u){try{return new URL(u,base).href}catch(e){return u}}
        function unwrap(u){if(typeof u!=="string")return u;var i=u.indexOf(P);if(i!==-1){try{return decodeURIComponent(u.substring(i+P.length).split("&")[0])}catch(_){}}return u}
        function wrap(u){if(typeof u!=="string")return u;if(/^(data:|blob:|javascript:|mailto:|tel:|about:|#)/i.test(u))return u;if(u.indexOf(P)===0)return u;return P+encodeURIComponent(abs(unwrap(u)))}
        // XHR
        var _open=XMLHttpRequest.prototype.open;
        XMLHttpRequest.prototype.open=function(m,u){if(typeof u==="string")u=wrap(u);return _open.apply(this,[m,u].concat([].slice.call(arguments,2)))};
        // fetch
        var _fetch=window.fetch;
        if(_fetch){window.fetch=function(i,init){if(typeof i==="string")i=wrap(i);return _fetch.call(this,i,init)}}
        // window.open → keep in same frame
        window.open=function(u){try{location.href=wrap(u||"about:blank")}catch(_){}return window};
        // Form submissions — GET forms strip query when action already has ?url=, so build it ourselves
        document.addEventListener("submit",function(e){
          var f=e.target; if(!f||f.tagName!=="FORM")return;
          var action=unwrap(f.getAttribute("action")||location.href);
          action=abs(action);
          var method=(f.method||"get").toLowerCase();
          if(method==="get"){
            e.preventDefault();
            var data=new FormData(f);
            var qs=new URLSearchParams();
            data.forEach(function(v,k){qs.append(k,v)});
            var hash=""; var h=action.indexOf("#"); if(h!==-1){hash=action.substring(h);action=action.substring(0,h)}
            var target=action+(action.indexOf("?")>-1?"&":"?")+qs.toString()+hash;
            window.location.href=P+encodeURIComponent(target);
          }else{
            f.setAttribute("action",P+encodeURIComponent(action));
          }
        },true);
        // Click guard — neutralize target=_blank / _top / _parent so we stay in the same frame
        document.addEventListener("click",function(e){
          var a=e.target&&e.target.closest&&e.target.closest("a[target]");
          if(a&&/^(_blank|_top|_parent)$/i.test(a.getAttribute("target"))) a.setAttribute("target","_self");
        },true);
        // history.pushState/replaceState rewriting (so SPA navigations still resolve through proxy on reload)
        ["pushState","replaceState"].forEach(function(fn){
          var orig=history[fn];
          history[fn]=function(s,t,u){if(typeof u==="string"&&u){try{u=P+encodeURIComponent(abs(unwrap(u)))}catch(_){}}return orig.call(this,s,t,u)};
        });
    }catch(e){}})();</script>';
    // Force everything to stay in our top frame
    $shim = '<base target="_self">' . $shim;
    if (stripos($html, '</head>') !== false) {
        $html = preg_replace('~</head>~i', $shim . '</head>', $html, 1);
    } else {
        $html = $shim . $html;
    }
    return $html;
}
