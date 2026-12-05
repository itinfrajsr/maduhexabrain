<?php
declare(strict_types=1);

/**
 * Fungsi bersama untuk halaman depan (index.php) dan admin (admin/index.php).
 * Penyimpanan: file JSON di folder data/, berawalan baris penjaga PHP supaya
 * tidak bisa dibaca lewat browser walaupun server tidak mendukung .htaccess.
 */

// Kompatibel dengan PHP 7.4+ (banyak hosting belum memakai PHP 8)
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $h, string $n): bool { return $n === '' || strncmp($h, $n, strlen($n)) === 0; }
}
if (!function_exists('str_contains')) {
    function str_contains(string $h, string $n): bool { return $n === '' || strpos($h, $n) !== false; }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $h, string $n): bool { return $n === '' || substr($h, -strlen($n)) === $n; }
}

date_default_timezone_set('Asia/Jakarta');

define('ROOT', dirname(__DIR__));
define('DATA_DIR', ROOT . '/data');
const GUARD = "<?php http_response_code(403); exit; ?>\n";

const STATUS_PESANAN = [
    'baru'     => 'Baru',
    'diproses' => 'Diproses',
    'dikirim'  => 'Dikirim',
    'selesai'  => 'Selesai',
    'batal'    => 'Batal',
];

function db_path(string $nama): string
{
    return DATA_DIR . '/' . preg_replace('/[^a-z_]/', '', $nama) . '.json.php';
}

/** Baca satu "tabel". Mengembalikan $default jika belum ada. */
function db_read(string $nama, $default = [])
{
    $p = db_path($nama);
    if (!is_file($p)) {
        return $default;
    }
    $raw = (string)@file_get_contents($p);
    if (str_starts_with($raw, GUARD)) {
        $raw = substr($raw, strlen(GUARD));
    }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : $default;
}

/** Baca-ubah-tulis dengan kunci file (aman untuk banyak pengunjung sekaligus). */
function db_update(string $nama, callable $fn, $default = [])
{
    if (!is_dir(DATA_DIR)) {
        @mkdir(DATA_DIR, 0755, true);
    }
    $fh = @fopen(db_path($nama), 'c+');
    if (!$fh) {
        throw new RuntimeException('Folder data/ tidak bisa ditulis. Atur izin folder (chmod 755/775).');
    }
    flock($fh, LOCK_EX);
    $raw = (string)stream_get_contents($fh);
    if (str_starts_with($raw, GUARD)) {
        $raw = substr($raw, strlen(GUARD));
    }
    $cur = json_decode($raw, true);
    if (!is_array($cur)) {
        $cur = $default;
    }
    $baru = $fn($cur);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, GUARD . json_encode($baru, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($nama === 'pengaturan') {
        live_tandai();
    }
    return $baru;
}

/** Gambar-gambar landing page (urut dari atas ke bawah). 'cta' = tampilkan tombol "Pesan Sekarang" setelah gambar ini. */
function halaman_default(): array
{
    return [
        ['id' => 'h1', 'gambar' => 'img/1-hook.webp',      'w' => 1080, 'h' => 1550, 'aktif' => true, 'cta' => false,
         'alt' => 'Anak sulit fokus dan konsentrasi? Maksimalkan perkembangan otaknya dengan Madu Hexabrain.'],
        ['id' => 'h2', 'gambar' => 'img/2-intro.webp',     'w' => 1080, 'h' => 1675, 'aktif' => true, 'cta' => false,
         'alt' => 'Mengenalkan kembali Madu Hexabrain, madu kecerdasan anak andalan Ibu. Rekomendasi dr. Zaidul Akbar.'],
        ['id' => 'h3', 'gambar' => 'img/3-manfaat.webp',   'w' => 1080, 'h' => 1290, 'aktif' => true, 'cta' => true,
         'alt' => 'Manfaat Madu Hexabrain: menutrisi pencernaan, mendukung kecepatan berpikir dan daya fokus, meningkatkan daya ingat, mendukung perkembangan kognitif, mengoptimalkan tumbuh kembang anak.'],
        ['id' => 'h4', 'gambar' => 'img/4-nutrisi.webp',   'w' => 1080, 'h' => 1275, 'aktif' => true, 'cta' => false,
         'alt' => 'Tiap Madu Hexabrain mengandung 100% madu murni pilihan, Royal Jelly dan Bee Pollen, Propolis dan strain probiotik. Bersertifikat Halal Indonesia.'],
        ['id' => 'h5', 'gambar' => 'img/5-hero.webp',      'w' => 1080, 'h' => 1755, 'aktif' => true, 'cta' => false,
         'alt' => 'Madu Hexabrain JSR, nutrisi terbaik untuk kecerdasan dan kesehatan otak. Siap melayani pengiriman ke seluruh Indonesia.'],
        ['id' => 'h6', 'gambar' => 'img/6-testimoni.webp', 'w' => 1080, 'h' => 2053, 'aktif' => true, 'cta' => false,
         'alt' => 'Apa kata Bunda tentang Madu Hexabrain JSR: tiga testimoni pelanggan.'],
        ['id' => 'h7', 'gambar' => 'img/7-harga.webp',     'w' => 1080, 'h' => 1720, 'aktif' => true, 'cta' => false,
         'alt' => 'Dapatkan nutrisi otak terbaik sekarang. Harga mulai dari Rp117.600. Tersedia kemasan 530 ml dan 360 gram.'],
    ];
}

function pengaturan_default(): array
{
    return [
        'admin_wa' => '6281234567890',
        'halaman'  => halaman_default(),
        'produk'   => [
            ['id' => 'madu360', 'nama' => 'Madu Hexabrain 360 gram', 'harga' => 113190,
             'gambar' => 'assets/images/madu_hexabrain_360_gram.png', 'qty' => 1, 'aktif' => true],
            ['id' => 'madu760', 'nama' => 'Madu Hexabrain 760 gram', 'harga' => 218680,
             'gambar' => 'assets/images/madu_hexabrain_760_gram.png', 'qty' => 0, 'aktif' => true],
        ],
    ];
}

function pengaturan(): array
{
    $s = db_read('pengaturan', null);
    if (!is_array($s) || empty($s['produk'])) {
        return pengaturan_default();
    }
    $s['halaman'] = $s['halaman'] ?? halaman_default(); // pengaturan lama belum punya daftar gambar halaman
    return $s;
}

/** "0812-3456 7890" / "+62812..." / "812..." -> "62812..." */
function normalisasi_wa(string $no): string
{
    $d = preg_replace('/\D/', '', $no);
    if (str_starts_with($d, '0')) {
        return '62' . substr($d, 1);
    }
    if (str_starts_with($d, '8')) {
        return '62' . $d;
    }
    return $d;
}

/** Simpan pesanan baru, kembalikan nomor urutnya. */
function simpan_pesanan(array $o): int
{
    $no = 0;
    db_update('pesanan', function (array $list) use ($o, &$no) {
        $no = ($list ? (int)max(array_column($list, 'no')) : 0) + 1;
        $o['no']     = $no;
        $o['waktu']  = date('c');
        $o['status'] = 'baru';
        $list[] = $o;
        return $list;
    });
    return $no;
}

function rupiah(int $n): string
{
    return number_format($n, 0, ',', '.');
}

/**
 * Penanda perubahan untuk pembaruan realtime di landing page.
 * File statis kecil assets/live.txt berisi "versi"; browser pengunjung memeriksanya tiap beberapa detik
 * (murah, tanpa PHP) dan hanya mengambil data baru jika versinya berubah.
 */
function live_file(): string
{
    return ROOT . '/assets/live.txt';
}

function live_tandai(): void
{
    if (!is_dir(ROOT . '/assets')) {
        @mkdir(ROOT . '/assets', 0755, true);
    }
    @file_put_contents(live_file(), (string)round(microtime(true) * 1000), LOCK_EX);
    @chmod(live_file(), 0644);
}

function live_versi(): string
{
    return is_file(live_file()) ? trim((string)@file_get_contents(live_file())) : '';
}
