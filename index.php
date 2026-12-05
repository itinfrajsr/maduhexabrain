<?php
if (!is_file(__DIR__ . '/inc/lib.php')) {
    http_response_code(500);
    exit('File inc/lib.php tidak ditemukan. Upload folder inc/ bersama index.php (lihat petunjuk pemasangan).');
}
require __DIR__ . '/inc/lib.php';
// ===================== KONFIGURASI =====================
header('Cache-Control: no-cache, must-revalidate'); // halaman dinamis: jangan di-cache browser/hosting
$pengaturan = pengaturan();
$adminWa = $pengaturan['admin_wa']; // diatur lewat admin/

// Daftar produk yang bisa dipilih di pop up "Ubah Pembelian".
// 'qty' = jumlah awal saat halaman dibuka (0 = tidak dipilih).
$produkList = [];
foreach ($pengaturan['produk'] as $pr) {
    if (empty($pr['aktif'])) {
        continue;
    }
    $produkList[$pr['id']] = [
        'nama'   => $pr['nama'],
        'harga'  => (int)$pr['harga'],
        // ?v=... mencegah browser/CDN menampilkan gambar lama setelah diganti di admin
        'gambar' => ($pr['gambar'] ?: 'assets/images/none.png')
                    . (is_file(__DIR__ . '/' . $pr['gambar']) ? '?v=' . filemtime(__DIR__ . '/' . $pr['gambar']) : ''),
        'warna'  => 'from-amber-300 to-amber-600',
        'qty'    => (int)$pr['qty'],
    ];
}
$hargaMulai = $produkList ? min(array_column($produkList, 'harga')) : 0; // untuk tombol "Mulai Rp..." dan meta description
if ($produkList && array_sum(array_column($produkList, 'qty')) < 1) {
    $produkList[array_key_first($produkList)]['qty'] = 1; // minimal 1 produk terpilih di awal
}
// Endpoint pembaruan realtime: index.php?live=1 (dipanggil browser pengunjung saat admin mengubah sesuatu)
if (isset($_GET['live'])) {
    $q0 = array_map(fn($p) => (int)$p['qty'], $produkList);
    if ($produkList && array_sum($q0) < 1) {
        $q0[array_key_first($produkList)] = 1;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'v'          => live_versi(),
        'galeri'     => galeri_items($pengaturan),
        'harga_mulai' => rupiah($hargaMulai),
        'harga'      => array_map(fn($p) => (int)$p['harga'], $produkList),
        'qty0'       => $q0,
        'ringkasan'  => tpl_ringkasan($produkList, $q0),
        'modal'      => tpl_modal($produkList, $q0),
        'qtyinputs'  => tpl_qtyinputs($produkList, $q0),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}


/* $bonus = [
    ['nama' => 'E-Book Menu Sehat Nabi Sehari-Hari',          'gambar' => 'assets/ebook-menu-sehat.jpg',  'warna' => 'from-stone-300 to-stone-500'],
    ['nama' => 'E-Book Kenal Lebih Dekat dengan Asam Lambung', 'gambar' => 'assets/ebook-asam-lambung.jpg', 'warna' => 'from-green-700 to-green-900'],
]; */

$bonus = [];

// ===================== AUTOCOMPLETE KECAMATAN =====================
// Data: data/kecamatan.json  -> [["Pondokgede","Kota Bekasi","Jawa Barat"], ...]
function normKec(string $s): string
{
    return preg_replace('/[^a-z0-9]/', '', mb_strtolower($s, 'UTF-8'));
}

function cariKecamatan(string $q, int $limit = 20): array
{
    $qn = normKec($q);
    $len = strlen($qn);
    if ($len < 2) {
        return [];
    }

    $data = json_decode((string)@file_get_contents(__DIR__ . '/data/kecamatan.json'), true) ?: [];
    $maxDist = max(1, intdiv($len, 3)); // toleransi salah ketik
    $hasil = [];

    foreach ($data as [$nama, $kab, $prov]) {
        $nn  = normKec($nama);
        $pos = strpos($nn, $qn);

        if ($nn === $qn) {
            $skor = 0;
        } elseif ($pos === 0) {
            $skor = 1;
        } elseif ($pos !== false) {
            $skor = 2;
        } elseif (strpos(normKec("$nama $kab $prov"), $qn) !== false) {
            $skor = 3; // cocok di nama kab/kota atau provinsi
        } else {
            $d = levenshtein($qn, substr($nn, 0, max($len, 1) + 1));
            $d = min($d, levenshtein($qn, $nn));
            if ($d > $maxDist) {
                continue;
            }
            $skor = 10 + $d; // pencocokan mendekati
        }
        $hasil[] = [$skor, "$nama, $kab, $prov"];
    }

    usort($hasil, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

    return array_map(fn($r) => $r[1], array_slice($hasil, 0, $limit));
}

// Endpoint JSON: index.php?kec=pondok
if (isset($_GET['kec'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(cariKecamatan((string)$_GET['kec']), JSON_UNESCAPED_UNICODE);
    exit;
}

// ===================== PROSES FORM =====================
$errors = [];
$old = ['wa' => '', 'nama' => '', 'kecamatan' => '', 'alamat' => ''];
$qtys = array_map(fn($p) => (int)$p['qty'], $produkList); // [id => jumlah]

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($produkList as $id => $p) {
        $qtys[$id] = max(0, min(999, (int)($_POST['qty'][$id] ?? 0)));
    }
    $old['wa']   = trim($_POST['wa'] ?? '');
    $old['nama'] = trim($_POST['nama'] ?? '');
    $old['kecamatan'] = trim($_POST['kecamatan'] ?? '');
    $old['alamat'] = trim($_POST['alamat'] ?? '');

    $waBersih = preg_replace('/\D/', '', $old['wa']);

    if ($waBersih === '' || strlen($waBersih) < 9 || strlen($waBersih) > 15) {
        $errors['wa'] = 'Nomor WhatsApp tidak valid.';
    }
    if ($old['nama'] === '') {
        $errors['nama'] = 'Nama wajib diisi.';
    }
    // Kecamatan baru diwajibkan jika No. WhatsApp & Nama sudah valid (field-nya muncul)
    if (!$errors && $old['kecamatan'] === '') {
        $errors['kecamatan'] = 'Kecamatan wajib diisi.';
    }
    // Alamat Lengkap baru diwajibkan setelah Kecamatan terisi (field-nya muncul)
    if (!$errors && $old['alamat'] === '') {
        $errors['alamat'] = 'Alamat lengkap wajib diisi.';
    }

    // Minimal 1 produk harus dipilih
    if (!$errors && array_sum($qtys) < 1) {
        $errors['produk'] = 'Pilih minimal 1 produk lewat "Ubah Pembelian".';
    }

    if (!$errors) {
        $total = 0;
        $baris = '';
        foreach ($produkList as $id => $p) {
            if ($qtys[$id] > 0) {
                $total += $p['harga'] * $qtys[$id];
                $baris .= "- {$p['nama']} x{$qtys[$id]} (Rp " . rupiah($p['harga'] * $qtys[$id]) . ")\n";
            }
        }
        // Catat pesanan (dilihat di admin/). Jika gagal menyimpan, pembeli tetap diarahkan ke WhatsApp.
        $noPesanan = 0;
        try {
            $items = [];
            foreach ($produkList as $id => $p) {
                if ($qtys[$id] > 0) {
                    $items[] = ['id' => $id, 'nama' => $p['nama'], 'harga' => $p['harga'], 'qty' => $qtys[$id]];
                }
            }
            $noPesanan = simpan_pesanan([
                'nama' => $old['nama'], 'wa' => $waBersih, 'kecamatan' => $old['kecamatan'],
                'alamat' => $old['alamat'], 'items' => $items, 'total' => $total,
            ]);
        } catch (Throwable $e) {
            error_log('Gagal menyimpan pesanan: ' . $e->getMessage());
        }

        $pesan  = "Halo, saya mau pesan" . ($noPesanan ? " (No. Pesanan #$noPesanan)" : '') . ":\n\n";
        $pesan .= "Nama: {$old['nama']}\n";
        $pesan .= "No. WhatsApp: {$waBersih}\n";
        $pesan .= "Kecamatan: {$old['kecamatan']}\n";
        $pesan .= "Alamat Lengkap: {$old['alamat']}\n\n";
        $pesan .= "Produk:\n{$baris}";
        if (!empty($bonus)) {
            $pesan .= "Bonus:\n";
            foreach ($bonus as $b) {
                $pesan .= "- {$b['nama']} (GRATIS)\n";
            }
        }
        $pesan .= "\nTotal: Rp " . rupiah($total);

        header('Location: https://wa.me/' . $adminWa . '?text=' . rawurlencode($pesan));
        exit;
    }
}

$total = 0;
foreach ($produkList as $id => $p) {
    $total += $p['harga'] * $qtys[$id];
}

// Kecamatan tampil hanya jika No. WhatsApp dan Nama sudah terisi
$waLen   = strlen(preg_replace('/\D/', '', $old['wa']));
$showKec = $waLen > 0 && $old['nama'] !== '';
// Alamat Lengkap tampil setelah Kecamatan terisi
$showAlamat = $showKec && $old['kecamatan'] !== '';

// ===================== TEMPLATE (dipakai halaman & pembaruan realtime) =====================
function galeri_items(array $pengaturan): array
{
    $out = [];
    foreach ($pengaturan['halaman'] as $h) {
        if (empty($h['aktif'])) {
            continue;
        }
        $file = __DIR__ . '/' . $h['gambar'];
        $out[] = [
            'src' => $h['gambar'] . (is_file($file) ? '?v=' . filemtime($file) : ''),
            'w' => (int)$h['w'], 'h' => (int)$h['h'], 'alt' => (string)$h['alt'], 'cta' => !empty($h['cta']),
        ];
    }
    return $out;
}

function tpl_qtyinputs(array $produkList, array $qtys): string
{
    ob_start();
    foreach ($produkList as $id => $p): ?>
        <input type="hidden" name="qty[<?= $id ?>]" id="qtyInput-<?= $id ?>" value="<?= $qtys[$id] ?>">
    <?php endforeach;
    return ob_get_clean();
}

function tpl_ringkasan(array $produkList, array $qtys): string
{
    ob_start();
    foreach ($produkList as $id => $p): ?>
                <div id="row-<?= $id ?>" class="flex items-start gap-4 <?= $qtys[$id] > 0 ? '' : 'hidden' ?>">
                    <div class="h-16 w-16 shrink-0 overflow-hidden rounded bg-gradient-to-br <?= $p['warna'] ?>">
                        <img src="<?= htmlspecialchars($p['gambar']) ?>" alt="" class="h-full w-full object-cover"
                             onerror="this.style.display='none'">
                    </div>
                    <div class="flex-1">
                        <p class="text-base text-gray-800"><?= htmlspecialchars($p['nama']) ?></p>
                        <div class="mt-1 flex justify-between text-sm text-gray-700">
                            <span><?= rupiah($p['harga']) ?></span>
                            <span class="pr-1"><span id="qtyLabel-<?= $id ?>"><?= $qtys[$id] ?></span>x</span>
                        </div>
                    </div>
                </div>
    <?php endforeach;
    return ob_get_clean();
}

function tpl_modal(array $produkList, array $qtys): string
{
    ob_start();
    foreach ($produkList as $id => $p): ?>
                <div class="flex flex-col gap-4 py-4 first:pt-0 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-4 sm:gap-y-3" data-produk="<?= $id ?>">
                    <!-- Baris 1: gambar + nama (+ harga di mobile) -->
                    <div class="flex items-center gap-3 sm:contents">
                        <div class="h-14 w-14 shrink-0 overflow-hidden rounded bg-gradient-to-br <?= $p['warna'] ?> sm:h-11 sm:w-11">
                            <img src="<?= htmlspecialchars($p['gambar']) ?>" alt="" class="h-full w-full object-cover"
                                 onerror="this.style.display='none'">
                        </div>
                        <div class="min-w-0 flex-1 sm:min-w-[10rem]">
                            <p class="text-sm leading-snug text-gray-800"><?= htmlspecialchars($p['nama']) ?></p>
                            <p class="mt-0.5 text-sm text-gray-500 sm:hidden"><?= rupiah($p['harga']) ?></p>
                        </div>
                        <p class="hidden text-sm text-gray-700 sm:block"><?= rupiah($p['harga']) ?></p>
                    </div>

                    <!-- Baris 2: stepper + subtotal -->
                    <div class="flex items-center justify-between sm:contents">
                        <div class="flex items-center rounded border border-gray-300">
                            <button type="button" data-aksi="minus" class="px-3.5 py-2.5 text-gray-500 active:bg-gray-100 sm:px-2.5 sm:py-1.5 sm:text-gray-400 sm:hover:text-gray-700" aria-label="Kurangi <?= htmlspecialchars($p['nama']) ?>">
                                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M5 12h14"/></svg>
                            </button>
                            <input id="modalQty-<?= $id ?>" data-qty type="number" inputmode="numeric" min="0" value="<?= $qtys[$id] ?>"
                                   aria-label="Jumlah <?= htmlspecialchars($p['nama']) ?>"
                                   class="w-14 border-x border-gray-300 py-2.5 text-center text-base focus:outline-none sm:py-1.5 sm:text-sm [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none">
                            <button type="button" data-aksi="plus" class="px-3.5 py-2.5 text-gray-500 active:bg-gray-100 sm:px-2.5 sm:py-1.5 sm:text-gray-400 sm:hover:text-gray-700" aria-label="Tambah <?= htmlspecialchars($p['nama']) ?>">
                                <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M12 5v14M5 12h14"/></svg>
                            </button>
                        </div>

                        <p class="text-right text-sm text-gray-700 sm:w-24" id="modalSubtotal-<?= $id ?>"><?= rupiah($p['harga'] * $qtys[$id]) ?></p>
                    </div>
                </div>
    <?php endforeach;
    return ob_get_clean();
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Madu Hexabrain JSR – Nutrisi Terbaik untuk Kecerdasan &amp; Kesehatan Otak Anak</title>
    <meta name="description" content="Madu Hexabrain JSR: madu murni dengan Royal Jelly, Bee Pollen, Propolis dan strain probiotik untuk mendukung tumbuh kembang anak. Harga mulai Rp<?= rupiah($hargaMulai) ?>.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: { extend: { colors: { brand: { DEFAULT: '#c8701f', dark: '#a85a12' } } } }
        };
    </script>
    <style>
        html { scroll-behavior: smooth; }
        body { background: #efe3bd; }
        .page { max-width: 480px; margin: 0 auto; background: #fbf1d6; box-shadow: 0 0 40px rgba(80,50,10,.18); font-family: 'Nunito', system-ui, sans-serif; overflow: hidden; }
        .page img.sec { display: block; width: 100%; height: auto; }
        .cta-wrap { padding: 18px 20px; }
        .btn-wa { display: flex; align-items: center; justify-content: center; gap: 10px; width: 100%; padding: 16px 18px; border-radius: 14px; font-weight: 800; font-size: 17px; line-height: 1.2; color: #fff; background: #25d366; text-decoration: none; box-shadow: 0 6px 0 #1a9c4b, 0 10px 20px rgba(26,156,75,.25); transition: transform .12s, box-shadow .12s; }
        .btn-wa:active { transform: translateY(4px); box-shadow: 0 2px 0 #1a9c4b; }
        .btn-wa svg { width: 22px; height: 22px; flex: none; }
        .pulse { animation: pulse 2.2s ease-in-out infinite; }
        @keyframes pulse { 0%,100% { transform: scale(1); } 50% { transform: scale(1.025); } }
        @media (prefers-reduced-motion: reduce) { .pulse { animation: none; } html { scroll-behavior: auto; } }
        .trust { display: flex; justify-content: center; gap: 10px; flex-wrap: wrap; padding: 6px 16px 22px; font-size: 12.5px; font-weight: 700; color: #a85a12; }
        .trust span { background: #fff; border: 1px solid #f0d99b; border-radius: 99px; padding: 6px 12px; }
        .page footer { padding: 22px 20px 96px; text-align: center; font-size: 12.5px; color: #7a6a55; line-height: 1.6; background: #f5e6bb; }
        .page footer strong { color: #2d2218; }
        .sticky-cta { position: fixed; left: 0; right: 0; bottom: 0; z-index: 20; display: flex; justify-content: center; padding: 10px 14px calc(10px + env(safe-area-inset-bottom)); background: linear-gradient(to top, rgba(251,241,214,.98) 70%, rgba(251,241,214,0)); pointer-events: none; }
        .sticky-cta .in { width: 100%; max-width: 452px; pointer-events: auto; }
        .sticky-cta .btn-wa { padding: 14px 18px; }
    </style>
</head>
<body class="bg-white text-gray-700 font-sans">
<main class="page">

    <div id="galeri">
    <?php foreach (galeri_items($pengaturan) as $i => $h): ?>
    <img class="sec" src="<?= htmlspecialchars($h['src']) ?>" width="<?= (int)$h['w'] ?>" height="<?= (int)$h['h'] ?>"
         alt="<?= htmlspecialchars($h['alt']) ?>" <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>>
    <?php if ($h['cta']): ?>
    <div class="cta-wrap"><a class="btn-wa pulse" href="#pesan" data-scroll>Pesan Sekarang</a></div>
    <?php endif; ?>
    <?php endforeach; ?>
    </div>

    <div class="trust" aria-label="Keunggulan">
        <span>✔ Halal Indonesia</span>
        <span>✔ PIRT 2073275020958-29</span>
        <span>✔ Kirim ke seluruh Indonesia</span>
    </div>

    <!-- ================= SECTION PEMESANAN (kode checkout) ================= -->
    <div id="pesan" class="scroll-mt-2">
<form method="POST" action="" id="checkoutForm" class="mx-auto w-full max-w-md" novalidate>
    <div id="qtyInputs"><?= tpl_qtyinputs($produkList, $qtys) ?></div>

    <!-- ============ FORM DATA DIRI ============ -->
    <section class="bg-[#fbf1d6] px-4 pt-6 pb-8 space-y-4">
        <h2 class="text-center text-xl font-extrabold text-brand">Isi Data Pengiriman</h2>
        <div>
            <label for="wa" class="block text-sm font-bold italic text-stone-700 mb-1">
                No. WhatsApp (Pastikan Bisa Dihubungi)
            </label>
            <input type="tel" id="wa" name="wa" placeholder="081327282182"
                   value="<?= htmlspecialchars($old['wa']) ?>"
                   class="w-full rounded border bg-white px-3 py-3 text-base placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand/50
                          <?= isset($errors['wa']) ? 'border-red-400' : 'border-amber-200' ?>">
            <?php if (isset($errors['wa'])): ?>
                <p class="mt-1 text-xs text-red-500"><?= $errors['wa'] ?></p>
            <?php endif; ?>
        </div>

        <div>
            <label for="nama" class="block text-sm font-bold italic text-stone-700 mb-1">Nama</label>
            <input type="text" id="nama" name="nama" placeholder="Contoh: Aliqa"
                   value="<?= htmlspecialchars($old['nama']) ?>"
                   class="w-full rounded border bg-white px-3 py-3 text-base placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand/50
                          <?= isset($errors['nama']) ? 'border-red-400' : 'border-amber-200' ?>">
            <?php if (isset($errors['nama'])): ?>
                <p class="mt-1 text-xs text-red-500"><?= $errors['nama'] ?></p>
            <?php endif; ?>
        </div>

        <!-- Kecamatan: muncul otomatis setelah No. WhatsApp & Nama terisi -->
        <div id="kecWrap"
             class="!mt-0 grid transition-all duration-300 ease-out <?= $showKec ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0' ?>"
             aria-hidden="<?= $showKec ? 'false' : 'true' ?>" <?= $showKec ? '' : 'inert' ?>>
            <!-- overflow-hidden hanya dipakai saat animasi buka/tutup, supaya dropdown tidak terpotong -->
            <div id="kecInner" class="<?= $showKec ? '' : 'overflow-hidden' ?>">
                <div class="pt-4">
                    <label for="kecamatan" class="block text-sm font-bold italic text-stone-700 mb-1">Kecamatan</label>
                    <div id="kecBox" class="relative">
                        <input type="text" id="kecamatan" name="kecamatan" placeholder="Contoh: Kemayoran"
                               autocomplete="off" role="combobox" aria-expanded="false" aria-controls="kecList"
                               value="<?= htmlspecialchars($old['kecamatan']) ?>"
                               class="w-full rounded border bg-white px-3 py-3 text-base placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand/50
                                      <?= isset($errors['kecamatan']) ? 'border-red-400' : 'border-amber-200' ?>">

                        <!-- Dropdown autocomplete -->
                        <div id="kecPanel"
                             class="absolute left-0 right-0 top-full z-40 mt-3 hidden origin-top -translate-y-1 opacity-0 transition duration-150 ease-out">
                            <div class="overflow-hidden rounded border border-gray-300 bg-white shadow-lg">
                                <div class="flex border-b border-amber-200">
                                    <input id="kecSearch" type="text" autocomplete="off" autocapitalize="off" spellcheck="false"
                                           aria-label="Cari kecamatan"
                                           class="min-w-0 flex-1 px-3 py-3 text-lg text-gray-900 focus:outline-none">
                                    <span class="flex w-14 shrink-0 items-center justify-center border-l border-amber-200 bg-gray-100 text-gray-400" aria-hidden="true">
                                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round">
                                            <circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21"/>
                                        </svg>
                                    </span>
                                </div>
                                <ul id="kecList" role="listbox" class="max-h-72 overflow-y-auto py-1"></ul>
                            </div>
                            <!-- panah kecil di atas dropdown -->
                            <span class="absolute -top-1.5 left-4 h-3 w-3 rotate-45 border-l border-t border-gray-300 bg-white" aria-hidden="true"></span>
                        </div>
                    </div>
                    <?php if (isset($errors['kecamatan'])): ?>
                        <p class="mt-1 text-xs text-red-500"><?= $errors['kecamatan'] ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Alamat Lengkap: muncul otomatis setelah Kecamatan dipilih -->
        <div id="alamatWrap"
             class="!mt-0 grid transition-all duration-300 ease-out <?= $showAlamat ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0' ?>"
             aria-hidden="<?= $showAlamat ? 'false' : 'true' ?>" <?= $showAlamat ? '' : 'inert' ?>>
            <div class="overflow-hidden">
                <div class="pt-4">
                    <label for="alamat" class="block text-sm font-bold italic text-stone-700 mb-1">Alamat Lengkap :</label>
                    <textarea id="alamat" name="alamat" rows="3"
                              placeholder="Contoh : Jalan Cendrawasih No 1 Kampung Babakan RT 04 RW 02 Dusun Cikawung Desa Mekarsari Kecamatan Cisayong Kabupaten Tasikmalaya Jawa Barat 46153"
                              class="block w-full resize-y rounded border bg-white px-3 py-3 text-base leading-relaxed placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand/50
                                     <?= isset($errors['alamat']) ? 'border-red-400' : 'border-amber-200' ?>"><?= htmlspecialchars($old['alamat']) ?></textarea>
                    <?php if (isset($errors['alamat'])): ?>
                        <p class="mt-1 text-xs text-red-500"><?= $errors['alamat'] ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- ============ RINGKASAN PESANAN ============ -->
    <section class="border-t-2 border-amber-200 bg-[#f7e9c3] px-4 py-6">
        <!-- Produk yang dipilih (baris dengan jumlah 0 disembunyikan) -->
        <div class="space-y-4 pt-4">
            <div id="ringkasanRows" class="space-y-4"><?= tpl_ringkasan($produkList, $qtys) ?></div>
            <p id="produkKosong" class="text-sm text-gray-500 <?= array_sum($qtys) > 0 ? 'hidden' : '' ?>">Belum ada produk dipilih.</p>
            <?php if (isset($errors['produk'])): ?>
                <p class="text-xs text-red-500"><?= $errors['produk'] ?></p>
            <?php endif; ?>
        </div>

        <div class="mt-8 text-right">
            <button type="button" id="btnUbah" class="text-sm font-bold text-brand hover:underline">Ubah Pembelian</button>
        </div>

<?php if (!empty($bonus)): ?>
        <!-- Divider bonus -->
        <div class="mt-3 flex items-center gap-3 text-xs uppercase tracking-wide text-gray-400">
            <span class="h-px flex-1 bg-gray-300"></span>
            <span><?= count($bonus) ?> E-Book Kesehatan Lambung</span>
            <span class="h-px flex-1 bg-gray-300"></span>
        </div>

        <!-- Daftar bonus -->
        <div class="mt-5 space-y-4">
            <?php foreach ($bonus as $b): ?>
                <div class="flex items-start gap-4">
                    <div class="h-16 w-16 shrink-0 overflow-hidden rounded border border-amber-200 bg-white p-1">
                        <div class="h-full w-full rounded-sm bg-gradient-to-br <?= $b['warna'] ?>">
                            <img src="<?= htmlspecialchars($b['gambar']) ?>" alt=""
                                 class="h-full w-full object-cover" onerror="this.style.display='none'">
                        </div>
                    </div>
                    <div class="flex-1">
                        <p class="text-base text-gray-800 leading-snug"><?= htmlspecialchars($b['nama']) ?></p>
                        <div class="mt-1 flex justify-between text-sm text-gray-700">
                            <span>1x</span>
                            <span class="text-xs">GRATIS</span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
<?php endif; ?>

        <!-- Total -->
        <div class="mt-8 border-t border-amber-200 pt-6">
            <div class="flex items-center justify-between">
                <span class="text-xl text-gray-600">Total</span>
                <span class="text-xl text-gray-700">Rp <span id="totalText"><?= rupiah($total) ?></span></span>
            </div>

            <button type="submit"
                    class="mt-5 flex w-full items-center justify-center gap-2 rounded-xl bg-[#25d366] py-3.5 text-lg font-extrabold text-white shadow-[0_5px_0_#1a9c4b] transition active:translate-y-1 active:shadow-[0_1px_0_#1a9c4b] hover:bg-[#1fb458]">
                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.14-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.22 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.26.49 1.69.63.71.23 1.36.2 1.87.12.57-.09 1.76-.72 2-1.41.25-.7.25-1.29.17-1.41-.07-.13-.27-.2-.57-.35zM12.05 21.8h-.01a9.9 9.9 0 0 1-5.03-1.38l-.36-.21-3.74.98 1-3.65-.24-.37a9.86 9.86 0 0 1-1.51-5.26c0-5.45 4.44-9.88 9.89-9.88a9.82 9.82 0 0 1 6.99 2.9 9.82 9.82 0 0 1 2.89 6.99c0 5.45-4.44 9.88-9.88 9.88zM20.5 3.49A11.8 11.8 0 0 0 12.05 0C5.5 0 .16 5.34.16 11.89c0 2.1.55 4.14 1.59 5.95L.06 24l6.3-1.65a11.88 11.88 0 0 0 5.68 1.45h.01c6.55 0 11.89-5.34 11.89-11.89 0-3.18-1.24-6.17-3.48-8.42z"/>
                </svg>
                Saya Mau Dong!
            </button>
        </div>
    </section>
</form>

<!-- ============ MODAL UBAH PEMBELIAN ============ -->
<!-- Mobile: bottom sheet naik dari bawah | Desktop (sm ke atas): kotak di tengah atas -->
<div id="modal" class="fixed inset-0 z-50 hidden items-end justify-center bg-slate-900/50 opacity-0 transition-opacity duration-300 ease-out sm:items-start sm:px-3 sm:pt-32" aria-hidden="true">
    <div id="modalPanel" class="max-h-[90vh] w-full max-w-3xl translate-y-full overflow-y-auto rounded-t-2xl bg-white px-4 pb-[max(1rem,env(safe-area-inset-bottom))] pt-2 opacity-0 shadow-2xl transition-all duration-300 ease-out sm:max-h-none sm:-translate-y-8 sm:scale-95 sm:rounded sm:p-6" role="dialog" aria-modal="true" aria-labelledby="modalTitle">

        <!-- Handle (mobile): tarik ke bawah untuk menutup -->
        <div id="modalHandle" class="-mx-4 flex touch-none justify-center py-2 sm:hidden" aria-hidden="true">
            <span class="h-1.5 w-12 rounded-full bg-gray-300"></span>
        </div>

        <h2 id="modalTitle" class="text-lg text-gray-800 sm:text-xl">Ubah Pembelian</h2>

        <p class="mt-1 text-xs text-gray-400">Pilih produk dengan mengatur jumlahnya. Jumlah 0 berarti tidak dibeli.</p>

        <div id="modalRows" class="mt-4 divide-y divide-gray-100 sm:mt-5">
            <?= tpl_modal($produkList, $qtys) ?>
        </div>

        <div class="mt-3 flex items-center justify-between border-t border-gray-100 pt-4 text-lg text-gray-800 sm:justify-end sm:border-0 sm:pt-0 sm:text-xl">
            <span class="sm:mr-1">Total:</span>
            <span id="modalTotal"><?= rupiah($total) ?></span>
        </div>
        <p id="modalWarn" class="mt-1 hidden text-right text-xs text-red-500">Pilih minimal 1 produk.</p>

        <div class="mt-4 flex gap-3 sm:mt-5 sm:justify-end">
            <button type="button" id="btnSimpan" class="flex-1 rounded bg-brand px-6 py-3 text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50 sm:min-w-[8rem] sm:flex-none sm:py-2">Simpan</button>
            <button type="button" id="btnBatal" class="flex-1 rounded border border-brand/60 bg-white px-6 py-3 text-brand hover:bg-amber-50 sm:min-w-[8rem] sm:flex-none sm:py-2">Batal</button>
        </div>
    </div>
</div>

<script>
(() => {
    // Data produk dari PHP: { id: harga }
    const HARGA = <?= json_encode(array_map(fn($p) => (int)$p['harga'], $produkList)) ?>;
    let IDS = Object.keys(HARGA);
    const fmt = n => new Intl.NumberFormat('id-ID').format(n);

    const $ = id => document.getElementById(id);
    const modal = $('modal');
    // jumlah yang sedang tersimpan di halaman: { id: qty }
    let qty = <?= json_encode($qtys) ?>;

    const clampQty = v => Math.min(999, Math.max(0, parseInt(v, 10) || 0));
    const qtyEl = id => $('modalQty-' + id);
    const hitungTotal = jumlah => IDS.reduce((t, id) => t + HARGA[id] * jumlah[id], 0);
    const modalJumlah = () => Object.fromEntries(IDS.map(id => [id, clampQty(qtyEl(id).value)]));

    function refreshModal() {
        const j = modalJumlah();
        IDS.forEach(id => { $('modalSubtotal-' + id).textContent = fmt(HARGA[id] * j[id]); });
        const kosong = IDS.every(id => j[id] === 0);
        $('modalTotal').textContent = fmt(hitungTotal(j));
        $('modalWarn').classList.toggle('hidden', !kosong);
        $('btnSimpan').disabled = kosong;
    }

    const panel = $('modalPanel');
    const DURASI = 300; // ms, samakan dengan duration-300 di Tailwind
    // kelas kondisi "tersembunyi": mobile geser ke bawah, desktop naik + mengecil
    const HIDDEN_PANEL = ['translate-y-full', 'sm:-translate-y-8', 'sm:scale-95', 'opacity-0'];
    let closeTimer = null;

    function openModal() {
        clearTimeout(closeTimer);
        IDS.forEach(id => { qtyEl(id).value = qty[id]; });
        refreshModal();

        modal.classList.remove('hidden');
        modal.classList.add('flex');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('overflow-hidden');

        void modal.offsetWidth; // paksa reflow agar transisi berjalan

        // animasi masuk: overlay fade-in, kotak turun + zoom-in
        modal.classList.remove('opacity-0');
        panel.classList.remove(...HIDDEN_PANEL);
    }

    function closeModal() {
        if (modal.classList.contains('hidden')) return;

        // animasi keluar: overlay fade-out, kotak naik + zoom-out
        modal.classList.add('opacity-0');
        panel.classList.add(...HIDDEN_PANEL);
        modal.setAttribute('aria-hidden', 'true');

        closeTimer = setTimeout(() => {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }, DURASI);
    }

    function save() {
        const j = modalJumlah();
        if (IDS.every(id => j[id] === 0)) return; // minimal 1 produk
        qty = j;
        IDS.forEach(id => {
            $('qtyInput-' + id).value = qty[id];
            $('qtyLabel-' + id).textContent = qty[id];
            $('row-' + id).classList.toggle('hidden', qty[id] === 0);
        });
        $('produkKosong').classList.add('hidden');
        $('totalText').textContent = fmt(hitungTotal(qty));
        closeModal();
    }

    $('btnUbah').addEventListener('click', openModal);
    $('btnBatal').addEventListener('click', closeModal);
    $('btnSimpan').addEventListener('click', save);

    // stepper +/- dan input jumlah untuk tiap produk
    function bindRow(id) {
        const baris = document.querySelector(`[data-produk="${id}"]`);
        baris.querySelector('[data-aksi="minus"]').addEventListener('click', () => { qtyEl(id).value = Math.max(0, clampQty(qtyEl(id).value) - 1); refreshModal(); });
        baris.querySelector('[data-aksi="plus"]').addEventListener('click', () => { qtyEl(id).value = Math.min(999, clampQty(qtyEl(id).value) + 1); refreshModal(); });
        qtyEl(id).addEventListener('input', refreshModal);
    }
    IDS.forEach(bindRow);

    // Pembaruan realtime: dipanggil saat admin mengubah produk/harga/gambar produk.
    // Pilihan jumlah pembeli dipertahankan; kolom nama/WA/alamat tidak disentuh.
    window.hxTerapkanProduk = d => {
        const modalTerbuka = !modal.classList.contains('hidden');
        const mj = Object.fromEntries(IDS.filter(id => qtyEl(id)).map(id => [id, clampQty(qtyEl(id).value)]));
        const lama = qty;
        Object.keys(HARGA).forEach(k => delete HARGA[k]);
        Object.assign(HARGA, d.harga);
        IDS = Object.keys(HARGA);
        $('ringkasanRows').innerHTML = d.ringkasan;
        $('modalRows').innerHTML = d.modal;
        $('qtyInputs').innerHTML = d.qtyinputs;
        qty = Object.fromEntries(IDS.map(id => [id, id in lama ? lama[id] : 0]));
        if (IDS.length && IDS.every(id => qty[id] === 0)) { // produk yang dipilih pembeli sudah dihapus/dinonaktifkan
            IDS.forEach(id => { qty[id] = d.qty0[id] || 0; });
        }
        IDS.forEach(id => {
            $('qtyInput-' + id).value = qty[id];
            $('qtyLabel-' + id).textContent = qty[id];
            $('row-' + id).classList.toggle('hidden', qty[id] === 0);
            qtyEl(id).value = modalTerbuka && id in mj ? mj[id] : qty[id];
            bindRow(id);
        });
        $('produkKosong').classList.toggle('hidden', IDS.some(id => qty[id] > 0));
        $('totalText').textContent = fmt(hitungTotal(qty));
        refreshModal();
    };

    // Kecamatan muncul otomatis hanya jika No. WhatsApp & Nama sudah terisi
    const waEl = $('wa'), namaEl = $('nama'), kecWrap = $('kecWrap');

    function toggleKecamatan() {
        const digits = waEl.value.replace(/\D/g, '').length;
        const tampil = digits > 0 && namaEl.value.trim() !== '';

        kecWrap.classList.toggle('grid-rows-[1fr]', tampil);
        kecWrap.classList.toggle('opacity-100', tampil);
        kecWrap.classList.toggle('grid-rows-[0fr]', !tampil);
        kecWrap.classList.toggle('opacity-0', !tampil);
        kecWrap.setAttribute('aria-hidden', tampil ? 'false' : 'true');
        kecWrap.toggleAttribute('inert', !tampil);

        clearTimeout(kecInnerTimer);
        if (tampil) {
            // lepas overflow-hidden setelah animasi buka selesai agar dropdown tidak terpotong
            kecInnerTimer = setTimeout(() => kecInner.classList.remove('overflow-hidden'), DURASI);
        } else {
            kecInner.classList.add('overflow-hidden');
            kecClose(true);
        }
        toggleAlamat(); // Alamat ikut tersembunyi jika WhatsApp/Nama dikosongkan
    }
    waEl.addEventListener('input', toggleKecamatan);
    namaEl.addEventListener('input', toggleKecamatan);

    // ---------- Autocomplete Kecamatan ----------
    const kecInner = $('kecInner'), kecBox = $('kecBox'), kecInput = $('kecamatan');
    const kecPanel = $('kecPanel'), kecSearch = $('kecSearch'), kecList = $('kecList');
    let kecInnerTimer = null, kecCloseTimer = null, kecDebounce = null, kecAbort = null;
    let kecSelected = kecInput.value;   // pilihan terakhir (dipulihkan jika pencarian dibatalkan)
    let kecItems = [], kecActive = -1;

    // Alamat Lengkap muncul otomatis setelah Kecamatan dipilih (dan WhatsApp & Nama masih terisi)
    const alamatWrap = $('alamatWrap');

    function toggleAlamat() {
        const digits = waEl.value.replace(/\D/g, '').length;
        const tampil = digits > 0 && namaEl.value.trim() !== '' && kecSelected !== '';

        alamatWrap.classList.toggle('grid-rows-[1fr]', tampil);
        alamatWrap.classList.toggle('opacity-100', tampil);
        alamatWrap.classList.toggle('grid-rows-[0fr]', !tampil);
        alamatWrap.classList.toggle('opacity-0', !tampil);
        alamatWrap.setAttribute('aria-hidden', tampil ? 'false' : 'true');
        alamatWrap.toggleAttribute('inert', !tampil);
    }

    const kecIsOpen = () => !kecPanel.classList.contains('hidden');

    function kecOpen(query) {
        clearTimeout(kecCloseTimer);
        if (!kecIsOpen()) {
            kecPanel.classList.remove('hidden');
            void kecPanel.offsetWidth; // paksa reflow agar transisi berjalan
            kecPanel.classList.remove('opacity-0', '-translate-y-1');
            kecInput.setAttribute('aria-expanded', 'true');
        }
        kecSearch.value = query;
        kecSearch.focus();
        kecSearch.setSelectionRange(query.length, query.length);
        kecCari(query, true);
    }

    function kecClose(instan = false) {
        if (!kecIsOpen()) return;
        clearTimeout(kecDebounce);
        if (kecAbort) kecAbort.abort();
        kecInput.setAttribute('aria-expanded', 'false');
        kecPanel.classList.add('opacity-0', '-translate-y-1');
        const selesai = () => kecPanel.classList.add('hidden');
        if (instan) selesai(); else kecCloseTimer = setTimeout(selesai, 150);
    }

    function kecPesan(teks) {
        kecItems = []; kecActive = -1;
        const li = document.createElement('li');
        li.className = 'px-4 py-3 text-sm text-gray-400';
        li.textContent = teks;
        kecList.replaceChildren(li);
    }

    function kecAktif(i) {
        kecActive = i;
        [...kecList.children].forEach((li, idx) => {
            const on = idx === i;
            li.classList.toggle('bg-gray-100', on);
            if (on) li.scrollIntoView({ block: 'nearest' });
        });
    }

    function kecRender(items) {
        if (!items.length) return kecPesan('Kecamatan tidak ditemukan');
        kecItems = items; kecActive = -1;
        kecList.replaceChildren(...items.map((label, i) => {
            const li = document.createElement('li');
            li.role = 'option';
            li.className = 'cursor-pointer px-4 py-3 text-base leading-snug text-gray-800 hover:bg-gray-100';
            li.textContent = label;
            // mousedown (bukan click) agar terpilih sebelum input kehilangan fokus
            li.addEventListener('mousedown', e => { e.preventDefault(); kecPilih(label); });
            li.addEventListener('mousemove', () => { if (kecActive !== i) kecAktif(i); });
            return li;
        }));
    }

    function kecPilih(label) {
        kecSelected = label;
        kecInput.value = label;
        kecInput.classList.remove('border-red-400');
        kecInput.classList.add('border-amber-200');
        kecClose();
        toggleAlamat();
    }

    function kecCari(q, segera = false) {
        clearTimeout(kecDebounce);
        if (q.trim().length < 2) {
            if (kecAbort) kecAbort.abort();
            return kecPesan('Ketik minimal 2 huruf untuk mencari');
        }
        const jalankan = async () => {
            if (kecAbort) kecAbort.abort();
            kecAbort = new AbortController();
            kecPesan('Mencari…');
            try {
                const res = await fetch(`${location.pathname}?kec=${encodeURIComponent(q.trim())}`, {
                    signal: kecAbort.signal, headers: { Accept: 'application/json' }
                });
                if (!res.ok) throw new Error('HTTP ' + res.status);
                kecRender(await res.json());
            } catch (err) {
                if (err.name !== 'AbortError') kecPesan('Gagal memuat data, coba lagi.');
            }
        };
        if (segera) jalankan(); else kecDebounce = setTimeout(jalankan, 200);
    }

    // Mengetik di input Kecamatan -> dropdown muncul, teks pindah ke kotak pencarian
    kecInput.addEventListener('input', () => {
        const q = kecInput.value;
        kecInput.value = '';
        kecOpen(q);
    });
    // Klik input Kecamatan -> buka dropdown (kotak pencarian kosong)
    kecInput.addEventListener('click', () => { if (!kecIsOpen()) kecOpen(''); });

    kecSearch.addEventListener('input', () => kecCari(kecSearch.value));

    kecSearch.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (kecItems.length) kecAktif((kecActive + 1) % kecItems.length);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (kecItems.length) kecAktif((kecActive - 1 + kecItems.length) % kecItems.length);
        } else if (e.key === 'Enter') {
            e.preventDefault(); // jangan submit form
            const i = kecActive >= 0 ? kecActive : 0;
            if (kecItems[i]) kecPilih(kecItems[i]);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            kecInput.value = kecSelected;
            kecClose();
            kecInput.focus();
        } else if (e.key === 'Tab') {
            kecInput.value = kecSelected;
            kecClose();
        }
    });

    // Klik di luar dropdown -> tutup & pulihkan pilihan sebelumnya
    document.addEventListener('mousedown', e => {
        if (kecIsOpen() && !kecBox.contains(e.target)) {
            kecInput.value = kecSelected;
            kecClose();
        }
    });

    // Mobile: tarik handle ke bawah untuk menutup bottom sheet
    const handle = $('modalHandle');
    let startY = 0, dragY = 0, dragging = false;

    handle.addEventListener('touchstart', e => {
        startY = e.touches[0].clientY;
        dragY = 0;
        dragging = true;
        panel.style.transition = 'none';
    }, { passive: true });

    handle.addEventListener('touchmove', e => {
        if (!dragging) return;
        dragY = Math.max(0, e.touches[0].clientY - startY);
        panel.style.transform = `translateY(${dragY}px)`;
    }, { passive: true });

    const endDrag = () => {
        if (!dragging) return;
        dragging = false;
        panel.style.transition = '';
        panel.style.transform = '';
        if (dragY > 80) closeModal();
    };
    handle.addEventListener('touchend', endDrag);
    handle.addEventListener('touchcancel', endDrag);

    // klik area gelap di luar kotak = tutup, Esc = tutup
    modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });
})();
</script>
    </div>
    <!-- ================= /SECTION PEMESANAN ================= -->

    <footer id="pageFooter">
        <strong>Madu Hexabrain JSR</strong><br>
        Dikemas oleh UBB – Jakarta · PIRT No. 2073275020958-29<br>
        Testimoni merupakan pengalaman pribadi pelanggan; hasil dapat berbeda pada tiap anak.
    </footer>
</main>

<div class="sticky-cta" id="stickyCta"><div class="in">
    <a class="btn-wa" href="#pesan" data-scroll>
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.14-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.22 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.26.49 1.69.63.71.23 1.36.2 1.87.12.57-.09 1.76-.72 2-1.41.25-.7.25-1.29.17-1.41-.07-.13-.27-.2-.57-.35zM12.05 21.8h-.01a9.9 9.9 0 0 1-5.03-1.38l-.36-.21-3.74.98 1-3.65-.24-.37a9.86 9.86 0 0 1-1.51-5.26c0-5.45 4.44-9.88 9.89-9.88a9.82 9.82 0 0 1 6.99 2.9 9.82 9.82 0 0 1 2.89 6.99c0 5.45-4.44 9.88-9.88 9.88zM20.5 3.49A11.8 11.8 0 0 0 12.05 0C5.5 0 .16 5.34.16 11.89c0 2.1.55 4.14 1.59 5.95L.06 24l6.3-1.65a11.88 11.88 0 0 0 5.68 1.45h.01c6.55 0 11.89-5.34 11.89-11.89 0-3.18-1.24-6.17-3.48-8.42z"/></svg>
        Pesan Sekarang · Mulai Rp<span id="hargaMulai"><?= rupiah($hargaMulai) ?></span>
    </a>
</div></div>

<script>
// Tombol "Pesan Sekarang" -> scroll ke form; tombol sticky disembunyikan saat form/footer terlihat
document.addEventListener('click', e => {
    if (!e.target.closest('[data-scroll]')) return;
    e.preventDefault();
    document.getElementById('pesan').scrollIntoView({ behavior: 'smooth', block: 'start' });
    setTimeout(() => { const w = document.getElementById('wa'); if (w) w.focus({ preventScroll: true }); }, 600);
});
if ('IntersectionObserver' in window) {
    const vis = new Set(), bar = document.getElementById('stickyCta');
    const io = new IntersectionObserver(es => {
        es.forEach(e => e.isIntersecting ? vis.add(e.target.id) : vis.delete(e.target.id));
        bar.style.display = vis.size ? 'none' : 'flex';
    }, { threshold: 0.15 });
    io.observe(document.getElementById('pesan'));
    io.observe(document.getElementById('pageFooter'));
}
</script>

<script>
// ============ PEMBARUAN REALTIME ============
// Admin mengubah gambar/harga -> landing page ikut berubah dalam beberapa detik, tanpa refresh.
(() => {
    let versi = <?= json_encode(live_versi()) ?>;
    const INTERVAL = 5000;
    let sibuk = false;

    const muat = src => new Promise(ok => { const i = new Image(); i.onload = i.onerror = ok; i.src = src; });

    async function terapkanGaleri(items) {
        // muat gambar baru lebih dulu agar tidak berkedip (maks. 4 detik)
        await Promise.race([Promise.all(items.map(h => muat(h.src))), new Promise(ok => setTimeout(ok, 4000))]);
        const frag = document.createDocumentFragment();
        items.forEach((h, i) => {
            const im = document.createElement('img');
            im.className = 'sec'; im.src = h.src; im.width = h.w; im.height = h.h; im.alt = h.alt;
            if (i > 0) im.loading = 'lazy';
            frag.appendChild(im);
            if (h.cta) {
                const d = document.createElement('div'); d.className = 'cta-wrap';
                const a = document.createElement('a'); a.className = 'btn-wa pulse'; a.href = '#pesan';
                a.setAttribute('data-scroll', ''); a.textContent = 'Pesan Sekarang';
                d.appendChild(a); frag.appendChild(d);
            }
        });
        document.getElementById('galeri').replaceChildren(frag);
    }

    async function cek() {
        if (sibuk || document.hidden) return;
        sibuk = true;
        try {
            const r = await fetch('assets/live.txt?t=' + Date.now(), { cache: 'no-store' });
            const baru = r.ok ? (await r.text()).trim() : '';
            if (baru === versi) return;
            const res = await fetch(location.pathname + '?live=1&t=' + Date.now(), { cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!res.ok) return;
            const d = await res.json();
            await terapkanGaleri(d.galeri);
            const hm = document.getElementById('hargaMulai'); if (hm) hm.textContent = d.harga_mulai;
            if (window.hxTerapkanProduk) window.hxTerapkanProduk(d);
            versi = d.v;
        } catch (err) { /* jaringan putus sebentar: coba lagi di putaran berikutnya */ }
        finally { sibuk = false; }
    }

    setInterval(cek, INTERVAL);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) cek(); });
})();
</script>
</body>
</html>
