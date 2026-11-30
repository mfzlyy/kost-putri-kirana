<?php

namespace App\Console\Commands;

use App\Enums\JenisTransaksiErp;
use App\Enums\LokasiKeluhan;
use App\Enums\PeranPengguna;
use App\Enums\StatusAkun;
use App\Enums\StatusPenghuni;
use App\Enums\StatusSinkronisasi;
use App\Enums\StatusTagihan;
use App\Enums\StatusTiket;
use App\Enums\StatusVerifikasi;
use App\Models\Fasilitas;
use App\Models\Kamar;
use App\Models\Kontrak;
use App\Models\Pembayaran;
use App\Models\Penghuni;
use App\Models\SinkronisasiErp;
use App\Models\Tagihan;
use App\Models\TiketKeluhan;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Odoo\OdooClient;
use App\Services\Odoo\OdooException;
use App\Support\Tagihan\PenghitungNominal;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

class OdooUjiIntegrasi extends Command
{
    protected $signature = 'odoo:uji-integrasi
        {--siapkan : Buat data fiktif dan jalankan aksi web}
        {--cocokkan : Baca dan rekonsiliasi data web dan Odoo (bawaan)}
        {--uji-gagal : Dengan --siapkan, antrekan hanya T05 dan T10 saat Odoo berhenti}
        {--kirim-ulang : Dengan --siapkan, antrekan ulang T05 dan T10 yang gagal}
        {--ulang= : Dengan --siapkan, buat tiket pengganti untuk daftar skenario tiket, misalnya T06,T07}
        {--paksa : Izinkan lingkungan production atau basis data Odoo selain kpk_odoo}';

    protected $description = 'Siapkan atau rekonsiliasi uji integrasi web dan Odoo KPK-53';

    private const SKENARIO = [
        'T01' => ['F-22', 'Bayar penuh tepat waktu', 1400000],
        'T02' => ['F-22', 'Bayar penuh dengan nominal berbeda', 1650000],
        'T03' => ['F-22', 'Bayar tagihan prarata', 1500000],
        'T04' => ['F-22', 'Bayar setelah jatuh tempo', 1450000],
        'T05' => ['F-22 + F-25', 'Pembayaran gagal lalu dikirim ulang', 1550000],
        'T06' => ['F-23', 'Biaya perbaikan vendor pertama', 150000],
        'T07' => ['F-23', 'Biaya berbeda dan vendor lain', 275000],
        'T08' => ['F-23', 'Biaya perbaikan Rp0', 0],
        'T09' => ['F-23', 'Selesai dekat tengah malam WIB', 95000],
        'T10' => ['F-23 + F-25', 'Biaya gagal lalu dikirim ulang', 125000],
        'P01' => ['F-24', 'Pemeliharaan pada tiket T06', 0],
        'P02' => ['F-24', 'Pemeliharaan pada tiket T07', 0],
    ];

    private const FASILITAS = [
        'T06' => 'UJI KPK-53 P01 Pompa',
        'T07' => 'UJI KPK-53 P02 Kipas',
    ];

    private const UJI_GAGAL = ['T05', 'T10'];

    private const SKENARIO_TIKET = ['T06', 'T07', 'T08', 'T09', 'T10'];

    private const PENANDA_PENGGANTI = '; menggantikan ';

    private const KOLOM = [
        'No', 'Fitur', 'Skenario', 'Referensi web (ID + referensi_unik)', 'Model Odoo + ID',
        'Nominal diharapkan', 'Nominal aktual', 'Tanggal diharapkan', 'Tanggal aktual',
        'Status diharapkan', 'Status aktual', 'Jumlah record di Odoo', 'Hasil', 'Bukti',
    ];

    public function handle(OdooClient $odoo): int
    {
        if (! $this->option('paksa') && (app()->isProduction() || config('services.odoo.db') !== 'kpk_odoo')) {
            $this->error('Uji ditolak: lingkungan production atau ODOO_DB bukan kpk_odoo. Gunakan --paksa hanya setelah memastikan basis data aman untuk diuji.');

            return self::FAILURE;
        }

        $siapkan = $this->option('siapkan');
        $ujiGagal = $this->option('uji-gagal');
        $kirimUlang = $this->option('kirim-ulang');
        $ulang = $this->option('ulang');
        $adaUlang = $ulang !== null || $this->input->hasParameterOption('--ulang', true);

        if (($siapkan && $this->option('cocokkan')) || (! $siapkan && ($ujiGagal || $kirimUlang || $adaUlang))
            || count(array_filter([$ujiGagal, $kirimUlang, $adaUlang])) > 1) {
            $this->error('Pilih --siapkan atau --cocokkan. Gunakan --uji-gagal, --kirim-ulang, atau --ulang hanya dengan --siapkan dan secara terpisah.');

            return self::INVALID;
        }

        if ($kirimUlang) {
            return $this->kirimUlang();
        }

        $pengganti = $adaUlang ? array_map(trim(...), explode(',', $ulang ?? '')) : [];

        if (array_diff($pengganti, self::SKENARIO_TIKET) !== [] || $pengganti !== array_unique($pengganti)) {
            $this->error('Isi --ulang dengan daftar skenario tiket T06 sampai T10 tanpa duplikat, misalnya --ulang=T06,T07.');

            return self::INVALID;
        }

        return $siapkan ? $this->siapkan($odoo, (bool) $ujiGagal, $pengganti) : $this->cocokkan($odoo);
    }

    /** @param list<string> $pengganti */
    private function siapkan(OdooClient $odoo, bool $ujiGagal, array $pengganti): int
    {
        if (! $ujiGagal && $pengganti === []) {
            $belumTertaut = [];

            foreach (self::FASILITAS as $nama) {
                $fasilitas = $this->fasilitasUji($nama);

                if ($fasilitas->odoo_equipment_id === null) {
                    $belumTertaut[] = $fasilitas->namaPeralatanErp();
                }
            }

            if ($belumTertaut !== []) {
                $this->error('Buat peralatan berikut di Odoo, jalankan erp:cocokkan-peralatan --simpan, lalu ulangi --siapkan:');
                $this->line(implode(PHP_EOL, $belumTertaut));

                return self::FAILURE;
            }
        }

        try {
            $pesan = DB::transaction(fn () => $this->siapkanSkenario($odoo, $ujiGagal, $pengganti));
        } catch (OdooException) {
            $pesan = 'Referensi tiket belum dapat diperiksa di Odoo. Nyalakan Odoo dan jalankan php artisan odoo:periksa sebelum --siapkan.';
        }

        if ($pesan !== null) {
            $this->error($pesan);

            return self::FAILURE;
        }

        $this->info(match (true) {
            $pengganti !== [] => 'Tiket pengganti untuk '.implode(', ', $pengganti).' siap. Proses antrean saat Odoo menyala, lalu jalankan --cocokkan.',
            $ujiGagal => 'T05 dan T10 siap. Proses antrean saat Odoo berhenti dan pastikan keduanya gagal sebelum menyalakan Odoo.',
            default => 'Skenario normal dan P01–P02 siap. Proses antrean sebelum menghentikan Odoo untuk --siapkan --uji-gagal.',
        });

        return self::SUCCESS;
    }

    /** @param list<string> $pengganti */
    private function siapkanSkenario(OdooClient $odoo, bool $ujiGagal, array $pengganti): ?string
    {
        // Gunakan kunci yang sama dengan ajukanKeluhan agar nomor yang diperiksa tidak disela tiket lain.
        DB::select('select pg_advisory_xact_lock(?)', [TiketKeluhan::KUNCI_NOMOR_TIKET]);

        $tiketLama = [];
        foreach ($pengganti as $no) {
            $tiket = $this->sumber($no);
            if (! $tiket instanceof TiketKeluhan) {
                return "Tiket {$no} belum disiapkan. --ulang hanya menggantikan tiket uji yang sudah ada.";
            }
            if (isset(self::FASILITAS[$no]) && $tiket->fasilitas?->odoo_equipment_id === null) {
                return "Peralatan Odoo untuk {$no} belum tertaut. Jalankan erp:cocokkan-peralatan --simpan sebelum --ulang.";
            }
            $tiketLama[$no] = $tiket;
        }

        $tiketGagal = $this->sumber('T10');
        if ($ujiGagal && ! $tiketGagal instanceof TiketKeluhan) {
            return 'Tiket T10 belum disiapkan. Jalankan --siapkan saat Odoo menyala sebelum menjalankan --uji-gagal.';
        }

        if (! $ujiGagal) {
            $jumlahTiket = $pengganti === []
                ? count(array_filter(self::SKENARIO_TIKET, fn (string $no) => $this->sumber($no) === null))
                : count($pengganti);
            $bentrok = $this->cekNomorTiket($odoo, $jumlahTiket);

            if ($bentrok !== []) {
                return 'BENTROK: referensi sudah dipakai di Odoo: '.implode(', ', $bentrok)
                    .'. Tidak ada transaksi uji baru. Gunakan salinan basis data uji web dan Odoo yang sepasang; jangan hapus atau ubah catatan Odoo. Lihat runbook KPK-53.';
            }
        }

        $pengelola = $this->akun('pengelola', PeranPengguna::Pengelola);
        if ($tiketLama !== []) {
            foreach ($tiketLama as $no => $tiket) {
                $this->buatTiket($no, self::SKENARIO[$no][2], $pengelola, $tiket);
            }

            return null;
        }

        $periode = CarbonImmutable::now('Asia/Jakarta')->startOfMonth()->subMonth();

        foreach (self::SKENARIO as $no => [, , $nominal]) {
            if (str_starts_with($no, 'P') || ($ujiGagal && ! in_array($no, self::UJI_GAGAL, true)) || (! $ujiGagal && $no === 'T05')) {
                continue;
            }

            if ($ujiGagal && $no === 'T10' && $tiketGagal->status_tiket === StatusTiket::Dikerjakan) {
                $tiketGagal->selesaikan($nominal, $tiketGagal->vendor->user);
            } elseif ($this->sumber($no) === null) {
                if ($no <= 'T05') {
                    $this->buatPembayaran($no, $nominal, $periode, $pengelola);
                } else {
                    $this->buatTiket($no, $nominal, $pengelola);
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function cekNomorTiket(OdooClient $odoo, int $jumlah): array
    {
        $berikut = (int) substr(TiketKeluhan::nomorBerikutnya(), 4);
        $bentrok = [];

        for ($i = 0; $i < $jumlah; $i++) {
            $tiket = new TiketKeluhan(['nomor_tiket' => sprintf('KLH-%04d', $berikut++)]);
            $biaya = $tiket->referensiErp('B');
            $pemeliharaan = $tiket->referensiErp('M');

            if ($odoo->searchRead('account.move', [['ref', '=', $biaya], ['move_type', '=', 'in_invoice']], ['id'], limit: 1) !== []) {
                $bentrok[] = $biaya;
            }

            if ($odoo->searchRead('maintenance.request', [['name', '=like', "{$pemeliharaan} %"]], ['id'], limit: 1) !== []) {
                $bentrok[] = $pemeliharaan;
            }
        }

        return $bentrok;
    }

    private function buatPembayaran(string $no, int $tarif, CarbonImmutable $periode, User $pengelola): void
    {
        $penghuni = $this->penghuni($no);
        $kamar = Kamar::query()->create(['nomor_kamar' => "UJI53-{$no}", 'tarif_bulanan' => $tarif]);
        $mulai = $no === 'T03' ? $periode->day(16) : $periode;
        $kontrak = Kontrak::buat($penghuni->id, $kamar->id, $mulai, $periode->addMonths(2)->endOfMonth(), $tarif);
        $penghitung = new PenghitungNominal(PenghitungNominal::PRORATA);
        $jatuhTempo = $penghitung->jatuhTempoUntuk($kontrak, $periode, 10);
        $tagihan = Tagihan::query()->forceCreate([
            'kontrak_id' => $kontrak->id,
            'periode' => $periode->toDateString(),
            'nominal' => $penghitung->untuk($kontrak, $periode),
            'jatuh_tempo' => $jatuhTempo->toDateString(),
            'status_tagihan' => StatusTagihan::MenungguVerifikasi,
        ]);
        $pembayaran = Pembayaran::query()->forceCreate([
            'tagihan_id' => $tagihan->id,
            'tanggal_bayar' => ($no === 'T04' ? $jatuhTempo->addDays(5) : $jatuhTempo)->toDateString(),
            'nominal_bayar' => $tagihan->nominal,
            'bukti_bayar_path' => Pembayaran::PATH_TANPA_BUKTI,
            'diunggah_pada' => now(),
            'status_verifikasi' => StatusVerifikasi::Menunggu,
        ]);

        $pembayaran->terima($pengelola);
    }

    private function buatTiket(string $no, int $biaya, User $pengelola, ?TiketKeluhan $tiketLama = null): void
    {
        $penghuni = $this->penghuni($no);
        $namaVendor = $no === 'T07' ? 'vendor-b' : 'vendor-a';
        $akunVendor = $this->akun($namaVendor, PeranPengguna::Vendor);
        $vendor = Vendor::query()->firstOrCreate(['user_id' => $akunVendor->id], [
            'nama_vendor' => $akunVendor->nama,
            'jenis_layanan' => 'Perbaikan uji',
            'no_telepon' => '000000000000',
        ]);
        $fasilitas = $tiketLama->fasilitas ?? $this->fasilitasUji(self::FASILITAS[$no] ?? "UJI KPK-53 {$no}");
        $waktu = CarbonImmutable::now('Asia/Jakarta');
        $deskripsi = "UJI KPK-53 {$no}".($tiketLama === null ? '' : self::PENANDA_PENGGANTI.$tiketLama->nomor_tiket);

        Date::withTestNow($no === 'T09' ? $waktu->subDay()->setTime(0, 5) : $waktu, function () use ($no, $biaya, $pengelola, $penghuni, $akunVendor, $vendor, $fasilitas, $deskripsi, $tiketLama): void {
            $tiket = TiketKeluhan::ajukanKeluhan($penghuni, LokasiKeluhan::AreaBersama, $fasilitas, $deskripsi, $penghuni->user);
            $tiket->tugaskanVendor($vendor, 'Perbaikan uji', 'Khusus uji KPK-53.', $pengelola);
            $tiket->mulaiKerjakan($akunVendor);
            if ($no !== 'T10' || $tiketLama !== null) {
                $tiket->selesaikan($biaya, $akunVendor);
            }
        });
    }

    private function fasilitasUji(string $nama): Fasilitas
    {
        return Fasilitas::query()->firstOrCreate(['nama_fasilitas' => $nama, 'kamar_id' => null], ['lokasi' => 'Area bersama']);
    }

    private function penghuni(string $no): Penghuni
    {
        $akun = $this->akun($no, PeranPengguna::Penghuni);

        return Penghuni::query()->firstOrCreate(['user_id' => $akun->id], [
            'no_identitas_enc' => str_pad(substr($no, 1), 16, '0', STR_PAD_LEFT),
            'no_telepon' => '000000000000',
            'status_penghuni' => StatusPenghuni::Aktif,
        ]);
    }

    private function akun(string $no, PeranPengguna $peran): User
    {
        return User::query()->firstOrCreate(['email' => $this->emailUji($no)], [
            'nama' => "UJI KPK-53 {$no}",
            'password_hash' => Str::random(48),
            'peran' => $peran,
            'status_akun' => StatusAkun::Aktif,
        ]);
    }

    private function emailUji(string $no): string
    {
        return 'uji-kpk53-'.strtolower($no).'@example.invalid';
    }

    private function sumber(string $no): Pembayaran|TiketKeluhan|null
    {
        if ($no >= 'T01' && $no <= 'T05') {
            return Pembayaran::query()->with(['tagihan', 'sinkronisasi'])
                ->whereRelation('tagihan.kontrak.penghuni.user', 'email', $this->emailUji($no))->first();
        }

        $tiket = match ($no) {
            'P01' => 'T06',
            'P02' => 'T07',
            default => $no,
        };

        $deskripsi = "UJI KPK-53 {$tiket}";

        return TiketKeluhan::query()->with(['sinkronisasi', 'vendor', 'fasilitas', 'riwayatStatus'])
            ->where(fn ($query) => $query->where('deskripsi', $deskripsi)
                ->orWhere('deskripsi', 'like', $deskripsi.self::PENANDA_PENGGANTI.'KLH-%'))
            ->whereRelation('penghuni.user', 'email', $this->emailUji($tiket))
            ->latest('id')->first();
    }

    private function kirimUlang(): int
    {
        $gagal = [];

        foreach (self::UJI_GAGAL as $no) {
            $baris = $this->barisErp($no, $this->sumber($no));

            if ($baris?->status_sinkronisasi !== StatusSinkronisasi::Gagal) {
                $this->error("{$no} belum berstatus gagal. Periksa halaman Sinkronisasi ERP; tidak ada pengiriman ulang yang diantrekan.");

                return self::FAILURE;
            }

            $gagal[] = $baris;
        }

        $pengelola = $this->akun('pengelola', PeranPengguna::Pengelola);

        foreach ($gagal as $baris) {
            $baris->kirimUlang($pengelola);
            $this->info("{$baris->referensi_unik} diantrekan ulang.");
        }

        return self::SUCCESS;
    }

    private function barisErp(string $no, Pembayaran|TiketKeluhan|null $sumber): ?SinkronisasiErp
    {
        return match (true) {
            $sumber instanceof Pembayaran => $sumber->sinkronisasi,
            $sumber instanceof TiketKeluhan => $sumber->sinkronisasi->firstWhere('jenis_transaksi',
                str_starts_with($no, 'P') ? JenisTransaksiErp::Pemeliharaan : JenisTransaksiErp::BiayaPerbaikan),
            default => null,
        };
    }

    private function cocokkan(OdooClient $odoo): int
    {
        $sumber = [];
        foreach (self::SKENARIO as $no => $_) {
            $sumber[$no] = $this->sumber($no);
        }

        if (array_filter($sumber) === []) {
            $this->error('Belum ada data uji KPK-53. Jalankan --siapkan dan ikuti runbook KPK-53.');

            return self::FAILURE;
        }

        $tanggal = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $nama = "kpk53-{$tanggal}";
        $matriks = [];
        $cocok = 0;
        $cocokPemeliharaan = 0;
        $this->info('Memeriksa koneksi dan mencocokkan referensi uji di Odoo...');

        try {
            $odoo->panggil('res.users', 'context_get');

            foreach (self::SKENARIO as $no => [$fitur, $skenario]) {
                $baris = $this->cocokkanBaris($odoo, $no, $sumber[$no]);
                if ($baris[9] === 'COCOK') {
                    str_starts_with($no, 'P') ? $cocokPemeliharaan++ : $cocok++;
                }
                $matriks[] = [$no, $fitur, $skenario, ...$baris, "{$nama}.csv"];
            }
        } catch (OdooException) {
            $this->error('Odoo tidak dapat dihubungi atau datanya tidak dapat dibaca. Jalankan php artisan odoo:periksa dan periksa konfigurasi serta izin baca Odoo.');

            return self::FAILURE;
        }

        $git = Process::path(base_path())->run(['git', 'rev-parse', '--short', 'HEAD']);
        $sha = $git->successful() ? trim($git->output()) : 'tidak tersedia';
        $ringkasan = "{$cocok}/10 cocok; pemeliharaan {$cocokPemeliharaan}/2 cocok; tanggal uji: {$tanggal}; SHA commit: {$sha}";
        $this->table(self::KOLOM, $matriks);
        $this->info($ringkasan);

        if (! $this->simpanLaporan($nama, $matriks, $ringkasan)) {
            $this->error('Laporan CSV atau Markdown tidak dapat disimpan di storage/app/uji-integrasi.');

            return self::FAILURE;
        }

        $this->info("Laporan: storage/app/uji-integrasi/{$nama}.csv dan .md");

        return $cocok === 10 && $cocokPemeliharaan === 2 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<string> */
    private function cocokkanBaris(OdooClient $odoo, string $no, Pembayaran|TiketKeluhan|null $sumber): array
    {
        $pemeliharaan = str_starts_with($no, 'P');
        $model = $pemeliharaan ? 'maintenance.request' : 'account.move';
        $web = $this->barisErp($no, $sumber);

        if ($sumber === null) {
            return ['Belum disiapkan', $model, '-', '-', '-', '-', '-', '-', '-', 'TIDAK COCOK'];
        }

        $ref = $web->referensi_unik
            ?? ($sumber instanceof Pembayaran ? sprintf('KPK-PAY-%06d', $sumber->id) : $sumber->referensiErp($pemeliharaan ? 'M' : 'B'));
        $catatanPengganti = '';
        if ($sumber instanceof TiketKeluhan && str_contains($sumber->deskripsi, self::PENANDA_PENGGANTI)) {
            $nomorLama = Str::after($sumber->deskripsi, self::PENANDA_PENGGANTI);
            $tiketLama = new TiketKeluhan(['nomor_tiket' => $nomorLama]);
            $catatanPengganti = self::PENANDA_PENGGANTI.$tiketLama->referensiErp($pemeliharaan ? 'M' : 'B');
        }

        $rekonsiliasi = $pemeliharaan && $sumber instanceof TiketKeluhan
            ? $this->cocokkanPemeliharaan($odoo, $ref, $sumber)
            : $this->cocokkanKeuangan($odoo, $ref, $sumber);
        [$records, $nominal, $nominalAktual, $tanggal, $tanggalAktual, $status, $statusAktual, $sama] = $rekonsiliasi;
        $ids = array_column($records, 'id');
        $jumlah = count($ids);
        $statusWeb = $web?->status_sinkronisasi->value ?? 'baris ERP belum ada';
        $cocok = $sama && $jumlah === 1 && $web?->status_sinkronisasi === StatusSinkronisasi::Terkirim;
        $bentrok = $this->alasanBentrok($records, $sumber, $web);

        if ($bentrok !== null) {
            $statusAktual .= "; {$bentrok}. Lihat bagian Bentrok referensi pada runbook.";
        }

        return [
            ($sumber instanceof Pembayaran ? 'Pembayaran' : 'Tiket')." #{$sumber->id}; ERP #".($web->id ?? '-')."; {$ref}{$catatanPengganti}",
            $model.' #'.($ids !== [] ? implode(', #', $ids) : '-'),
            $nominal, $nominalAktual, $tanggal, $tanggalAktual, $status,
            "ERP web: {$statusWeb}; Odoo: ".($jumlah === 0 ? 'referensi belum ada' : $statusAktual),
            (string) $jumlah, $bentrok !== null ? 'BENTROK' : ($cocok ? 'COCOK' : 'TIDAK COCOK'),
        ];
    }

    /** @param list<array<string, mixed>> $records */
    private function alasanBentrok(array $records, Pembayaran|TiketKeluhan $sumber, ?SinkronisasiErp $web): ?string
    {
        if ($records === []) {
            return null;
        }

        $waktuAksi = $sumber instanceof Pembayaran
            ? $sumber->diverifikasi_pada
            : $sumber->riwayatStatus->firstWhere('status_sesudah', StatusTiket::Selesai)?->waktu_perubahan;

        foreach ($records as $record) {
            $waktuOdoo = $record['create_date'] ?? null;

            if ($waktuAksi !== null && is_string($waktuOdoo) && $waktuOdoo !== ''
                && CarbonImmutable::parse($waktuOdoo, 'UTC')->lt($waktuAksi->startOfSecond())) {
                return 'catatan Odoo dibuat sebelum aksi web';
            }
        }

        if ($web?->odoo_record_id !== null && ! in_array($web->odoo_record_id, array_column($records, 'id'), true)) {
            return 'ID Odoo tidak sama dengan ID pada sinkronisasi web';
        }

        if ($web?->status_sinkronisasi === StatusSinkronisasi::Gagal
            && str_contains($web->pesan_error ?? '', 'di Odoo tidak cocok dengan data web')) {
            return 'catatan dengan referensi ini ditolak saat sinkronisasi karena datanya berbeda';
        }

        return null;
    }

    /** @return array{list<array<string, mixed>>, string, string, string, string, string, string, bool} */
    private function cocokkanKeuangan(OdooClient $odoo, string $ref, Pembayaran|TiketKeluhan $sumber): array
    {
        $bayar = $sumber instanceof Pembayaran;
        $jenis = $bayar ? 'out_invoice' : 'in_invoice';
        $fields = $bayar
            ? ['id', 'move_type', 'amount_total', 'invoice_date', 'invoice_date_due', 'state', 'payment_state', 'reconciled_payment_ids']
            : ['id', 'move_type', 'amount_total', 'invoice_date', 'state', 'partner_id'];
        $records = $odoo->searchRead('account.move', [['ref', '=', $ref], ['move_type', '=', $jenis]], [...$fields, 'create_date']);
        $aktual = count($records) === 1 ? $records[0] : [];
        $nominal = $bayar ? $sumber->tagihan->nominal : ($sumber->biaya_perbaikan ?? '-');
        $tanggal = $bayar ? $sumber->tagihan->periode->toDateString() : ($sumber->tanggalSelesai()?->toDateString() ?? '-');
        $status = $bayar ? 'posted; paid atau in_payment' : 'posted';
        $aktualNominal = $this->nilaiOdoo($aktual['amount_total'] ?? null);
        $aktualTanggal = $this->nilaiOdoo($aktual['invoice_date'] ?? null);
        $aktualStatus = $this->nilaiOdoo($aktual['state'] ?? null);
        $sama = ($aktual['move_type'] ?? null) === $jenis && $aktualStatus === 'posted'
            && $tanggal !== '-' && $tanggal === $aktualTanggal && $this->nominalSama($nominal, $aktual['amount_total'] ?? null);

        if ($bayar) {
            $jatuhTempo = $sumber->tagihan->jatuh_tempo->toDateString();
            $tanggalBayar = $sumber->tanggal_bayar->toDateString();
            $pembayaran = $aktual === [] ? [] : $odoo->searchRead('account.payment', [['memo', '=', $ref]],
                ['id', 'amount', 'date']);
            $catatanBayar = count($pembayaran) === 1 ? $pembayaran[0] : [];
            $statusBayar = $aktual['payment_state'] ?? '-';
            $sama = $sama && $sumber->tagihan->status_tagihan === StatusTagihan::Lunas
                && in_array($statusBayar, ['paid', 'in_payment'], true)
                && ($aktual['invoice_date_due'] ?? null) === $jatuhTempo
                && ($catatanBayar['date'] ?? null) === $tanggalBayar
                && $this->nominalSama($sumber->nominal_bayar, $catatanBayar['amount'] ?? null)
                && $this->nominalSama($nominal, $sumber->nominal_bayar)
                && in_array($catatanBayar['id'] ?? null, (array) ($aktual['reconciled_payment_ids'] ?? []), true);
            $tanggal .= "; jatuh tempo {$jatuhTempo}; bayar {$tanggalBayar}";
            $aktualTanggal .= '; jatuh tempo '.$this->nilaiOdoo($aktual['invoice_date_due'] ?? null).'; bayar '.$this->nilaiOdoo($catatanBayar['date'] ?? null);
            $aktualStatus .= '; '.$this->nilaiOdoo($statusBayar).'; '.count($pembayaran).' pembayaran';
            $nominal .= "; bayar {$sumber->nominal_bayar}";
            $aktualNominal .= '; bayar '.$this->nilaiOdoo($catatanBayar['amount'] ?? null);
        } else {
            $idPartner = is_array($aktual['partner_id'] ?? null) ? ($aktual['partner_id'][0] ?? null) : null;
            $refVendor = $sumber->vendor !== null ? "VDR-{$sumber->vendor->id}" : '-';
            $partner = is_int($idPartner) ? $odoo->searchRead('res.partner', [['id', '=', $idPartner]], ['ref']) : [];
            $aktualVendor = $partner[0]['ref'] ?? '-';
            $sama = $sama && $sumber->status_tiket === StatusTiket::Selesai && $refVendor !== '-' && $refVendor === $aktualVendor;
            $status .= "; vendor {$refVendor}";
            $aktualStatus .= '; vendor '.$this->nilaiOdoo($aktualVendor);
        }

        return [$records, $nominal, $aktualNominal, $tanggal, $aktualTanggal, $status, $aktualStatus, $sama];
    }

    private function nominalSama(string $harapan, mixed $aktual): bool
    {
        return is_numeric($harapan) && is_numeric($aktual) && (float) $harapan === (float) $aktual;
    }

    private function nilaiOdoo(mixed $nilai): string
    {
        return match ($nilai) {
            false => 'false',
            true => 'true',
            null => '-',
            default => is_scalar($nilai) ? (string) $nilai : '-',
        };
    }

    /** @return array{list<array<string, mixed>>, string, string, string, string, string, string, bool} */
    private function cocokkanPemeliharaan(OdooClient $odoo, string $ref, TiketKeluhan $tiket): array
    {
        $records = $odoo->searchRead('maintenance.request', [['name', '=like', "{$ref} %"]], ['id', 'request_date', 'equipment_id', 'stage_id', 'create_date']);
        $aktual = count($records) === 1 ? $records[0] : [];
        $idTahap = is_array($aktual['stage_id'] ?? null) ? ($aktual['stage_id'][0] ?? null) : null;
        $tahap = is_int($idTahap) ? $odoo->searchRead('maintenance.stage', [['id', '=', $idTahap]], ['done']) : [];
        $done = $tahap[0]['done'] ?? null;
        $peralatan = $tiket->fasilitas->odoo_equipment_id;
        $idPeralatan = is_array($aktual['equipment_id'] ?? null) ? ($aktual['equipment_id'][0] ?? null) : null;
        $tanggal = $tiket->tanggalSelesai()?->toDateString() ?? '-';
        $tanggalAktual = $this->nilaiOdoo($aktual['request_date'] ?? null);
        $status = 'done = true; peralatan #'.($peralatan ?? '-');
        $statusAktual = 'done = '.match ($done) {
            true => 'true',
            false => 'false',
            default => '-',
        }.'; peralatan #'.($idPeralatan ?? '-');
        $sama = $done === true && $peralatan !== null && $peralatan === $idPeralatan
            && $tanggal !== '-' && $tanggal === $tanggalAktual;

        return [$records, '-', '-', $tanggal, $tanggalAktual, $status, $statusAktual, $sama];
    }

    /** @param list<list<string>> $matriks */
    private function simpanLaporan(string $nama, array $matriks, string $ringkasan): bool
    {
        $folder = storage_path('app/uji-integrasi');
        File::ensureDirectoryExists($folder);
        $csv = @fopen("{$folder}/{$nama}.csv", 'wb');

        if ($csv === false) {
            return false;
        }

        try {
            foreach ([self::KOLOM, ...$matriks, [], [$ringkasan]] as $baris) {
                if (fputcsv($csv, $baris, escape: '') === false) {
                    return false;
                }
            }
        } finally {
            fclose($csv);
        }

        $markdown = ['# Matriks IV.4.3 KPK-53', '', $ringkasan, ''];
        foreach ([self::KOLOM, array_fill(0, count(self::KOLOM), '---'), ...$matriks] as $baris) {
            $markdown[] = '| '.implode(' | ', $baris).' |';
        }

        return File::put("{$folder}/{$nama}.md", implode(PHP_EOL, $markdown).PHP_EOL) !== false;
    }
}
