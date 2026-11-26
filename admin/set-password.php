<?php
// Yönetim paneli parolasını değiştirir: sudo php /var/www/ruyatabiri/admin/set-password.php
// Parolayı komut satırına yazmaz, sorar; /etc/ruyatabiri.env içindeki ADMIN_PASSWORD_HASH satırını günceller.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$file = getenv('RUYA_ENV_FILE') ?: '/etc/ruyatabiri.env';
if (!is_writable($file)) {
    fwrite(STDERR, "Yazılamıyor: $file (sudo ile çalıştırın)\n");
    exit(1);
}
echo 'Yeni parola (en az 12 karakter): ';
system('stty -echo');
$pw = trim((string) fgets(STDIN));
system('stty echo');
echo "\n";
if (strlen($pw) < 12) {
    fwrite(STDERR, "Parola çok kısa.\n");
    exit(1);
}
$line = 'ADMIN_PASSWORD_HASH=' . password_hash($pw, PASSWORD_BCRYPT);
$lines = file($file, FILE_IGNORE_NEW_LINES);
$done = false;
foreach ($lines as $i => $l) {
    if (strpos($l, 'ADMIN_PASSWORD_HASH=') === 0) {
        $lines[$i] = $line;
        $done = true;
    }
}
if (!$done) {
    $lines[] = $line;
}
file_put_contents($file, implode("\n", $lines) . "\n");
echo "Parola güncellendi.\n";
