<?php
declare(strict_types=1);
/**
 * Halaman diagnosis (hanya untuk admin yang sudah login).
 * Buka: /admin/cek.php   -- hapus file ini setelah masalah selesai.
 */
require __DIR__ . '/../inc/lib.php';
session_name('hxadm');
session_start();
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
if (empty($_SESSION['login'])) {
    http_response_code(403);
    exit('Masuk dulu lewat /admin/ di browser yang sama, lalu buka halaman ini lagi.');
}

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function izin(string $p): string { return is_file($p) || is_dir($p) ? substr(sprintf('%o', fileperms($p)), -4) : '-'; }
function ok(bool $b): string { return $b ? '<b style="color:#15803d">OK</b>' : '<b style="color:#b91c1c">TIDAK</b>'; }

$s   = pengaturan();
$idx = ROOT . '/index.php';
$idxSrc = is_file($idx) ? (string)file_get_contents($idx) : '';
$base = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/');

echo '<!DOCTYPE html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Diagnosis</title>
<body style="font:14px/1.5 system-ui;max-width:900px;margin:20px auto;padding:0 12px;background:#fbf1d6">
<h1 style="color:#c8701f">Diagnosis Madu Hexabrain</h1>';

echo '<h2>Server</h2><ul>';
echo '<li>Folder situs (ROOT): <code>' . e(ROOT) . '</code></li>';
echo '<li>PHP: ' . e(PHP_VERSION) . ' · upload_max_filesize: ' . e(ini_get('upload_max_filesize')) . ' · post_max_size: ' . e(ini_get('post_max_size')) . ' · GD: ' . (function_exists('imagecreatefromstring') ? 'ada' : 'tidak ada') . '</li>';
echo '<li>Folder data/ bisa ditulis: ' . ok(is_writable(DATA_DIR)) . ' (izin ' . e(izin(DATA_DIR)) . ')</li>';
$pf = db_path('pengaturan');
echo '<li>File pengaturan ada: ' . ok(is_file($pf)) . (is_file($pf) ? ' · terakhir diubah ' . date('d M Y H:i:s', filemtime($pf)) . ' WIB' : ' (belum pernah disimpan dari admin, memakai nilai bawaan)') . '</li>';
echo '<li>assets/uploads/ ada: ' . ok(is_dir(ROOT . '/assets/uploads')) . ' (izin ' . e(izin(ROOT . '/assets/uploads')) . ')</li>';
echo '</ul>';

echo '<h2>index.php (halaman depan)</h2><ul>';
echo '<li>Ada di folder yang sama dengan admin/: ' . ok(is_file($idx)) . '</li>';
echo '<li>Terakhir diubah: ' . (is_file($idx) ? date('d M Y H:i:s', filemtime($idx)) . ' WIB' : '-') . '</li>';
echo '<li>Membaca pengaturan dari admin: ' . ok(str_contains($idxSrc, 'pengaturan()')) . '</li>';
echo '<li>Versi terbaru (gambar halaman dari admin): ' . ok(str_contains($idxSrc, "\$pengaturan['halaman']")) . '</li>';
echo '<li>Versi terbaru (harga tombol otomatis): ' . ok(str_contains($idxSrc, 'hargaMulai')) . '</li>';
echo '</ul><p>Jika ada yang "TIDAK": upload ulang <code>index.php</code>, folder <code>inc/</code> dan <code>admin/</code> dari zip terbaru (jangan menimpa <code>data/</code> dan <code>assets/uploads/</code>).</p>';

function baris(string $label, string $path, string $base): void
{
    $abs = ROOT . '/' . $path; $ada = is_file($abs);
    $url = $base . '/' . $path;
    echo '<tr><td>' . e($label) . '</td><td><code>' . e($path) . '</code></td><td>' . ok($ada) . '</td><td>'
        . ($ada ? e(izin($abs)) . ' · ' . round(filesize($abs) / 1024) . ' KB' : '-') . '</td><td>'
        . '<a href="' . e($url) . '" target="_blank" rel="noopener">buka</a></td><td>'
        . ($ada ? '<img src="' . e($url) . '?v=' . filemtime($abs) . '" style="height:48px">' : '') . '</td></tr>';
}
$th = '<tr style="text-align:left"><th>Item</th><th>Lokasi file</th><th>Ada</th><th>Izin · ukuran</th><th>Tes</th><th>Pratinjau</th></tr>';
echo '<h2>Foto produk (form pesanan)</h2><table border="1" cellpadding="5" style="border-collapse:collapse;background:#fff">' . $th;
foreach ($s['produk'] as $p) baris($p['nama'] . ($p['aktif'] ? '' : ' (nonaktif)'), (string)$p['gambar'], $base);
echo '</table><h2>Gambar halaman</h2><table border="1" cellpadding="5" style="border-collapse:collapse;background:#fff">' . $th;
foreach ($s['halaman'] as $i => $h) baris('#' . ($i + 1) . ($h['aktif'] ? '' : ' (disembunyikan)'), (string)$h['gambar'], $base);
echo '</table><p>Klik "buka": jika muncul error 403/404 padahal kolom "Ada" bernilai OK, masalahnya di izin file atau aturan server. Izin yang benar: file 0644, folder 0755.</p>';

echo '<h2>Isi assets/uploads/</h2><pre style="background:#fff;padding:8px">';
foreach (glob(ROOT . '/assets/uploads/*') ?: [] as $f) echo e(basename($f)) . '  ' . izin($f) . '  ' . round(filesize($f) / 1024) . " KB\n";
echo '</pre><p style="color:#b91c1c"><b>Hapus file admin/cek.php setelah selesai.</b></p>';
