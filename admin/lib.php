<?php
// Rüya Tabiri yönetim paneli: ortak yardımcılar (oturum, CSRF, sorgu, şablon).
// Hiç JavaScript yok; tüm çıktı h() ile kaçırılır, tüm sorgular hazırlanmış ifadedir.

function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_session_start()
{
    $dir = dirname(__DIR__) . '/logs/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    session_save_path($dir);
    session_name('ruya_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', '28800');
    session_start();
}

function admin_headers()
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}

function csrf_token()
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field()
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check()
{
    $ok = isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string) $_POST['csrf']);
    if (!$ok) {
        http_response_code(400);
        exit('Geçersiz istek (CSRF). Sayfayı yenileyip tekrar deneyin.');
    }
}

function flash($msg, $type = 'ok')
{
    $_SESSION['flash'] = [$msg, $type];
}

function redirect($url)
{
    header('Location: ' . $url);
    exit;
}

// Hazırlanmış sorgu: SELECT için satır dizisi, diğerleri için affected_rows döner. Hata: null
function db($sql, $types = '', ...$params)
{
    global $conn;
    $st = $conn->prepare($sql);
    if (!$st) {
        error_log('admin sql hazirlama: ' . $conn->error);
        return null;
    }
    if ($types !== '') {
        $st->bind_param($types, ...$params);
    }
    if (!$st->execute()) {
        error_log('admin sql calistirma: ' . $st->error);
        return null;
    }
    $res = $st->get_result();
    if ($res instanceof mysqli_result) {
        return $res->fetch_all(MYSQLI_ASSOC);
    }
    return $st->affected_rows;
}

function db_one($sql, $types = '', ...$params)
{
    $rows = db($sql, $types, ...$params);
    return $rows ? $rows[0] : null;
}

function admin_log($action, $detail = '')
{
    db('INSERT INTO admin_log (action, detail, ip) VALUES (?, ?, ?)', 'sss', $action, mb_substr($detail, 0, 500), $_SERVER['REMOTE_ADDR'] ?? '');
}

// Veritabanı UTC tutar, panel Türkiye saatiyle gösterir
function tr_time($utc)
{
    if (!$utc) {
        return '-';
    }
    try {
        $d = new DateTime($utc, new DateTimeZone('UTC'));
        $d->setTimezone(new DateTimeZone('Europe/Istanbul'));
        return $d->format('d.m.Y H:i');
    } catch (Exception $e) {
        return (string) $utc;
    }
}

function short($s, $n = 60)
{
    $s = (string) $s;
    return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
}

// "3 saat önce" biçimi (veritabanı UTC)
function ago($utc)
{
    if (!$utc) {
        return '-';
    }
    $diff = time() - strtotime($utc . ' UTC');
    if ($diff < 60) {
        return 'az önce';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' dk önce';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' sa önce';
    }
    if ($diff < 86400 * 30) {
        return floor($diff / 86400) . ' gün önce';
    }
    return tr_time($utc);
}

// Kimlik biçiminden giriş türü tahmini (Apple: 000000.hex32.0000)
function provider($uid)
{
    return preg_match('/^\d{6}\.[0-9a-f]{32}\.\d{4}$/', (string) $uid) ? 'Apple' : 'Diğer';
}

function initials($name, $fallback = '?')
{
    $name = trim((string) $name);
    if ($name === '') {
        return $fallback;
    }
    $parts = preg_split('/\s+/u', $name);
    $s = mb_strtoupper(mb_substr($parts[0], 0, 1));
    if (count($parts) > 1) {
        $s .= mb_strtoupper(mb_substr(end($parts), 0, 1));
    }
    return $s;
}

function badge($text, $kind = '')
{
    return '<span class="badge ' . h($kind) . '">' . h($text) . '</span>';
}

// Kredi durumu: bakiye varsa sayı, bittiyse yenilenme zamanı
function credit_cell($token, $tokenAt)
{
    if ((int) $token > 0) {
        return '<b>' . (int) $token . '</b>';
    }
    $left = '';
    if ($tokenAt) {
        $renew = strtotime($tokenAt . ' UTC') + 86400;
        $left = $renew > time() ? ' <span class="mut">(' . floor(($renew - time()) / 3600) . ' sa sonra yenilenir)</span>' : ' <span class="mut">(yenilenmeli)</span>';
    }
    return badge('0', 'bad') . $left;
}

function bars_chart($data)
{
    $max = max(1, max($data));
    $keys = array_keys($data);
    $s = '<div class="bar">';
    foreach ($data as $d => $c) {
        $s .= '<i title="' . h($d . ': ' . $c) . '" style="height:' . ($c ? max(6, (int) round($c / $max * 100)) : 2) . '%"></i>';
    }
    $s .= '</div><div class="barlab"><span>' . h(date('d.m', strtotime($keys[0]))) . '</span><span>Toplam ' . array_sum($data) . ' · en yüksek ' . $max . '</span><span>' . h(date('d.m', strtotime(end($keys)))) . '</span></div>';
    return $s;
}

function day_series($table, $col, $n = 30)
{
    $got = [];
    foreach (db("SELECT DATE($col) d, COUNT(*) c FROM $table WHERE $col >= UTC_DATE() - INTERVAL " . ($n - 1) . " DAY GROUP BY d") ?? [] as $r) {
        $got[$r['d']] = (int) $r['c'];
    }
    $out = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $d = gmdate('Y-m-d', strtotime("-$i day"));
        $out[$d] = $got[$d] ?? 0;
    }
    return $out;
}

function render($title, $body, $active = '')
{
    $nav = ['dash' => 'Pano', 'users' => 'Kullanıcılar', 'purchases' => 'Satın almalar', 'push' => 'Bildirim', 'log' => 'Kayıt'];
    $flash = '';
    if (!empty($_SESSION['flash'])) {
        [$msg, $type] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        $flash = '<div class="flash ' . h($type) . '">' . h($msg) . '</div>';
    }
    echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' · Rüya Tabiri Yönetim</title><style>' . admin_css() . '</style></head><body>';
    if ($active !== 'login') {
        echo '<header><strong>Rüya Tabiri Yönetim</strong><nav>';
        foreach ($nav as $k => $v) {
            echo '<a href="/admin/?p=' . $k . '"' . ($k === $active ? ' class="on"' : '') . '>' . h($v) . '</a>';
        }
        echo '</nav><form method="post" action="/admin/?p=logout">' . csrf_field() . '<button class="link">Çıkış</button></form></header>';
    }
    echo '<main>' . $flash . $body . '</main></body></html>';
}

function admin_css()
{
    return <<<CSS
:root{--bg:#0f1024;--card:#181a3a;--ink:#e9e8ff;--mut:#a3a2c9;--line:#2b2e5c;--acc:#9b8cff;--ok:#5fd3a0;--bad:#ff7a90}
@media (prefers-color-scheme:light){:root{--bg:#f4f3ff;--card:#fff;--ink:#1c1b3a;--mut:#5d5b86;--line:#dcdaf5;--acc:#5b4bd6;--ok:#14805a;--bad:#c2243f}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 -apple-system,system-ui,Segoe UI,Roboto,sans-serif}
header{display:flex;flex-wrap:wrap;gap:12px 20px;align-items:center;padding:12px 16px;background:var(--card);border-bottom:1px solid var(--line)}
header nav{display:flex;flex-wrap:wrap;gap:4px;flex:1}header nav a{padding:6px 10px;border-radius:8px;color:var(--mut);text-decoration:none}
header nav a.on,header nav a:hover{background:var(--line);color:var(--ink)}
main{max-width:1100px;margin:0 auto;padding:20px 16px 60px}h1{font-size:22px;margin:0 0 16px}h2{font-size:17px;margin:26px 0 10px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px}.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px 16px}
.card b{display:block;font-size:26px;line-height:1.2}.card span{color:var(--mut);font-size:13px}
table{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line);border-radius:12px;overflow:hidden}
th,td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--line);vertical-align:top;font-size:14px}th{color:var(--mut);font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.04em}
tr:last-child td{border-bottom:0}.wrap{overflow-x:auto}a{color:var(--acc)}.mut{color:var(--mut)}.mono{font-family:ui-monospace,Menlo,monospace;font-size:13px}
input,select,textarea{width:100%;padding:9px 10px;border-radius:8px;border:1px solid var(--line);background:var(--bg);color:var(--ink);font:inherit}
label{display:block;margin:10px 0 4px;color:var(--mut);font-size:13px}.row{display:flex;gap:10px;flex-wrap:wrap}.row>*{flex:1;min-width:140px}
button,.btn{padding:9px 14px;border:0;border-radius:8px;background:var(--acc);color:#fff;font:inherit;font-weight:600;cursor:pointer;text-decoration:none;display:inline-block}
button.bad{background:var(--bad)}button.link{background:none;color:var(--mut);padding:6px 10px;font-weight:400}.flash{padding:10px 14px;border-radius:10px;margin-bottom:14px;border:1px solid var(--line)}
.flash.ok{background:color-mix(in srgb,var(--ok) 18%,transparent)}.flash.err{background:color-mix(in srgb,var(--bad) 18%,transparent)}
.login{max-width:340px;margin:12vh auto;padding:0 16px}details{margin:6px 0}summary{cursor:pointer;color:var(--acc)}pre{white-space:pre-wrap;word-break:break-word;margin:6px 0;font:inherit}
.bar{display:flex;align-items:flex-end;gap:3px;height:70px}.bar i{flex:1;background:var(--acc);border-radius:3px 3px 0 0;min-height:2px;opacity:.85}.pager{display:flex;gap:10px;margin-top:12px}

.badge{display:inline-block;padding:1px 8px;border-radius:99px;font-size:12px;font-weight:600;background:var(--line);color:var(--ink)}
.badge.ok{background:color-mix(in srgb,var(--ok) 22%,transparent);color:var(--ok)}.badge.bad{background:color-mix(in srgb,var(--bad) 22%,transparent);color:var(--bad)}.badge.acc{background:color-mix(in srgb,var(--acc) 24%,transparent);color:var(--acc)}
.av{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:50%;background:var(--acc);color:#fff;font-weight:700;font-size:13px;flex:none}
.av.big{width:56px;height:56px;font-size:20px}.who{display:flex;gap:10px;align-items:center}.who div{line-height:1.25;min-width:0}.who small{color:var(--mut);display:block;overflow:hidden;text-overflow:ellipsis}
.pills{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0}.pills a{padding:5px 12px;border-radius:99px;background:var(--card);border:1px solid var(--line);color:var(--mut);text-decoration:none;font-size:13px}.pills a.on{background:var(--acc);border-color:var(--acc);color:#fff}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.toolbar input{flex:2;min-width:200px}.toolbar select{flex:1;min-width:150px}
tbody tr:hover td{background:color-mix(in srgb,var(--acc) 8%,transparent)}th a{color:inherit;text-decoration:none}td b{font-size:15px}
.barlab{display:flex;justify-content:space-between;font-size:12px;color:var(--mut);margin-top:6px}.bar{height:90px}
.two{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px}.kv{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;font-size:14px}.kv dt{color:var(--mut)}.kv dd{margin:0;word-break:break-all}
.card.hot b{color:var(--acc)}.sub{font-size:12px;color:var(--mut);margin-top:2px;display:block}.quick{display:flex;gap:6px;flex-wrap:wrap}.quick form{display:inline}.quick button{padding:6px 12px}
@media (max-width:720px){header nav{flex:1 1 100%;order:3;flex-wrap:nowrap;overflow-x:auto}header nav a{white-space:nowrap}th,td{padding:7px 8px}}
.hero{display:flex;gap:16px;align-items:center;margin-bottom:14px}.hero h1{margin:0}
CSS;
}
