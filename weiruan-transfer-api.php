<?php
/** Plugin Name: 威软临时文件传输 API
 * Description: 临时文件传输后端：上传得取件码，到期自动删除。
 * Version: 1.0.1
 * Author: 威软科技 */
if (!defined('ABSPATH')) exit;
function wrt_dir() { $u = wp_upload_dir(); $d = $u['basedir'] . '/wr-transfer'; if (!is_dir($d)) { wp_mkdir_p($d); file_put_contents($d . '/index.html', ''); file_put_contents($d . '/.htaccess', "Deny from all\n"); } return $d; }
function wrt_cleanup() { foreach (glob(wrt_dir() . '/*.json') ?: [] as $j) { $m = json_decode(file_get_contents($j), true); if (!$m || time() > ($m['exp'] ?? 0)) { @unlink($j); if (!empty($m['file'])) @unlink(wrt_dir() . '/' . basename($m['file'])); } } }

function wrt_meta_path($code) { return wrt_dir() . '/' . hash('sha256', 'wrt:' . $code) . '.json'; }
function wrt_fail_limited() { $k='wrt_fail_'.md5($_SERVER['REMOTE_ADDR']??'x'); return (int)get_transient($k) >= 30; }
function wrt_fail_hit() { $k='wrt_fail_'.md5($_SERVER['REMOTE_ADDR']??'x'); set_transient($k,(int)get_transient($k)+1,10*MINUTE_IN_SECONDS); }
function wrt_total_bytes() { $t=0; foreach (glob(wrt_dir().'/*.bin')?:[] as $f) $t+=filesize($f); return $t; }
add_action('rest_api_init', function () {
    register_rest_route('wr-transfer/v1', '/upload', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function ($req) {
        wrt_cleanup();
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
        $k = 'wrt_rl_' . md5($ip); $n = (int) get_transient($k);
        if ($n >= 20) return new WP_Error('rate', '上传太频繁，稍后再试', ['status' => 429]);
        set_transient($k, $n + 1, HOUR_IN_SECONDS);
        $files = $req->get_file_params();
        if (empty($files['file'])) return new WP_Error('nofile', '没有文件', ['status' => 400]);
        $f = $files['file'];
        if ($f['error'] !== UPLOAD_ERR_OK) return new WP_Error('up', '上传失败', ['status' => 400]);
        if ($f['size'] > 100 * 1024 * 1024) return new WP_Error('big', '文件不能超过 100MB', ['status' => 413]);
        if (wrt_total_bytes() + $f['size'] > 2 * 1024 * 1024 * 1024) return new WP_Error('full', '临时空间已满，稍后再试', ['status' => 507]);
        $hours = min(168, max(1, (int) $req->get_param('hours') ?: 24));
        do { $code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6)); } while (file_exists(wrt_meta_path($code)));
        // Never keep the uploader's extension: uploads dir is web-accessible and
        // .htaccess does not protect it on nginx, so a .php upload must not be executable.
        $stored = bin2hex(random_bytes(16)) . '.bin';
        if (!move_uploaded_file($f['tmp_name'], wrt_dir() . '/' . $stored)) return new WP_Error('mv', '保存失败', ['status' => 500]);
        $meta = ['name' => sanitize_file_name($f['name']), 'file' => $stored, 'size' => $f['size'], 'exp' => time() + $hours * 3600];
        file_put_contents(wrt_meta_path($code), wp_json_encode($meta));
        return ['code' => $code, 'name' => $meta['name'], 'size' => $meta['size'], 'exp' => $meta['exp']];
    }]);
    register_rest_route('wr-transfer/v1', '/info', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function ($req) {
        wrt_cleanup();
        if (wrt_fail_limited()) return new WP_Error('rate', '尝试太频繁，稍后再试', ['status' => 429]);
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $req->get_param('code') ?? ''));
        $j = wrt_meta_path($code);
        if (!$code || !file_exists($j)) { wrt_fail_hit(); return new WP_Error('nf', '取件码不存在或已过期', ['status' => 404]); }
        $m = json_decode(file_get_contents($j), true);
        return ['code' => $code, 'name' => $m['name'], 'size' => $m['size'], 'exp' => $m['exp']];
    }]);
    register_rest_route('wr-transfer/v1', '/download', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function ($req) {
        wrt_cleanup();
        if (wrt_fail_limited()) { status_header(429); echo '尝试太频繁，稍后再试'; exit; }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $req->get_param('code') ?? ''));
        $j = wrt_meta_path($code);
        if (!$code || !file_exists($j)) { wrt_fail_hit(); status_header(404); echo '取件码不存在或已过期'; exit; }
        $m = json_decode(file_get_contents($j), true);
        $path = wrt_dir() . '/' . basename($m['file'] ?? '');
        if (!file_exists($path)) { status_header(404); echo '文件已过期'; exit; }
        header('Content-Type: application/octet-stream'); header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . rawurlencode($m['name']) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path); exit;
    }]);
});
add_action('template_redirect', function () {
    $wrt_path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/'); if ($wrt_path !== '/transfer' && $wrt_path !== '/index.php/transfer') return;
    status_header(200); header('Content-Type: text/html; charset=utf-8');
    $home = esc_url(home_url('/')); $tools = esc_url(home_url('/index.php/tools/'));
    echo <<<HTML
<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>临时文件传输 - WeiRuan Technology</title>
<style>body{margin:0;font-family:-apple-system,"PingFang SC",sans-serif;background:linear-gradient(160deg,#eaf3ff,#f7fbff);color:#12233d;min-height:100vh}
.wrap{max-width:560px;margin:0 auto;padding:18px}nav{display:flex;align-items:center;gap:8px;margin-bottom:16px}nav a{color:#5b7aa6;text-decoration:none;font-size:13px}
.logo{width:32px;height:32px;border-radius:8px;background:#e63946;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800}
.card{background:#fff;border-radius:16px;padding:22px;box-shadow:0 8px 24px rgba(10,42,94,.08);margin-bottom:14px}
h1{font-size:20px;text-align:center;margin:0}.sub{text-align:center;color:#5b7aa6;font-size:12px;margin:6px 0 16px}
.drop{border:2px dashed #b9d2f5;border-radius:12px;padding:28px;text-align:center;color:#5b7aa6;cursor:pointer}
button{width:100%;border:0;background:linear-gradient(90deg,#2563eb,#7c3aed);color:#fff;padding:13px;border-radius:10px;font-weight:700;font-size:15px;cursor:pointer;margin-top:12px}
input,select{width:100%;box-sizing:border-box;border:1px solid #dbe7fa;border-radius:10px;padding:12px;margin-top:8px;font-size:15px}
.msg{text-align:center;font-size:14px;margin-top:12px;word-break:break-all}.code{font-size:30px;font-weight:800;letter-spacing:4px;color:#2563eb}
</style></head><body><div class="wrap">
<nav><div class="logo">G</div><b>WeiRuan Technology</b><span style="margin-left:auto"><a href="$home">首页</a> · <a href="$tools">工具门户</a></span></nav>
<div class="card"><h1>📦 临时文件传输</h1><p class="sub">上传得取件码，对方凭码下载 · 到期自动删除 · 单文件≤100MB</p>
<div class="drop" id="drop">点这里选择文件，或拖进来<input type="file" id="file" hidden></div>
<select id="hours"><option value="1">保存 1 小时</option><option value="24" selected>保存 24 小时</option><option value="72">保存 3 天</option><option value="168">保存 7 天</option></select>
<button id="up">上传</button><p class="msg" id="msg"></p></div>
<div class="card"><h1>取件</h1><input id="code" placeholder="输入 6 位取件码" style="text-transform:uppercase"><button id="get">下载文件</button><p class="msg" id="msg2"></p></div>
</div><script>
const api='/?rest_route=/wr-transfer/v1/';
let f=null;const drop=document.getElementById('drop'),fi=document.getElementById('file');
drop.onclick=()=>fi.click();fi.onchange=()=>{f=fi.files[0];drop.textContent=f?f.name+' ('+(f.size/1048576).toFixed(1)+' MB)':'点这里选择文件';};
drop.ondragover=e=>e.preventDefault();drop.ondrop=e=>{e.preventDefault();f=e.dataTransfer.files[0];drop.textContent=f.name;};
document.getElementById('up').onclick=async()=>{const m=document.getElementById('msg');
 if(!f){m.textContent='先选文件';return;} m.textContent='上传中…';
 const fd=new FormData();fd.append('file',f);fd.append('hours',document.getElementById('hours').value);
 try{const r=await fetch(api+'upload',{method:'POST',body:fd});const d=await r.json();
  m.innerHTML=r.ok?'取件码<div class="code">'+d.code+'</div>把码发给对方即可，到期自动删除':(d.message||'上传失败');}
 catch(e){m.textContent='上传失败，稍后再试';}};
document.getElementById('get').onclick=async()=>{const c=document.getElementById('code').value.trim().toUpperCase(),m=document.getElementById('msg2');
 if(!c){m.textContent='输入取件码';return;}
 const r=await fetch(api+'info&code='+c);const d=await r.json();
 if(!r.ok){m.textContent=d.message||'取件码不存在或已过期';return;}
 m.textContent='正在下载 '+d.name;location.href=api+'download&code='+c;};
</script></body></html>
HTML;
    exit;
});
