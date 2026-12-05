<?php
// Rüya Tabiri yönetim paneli. Tek giriş noktası: /admin/?p=<sayfa>
// Giriş parolası: /etc/ruyatabiri.env içindeki ADMIN_PASSWORD_HASH (bcrypt). Değiştirmek için: php admin/set-password.php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/lib.php';

admin_headers();
admin_session_start();

$p = (string) ($_GET['p'] ?? 'dash');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$hash = ruya_env('ADMIN_PASSWORD_HASH', '');

// ---- Giriş ----
if ($p === 'logout' && $isPost) {
    csrf_check();
    $_SESSION = [];
    session_destroy();
    redirect('/admin/');
}

$logged = !empty($_SESSION['admin']) && (time() - ($_SESSION['at'] ?? 0)) < 28800;
if (!$logged) {
    $err = '';
    if ($isPost && $p === 'login') {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $fails = db_one("SELECT COUNT(*) c FROM admin_log WHERE action = 'login_fail' AND ip = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE", 's', $ip);
        if ($fails && (int) $fails['c'] >= 5) {
            $err = 'Çok fazla hatalı deneme. 15 dakika sonra tekrar deneyin.';
        } elseif ($hash !== '' && password_verify((string) ($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['at'] = time();
            admin_log('login');
            redirect('/admin/');
        } else {
            usleep(700000);
            admin_log('login_fail');
            $err = 'Parola hatalı.';
        }
    }
    if ($hash === '') {
        $err = 'Yönetim parolası tanımlı değil (ADMIN_PASSWORD_HASH).';
    }
    ob_start();
    echo '<div class="login"><h1>Rüya Tabiri Yönetim</h1>';
    if ($err) {
        echo '<div class="flash err">' . h($err) . '</div>';
    }
    echo '<form method="post" action="/admin/?p=login"><label for="pw">Parola</label><input id="pw" type="password" name="password" autocomplete="current-password" autofocus required><br><br><button>Giriş</button></form></div>';
    $body = ob_get_clean();
    render('Giriş', $body, 'login');
    exit;
}
$_SESSION['at'] = time();

// ---- İşlemler (POST) ----
if ($isPost) {
    csrf_check();
    $a = (string) ($_POST['a'] ?? '');

    if ($a === 'credit_adjust') {
        $uid = (string) ($_POST['userId'] ?? '');
        $delta = (int) ($_POST['delta'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $user = db_one('SELECT id FROM users WHERE userId = ?', 's', $uid);
        if (!$user || $delta === 0 || abs($delta) > 100) {
            flash('Geçersiz kredi değişikliği (0 olamaz, en fazla ±100).', 'err');
        } else {
            $row = db_one('SELECT token FROM tokens WHERE userId = ?', 's', $uid);
            if ($row) {
                db('UPDATE tokens SET token = GREATEST(0, token + ?) WHERE userId = ?', 'is', $delta, $uid);
            } else {
                db('INSERT INTO tokens (userId, token, created_at) VALUES (?, ?, NOW())', 'si', $uid, max(0, $delta));
            }
            $new = db_one('SELECT token FROM tokens WHERE userId = ?', 's', $uid);
            if ($new && (int) $new['token'] === 0) {
                db('UPDATE tokens SET created_at = NOW() WHERE userId = ?', 's', $uid); // 24 saatlik yenilenme sayacı
            }
            admin_log('kredi', $uid . ' ' . ($delta > 0 ? '+' : '') . $delta . ' -> ' . ($new['token'] ?? '?') . ($reason !== '' ? ' (' . $reason . ')' : ''));
            flash('Kredi güncellendi. Yeni bakiye: ' . ($new['token'] ?? '?'));
        }
        redirect('/admin/?p=user&id=' . (int) ($user['id'] ?? 0));
    }

    if ($a === 'user_delete') {
        $uid = (string) ($_POST['userId'] ?? '');
        $user = db_one('SELECT id, userId FROM users WHERE userId = ?', 's', $uid);
        if (!$user || ($_POST['confirm'] ?? '') !== $uid) {
            flash('Silme onayı için kullanıcı kimliğini aynen yazmalısınız.', 'err');
            redirect('/admin/?p=user&id=' . (int) ($user['id'] ?? 0));
        }
        $conn->begin_transaction();
        $ok = db('DELETE FROM device_tokens WHERE user_id = ?', 'i', $user['id']) !== null
            && db('DELETE FROM tokens WHERE userId = ?', 's', $uid) !== null
            && db('DELETE FROM dream_history WHERE user_id = ?', 's', $uid) !== null
            && db('DELETE FROM users WHERE userId = ?', 's', $uid) !== null;
        if ($ok) {
            $conn->commit();
            admin_log('kullanici_sil', $uid);
            flash('Kullanıcı ve tüm verileri silindi.');
        } else {
            $conn->rollback();
            flash('Silme başarısız, hiçbir şey değişmedi.', 'err');
        }
        redirect('/admin/?p=users');
    }

    if ($a === 'push_send') {
        require_once __DIR__ . '/../src/GetAccessToken.php';
        $title = trim((string) ($_POST['title'] ?? ''));
        $text = trim((string) ($_POST['body'] ?? ''));
        $target = (string) ($_POST['target'] ?? 'user');
        $uid = trim((string) ($_POST['userId'] ?? ''));
        if ($title === '' || $text === '' || mb_strlen($title) > 65 || mb_strlen($text) > 240) {
            flash('Başlık (en çok 65) ve metin (en çok 240 karakter) zorunlu.', 'err');
            redirect('/admin/?p=push');
        }
        if ($target === 'all') {
            if (($_POST['confirm'] ?? '') !== 'GONDER') {
                flash('Herkese göndermek için onay kutusuna GONDER yazın.', 'err');
                redirect('/admin/?p=push');
            }
            $tokens = db('SELECT DISTINCT device_token FROM device_tokens LIMIT 1000');
        } else {
            $tokens = db('SELECT DISTINCT dt.device_token FROM device_tokens dt JOIN users u ON u.id = dt.user_id WHERE u.userId = ?', 's', $uid);
        }
        if (!$tokens) {
            flash('Gönderilecek cihaz kaydı bulunamadı.', 'err');
            redirect('/admin/?p=push');
        }
        try {
            $sa = json_decode((string) file_get_contents(GOOGLE_SERVICE_ACCOUNT), true);
            $access = getAccessToken(GOOGLE_SERVICE_ACCOUNT);
        } catch (Throwable $e) {
            error_log('push access token: ' . $e->getMessage());
            flash('FCM erişim anahtarı alınamadı.', 'err');
            redirect('/admin/?p=push');
        }
        set_time_limit(300);
        $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($sa['project_id'] ?? '') . '/messages:send';
        $okc = 0;
        $bad = 0;
        $gone = 0;
        foreach ($tokens as $t) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access, 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['message' => ['token' => $t['device_token'], 'notification' => ['title' => $title, 'body' => $text]]]),
            ]);
            $res = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200) {
                $okc++;
            } else {
                $bad++;
                // Artık geçerli olmayan cihaz kaydını temizle
                if ($code === 404 || strpos((string) $res, 'UNREGISTERED') !== false) {
                    db('DELETE FROM device_tokens WHERE device_token = ?', 's', $t['device_token']);
                    $gone++;
                }
            }
        }
        admin_log('bildirim', ($target === 'all' ? 'herkes' : $uid) . ': ' . $title . " | basarili=$okc hata=$bad temizlenen=$gone");
        flash("Bildirim gönderildi: $okc başarılı, $bad hatalı" . ($gone ? " ($gone geçersiz cihaz kaydı silindi)" : '') . '.', $okc > 0 ? 'ok' : 'err');
        redirect('/admin/?p=push');
    }

    redirect('/admin/');
}

// ---- Sayfalar (GET) ----

// Kullanıcı listesi sorgusu (liste ve CSV dışa aktarma ortak kullanır)
function users_query($q, $f, $sort, $limit, $offset)
{
    $filters = [
        'all' => '1=1',
        'nocredit' => 'x.token <= 0',
        'buyers' => 'x.buys > 0',
        'device' => 'x.devs > 0',
        'nodream' => 'x.dreams = 0',
        'active7' => 'x.last_dream >= UTC_TIMESTAMP() - INTERVAL 7 DAY',
        'new7' => 'x.created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY',
    ];
    $sorts = [
        'new' => 'x.id DESC',
        'old' => 'x.id ASC',
        'dreams' => 'x.dreams DESC, x.id DESC',
        'credit' => 'x.token DESC, x.id DESC',
        'active' => 'x.last_dream IS NULL, x.last_dream DESC',
        'name' => 'x.name IS NULL, x.name ASC',
    ];
    $where = $filters[$f] ?? $filters['all'];
    $order = $sorts[$sort] ?? $sorts['new'];
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $base = 'SELECT u.id, u.userId, u.name, u.email, u.created_at, COALESCE(t.token, 0) token, t.created_at token_at,
                (SELECT COUNT(*) FROM dream_history d WHERE d.user_id = u.userId) dreams,
                (SELECT MAX(d.created_at) FROM dream_history d WHERE d.user_id = u.userId) last_dream,
                (SELECT COUNT(*) FROM iap_transactions i WHERE i.user_id = u.userId) buys,
                (SELECT COUNT(*) FROM device_tokens dt WHERE dt.user_id = u.id) devs
             FROM users u LEFT JOIN tokens t ON t.userId = u.userId
             WHERE (? = "" OR u.userId LIKE ? OR u.name LIKE ? OR u.email LIKE ?)';
    $total = (int) (db_one("SELECT COUNT(*) c FROM ($base) x WHERE $where", 'ssss', $q, $like, $like, $like)['c'] ?? 0);
    $rows = db("SELECT * FROM ($base) x WHERE $where ORDER BY $order LIMIT ? OFFSET ?", 'ssssii', $q, $like, $like, $like, $limit, $offset) ?? [];
    return [$rows, $total];
}

function csv_cell($v)
{
    $v = (string) $v;
    // Tablo programlarında formül olarak çalışmasın
    if ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) {
        $v = "'" . $v;
    }
    return $v;
}

if ($p === 'users_csv') {
    [$rows] = users_query(trim((string) ($_GET['q'] ?? '')), (string) ($_GET['f'] ?? 'all'), (string) ($_GET['s'] ?? 'new'), 20000, 0);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ruyatabiri-kullanicilar-' . gmdate('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['No', 'Ad', 'E-posta', 'Kimlik', 'Giriş', 'Kredi', 'Rüya', 'Son rüya', 'Satın alma', 'Cihaz', 'Kayıt'], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, array_map('csv_cell', [$r['id'], $r['name'], $r['email'], $r['userId'], provider($r['userId']), $r['token'], $r['dreams'], $r['last_dream'], $r['buys'], $r['devs'], $r['created_at']]), ',', '"', '\\');
    }
    admin_log('csv_disa_aktar', count($rows) . ' kullanıcı');
    exit;
}

ob_start();
switch ($p) {
    case 'users':
        $q = trim((string) ($_GET['q'] ?? ''));
        $f = (string) ($_GET['f'] ?? 'all');
        $sort = (string) ($_GET['s'] ?? 'new');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $per = 25;
        [$rows, $total] = users_query($q, $f, $sort, $per, ($page - 1) * $per);
        $qs = function ($over = []) use ($q, $f, $sort) {
            return '/admin/?' . http_build_query(array_merge(['p' => 'users', 'q' => $q, 'f' => $f, 's' => $sort], $over));
        };

        $stat = db_one('SELECT COUNT(*) total,
                        SUM(created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) new7,
                        (SELECT COUNT(DISTINCT user_id) FROM dream_history WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) active7,
                        (SELECT COUNT(DISTINCT user_id) FROM iap_transactions) buyers,
                        (SELECT COUNT(*) FROM tokens WHERE token <= 0) nocredit,
                        (SELECT COUNT(DISTINCT user_id) FROM device_tokens) withdev
                        FROM users');
        echo '<h1>Kullanıcılar</h1><div class="grid">';
        foreach ([
            ['Toplam', $stat['total'], ''], ['Son 7 günde yeni', $stat['new7'], ''], ['Son 7 günde aktif', $stat['active7'], 'rüya yorumlatan'],
            ['Satın alan', $stat['buyers'], ''], ['Kredisi biten', $stat['nocredit'], ''], ['Bildirim açık', $stat['withdev'], 'cihazı kayıtlı'],
        ] as [$l, $v, $sub]) {
            echo '<div class="card"><b>' . (int) $v . '</b><span>' . h($l) . '</span>' . ($sub ? '<span class="sub">' . h($sub) . '</span>' : '') . '</div>';
        }
        echo '</div>';

        $pills = ['all' => 'Tümü', 'new7' => 'Yeni (7 gün)', 'active7' => 'Aktif (7 gün)', 'nocredit' => 'Kredisi bitti', 'buyers' => 'Satın alanlar', 'device' => 'Bildirim açık', 'nodream' => 'Hiç rüya yok'];
        echo '<div class="pills">';
        foreach ($pills as $k => $v) {
            echo '<a href="' . h($qs(['f' => $k, 'page' => 1])) . '"' . ($k === $f ? ' class="on"' : '') . '>' . h($v) . '</a>';
        }
        echo '</div>';
        echo '<form method="get" class="toolbar"><input type="hidden" name="p" value="users"><input type="hidden" name="f" value="' . h($f) . '">';
        echo '<input name="q" value="' . h($q) . '" placeholder="Ad, e-posta veya kimlik ara"><select name="s">';
        foreach (['new' => 'En yeni kayıt', 'old' => 'En eski kayıt', 'active' => 'Son etkinlik', 'dreams' => 'En çok rüya', 'credit' => 'En çok kredi', 'name' => 'Ada göre'] as $k => $v) {
            echo '<option value="' . $k . '"' . ($k === $sort ? ' selected' : '') . '>' . h($v) . '</option>';
        }
        echo '</select><button>Uygula</button><a class="btn" style="background:var(--line);color:var(--ink)" href="' . h(str_replace('p=users', 'p=users_csv', $qs())) . '">CSV indir</a></form><br>';

        echo '<p class="mut">' . (int) $total . ' kullanıcı listeleniyor.</p>';
        echo '<div class="wrap"><table><tr><th>Kullanıcı</th><th>Giriş</th><th>Kredi</th><th>Rüya</th><th>Son etkinlik</th><th>Satın alma</th><th>Bildirim</th><th>Kayıt</th></tr>';
        foreach ($rows as $r) {
            $name = $r['name'] ?: 'İsimsiz';
            echo '<tr><td><a href="/admin/?p=user&id=' . (int) $r['id'] . '" style="text-decoration:none"><div class="who"><span class="av">' . h(initials($r['name'])) . '</span><div><b>' . h($name) . '</b><small>' . h($r['email'] ?: short($r['userId'], 22)) . '</small></div></div></a></td>';
            echo '<td>' . badge(provider($r['userId']), provider($r['userId']) === 'Apple' ? 'acc' : '') . '</td>';
            echo '<td>' . credit_cell($r['token'], $r['token_at']) . '</td>';
            echo '<td>' . (int) $r['dreams'] . '</td>';
            echo '<td>' . ($r['last_dream'] ? h(ago($r['last_dream'])) : '<span class="mut">-</span>') . '</td>';
            echo '<td>' . ((int) $r['buys'] > 0 ? badge((int) $r['buys'] . ' alım', 'ok') : '<span class="mut">-</span>') . '</td>';
            echo '<td>' . ((int) $r['devs'] > 0 ? badge('Açık', 'ok') : '<span class="mut">Yok</span>') . '</td>';
            echo '<td>' . h(tr_time($r['created_at'])) . '<span class="sub">' . h(ago($r['created_at'])) . '</span></td></tr>';
        }
        echo $rows ? '' : '<tr><td colspan="8" class="mut">Bu filtreyle kullanıcı yok.</td></tr>';
        echo '</table></div><div class="pager">';
        if ($page > 1) {
            echo '<a href="' . h($qs(['page' => $page - 1])) . '">← Önceki</a>';
        }
        echo '<span class="mut">Sayfa ' . $page . ' / ' . max(1, (int) ceil($total / $per)) . '</span>';
        if ($page * $per < $total) {
            echo '<a href="' . h($qs(['page' => $page + 1])) . '">Sonraki →</a>';
        }
        echo '</div>';
        $active = 'users';
        break;

    case 'user':
        $id = (int) ($_GET['id'] ?? 0);
        $u = db_one('SELECT u.id, u.userId, u.name, u.email, u.created_at, COALESCE(t.token, 0) token, t.created_at token_at
                     FROM users u LEFT JOIN tokens t ON t.userId = u.userId WHERE u.id = ?', 'i', $id);
        if (!$u) {
            echo '<h1>Kullanıcı bulunamadı</h1><p><a href="/admin/?p=users">← Kullanıcılar</a></p>';
            $active = 'users';
            break;
        }
        $dreams = db('SELECT id, dream, interpretation, created_at FROM dream_history WHERE user_id = ? ORDER BY id DESC LIMIT 30', 's', $u['userId']) ?? [];
        $dstat = db_one('SELECT COUNT(*) c, MIN(created_at) first, MAX(created_at) last FROM dream_history WHERE user_id = ?', 's', $u['userId']);
        $buys = db('SELECT platform, product_id, credits, order_id, created_at FROM iap_transactions WHERE user_id = ? ORDER BY id DESC', 's', $u['userId']) ?? [];
        $devs = (int) (db_one('SELECT COUNT(*) c FROM device_tokens WHERE user_id = ?', 'i', $u['id'])['c'] ?? 0);
        $credLog = db("SELECT detail, created_at FROM admin_log WHERE action = 'kredi' AND detail LIKE ? ORDER BY id DESC LIMIT 10", 's', addcslashes($u['userId'], '%_\\') . ' %') ?? [];
        $boughtCredits = array_sum(array_map(function ($b) {
            return (int) $b['credits'];
        }, $buys));

        echo '<p><a href="/admin/?p=users">← Kullanıcılar</a></p>';
        echo '<div class="hero"><span class="av big">' . h(initials($u['name'])) . '</span><div><h1>' . h($u['name'] ?: 'İsimsiz') . '</h1><span class="mut">' . h($u['email'] ?: 'E-posta yok') . '</span> ' . badge(provider($u['userId']), provider($u['userId']) === 'Apple' ? 'acc' : '') . ((int) $u['token'] <= 0 ? ' ' . badge('Kredisi bitti', 'bad') : '') . ($buys ? ' ' . badge('Satın alan', 'ok') : '') . '</div></div>';
        echo '<div class="grid"><div class="card hot"><b>' . (int) $u['token'] . '</b><span>Kalan kredi</span>' . ((int) $u['token'] <= 0 && $u['token_at'] ? '<span class="sub">' . strip_tags(credit_cell(0, $u['token_at'])) . '</span>' : '') . '</div>';
        echo '<div class="card"><b>' . (int) $dstat['c'] . '</b><span>Rüya yorumu</span><span class="sub">Son: ' . h($dstat['last'] ? ago($dstat['last']) : '-') . '</span></div>';
        echo '<div class="card"><b>' . count($buys) . '</b><span>Satın alma</span><span class="sub">' . $boughtCredits . ' kredi</span></div>';
        echo '<div class="card"><b>' . $devs . '</b><span>Bildirim cihazı</span></div></div>';

        echo '<div class="two"><div><h2>Hesap bilgisi</h2><div class="card"><dl class="kv">';
        echo '<dt>No</dt><dd>#' . (int) $u['id'] . '</dd><dt>Kimlik</dt><dd class="mono">' . h($u['userId']) . '</dd><dt>E-posta</dt><dd>' . h($u['email'] ?: '-') . '</dd>';
        echo '<dt>Kayıt</dt><dd>' . h(tr_time($u['created_at'])) . ' (' . h(ago($u['created_at'])) . ')</dd><dt>İlk rüya</dt><dd>' . h($dstat['first'] ? tr_time($dstat['first']) : '-') . '</dd><dt>Son rüya</dt><dd>' . h($dstat['last'] ? tr_time($dstat['last']) : '-') . '</dd>';
        echo '</dl></div></div><div><h2>Kredi işlemleri</h2><div class="card"><div class="quick">';
        foreach ([1, 3, 5, -1] as $d) {
            echo '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="credit_adjust"><input type="hidden" name="userId" value="' . h($u['userId']) . '"><input type="hidden" name="delta" value="' . $d . '"><input type="hidden" name="reason" value="hızlı işlem"><button' . ($d < 0 ? ' class="bad"' : '') . '>' . ($d > 0 ? '+' : '') . $d . '</button></form>';
        }
        echo '</div><form method="post">' . csrf_field() . '<input type="hidden" name="a" value="credit_adjust"><input type="hidden" name="userId" value="' . h($u['userId']) . '">';
        echo '<div class="row"><div><label>Değişim (örn. 10 veya -2)</label><input type="number" name="delta" min="-100" max="100" required></div><div><label>Not (isteğe bağlı)</label><input name="reason" maxlength="120"></div></div><br><button>Uygula</button></form>';
        if ($credLog) {
            echo '<h2 style="font-size:14px">Son elle değişiklikler</h2>';
            foreach ($credLog as $c) {
                echo '<div class="mut" style="font-size:13px">' . h(tr_time($c['created_at'])) . ' · ' . h(substr($c['detail'], strlen($u['userId']) + 1)) . '</div>';
            }
        }
        echo '</div></div></div>';

        echo '<h2>Satın almalar</h2><div class="wrap"><table><tr><th>Tarih</th><th>Platform</th><th>Ürün</th><th>Kredi</th><th>Sipariş</th></tr>';
        foreach ($buys as $b) {
            echo '<tr><td>' . h(tr_time($b['created_at'])) . '</td><td>' . badge($b['platform'] === 'ios' ? 'iOS' : 'Android', $b['platform'] === 'ios' ? 'acc' : 'ok') . '</td><td class="mono">' . h($b['product_id']) . '</td><td>+' . (int) $b['credits'] . '</td><td class="mono">' . h(short($b['order_id'], 24)) . '</td></tr>';
        }
        echo $buys ? '' : '<tr><td colspan="5" class="mut">Satın alma yok.</td></tr>';
        echo '</table></div><h2>Rüyalar (son ' . count($dreams) . ')</h2>';
        foreach ($dreams as $d) {
            echo '<div class="card"><span class="mut">' . h(tr_time($d['created_at'])) . ' · ' . h(ago($d['created_at'])) . '</span><pre>' . h(short($d['dream'], 400)) . '</pre><details><summary>Yorumu göster</summary><pre>' . h($d['interpretation']) . '</pre></details></div><br>';
        }
        echo $dreams ? '' : '<p class="mut">Rüya kaydı yok.</p>';
        echo '<h2>Kullanıcıyı sil</h2><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="user_delete"><input type="hidden" name="userId" value="' . h($u['userId']) . '">';
        echo '<p class="mut">Kullanıcıyı, kredisini, bildirim kaydını ve tüm rüya geçmişini kalıcı siler. Satın alma kayıtları muhasebe için kalır. Onay için kimliği aynen yazın: <span class="mono">' . h($u['userId']) . '</span></p><input name="confirm" autocomplete="off" required><br><br><button class="bad">Kalıcı olarak sil</button></form>';
        $active = 'users';
        break;

    case 'purchases':
        $rows = db('SELECT i.platform, i.product_id, i.credits, i.created_at, i.order_id, u.id uid, u.name, u.email FROM iap_transactions i LEFT JOIN users u ON u.userId = i.user_id ORDER BY i.id DESC LIMIT 200') ?? [];
        $sum = db_one('SELECT COUNT(*) c, COALESCE(SUM(credits), 0) s, COUNT(DISTINCT user_id) b, SUM(platform = "ios") ios, SUM(platform = "android") an, SUM(created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY) w FROM iap_transactions');
        echo '<h1>Satın almalar</h1><div class="grid">';
        foreach ([['Toplam satın alma', $sum['c']], ['Satılan kredi', $sum['s']], ['Satın alan kullanıcı', $sum['b']], ['Son 7 gün', $sum['w']], ['iOS', $sum['ios']], ['Android', $sum['an']]] as [$l, $v]) {
            echo '<div class="card"><b>' . (int) $v . '</b><span>' . h($l) . '</span></div>';
        }
        echo '</div><h2>Son 30 gün</h2><div class="card">' . bars_chart(day_series('iap_transactions', 'created_at')) . '</div><br>';
        echo '<div class="wrap"><table><tr><th>Tarih</th><th>Platform</th><th>Ürün</th><th>Kredi</th><th>Kullanıcı</th><th>Sipariş</th></tr>';
        foreach ($rows as $r) {
            echo '<tr><td>' . h(tr_time($r['created_at'])) . '<span class="sub">' . h(ago($r['created_at'])) . '</span></td><td>' . badge($r['platform'] === 'ios' ? 'iOS' : 'Android', $r['platform'] === 'ios' ? 'acc' : 'ok') . '</td><td class="mono">' . h($r['product_id']) . '</td><td>+' . (int) $r['credits'] . '</td><td>' . ($r['uid'] ? '<a href="/admin/?p=user&id=' . (int) $r['uid'] . '">' . h($r['name'] ?: ($r['email'] ?: '#' . $r['uid'])) . '</a>' : '<span class="mut">silinmiş</span>') . '</td><td class="mono">' . h(short($r['order_id'], 22)) . '</td></tr>';
        }
        echo $rows ? '' : '<tr><td colspan="6" class="mut">Henüz satın alma yok.</td></tr>';
        echo '</table></div><p class="mut">Sandbox ve gerçek satın almalar bu tabloda birlikte görünür (işlem numarası 2000001… ile başlıyorsa sandbox).</p>';
        $active = 'purchases';
        break;

    case 'push':
        $devs = (int) (db_one('SELECT COUNT(DISTINCT device_token) c FROM device_tokens')['c'] ?? 0);
        $devUsers = (int) (db_one('SELECT COUNT(DISTINCT user_id) c FROM device_tokens')['c'] ?? 0);
        $recent = db("SELECT detail, created_at FROM admin_log WHERE action = 'bildirim' ORDER BY id DESC LIMIT 8") ?? [];
        echo '<h1>Bildirim gönder</h1><div class="grid"><div class="card"><b>' . $devs . '</b><span>Kayıtlı cihaz</span></div><div class="card"><b>' . $devUsers . '</b><span>Bildirimi açık kullanıcı</span></div></div><br>';
        echo '<p class="mut">Bildirim gönderildiği anda kullanıcıların telefonuna düşer, geri alınamaz. İlk denemeyi tek kullanıcıya yapın.</p>';
        echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="push_send">';
        echo '<label>Başlık (en çok 65)</label><input name="title" maxlength="65" required><label>Metin (en çok 240)</label><textarea name="body" rows="3" maxlength="240" required></textarea>';
        echo '<div class="row"><div><label>Hedef</label><select name="target"><option value="user">Tek kullanıcı</option><option value="all">Herkes</option></select></div><div><label>Kullanıcı kimliği (tek kullanıcı için)</label><input name="userId" class="mono"></div><div><label>Herkese göndermek için GONDER yazın</label><input name="confirm" autocomplete="off"></div></div><br><button>Gönder</button></form>';
        echo '<h2>Son gönderimler</h2>';
        foreach ($recent as $r) {
            echo '<div class="card" style="margin-bottom:8px"><span class="mut">' . h(tr_time($r['created_at'])) . '</span><br>' . h($r['detail']) . '</div>';
        }
        echo $recent ? '' : '<p class="mut">Henüz bildirim gönderilmedi.</p>';
        $active = 'push';
        break;

    case 'log':
        $rows = db('SELECT action, detail, ip, created_at FROM admin_log ORDER BY id DESC LIMIT 100') ?? [];
        echo '<h1>Yönetim kaydı</h1><div class="wrap"><table><tr><th>Tarih</th><th>İşlem</th><th>Ayrıntı</th><th>IP</th></tr>';
        foreach ($rows as $r) {
            $kind = $r['action'] === 'login_fail' ? 'bad' : ($r['action'] === 'login' ? 'ok' : 'acc');
            echo '<tr><td>' . h(tr_time($r['created_at'])) . '</td><td>' . badge($r['action'], $kind) . '</td><td>' . h($r['detail']) . '</td><td class="mono">' . h($r['ip']) . '</td></tr>';
        }
        echo '</table></div>';
        $active = 'log';
        break;

    default:
        $one = function ($sql) {
            return (int) (db_one($sql)['c'] ?? 0);
        };
        $card = function ($label, $value, $sub = '') {
            return '<div class="card"><b>' . h($value) . '</b><span>' . h($label) . '</span>' . ($sub !== '' ? '<span class="sub">' . h($sub) . '</span>' : '') . '</div>';
        };
        $users = $one('SELECT COUNT(*) c FROM users');
        $newToday = $one('SELECT COUNT(*) c FROM users WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $new7 = $one('SELECT COUNT(*) c FROM users WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY');
        $dreams = $one('SELECT COUNT(*) c FROM dream_history');
        $dreamsToday = $one('SELECT COUNT(*) c FROM dream_history WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY');
        $active7 = $one('SELECT COUNT(DISTINCT user_id) c FROM dream_history WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY');
        $buys = $one('SELECT COUNT(*) c FROM iap_transactions');
        $buyers = $one('SELECT COUNT(DISTINCT user_id) c FROM iap_transactions');

        echo '<h1>Pano</h1><div class="grid">';
        echo $card('Kullanıcı', $users, '+' . $newToday . ' son 24 saat');
        echo $card('Yeni (7 gün)', $new7);
        echo $card('Aktif kullanıcı (7 gün)', $active7, 'rüya yorumlatan');
        echo $card('Rüya yorumu', $dreams, '+' . $dreamsToday . ' son 24 saat');
        echo $card('Kullanıcı başına rüya', $users ? number_format($dreams / $users, 1, ',', '') : '0');
        echo $card('Satın alma', $buys, $buyers . ' kullanıcı');
        echo $card('Dağıtılmış kalan kredi', $one('SELECT COALESCE(SUM(token), 0) c FROM tokens'));
        echo $card('Kredisi biten', $one('SELECT COUNT(*) c FROM tokens WHERE token <= 0'), 'kullanıcı');
        echo $card('Bildirim cihazı', $one('SELECT COUNT(DISTINCT device_token) c FROM device_tokens'));
        echo '</div>';

        echo '<div class="two"><div><h2>Rüya yorumu (son 30 gün)</h2><div class="card">' . bars_chart(day_series('dream_history', 'created_at')) . '</div></div>';
        echo '<div><h2>Yeni kullanıcı (son 30 gün)</h2><div class="card">' . bars_chart(day_series('users', 'created_at')) . '</div></div></div>';

        echo '<div class="two"><div><h2>Son kayıt olanlar</h2><div class="wrap"><table><tr><th>Kullanıcı</th><th>Kayıt</th></tr>';
        foreach (db('SELECT id, name, email, userId, created_at FROM users ORDER BY id DESC LIMIT 6') ?? [] as $r) {
            echo '<tr><td><a href="/admin/?p=user&id=' . (int) $r['id'] . '" style="text-decoration:none"><div class="who"><span class="av">' . h(initials($r['name'])) . '</span><div><b>' . h($r['name'] ?: 'İsimsiz') . '</b><small>' . h($r['email'] ?: short($r['userId'], 22)) . '</small></div></div></a></td><td>' . h(ago($r['created_at'])) . '</td></tr>';
        }
        echo '</table></div></div>';

        echo '<div><h2>En aktif kullanıcılar</h2><div class="wrap"><table><tr><th>Kullanıcı</th><th>Rüya</th><th>Son</th></tr>';
        foreach (db('SELECT u.id, u.name, u.email, u.userId, COUNT(*) c, MAX(d.created_at) last FROM dream_history d JOIN users u ON u.userId = d.user_id GROUP BY u.id, u.name, u.email, u.userId ORDER BY c DESC LIMIT 6') ?? [] as $r) {
            echo '<tr><td><a href="/admin/?p=user&id=' . (int) $r['id'] . '" style="text-decoration:none"><div class="who"><span class="av">' . h(initials($r['name'])) . '</span><div><b>' . h($r['name'] ?: 'İsimsiz') . '</b><small>' . h($r['email'] ?: short($r['userId'], 22)) . '</small></div></div></a></td><td><b>' . (int) $r['c'] . '</b></td><td>' . h(ago($r['last'])) . '</td></tr>';
        }
        echo '</table></div></div></div>';

        echo '<h2>Son satın almalar</h2><div class="wrap"><table><tr><th>Tarih</th><th>Platform</th><th>Ürün</th><th>Kredi</th><th>Kullanıcı</th></tr>';
        foreach (db('SELECT i.platform, i.product_id, i.credits, i.created_at, u.id uid, u.name, u.email FROM iap_transactions i LEFT JOIN users u ON u.userId = i.user_id ORDER BY i.id DESC LIMIT 5') ?? [] as $r) {
            echo '<tr><td>' . h(ago($r['created_at'])) . '</td><td>' . badge($r['platform'] === 'ios' ? 'iOS' : 'Android', $r['platform'] === 'ios' ? 'acc' : 'ok') . '</td><td class="mono">' . h($r['product_id']) . '</td><td>+' . (int) $r['credits'] . '</td><td>' . ($r['uid'] ? '<a href="/admin/?p=user&id=' . (int) $r['uid'] . '">' . h($r['name'] ?: ($r['email'] ?: '#' . $r['uid'])) . '</a>' : '-') . '</td></tr>';
        }
        echo $buys ? '' : '<tr><td colspan="5" class="mut">Henüz satın alma yok.</td></tr>';
        echo '</table></div><p class="mut">Tarot yorumları veritabanında saklanmadığı için burada sayılmaz.</p>';
        $active = 'dash';
}
$body = ob_get_clean();
render('Yönetim', $body, $active);
