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
ob_start();
switch ($p) {
    case 'users':
        $q = trim((string) ($_GET['q'] ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $per = 25;
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $total = (int) (db_one('SELECT COUNT(*) c FROM users u WHERE (? = "" OR u.userId LIKE ? OR u.name LIKE ? OR u.email LIKE ?)', 'ssss', $q, $like, $like, $like)['c'] ?? 0);
        $rows = db('SELECT u.id, u.userId, u.name, u.email, u.created_at, COALESCE(t.token, 0) token,
                    (SELECT COUNT(*) FROM dream_history d WHERE d.user_id = u.userId) dreams
                    FROM users u LEFT JOIN tokens t ON t.userId = u.userId
                    WHERE (? = "" OR u.userId LIKE ? OR u.name LIKE ? OR u.email LIKE ?)
                    ORDER BY u.id DESC LIMIT ? OFFSET ?', 'ssssii', $q, $like, $like, $like, $per, ($page - 1) * $per) ?? [];
        echo '<h1>Kullanıcılar <span class="mut">(' . $total . ')</span></h1>';
        echo '<form method="get" class="row"><input type="hidden" name="p" value="users"><input name="q" value="' . h($q) . '" placeholder="Kimlik, ad veya e-posta ara"><button>Ara</button></form><br>';
        echo '<div class="wrap"><table><tr><th>#</th><th>Ad</th><th>E-posta</th><th>Kimlik</th><th>Kredi</th><th>Rüya</th><th>Kayıt</th></tr>';
        foreach ($rows as $r) {
            echo '<tr><td><a href="/admin/?p=user&id=' . (int) $r['id'] . '">' . (int) $r['id'] . '</a></td><td>' . h($r['name'] ?: '-') . '</td><td>' . h($r['email'] ?: '-') . '</td><td class="mono">' . h(short($r['userId'], 18)) . '</td><td>' . (int) $r['token'] . '</td><td>' . (int) $r['dreams'] . '</td><td>' . h(tr_time($r['created_at'])) . '</td></tr>';
        }
        echo $rows ? '' : '<tr><td colspan="7" class="mut">Kayıt yok.</td></tr>';
        echo '</table></div><div class="pager">';
        if ($page > 1) {
            echo '<a href="/admin/?p=users&q=' . urlencode($q) . '&page=' . ($page - 1) . '">← Önceki</a>';
        }
        if ($page * $per < $total) {
            echo '<a href="/admin/?p=users&q=' . urlencode($q) . '&page=' . ($page + 1) . '">Sonraki →</a>';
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
        $dreams = db('SELECT id, dream, interpretation, created_at FROM dream_history WHERE user_id = ? ORDER BY id DESC LIMIT 20', 's', $u['userId']) ?? [];
        $buys = db('SELECT platform, product_id, credits, created_at FROM iap_transactions WHERE user_id = ? ORDER BY id DESC', 's', $u['userId']) ?? [];
        $devs = (int) (db_one('SELECT COUNT(*) c FROM device_tokens WHERE user_id = ?', 'i', $u['id'])['c'] ?? 0);
        echo '<p><a href="/admin/?p=users">← Kullanıcılar</a></p><h1>' . h($u['name'] ?: 'İsimsiz') . '</h1>';
        echo '<div class="grid"><div class="card"><b>' . (int) $u['token'] . '</b><span>Kredi</span></div><div class="card"><b>' . count($dreams) . '</b><span>Son rüyalar (en çok 20)</span></div><div class="card"><b>' . count($buys) . '</b><span>Satın alma</span></div><div class="card"><b>' . $devs . '</b><span>Bildirim cihazı</span></div></div>';
        echo '<p class="mut">E-posta: ' . h($u['email'] ?: '-') . ' · Kimlik: <span class="mono">' . h($u['userId']) . '</span> · Kayıt: ' . h(tr_time($u['created_at'])) . '</p>';
        echo '<h2>Kredi ekle / çıkar</h2><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="credit_adjust"><input type="hidden" name="userId" value="' . h($u['userId']) . '">';
        echo '<div class="row"><div><label>Değişim (örn. 3 veya -1)</label><input type="number" name="delta" min="-100" max="100" required></div><div><label>Not (isteğe bağlı)</label><input name="reason" maxlength="120"></div></div><br><button>Uygula</button></form>';
        echo '<h2>Satın almalar</h2><div class="wrap"><table><tr><th>Platform</th><th>Ürün</th><th>Kredi</th><th>Tarih</th></tr>';
        foreach ($buys as $b) {
            echo '<tr><td>' . h($b['platform']) . '</td><td class="mono">' . h($b['product_id']) . '</td><td>' . (int) $b['credits'] . '</td><td>' . h(tr_time($b['created_at'])) . '</td></tr>';
        }
        echo $buys ? '' : '<tr><td colspan="4" class="mut">Yok.</td></tr>';
        echo '</table></div><h2>Rüyalar</h2>';
        foreach ($dreams as $d) {
            echo '<div class="card"><span class="mut">' . h(tr_time($d['created_at'])) . '</span><pre>' . h(short($d['dream'], 400)) . '</pre><details><summary>Yorumu göster</summary><pre>' . h($d['interpretation']) . '</pre></details></div><br>';
        }
        echo $dreams ? '' : '<p class="mut">Rüya kaydı yok.</p>';
        echo '<h2>Kullanıcıyı sil</h2><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="user_delete"><input type="hidden" name="userId" value="' . h($u['userId']) . '">';
        echo '<p class="mut">Kullanıcıyı, kredisini, bildirim kaydını ve tüm rüya geçmişini kalıcı siler. Satın alma kayıtları muhasebe için kalır. Onay için kimliği aynen yazın: <span class="mono">' . h($u['userId']) . '</span></p><input name="confirm" autocomplete="off" required><br><br><button class="bad">Kalıcı olarak sil</button></form>';
        $active = 'users';
        break;

    case 'purchases':
        $rows = db('SELECT i.platform, i.product_id, i.credits, i.created_at, i.order_id, u.id uid, u.name FROM iap_transactions i LEFT JOIN users u ON u.userId = i.user_id ORDER BY i.id DESC LIMIT 200') ?? [];
        $sum = db_one('SELECT COUNT(*) c, COALESCE(SUM(credits), 0) s FROM iap_transactions');
        echo '<h1>Satın almalar</h1><div class="grid"><div class="card"><b>' . (int) $sum['c'] . '</b><span>Toplam satın alma</span></div><div class="card"><b>' . (int) $sum['s'] . '</b><span>Satılan kredi</span></div></div><br>';
        echo '<div class="wrap"><table><tr><th>Tarih</th><th>Platform</th><th>Ürün</th><th>Kredi</th><th>Kullanıcı</th><th>Sipariş</th></tr>';
        foreach ($rows as $r) {
            echo '<tr><td>' . h(tr_time($r['created_at'])) . '</td><td>' . h($r['platform']) . '</td><td class="mono">' . h($r['product_id']) . '</td><td>' . (int) $r['credits'] . '</td><td>' . ($r['uid'] ? '<a href="/admin/?p=user&id=' . (int) $r['uid'] . '">' . h($r['name'] ?: '#' . $r['uid']) . '</a>' : '-') . '</td><td class="mono">' . h(short($r['order_id'], 22)) . '</td></tr>';
        }
        echo $rows ? '' : '<tr><td colspan="6" class="mut">Henüz satın alma yok.</td></tr>';
        echo '</table></div><p class="mut">Sandbox ve gerçek satın almalar bu tabloda birlikte görünür.</p>';
        $active = 'purchases';
        break;

    case 'push':
        $devs = (int) (db_one('SELECT COUNT(DISTINCT device_token) c FROM device_tokens')['c'] ?? 0);
        echo '<h1>Bildirim gönder</h1><p class="mut">Kayıtlı cihaz: ' . $devs . '. Bildirim gönderildiği anda kullanıcıların telefonuna düşer, geri alınamaz.</p>';
        echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="a" value="push_send">';
        echo '<label>Başlık (en çok 65)</label><input name="title" maxlength="65" required><label>Metin (en çok 240)</label><textarea name="body" rows="3" maxlength="240" required></textarea>';
        echo '<div class="row"><div><label>Hedef</label><select name="target"><option value="user">Tek kullanıcı</option><option value="all">Herkes</option></select></div><div><label>Kullanıcı kimliği (tek kullanıcı için)</label><input name="userId" class="mono"></div><div><label>Herkese göndermek için GONDER yazın</label><input name="confirm" autocomplete="off"></div></div><br><button>Gönder</button></form>';
        $active = 'push';
        break;

    case 'log':
        $rows = db('SELECT action, detail, ip, created_at FROM admin_log ORDER BY id DESC LIMIT 100') ?? [];
        echo '<h1>Yönetim kaydı</h1><div class="wrap"><table><tr><th>Tarih</th><th>İşlem</th><th>Ayrıntı</th><th>IP</th></tr>';
        foreach ($rows as $r) {
            echo '<tr><td>' . h(tr_time($r['created_at'])) . '</td><td>' . h($r['action']) . '</td><td>' . h($r['detail']) . '</td><td class="mono">' . h($r['ip']) . '</td></tr>';
        }
        echo '</table></div>';
        $active = 'log';
        break;

    default:
        $one = function ($sql) {
            return (int) (db_one($sql)['c'] ?? 0);
        };
        $days = function ($table, $col) {
            $got = [];
            foreach (db("SELECT DATE($col) d, COUNT(*) c FROM $table WHERE $col >= UTC_DATE() - INTERVAL 13 DAY GROUP BY d") ?? [] as $r) {
                $got[$r['d']] = (int) $r['c'];
            }
            $out = [];
            for ($i = 13; $i >= 0; $i--) {
                $d = gmdate('Y-m-d', strtotime("-$i day"));
                $out[$d] = $got[$d] ?? 0;
            }
            return $out;
        };
        $bars = function ($data) {
            $max = max(1, max($data));
            $s = '<div class="bar">';
            foreach ($data as $d => $c) {
                $s .= '<i title="' . h($d . ': ' . $c) . '" style="height:' . max(3, (int) round($c / $max * 100)) . '%"></i>';
            }
            return $s . '</div>';
        };
        echo '<h1>Pano</h1><div class="grid">';
        $cards = [
            ['Kullanıcı', $one('SELECT COUNT(*) c FROM users')],
            ['Son 24 saatte yeni', $one('SELECT COUNT(*) c FROM users WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY')],
            ['Rüya yorumu (toplam)', $one('SELECT COUNT(*) c FROM dream_history')],
            ['Son 24 saatte rüya', $one('SELECT COUNT(*) c FROM dream_history WHERE created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY')],
            ['Dağıtılmış kalan kredi', $one('SELECT COALESCE(SUM(token), 0) c FROM tokens')],
            ['Kredisi biten kullanıcı', $one('SELECT COUNT(*) c FROM tokens WHERE token <= 0')],
            ['Satın alma', $one('SELECT COUNT(*) c FROM iap_transactions')],
            ['Bildirim cihazı', $one('SELECT COUNT(DISTINCT device_token) c FROM device_tokens')],
        ];
        foreach ($cards as [$l, $v]) {
            echo '<div class="card"><b>' . $v . '</b><span>' . h($l) . '</span></div>';
        }
        echo '</div><h2>Son 14 gün: rüya yorumu</h2><div class="card">' . $bars($days('dream_history', 'created_at')) . '</div>';
        echo '<h2>Son 14 gün: yeni kullanıcı</h2><div class="card">' . $bars($days('users', 'created_at')) . '</div>';
        echo '<p class="mut">Tarot yorumları veritabanında saklanmadığı için burada sayılmaz.</p>';
        $active = 'dash';
}
$body = ob_get_clean();
render('Yönetim', $body, $active);
