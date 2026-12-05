<?php
declare(strict_types=1);
require __DIR__ . '/../inc/lib.php';

// ---------- Sesi & header keamanan ----------
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('hxadm');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') ?: '/',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.gc_maxlifetime', '32400'); // 9 jam; batas sebenarnya diatur di bawah (SESI_IDLE / SESI_MAKS)
session_start();
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
function csrf(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }

function flash(string $tipe, string $pesan): void { $_SESSION['flash'] = [$tipe, $pesan]; }
function ke(string $url) { header('Location: ' . $url); exit; }

$self = $_SERVER['SCRIPT_NAME'];
$admin = db_read('admin', []);

// ---------- Masa berlaku sesi & "Ingat saya" ----------
const SESI_IDLE  = 1800;   // detik: 30 menit tanpa aktivitas -> keluar otomatis
const SESI_MAKS  = 28800;  // detik: maksimal 8 jam sejak masuk (tanpa "Ingat saya")
const INGAT_HARI = 30;     // lama "Ingat saya"

function cookie_path(): string { return rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') ?: '/'; }
function set_cookie_ingat(string $nilai, int $exp): void
{
    setcookie('hxrem', $nilai, ['expires' => $exp, 'path' => cookie_path(), 'secure' => $GLOBALS['https'], 'httponly' => true, 'samesite' => 'Lax']);
}
function hapus_cookie_ingat(): void { set_cookie_ingat('', time() - 3600); }

/** Token "Ingat saya": cookie = pemilih.token; di server hanya disimpan hash-nya. */
function buat_token_ingat(): void
{
    $sel = bin2hex(random_bytes(8)); $tok = bin2hex(random_bytes(24)); $exp = time() + INGAT_HARI * 86400;
    db_update('ingat', function (array $t) use ($sel, $tok, $exp) {
        foreach ($t as $k => $v) { if (($v['exp'] ?? 0) < time()) unset($t[$k]); }
        if (count($t) > 50) $t = array_slice($t, -49, null, true);
        $t[$sel] = ['h' => hash('sha256', $tok), 'exp' => $exp];
        return $t;
    });
    set_cookie_ingat($sel . '.' . $tok, $exp);
}
function cabut_token_ingat(bool $semua = false): void
{
    $sel = preg_match('/^([a-f0-9]{16})\./', (string)($_COOKIE['hxrem'] ?? ''), $m) ? $m[1] : null;
    db_update('ingat', function (array $t) use ($semua, $sel) {
        if ($semua) return [];
        if ($sel) unset($t[$sel]);
        return $t;
    });
    hapus_cookie_ingat();
}
function mulai_sesi(bool $ingat): void
{
    session_regenerate_id(true);
    $_SESSION['login'] = true; $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $_SESSION['mulai'] = time(); $_SESSION['terakhir'] = time(); $_SESSION['ingat'] = $ingat;
    if ($ingat) buat_token_ingat();
}
function akhiri_sesi(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => cookie_path(), 'secure' => $GLOBALS['https'], 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
function masuk_via_cookie(): bool
{
    if (!preg_match('/^([a-f0-9]{16})\.([a-f0-9]{48})$/', (string)($_COOKIE['hxrem'] ?? ''), $m)) return false;
    $ok = false; $baru = ''; $exp = time() + INGAT_HARI * 86400;
    db_update('ingat', function (array $t) use ($m, &$ok, &$baru, $exp) {
        foreach ($t as $k => $v) { if (($v['exp'] ?? 0) < time()) unset($t[$k]); }
        if (isset($t[$m[1]]) && hash_equals((string)$t[$m[1]]['h'], hash('sha256', $m[2]))) {
            $ok = true; $baru = bin2hex(random_bytes(24));
            $t[$m[1]] = ['h' => hash('sha256', $baru), 'exp' => $exp]; // token diganti tiap dipakai
        }
        return $t;
    });
    if (!$ok) { hapus_cookie_ingat(); return false; }
    session_regenerate_id(true);
    $_SESSION['login'] = true; $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $_SESSION['mulai'] = time(); $_SESSION['terakhir'] = time(); $_SESSION['ingat'] = true;
    set_cookie_ingat($m[1] . '.' . $baru, $exp);
    return true;
}

$sesiHabis = false;
if (!empty($_SESSION['login'])) {
    $now = time(); $ingatSesi = !empty($_SESSION['ingat']);
    $diam = $now - (int)($_SESSION['terakhir'] ?? 0);
    // ?sesi=habis berasal dari JavaScript yang sudah menghitung sesi habis: jam browser & server bisa selisih beberapa detik
    $idle = !$ingatSesi && ($diam > SESI_IDLE || (($_GET['sesi'] ?? '') === 'habis' && $diam >= SESI_IDLE - 10));
    $maks = $now - (int)($_SESSION['mulai'] ?? 0) > ($ingatSesi ? INGAT_HARI * 86400 : SESI_MAKS);
    if ($idle || $maks) {
        akhiri_sesi();
        $sesiHabis = true;
    } elseif (!isset($_GET['cek'])) {
        $_SESSION['terakhir'] = $now; // aktivitas memperpanjang sesi
    }
}
if (empty($_SESSION['login'])) {
    masuk_via_cookie();
}
if (empty($_SESSION['login']) && $sesiHabis) {
    flash('err', 'Sesi Anda sudah habis. Silakan masuk lagi.');
}
$login = !empty($_SESSION['login']);

// Pemeriksaan sesi oleh JavaScript: ?ping=1 memperpanjang, ?cek=1 hanya memeriksa
if (isset($_GET['ping']) || isset($_GET['cek'])) {
    header('Content-Type: application/json');
    if (!$login) { http_response_code(401); exit('{"sisa":0}'); }
    $sisa = !empty($_SESSION['ingat']) ? INGAT_HARI * 86400 : max(0, SESI_IDLE - (time() - (int)$_SESSION['terakhir']));
    exit(json_encode(['sisa' => $sisa]));
}

// ---------- Batas percobaan login ----------
function ip_key(): string { return sha1($_SERVER['REMOTE_ADDR'] ?? 'x'); }
function terkunci(): int
{
    $t = db_read('throttle', [])[ip_key()] ?? null;
    return ($t && ($t['sampai'] ?? 0) > time()) ? (int)$t['sampai'] - time() : 0;
}
function gagal_login(): void
{
    db_update('throttle', function (array $t) {
        $k = ip_key();
        foreach ($t as $kk => $v) { if (($v['ts'] ?? 0) < time() - 86400) unset($t[$kk]); }
        $n = (($t[$k]['n'] ?? 0) + 1);
        $t[$k] = ['n' => $n >= 5 ? 0 : $n, 'sampai' => $n >= 5 ? time() + 900 : 0, 'ts' => time()];
        return $t;
    });
}

// ---------- Upload gambar produk ----------
function kecilkan_gambar(string $path, string $ext, int $lebarMaks): void
{
    if (!function_exists('imagecreatefromstring')) return;
    [$w, $h] = getimagesize($path);
    if ($w <= $lebarMaks) return;
    // perkiraan memori yang dibutuhkan GD; lewati jika hosting tidak cukup (gambar tetap dipakai apa adanya)
    $lim = ini_get('memory_limit');
    $batas = $lim === '-1' ? PHP_INT_MAX : (int)$lim * (['g' => 1073741824, 'm' => 1048576, 'k' => 1024][strtolower(substr($lim, -1))] ?? 1);
    if ($w * $h * 5 + memory_get_usage() > $batas * 0.9) return;
    $src = @imagecreatefromstring((string)file_get_contents($path));
    if (!$src) return;
    $nh = (int)round($h * $lebarMaks / $w);
    $dst = imagecreatetruecolor($lebarMaks, $nh);
    if ($ext !== 'jpg') { imagealphablending($dst, false); imagesavealpha($dst, true); }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $lebarMaks, $nh, $w, $h);
    if ($ext === 'jpg') imagejpeg($dst, $path, 85);
    elseif ($ext === 'png') imagepng($dst, $path, 6);
    elseif ($ext === 'webp' && function_exists('imagewebp')) imagewebp($dst, $path, 85);
    imagedestroy($src); imagedestroy($dst);
}

function simpan_gambar(array $f, int $maks = 3 * 1024 * 1024, int $lebarMaks = 0): ?string
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE)
        throw new RuntimeException('File melebihi batas upload server (' . ini_get('upload_max_filesize') . '). Perkecil ukurannya atau naikkan upload_max_filesize di pengaturan PHP hosting.');
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Upload gambar gagal (kode ' . $f['error'] . ').');
    if ($f['size'] > $maks) throw new RuntimeException('Ukuran gambar maksimal ' . round($maks / 1048576) . ' MB.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext || !@getimagesize($f['tmp_name'])) throw new RuntimeException('Gambar harus berformat JPG, PNG atau WebP.');
    $dir = ROOT . '/assets/uploads';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @chmod($dir, 0755);
    if (!is_file($dir . '/.htaccess')) {
        // hanya aktif di Apache 2.4+; di server lain diabaikan (tidak menyebabkan error 500)
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  <FilesMatch \"\\.(php|phtml|phar)$\">\n    Require all denied\n  </FilesMatch>\n</IfModule>\n");
    }
    $nama = bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$nama")) throw new RuntimeException('Gambar tidak bisa disimpan. Cek izin folder assets/uploads/.');
    @chmod("$dir/$nama", 0644); // file upload bawaan PHP berizin 0600 -> web server bisa menolak (403) di hosting
    if ($lebarMaks > 0) kecilkan_gambar("$dir/$nama", $ext, $lebarMaks);
    return 'assets/uploads/' . $nama;
}
function hapus_gambar_upload(string $path): void
{
    if (preg_match('#^assets/uploads/[a-f0-9]{16}\.(jpg|png|webp)$#', $path)) @unlink(ROOT . '/' . $path);
}

// ============================================================
//  AKSI (POST)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        if (!$login && !in_array((string)($_POST['aksi'] ?? ''), ['login', 'setup'], true)) {
            flash('err', 'Sesi Anda sudah habis. Silakan masuk lagi.'); // misalnya form dikirim setelah sesi berakhir
            ke($self);
        }
        http_response_code(400);
        exit('Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    }
    $aksi = (string)($_POST['aksi'] ?? '');
    $balik = $self;

    try {
        // ----- Belum login -----
        if (!$login) {
            if ($aksi === 'setup' && !$admin) {
                $p1 = (string)($_POST['pw'] ?? ''); $p2 = (string)($_POST['pw2'] ?? '');
                if (strlen($p1) < 10) throw new RuntimeException('Password minimal 10 karakter.');
                if ($p1 !== $p2) throw new RuntimeException('Konfirmasi password tidak sama.');
                db_update('admin', fn() => ['hash' => password_hash($p1, PASSWORD_DEFAULT)]);
                mulai_sesi(false);
                ke($self);
            }
            if ($aksi === 'login') {
                if ($w = terkunci()) throw new RuntimeException('Terlalu banyak percobaan. Coba lagi dalam ' . ceil($w / 60) . ' menit.');
                $ok = $admin && password_verify((string)($_POST['pw'] ?? ''), (string)($admin['hash'] ?? ''));
                if (!$ok) { gagal_login(); usleep(400000); throw new RuntimeException('Password salah.'); }
                db_update('throttle', function (array $t) { unset($t[ip_key()]); return $t; });
                cabut_token_ingat(); // buang token lama di perangkat ini
                mulai_sesi(!empty($_POST['ingat']));
                ke($self);
            }
            ke($self);
        }

        // ----- Sudah login -----
        switch ($aksi) {
            case 'logout':
                cabut_token_ingat();
                akhiri_sesi();
                ke($self);

            case 'status':
                $no = (int)$_POST['no']; $st = (string)$_POST['status'];
                if (!isset(STATUS_PESANAN[$st])) throw new RuntimeException('Status tidak dikenal.');
                db_update('pesanan', function (array $l) use ($no, $st) {
                    foreach ($l as &$o) if ((int)$o['no'] === $no) $o['status'] = $st;
                    return $l;
                });
                flash('ok', "Pesanan #$no ditandai " . STATUS_PESANAN[$st] . '.');
                $balik = (string)($_POST['kembali'] ?? $self);
                break;

            case 'hapus_pesanan':
                $no = (int)$_POST['no'];
                db_update('pesanan', fn(array $l) => array_values(array_filter($l, fn($o) => (int)$o['no'] !== $no)));
                flash('ok', "Pesanan #$no dihapus.");
                $balik = (string)($_POST['kembali'] ?? $self);
                break;

            case 'produk_simpan':
            case 'produk_tambah':
                $nama  = trim((string)($_POST['nama'] ?? ''));
                $harga = (int)preg_replace('/\D/', '', (string)($_POST['harga'] ?? '0'));
                $qty   = max(0, min(99, (int)($_POST['qty'] ?? 0)));
                $aktif = !empty($_POST['aktif']);
                if ($nama === '' || mb_strlen($nama) > 80) throw new RuntimeException('Nama produk wajib diisi (maks. 80 karakter).');
                if ($harga < 1 || $harga > 100000000) throw new RuntimeException('Harga tidak valid.');
                $gambarBaru = simpan_gambar($_FILES['gambar'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
                $id = (string)($_POST['id'] ?? '');
                $galat = null; $hapusFile = null;

                db_update('pengaturan', function (array $s) use ($aksi, $id, $nama, $harga, $qty, $aktif, $gambarBaru, &$galat, &$hapusFile) {
                    if (empty($s['produk'])) $s = pengaturan_default();
                    $asli = $s;
                    if ($aksi === 'produk_tambah') {
                        $s['produk'][] = ['id' => 'p' . bin2hex(random_bytes(3)), 'nama' => $nama, 'harga' => $harga,
                            'gambar' => $gambarBaru ?? '', 'qty' => $qty, 'aktif' => $aktif];
                    } else {
                        $ditemukan = false;
                        foreach ($s['produk'] as &$p) {
                            if ($p['id'] !== $id) continue;
                            $ditemukan = true;
                            if ($gambarBaru !== null) { $hapusFile = $p['gambar']; $p['gambar'] = $gambarBaru; }
                            $p['nama'] = $nama; $p['harga'] = $harga; $p['qty'] = $qty; $p['aktif'] = $aktif;
                        }
                        unset($p);
                        if (!$ditemukan) $galat = 'Produk tidak ditemukan.';
                    }
                    if (!array_filter($s['produk'], fn($p) => $p['aktif'])) { $galat = 'Minimal satu produk harus aktif.'; return $asli; }
                    return $s;
                }, pengaturan_default());
                if ($galat) { if ($gambarBaru) hapus_gambar_upload($gambarBaru); throw new RuntimeException($galat); }
                if ($hapusFile) hapus_gambar_upload($hapusFile);
                flash('ok', $aksi === 'produk_tambah' ? 'Produk ditambahkan.' : 'Produk disimpan.');
                $balik = $self . '?p=produk';
                break;

            case 'produk_hapus':
                $id = (string)$_POST['id']; $galat = null; $hapusFile = null;
                db_update('pengaturan', function (array $s) use ($id, &$galat, &$hapusFile) {
                    if (empty($s['produk'])) $s = pengaturan_default();
                    $sisa = array_values(array_filter($s['produk'], fn($p) => $p['id'] !== $id));
                    if (!array_filter($sisa, fn($p) => $p['aktif'])) { $galat = 'Minimal satu produk aktif harus tersisa.'; return $s; }
                    foreach ($s['produk'] as $p) if ($p['id'] === $id) $hapusFile = $p['gambar'];
                    $s['produk'] = $sisa;
                    return $s;
                }, pengaturan_default());
                if ($galat) throw new RuntimeException($galat);
                if ($hapusFile) hapus_gambar_upload($hapusFile);
                flash('ok', 'Produk dihapus.');
                $balik = $self . '?p=produk';
                break;

            case 'hal_simpan':
            case 'hal_tambah':
                $alt   = trim(mb_substr((string)($_POST['alt'] ?? ''), 0, 250));
                $aktif = !empty($_POST['aktif']); $cta = !empty($_POST['cta']);
                $baru  = simpan_gambar($_FILES['gambar'] ?? ['error' => UPLOAD_ERR_NO_FILE], 6 * 1024 * 1024, 1080);
                if ($aksi === 'hal_tambah' && $baru === null) throw new RuntimeException('Pilih gambar yang akan ditambahkan.');
                $id = (string)($_POST['id'] ?? ''); $hapusFile = null; $galat = null;
                $pos = isset($_POST['posisi']) && $_POST['posisi'] !== '' ? (int)$_POST['posisi'] : null;
                db_update('pengaturan', function (array $s) use ($aksi, $id, $alt, $aktif, $cta, $baru, $pos, &$hapusFile, &$galat) {
                    if (empty($s['produk'])) $s = pengaturan_default();
                    $s['halaman'] = $s['halaman'] ?? halaman_default();
                    [$w, $h] = $baru ? array_slice(getimagesize(ROOT . '/' . $baru), 0, 2) : [0, 0];
                    if ($aksi === 'hal_tambah') {
                        $item = ['id' => 'h' . bin2hex(random_bytes(3)), 'gambar' => $baru, 'w' => $w, 'h' => $h, 'aktif' => true, 'cta' => $cta, 'alt' => $alt];
                        $n = count($s['halaman']);
                        if ($pos === null || $pos < 0 || $pos > $n) $pos = $n;
                        array_splice($s['halaman'], $pos, 0, [$item]);
                        return $s;
                    }
                    $ada = false;
                    foreach ($s['halaman'] as &$x) {
                        if ($x['id'] !== $id) continue;
                        $ada = true;
                        if ($baru) { $hapusFile = $x['gambar']; $x['gambar'] = $baru; $x['w'] = $w; $x['h'] = $h; }
                        $x['alt'] = $alt; $x['aktif'] = $aktif; $x['cta'] = $cta;
                    }
                    unset($x);
                    if (!$ada) $galat = 'Gambar tidak ditemukan.';
                    return $s;
                }, pengaturan_default());
                if ($galat) { if ($baru) hapus_gambar_upload($baru); throw new RuntimeException($galat); }
                if ($hapusFile) hapus_gambar_upload($hapusFile);
                flash('ok', $aksi === 'hal_tambah' ? 'Gambar ditambahkan.' : 'Gambar disimpan.');
                $balik = $self . '?p=halaman';
                break;

            case 'hal_hapus':
                $id = (string)$_POST['id']; $hapusFile = null; $galat = null;
                db_update('pengaturan', function (array $s) use ($id, &$hapusFile, &$galat) {
                    if (empty($s['produk'])) $s = pengaturan_default();
                    $s['halaman'] = $s['halaman'] ?? halaman_default();
                    if (count($s['halaman']) <= 1) { $galat = 'Minimal satu gambar harus tersisa.'; return $s; }
                    foreach ($s['halaman'] as $x) if ($x['id'] === $id) $hapusFile = $x['gambar'];
                    $s['halaman'] = array_values(array_filter($s['halaman'], fn($x) => $x['id'] !== $id));
                    return $s;
                }, pengaturan_default());
                if ($galat) throw new RuntimeException($galat);
                if ($hapusFile) hapus_gambar_upload($hapusFile);
                flash('ok', 'Gambar dihapus.');
                $balik = $self . '?p=halaman';
                break;

            case 'hal_naik':
            case 'hal_turun':
                $id = (string)$_POST['id'];
                db_update('pengaturan', function (array $s) use ($aksi, $id) {
                    if (empty($s['produk'])) $s = pengaturan_default();
                    $l = $s['halaman'] ?? halaman_default();
                    foreach ($l as $i => $x) {
                        if ($x['id'] !== $id) continue;
                        $j = $aksi === 'hal_naik' ? $i - 1 : $i + 1;
                        if (isset($l[$j])) { [$l[$i], $l[$j]] = [$l[$j], $l[$i]]; }
                        break;
                    }
                    $s['halaman'] = $l; return $s;
                }, pengaturan_default());
                $balik = $self . '?p=halaman';
                break;

            case 'wa':
                $wa = normalisasi_wa((string)($_POST['wa'] ?? ''));
                if (strlen($wa) < 9 || strlen($wa) > 15) throw new RuntimeException('Nomor WhatsApp tidak valid.');
                db_update('pengaturan', function (array $s) use ($wa) {
                    if (empty($s['produk'])) $s = pengaturan_default();
                    $s['admin_wa'] = $wa; return $s;
                }, pengaturan_default());
                flash('ok', 'Nomor WhatsApp admin disimpan.');
                $balik = $self . '?p=pengaturan';
                break;

            case 'password':
                if (!password_verify((string)$_POST['lama'], (string)($admin['hash'] ?? ''))) throw new RuntimeException('Password lama salah.');
                $p1 = (string)$_POST['baru'];
                if (strlen($p1) < 10) throw new RuntimeException('Password baru minimal 10 karakter.');
                if ($p1 !== (string)$_POST['ulang']) throw new RuntimeException('Konfirmasi password tidak sama.');
                db_update('admin', fn() => ['hash' => password_hash($p1, PASSWORD_DEFAULT)]);
                session_regenerate_id(true);
                cabut_token_ingat(true); $_SESSION['ingat'] = false; // semua perangkat "ingat saya" dikeluarkan
                flash('ok', 'Password diganti. Semua perangkat yang memakai "Ingat saya" harus masuk ulang.');
                $balik = $self . '?p=pengaturan';
                break;
        }
    } catch (Throwable $ex) {
        flash('err', $ex->getMessage());
        if (!$login) $balik = $self;
        elseif ($aksi === 'wa' || $aksi === 'password') $balik = $self . '?p=pengaturan';
        elseif (str_starts_with($aksi, 'produk')) $balik = $self . '?p=produk';
        elseif (str_starts_with($aksi, 'hal_')) $balik = $self . '?p=halaman';
        else $balik = (string)($_POST['kembali'] ?? $self);
    }
    // hanya izinkan redirect ke dalam halaman admin ini
    if (!str_starts_with($balik, $self)) $balik = $self;
    ke($balik);
}

// ============================================================
//  EKSPOR CSV
// ============================================================
function urut_pesanan(): array { $l = db_read('pesanan', []); usort($l, fn($a, $b) => $b['no'] <=> $a['no']); return $l; }
function ringkas_item(array $o): string
{
    return implode('; ', array_map(fn($i) => $i['nama'] . ' x' . $i['qty'], $o['items'] ?? []));
}

if ($login && ($_GET['p'] ?? '') === 'export') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="pesanan-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['No', 'Waktu', 'Nama', 'WhatsApp', 'Kecamatan', 'Alamat', 'Produk', 'Total', 'Status']);
    $aman = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : $v; // cegah formula injection di Excel
    foreach (array_reverse(urut_pesanan()) as $o) {
        fputcsv($out, [$o['no'], date('Y-m-d H:i', strtotime($o['waktu'])), $aman($o['nama']), $aman($o['wa']),
            $aman($o['kecamatan']), $aman($o['alamat']), $aman(ringkas_item($o)), $o['total'], STATUS_PESANAN[$o['status']] ?? $o['status']]);
    }
    exit;
}

// ============================================================
//  TAMPILAN
// ============================================================
$p = (string)($_GET['p'] ?? 'pesanan');
if (!in_array($p, ['pesanan', 'produk', 'halaman', 'pengaturan'], true)) $p = 'pesanan';
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

function head(string $judul): void { ?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= e($judul) ?> · Admin Madu Hexabrain</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com"></script>
<script>tailwind.config={theme:{extend:{colors:{brand:{DEFAULT:'#c8701f',dark:'#a85a12'}},fontFamily:{sans:['Nunito','system-ui','sans-serif']}}}};</script>
</head>
<body class="bg-[#fbf1d6] font-sans text-stone-800 min-h-screen">
<?php }

function foot(): void { echo "</body></html>"; }

function flash_html(?array $f): void
{
    if (!$f) return;
    $c = $f[0] === 'ok' ? 'bg-green-50 border-green-300 text-green-800' : 'bg-red-50 border-red-300 text-red-800';
    echo '<div role="status" class="mb-4 rounded-lg border px-4 py-3 text-sm font-semibold ' . $c . '">' . e($f[1]) . '</div>';
}

// ---------- Belum login ----------
if (!$login) {
    head($admin ? 'Masuk' : 'Buat Password'); ?>
<main class="mx-auto flex min-h-screen max-w-sm flex-col justify-center px-5 py-10">
  <div class="rounded-2xl border-2 border-amber-200 bg-white p-6 shadow-lg">
    <h1 class="text-center text-2xl font-extrabold text-brand">Admin Hexabrain</h1>
    <p class="mb-5 mt-1 text-center text-sm text-stone-500"><?= $admin ? 'Masukkan password untuk masuk.' : 'Belum ada password. Buat password admin pertama Anda.' ?></p>
    <?php if (!$flash && ($_GET['sesi'] ?? '') === 'habis') flash_html(['err', 'Sesi Anda sudah habis karena tidak aktif. Silakan masuk lagi.']); flash_html($flash); ?>
    <form method="post" class="space-y-4">
      <?= csrf() ?>
      <input type="hidden" name="aksi" value="<?= $admin ? 'login' : 'setup' ?>">
      <div>
        <label for="pw" class="mb-1 block text-sm font-bold">Password</label>
        <input id="pw" name="pw" type="password" required autofocus autocomplete="<?= $admin ? 'current-password' : 'new-password' ?>" <?= $admin ? '' : 'minlength="10"' ?>
               class="w-full rounded-lg border border-amber-200 bg-[#fffaf0] px-3 py-3 focus:outline-none focus:ring-2 focus:ring-brand/50">
      </div>
      <?php if (!$admin): ?>
      <div>
        <label for="pw2" class="mb-1 block text-sm font-bold">Ulangi password (min. 10 karakter)</label>
        <input id="pw2" name="pw2" type="password" required minlength="10" autocomplete="new-password"
               class="w-full rounded-lg border border-amber-200 bg-[#fffaf0] px-3 py-3 focus:outline-none focus:ring-2 focus:ring-brand/50">
      </div>
      <?php else: ?>
      <label class="flex cursor-pointer items-start gap-2 text-sm">
        <input type="checkbox" name="ingat" value="1" class="mt-0.5 h-4 w-4 shrink-0 accent-[#c8701f]">
        <span><b>Ingat saya</b> selama <?= INGAT_HARI ?> hari di perangkat ini.<br>
          <span class="text-xs text-stone-500">Jangan dicentang di komputer umum. Tanpa ini, Anda keluar otomatis setelah <?= (int)round(SESI_IDLE / 60) ?> menit tidak aktif.</span></span>
      </label>
      <?php endif; ?>
      <button class="w-full rounded-xl bg-brand py-3 text-lg font-extrabold text-white shadow-[0_5px_0_#a85a12] active:translate-y-1 active:shadow-none"><?= $admin ? 'Masuk' : 'Simpan & Masuk' ?></button>
    </form>
  </div>
</main>
<?php foot(); exit; }

// ---------- Sudah login: kerangka ----------
function nav_item(string $kode, string $label, string $aktif, string $self): string
{
    $c = $kode === $aktif ? 'bg-brand text-white' : 'text-stone-700 hover:bg-amber-100';
    return '<a href="' . e($self) . ($kode === 'pesanan' ? '' : '?p=' . $kode) . '" class="rounded-lg px-3 py-2 text-sm font-bold ' . $c . '"' . ($kode === $aktif ? ' aria-current="page"' : '') . '>' . $label . '</a>';
}

head(ucfirst($p)); ?>
<header class="border-b-2 border-amber-200 bg-white">
  <div class="mx-auto flex max-w-5xl flex-wrap items-center gap-2 px-4 py-3">
    <span class="mr-2 text-lg font-extrabold text-brand">Admin Hexabrain</span>
    <nav class="flex flex-wrap gap-1" aria-label="Menu admin">
      <?= nav_item('pesanan', 'Pesanan', $p, $self) ?>
      <?= nav_item('produk', 'Produk', $p, $self) ?>
      <?= nav_item('halaman', 'Gambar Halaman', $p, $self) ?>
      <?= nav_item('pengaturan', 'Pengaturan', $p, $self) ?>
    </nav>
    <div class="ml-auto flex items-center gap-2">
      <a href="<?= e(rtrim(dirname(dirname($self)), '/') . '/') ?>" target="_blank" rel="noopener" class="text-sm font-bold text-brand hover:underline">Lihat halaman ↗</a>
      <form method="post"><?= csrf() ?><input type="hidden" name="aksi" value="logout">
        <button class="rounded-lg border border-amber-300 px-3 py-2 text-sm font-bold hover:bg-amber-50">Keluar</button></form>
    </div>
  </div>
</header>
<main class="mx-auto max-w-5xl px-4 py-6">
<?php flash_html($flash);

// ============================ PESANAN ============================
if ($p === 'pesanan'):
    $semua = urut_pesanan();
    $hari  = date('Y-m-d');
    $stat  = array_fill_keys(array_keys(STATUS_PESANAN), 0);
    $omzet = 0; $hariIni = 0;
    foreach ($semua as $o) {
        $stat[$o['status']] = ($stat[$o['status']] ?? 0) + 1;
        if ($o['status'] !== 'batal') $omzet += (int)$o['total'];
        if (substr($o['waktu'], 0, 10) === $hari) $hariIni++;
    }
    $fs = (string)($_GET['status'] ?? ''); $q = trim((string)($_GET['q'] ?? ''));
    $list = array_values(array_filter($semua, function ($o) use ($fs, $q) {
        if ($fs !== '' && $o['status'] !== $fs) return false;
        if ($q === '') return true;
        $hay = mb_strtolower($o['no'] . ' ' . $o['nama'] . ' ' . $o['wa'] . ' ' . $o['kecamatan'] . ' ' . $o['alamat'] . ' ' . ringkas_item($o));
        return str_contains($hay, mb_strtolower(ltrim($q, '#')));
    }));
    $perHal = 15; $total = count($list); $hal = max(1, min((int)($_GET['h'] ?? 1), max(1, (int)ceil($total / $perHal))));
    $tampil = array_slice($list, ($hal - 1) * $perHal, $perHal);
    $qs = fn(array $x) => '?' . http_build_query(array_filter(array_merge(['status' => $fs, 'q' => $q], $x), fn($v) => $v !== '' && $v !== null));
    $kembali = $self . $qs(['h' => $hal > 1 ? $hal : null]);
?>
  <section class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4" aria-label="Ringkasan">
    <?php foreach ([['Pesanan hari ini', $hariIni], ['Pesanan baru', $stat['baru']], ['Total pesanan', count($semua)], ['Omzet (tanpa batal)', 'Rp ' . rupiah($omzet)]] as [$l, $v]): ?>
      <div class="rounded-xl border-2 border-amber-200 bg-white p-4"><p class="text-xs font-bold uppercase tracking-wide text-stone-500"><?= e($l) ?></p><p class="mt-1 text-2xl font-extrabold text-brand"><?= e($v) ?></p></div>
    <?php endforeach; ?>
  </section>

  <form method="get" class="mb-4 flex flex-wrap gap-2">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Cari pesanan…" aria-label="Cari pesanan"
           class="min-w-0 flex-1 rounded-lg border border-amber-200 bg-white px-3 py-2 focus:outline-none focus:ring-2 focus:ring-brand/50">
    <select name="status" aria-label="Filter status" class="rounded-lg border border-amber-200 bg-white px-3 py-2">
      <option value="">Semua status</option>
      <?php foreach (STATUS_PESANAN as $k => $l): ?><option value="<?= $k ?>" <?= $fs === $k ? 'selected' : '' ?>><?= $l ?> (<?= $stat[$k] ?>)</option><?php endforeach; ?>
    </select>
    <button class="rounded-lg bg-brand px-4 py-2 font-bold text-white">Cari</button>
    <a href="<?= e($self) ?>?p=export" class="rounded-lg border border-brand px-4 py-2 font-bold text-brand hover:bg-amber-50">Unduh CSV</a>
  </form>

  <?php if (!$tampil): ?>
    <div class="rounded-xl border-2 border-dashed border-amber-300 bg-white/60 p-10 text-center text-stone-500">
      <?= $semua ? 'Tidak ada pesanan yang cocok.' : 'Belum ada pesanan. Pesanan akan muncul di sini setiap kali pembeli menekan "Saya Mau Dong!".' ?>
    </div>
  <?php endif; ?>

  <div class="space-y-3">
  <?php foreach ($tampil as $o):
      $wa = normalisasi_wa($o['wa']);
      $chat = 'https://wa.me/' . $wa . '?text=' . rawurlencode("Halo Kak {$o['nama']}, terima kasih sudah memesan Madu Hexabrain (Pesanan #{$o['no']}). Total pesanan: Rp " . rupiah((int)$o['total']) . ". Mohon konfirmasi alamat pengiriman ya, Kak.");
      $warna = ['baru' => 'bg-amber-100 text-amber-800', 'diproses' => 'bg-sky-100 text-sky-800', 'dikirim' => 'bg-indigo-100 text-indigo-800', 'selesai' => 'bg-green-100 text-green-800', 'batal' => 'bg-stone-200 text-stone-600'][$o['status']] ?? 'bg-stone-100';
  ?>
    <article class="rounded-xl border-2 border-amber-200 bg-white p-4" aria-label="Pesanan <?= (int)$o['no'] ?>">
      <div class="flex flex-wrap items-center gap-2">
        <h2 class="text-lg font-extrabold">#<?= (int)$o['no'] ?> · <?= e($o['nama']) ?></h2>
        <span class="rounded-full px-2.5 py-0.5 text-xs font-extrabold <?= $warna ?>"><?= e(STATUS_PESANAN[$o['status']] ?? $o['status']) ?></span>
        <time class="ml-auto text-xs text-stone-500" datetime="<?= e($o['waktu']) ?>"><?= date('d M Y, H:i', strtotime($o['waktu'])) ?> WIB</time>
      </div>
      <div class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
        <div>
          <p><span class="font-bold">WhatsApp:</span> <a class="text-brand underline" href="<?= e($chat) ?>" target="_blank" rel="noopener"><?= e($o['wa']) ?></a></p>
          <p class="mt-1"><span class="font-bold">Kecamatan:</span> <?= e($o['kecamatan']) ?></p>
          <p class="mt-1"><span class="font-bold">Alamat:</span> <?= nl2br(e($o['alamat'])) ?></p>
        </div>
        <div>
          <ul class="space-y-0.5">
            <?php foreach ($o['items'] as $i): ?><li><?= e($i['nama']) ?> <span class="text-stone-500">× <?= (int)$i['qty'] ?></span> <span class="float-right"><?= rupiah((int)$i['harga'] * (int)$i['qty']) ?></span></li><?php endforeach; ?>
          </ul>
          <p class="mt-2 border-t border-amber-200 pt-2 text-base font-extrabold">Total <span class="float-right text-brand">Rp <?= rupiah((int)$o['total']) ?></span></p>
        </div>
      </div>
      <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-amber-100 pt-3">
        <form method="post" class="flex items-center gap-2">
          <?= csrf() ?><input type="hidden" name="aksi" value="status"><input type="hidden" name="no" value="<?= (int)$o['no'] ?>"><input type="hidden" name="kembali" value="<?= e($kembali) ?>">
          <label class="sr-only" for="st<?= (int)$o['no'] ?>">Ubah status</label>
          <select id="st<?= (int)$o['no'] ?>" name="status" class="rounded-lg border border-amber-200 bg-[#fffaf0] px-2 py-1.5 text-sm">
            <?php foreach (STATUS_PESANAN as $k => $l): ?><option value="<?= $k ?>" <?= $o['status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
          </select>
          <button class="rounded-lg bg-brand px-3 py-1.5 text-sm font-bold text-white">Simpan status</button>
        </form>
        <a href="<?= e($chat) ?>" target="_blank" rel="noopener" class="rounded-lg bg-[#25d366] px-3 py-1.5 text-sm font-bold text-white">Chat pembeli</a>
        <form method="post" class="ml-auto" onsubmit="return confirm('Hapus pesanan #<?= (int)$o['no'] ?> secara permanen?')">
          <?= csrf() ?><input type="hidden" name="aksi" value="hapus_pesanan"><input type="hidden" name="no" value="<?= (int)$o['no'] ?>"><input type="hidden" name="kembali" value="<?= e($kembali) ?>">
          <button class="rounded-lg border border-red-300 px-3 py-1.5 text-sm font-bold text-red-700 hover:bg-red-50">Hapus</button>
        </form>
      </div>
    </article>
  <?php endforeach; ?>
  </div>

  <?php $jmlHal = max(1, (int)ceil($total / $perHal)); if ($jmlHal > 1): ?>
    <nav class="mt-5 flex items-center justify-center gap-3 text-sm font-bold" aria-label="Halaman">
      <?php if ($hal > 1): ?><a class="rounded-lg border border-amber-300 px-3 py-1.5 hover:bg-amber-50" href="<?= e($self . $qs(['h' => $hal - 1])) ?>">← Sebelumnya</a><?php endif; ?>
      <span>Halaman <?= $hal ?> / <?= $jmlHal ?></span>
      <?php if ($hal < $jmlHal): ?><a class="rounded-lg border border-amber-300 px-3 py-1.5 hover:bg-amber-50" href="<?= e($self . $qs(['h' => $hal + 1])) ?>">Berikutnya →</a><?php endif; ?>
    </nav>
  <?php endif; ?>

<?php
// ============================ PRODUK ============================
elseif ($p === 'produk'):
    $s = pengaturan();
    $in = 'w-full rounded-lg border border-amber-200 bg-[#fffaf0] px-3 py-2 focus:outline-none focus:ring-2 focus:ring-brand/50';
?>
  <h1 class="mb-1 text-2xl font-extrabold">Produk</h1>
  <p class="mb-5 text-sm text-stone-600">Produk aktif tampil di form pesanan. "Jumlah awal" adalah jumlah yang sudah terisi saat halaman dibuka (0 = tidak dipilih). Perubahan tampil otomatis di landing page dalam beberapa detik, tanpa perlu refresh.</p>

  <div class="space-y-4">
  <?php foreach ($s['produk'] as $pr): ?>
    <form method="post" enctype="multipart/form-data" class="rounded-xl border-2 border-amber-200 bg-white p-4">
      <?= csrf() ?><input type="hidden" name="aksi" value="produk_simpan"><input type="hidden" name="id" value="<?= e($pr['id']) ?>">
      <div class="flex gap-4">
        <div class="h-20 w-20 shrink-0 overflow-hidden rounded-lg bg-amber-100">
          <?php if ($pr['gambar']): ?><img src="<?= e('../' . $pr['gambar']) ?>" alt="" class="h-full w-full object-cover"><?php endif; ?>
        </div>
        <div class="grid min-w-0 flex-1 gap-3 sm:grid-cols-2">
          <div class="sm:col-span-2"><label class="mb-1 block text-xs font-bold">Nama produk</label><input name="nama" value="<?= e($pr['nama']) ?>" required maxlength="80" class="<?= $in ?>"></div>
          <div><label class="mb-1 block text-xs font-bold">Harga (Rp)</label><input name="harga" value="<?= (int)$pr['harga'] ?>" inputmode="numeric" required class="<?= $in ?>"></div>
          <div><label class="mb-1 block text-xs font-bold">Jumlah awal</label><input name="qty" type="number" min="0" max="99" value="<?= (int)$pr['qty'] ?>" class="<?= $in ?>"></div>
          <div class="sm:col-span-2"><label class="mb-1 block text-xs font-bold">Ganti gambar (JPG/PNG/WebP, maks. 3 MB)</label><input name="gambar" type="file" accept="image/jpeg,image/png,image/webp" class="w-full text-sm"></div>
        </div>
      </div>
      <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-amber-100 pt-3">
        <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" name="aktif" value="1" <?= $pr['aktif'] ? 'checked' : '' ?> class="h-4 w-4 accent-[#c8701f]"> Aktif (tampil di halaman)</label>
        <button class="ml-auto rounded-lg bg-brand px-4 py-2 font-bold text-white">Simpan</button>
        <button type="submit" form="hapus-<?= e($pr['id']) ?>" class="rounded-lg border border-red-300 px-3 py-2 text-sm font-bold text-red-700 hover:bg-red-50">Hapus</button>
      </div>
    </form>
    <form method="post" id="hapus-<?= e($pr['id']) ?>" onsubmit="return confirm('Hapus produk ini?')"><?= csrf() ?><input type="hidden" name="aksi" value="produk_hapus"><input type="hidden" name="id" value="<?= e($pr['id']) ?>"></form>
  <?php endforeach; ?>
  </div>

  <form method="post" enctype="multipart/form-data" class="mt-6 rounded-xl border-2 border-dashed border-amber-300 bg-white/70 p-4">
    <?= csrf() ?><input type="hidden" name="aksi" value="produk_tambah"><input type="hidden" name="aktif" value="1">
    <h2 class="mb-3 text-lg font-extrabold text-brand">+ Tambah produk</h2>
    <div class="grid gap-3 sm:grid-cols-3">
      <div class="sm:col-span-3"><label class="mb-1 block text-xs font-bold">Nama produk</label><input name="nama" required maxlength="80" class="<?= $in ?>" placeholder="Contoh: Madu Hexabrain Paket Hemat"></div>
      <div><label class="mb-1 block text-xs font-bold">Harga (Rp)</label><input name="harga" inputmode="numeric" required class="<?= $in ?>"></div>
      <div><label class="mb-1 block text-xs font-bold">Jumlah awal</label><input name="qty" type="number" min="0" max="99" value="0" class="<?= $in ?>"></div>
      <div><label class="mb-1 block text-xs font-bold">Gambar</label><input name="gambar" type="file" accept="image/jpeg,image/png,image/webp" class="w-full text-sm"></div>
    </div>
    <button class="mt-4 rounded-lg bg-brand px-4 py-2 font-bold text-white">Tambahkan</button>
  </form>

<?php
// ============================ GAMBAR HALAMAN ============================
elseif ($p === 'halaman'):
    $s = pengaturan();
    $in = 'w-full rounded-lg border border-amber-200 bg-[#fffaf0] px-3 py-2 focus:outline-none focus:ring-2 focus:ring-brand/50';
    $jml = count($s['halaman']);
?>
  <h1 class="mb-1 text-2xl font-extrabold">Gambar Halaman</h1>
  <p class="mb-5 text-sm text-stone-600">Gambar-gambar besar di landing page, dari atas ke bawah. Ganti gambar, ubah urutan, sembunyikan, atau tambah baru. Gambar selebar lebih dari 1080 px diperkecil otomatis. Gunakan gambar vertikal selebar layar HP agar rapi. Maksimal 6 MB. Perubahan tampil otomatis di landing page dalam beberapa detik, tanpa perlu refresh.</p>

  <?php
  // Tombol "Tambah gambar" di setiap posisi (sebelum gambar ke-N, dan paling akhir tepat sebelum form pengiriman)
  function tambah_di(int $pos, string $label, string $in): void { ?>
    <details class="group rounded-xl border-2 border-dashed border-amber-300 bg-white/70 open:bg-white">
      <summary class="cursor-pointer select-none px-4 py-2.5 text-sm font-extrabold text-brand">+ Tambah gambar di sini <span class="font-semibold text-stone-500">(<?= e($label) ?>)</span></summary>
      <form method="post" enctype="multipart/form-data" class="space-y-3 border-t border-amber-100 p-4">
        <?= csrf() ?><input type="hidden" name="aksi" value="hal_tambah"><input type="hidden" name="posisi" value="<?= $pos ?>">
        <div><label class="mb-1 block text-xs font-bold">Gambar (JPG/PNG/WebP, maks. 6 MB)</label><input name="gambar" type="file" required accept="image/jpeg,image/png,image/webp" class="w-full text-sm"></div>
        <div><label class="mb-1 block text-xs font-bold">Teks alternatif</label><input name="alt" maxlength="250" class="<?= $in ?>" placeholder="Jelaskan isi gambar singkat"></div>
        <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" name="cta" value="1" class="h-4 w-4 accent-[#c8701f]"> Tombol "Pesan Sekarang" setelah gambar ini</label>
        <button class="rounded-lg bg-brand px-4 py-2 font-bold text-white">Tambahkan</button>
      </form>
    </details>
  <?php } ?>

  <div class="space-y-4">
  <?php foreach ($s['halaman'] as $i => $h): $fid = e($h['id']); ?>
    <?php tambah_di($i, $i === 0 ? 'paling atas' : 'sebelum gambar #' . ($i + 1), $in); ?>
    <div class="rounded-xl border-2 border-amber-200 bg-white p-4 <?= $h['aktif'] ? '' : 'opacity-70' ?>">
      <div class="flex gap-4">
        <div class="flex shrink-0 flex-col items-center gap-1">
          <span class="text-xs font-extrabold text-stone-500">#<?= $i + 1 ?></span>
          <img src="<?= e('../' . $h['gambar']) ?>" alt="" class="w-28 rounded-lg border border-amber-200 sm:w-36">
        </div>
        <form method="post" enctype="multipart/form-data" class="min-w-0 flex-1 space-y-3">
          <?= csrf() ?><input type="hidden" name="aksi" value="hal_simpan"><input type="hidden" name="id" value="<?= $fid ?>">
          <div><label class="mb-1 block text-xs font-bold" for="alt-<?= $fid ?>">Teks alternatif (untuk pembaca layar &amp; SEO)</label>
            <textarea id="alt-<?= $fid ?>" name="alt" rows="2" maxlength="250" class="<?= $in ?>"><?= e($h['alt']) ?></textarea></div>
          <div><label class="mb-1 block text-xs font-bold">Ganti gambar (JPG/PNG/WebP)</label><input name="gambar" type="file" accept="image/jpeg,image/png,image/webp" class="w-full text-sm"></div>
          <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
            <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" name="aktif" value="1" <?= $h['aktif'] ? 'checked' : '' ?> class="h-4 w-4 accent-[#c8701f]"> Tampilkan</label>
            <label class="flex items-center gap-2 text-sm font-bold"><input type="checkbox" name="cta" value="1" <?= !empty($h['cta']) ? 'checked' : '' ?> class="h-4 w-4 accent-[#c8701f]"> Tombol "Pesan Sekarang" setelah gambar ini</label>
          </div>
          <button class="rounded-lg bg-brand px-4 py-2 font-bold text-white">Simpan</button>
        </form>
      </div>
      <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-amber-100 pt-3">
        <form method="post"><?= csrf() ?><input type="hidden" name="aksi" value="hal_naik"><input type="hidden" name="id" value="<?= $fid ?>">
          <button <?= $i === 0 ? 'disabled' : '' ?> class="rounded-lg border border-amber-300 px-3 py-1.5 text-sm font-bold hover:bg-amber-50 disabled:opacity-40" aria-label="Pindah ke atas">↑ Naik</button></form>
        <form method="post"><?= csrf() ?><input type="hidden" name="aksi" value="hal_turun"><input type="hidden" name="id" value="<?= $fid ?>">
          <button <?= $i === $jml - 1 ? 'disabled' : '' ?> class="rounded-lg border border-amber-300 px-3 py-1.5 text-sm font-bold hover:bg-amber-50 disabled:opacity-40" aria-label="Pindah ke bawah">↓ Turun</button></form>
        <form method="post" class="ml-auto" onsubmit="return confirm('Hapus gambar ini dari halaman?')"><?= csrf() ?><input type="hidden" name="aksi" value="hal_hapus"><input type="hidden" name="id" value="<?= $fid ?>">
          <button class="rounded-lg border border-red-300 px-3 py-1.5 text-sm font-bold text-red-700 hover:bg-red-50">Hapus</button></form>
      </div>
    </div>
    <?php endforeach; ?>
  <?php tambah_di($jml, 'paling bawah, tepat sebelum form Isi Data Pengiriman', $in); ?>

    <div class="rounded-xl border-2 border-green-300 bg-green-50 p-4" aria-label="Penanda form pengiriman">
      <p class="font-extrabold text-green-800">▼ Di sini: Form "Isi Data Pengiriman" &amp; ringkasan pesanan</p>
      <p class="text-sm text-green-800/80">Bagian ini tetap berada di bawah semua gambar. Gambar yang ditambahkan di posisi paling bawah akan tampil tepat di atasnya.</p>
    </div>
  </div>

<?php
// ============================ PENGATURAN ============================
else:
    $s = pengaturan();
    $in = 'w-full rounded-lg border border-amber-200 bg-[#fffaf0] px-3 py-2 focus:outline-none focus:ring-2 focus:ring-brand/50';
?>
  <h1 class="mb-5 text-2xl font-extrabold">Pengaturan</h1>
  <div class="grid gap-5 md:grid-cols-2">
    <form method="post" class="rounded-xl border-2 border-amber-200 bg-white p-4">
      <?= csrf() ?><input type="hidden" name="aksi" value="wa">
      <h2 class="mb-1 text-lg font-extrabold">Nomor WhatsApp admin</h2>
      <p class="mb-3 text-sm text-stone-600">Nomor tujuan pesan dari tombol "Saya Mau Dong!". Boleh ditulis 08xx atau 628xx.</p>
      <label for="wa" class="mb-1 block text-sm font-bold">Nomor</label>
      <input id="wa" name="wa" value="<?= e($s['admin_wa']) ?>" inputmode="tel" required class="<?= $in ?>">
      <button class="mt-4 rounded-lg bg-brand px-4 py-2 font-bold text-white">Simpan nomor</button>
    </form>

    <form method="post" class="rounded-xl border-2 border-amber-200 bg-white p-4">
      <?= csrf() ?><input type="hidden" name="aksi" value="password">
      <h2 class="mb-3 text-lg font-extrabold">Ganti password</h2>
      <div class="space-y-3">
        <div><label for="lama" class="mb-1 block text-sm font-bold">Password lama</label><input id="lama" name="lama" type="password" required autocomplete="current-password" class="<?= $in ?>"></div>
        <div><label for="baru" class="mb-1 block text-sm font-bold">Password baru (min. 10 karakter)</label><input id="baru" name="baru" type="password" required minlength="10" autocomplete="new-password" class="<?= $in ?>"></div>
        <div><label for="ulang" class="mb-1 block text-sm font-bold">Ulangi password baru</label><input id="ulang" name="ulang" type="password" required minlength="10" autocomplete="new-password" class="<?= $in ?>"></div>
      </div>
      <button class="mt-4 rounded-lg bg-brand px-4 py-2 font-bold text-white">Ganti password</button>
    </form>
  </div>
<?php endif; ?>
</main>
<footer class="px-4 pb-8 pt-2 text-center text-xs text-stone-500">
  <?= !empty($_SESSION['ingat']) ? 'Sesi diingat di perangkat ini selama ' . INGAT_HARI . ' hari.' : 'Keluar otomatis setelah ' . (int)round(SESI_IDLE / 60) . ' menit tidak aktif.' ?>
</footer>
<?php if (empty($_SESSION['ingat'])): ?>
<div id="sesiBar" role="alertdialog" aria-live="assertive" aria-label="Sesi akan berakhir" class="fixed inset-x-3 bottom-4 z-50 mx-auto hidden max-w-md items-center gap-3 rounded-xl border-2 border-amber-300 bg-white p-4 shadow-2xl">
  <p class="flex-1 text-sm font-bold">Sesi berakhir dalam <span id="sesiSisa">60</span> detik karena tidak ada aktivitas.</p>
  <button type="button" id="sesiLanjut" class="rounded-lg bg-brand px-3 py-2 text-sm font-bold text-white">Tetap masuk</button>
</div>
<script>
// Keluar otomatis saat tidak aktif; peringatan 60 detik sebelumnya.
(() => {
    const IDLE = <?= SESI_IDLE ?> * 1000, PERINGATAN = 60000, SELF = <?= json_encode($self) ?>;
    let terakhir = Date.now(), ping = Date.now(), cekSibuk = false;
    const bar = document.getElementById('sesiBar'), sisaEl = document.getElementById('sesiSisa');
    const keLogin = () => { location.href = SELF + '?sesi=habis'; };

    function aktivitas() {
        terakhir = Date.now();
        bar.classList.add('hidden'); bar.classList.remove('flex');
        if (Date.now() - ping > 120000) { // beri tahu server (maks. tiap 2 menit) agar sesi diperpanjang
            ping = Date.now();
            fetch(SELF + '?ping=1', { cache: 'no-store' }).then(r => { if (r.status === 401) keLogin(); }).catch(() => {});
        }
    }
    ['click', 'keydown', 'scroll', 'touchstart', 'mousemove'].forEach(ev => addEventListener(ev, aktivitas, { passive: true }));
    document.getElementById('sesiLanjut').addEventListener('click', () => { ping = 0; aktivitas(); });

    setInterval(async () => {
        const sisa = IDLE - (Date.now() - terakhir);
        if (sisa <= PERINGATAN && sisa > 0) { sisaEl.textContent = Math.ceil(sisa / 1000); bar.classList.remove('hidden'); bar.classList.add('flex'); }
        if (sisa <= 0 && !cekSibuk) {
            cekSibuk = true; // tab lain mungkin masih aktif: tanya server (tanpa memperpanjang sesi)
            try {
                const r = await fetch(SELF + '?cek=1', { cache: 'no-store' });
                if (r.status === 401) return keLogin();
                const d = await r.json();
                terakhir = Date.now() - (IDLE - d.sisa * 1000);
                if (d.sisa <= 0) keLogin();
            } catch (e) { /* jaringan putus: coba lagi putaran berikutnya */ } finally { cekSibuk = false; }
        }
    }, 1000);
})();
</script>
<?php endif; ?>
<?php foot();
