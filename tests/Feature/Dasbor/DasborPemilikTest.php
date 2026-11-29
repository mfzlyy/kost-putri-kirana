<?php

use App\Enums\StatusTiket;
use App\Models\Fasilitas;
use App\Models\Kamar;
use App\Models\Kontrak;
use App\Models\Pembayaran;
use App\Models\PengaturanOperasional;
use App\Models\RiwayatStatusTiket;
use App\Models\Tagihan;
use App\Models\TiketKeluhan;
use App\Models\User;
use App\Support\DasborPemilik;
use Carbon\CarbonImmutable;
use Database\Factories\TagihanFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-29 08:00', 'Asia/Jakarta'));
});

it('menampilkan dasbor kosong tanpa galat atau konfigurasi ERP', function () {
    config(['services.odoo.url' => '', 'services.odoo.api_key' => 'rahasia-khusus-tes']);

    $this->actingAs(User::factory()->pemilik()->create())
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('0%')
        ->assertSee('Rp0')
        ->assertSee('Belum ada data kamar.')
        ->assertSee('Tidak ada hal yang perlu perhatian.')
        ->assertSee('Belum ada keluhan selesai.')
        ->assertSee('Jatuh Tempo Belum Diatur')
        ->assertSee('Batas belum diatur')
        ->assertDontSee('Laporan Keuangan')
        ->assertDontSee('rahasia-khusus-tes');

    $this->assertDatabaseCount('pengaturan_operasional', 0);
});

it('hanya memberikan dasbor dan data ringkas kepada pemilik', function () {
    $kontrak = buatKontrakUji('01', 'Nama Khusus Dasbor');
    $kontrak->penghuni->update(['no_identitas_enc' => '1234567812345678']);
    config([
        'services.odoo.url' => 'http://localhost:8069/',
        'services.odoo.api_key' => 'rahasia-khusus-tes',
        'services.odoo.db' => 'basis-erp-khusus-tes',
    ]);

    $this->get('/dashboard')->assertRedirect('/login');

    foreach (['pengelola', 'penghuni', 'vendor'] as $peran) {
        $this->actingAs(User::factory()->{$peran}()->create())->get('/dashboard')
            ->assertForbidden()->assertDontSee('Nama Khusus Dasbor')->assertDontSee('Tingkat Hunian');
    }

    $respons = $this->actingAs(User::factory()->pemilik()->create())->get('/dashboard')
        ->assertOk()->assertSee('Nama Khusus Dasbor')
        ->assertDontSee('1234567812345678')->assertDontSee('no_identitas_enc')
        ->assertDontSee('rahasia-khusus-tes')->assertDontSee('basis-erp-khusus-tes');

    $html = htmlDasborUji($respons->getContent());
    expect($html->evaluate('normalize-space(//h1)'))->toBe('Dasbor')
        ->and($html->evaluate('count(//a[@href="http://localhost:8069/odoo" and @target="_blank" and @rel="noopener noreferrer" and normalize-space(.)="Laporan Keuangan"])'))->toBeGreaterThan(0.0);
});

it('menyamakan hunian dan papan tagihan dengan Kamar serta menyediakan drill-down', function () {
    $kontrak = collect(range(1, 6))->map(fn (int $i) => buatKontrakUji("0{$i}", "Penghuni Uji {$i}"));
    Kamar::factory()->create(['nomor_kamar' => '07']);
    Kamar::factory()->create(['nomor_kamar' => '08']);
    tagihanDasborUji($kontrak[0], '2026-11-01')->lunas()->create();
    tagihanDasborUji($kontrak[1], '2026-11-01')->menungguVerifikasi()->create(['jatuh_tempo' => '2026-11-30']);
    tagihanDasborUji($kontrak[2], '2026-11-01')->create(['jatuh_tempo' => '2026-11-30']);
    tagihanDasborUji($kontrak[3], '2026-10-01')->create();
    tagihanDasborUji($kontrak[3], '2026-11-01')->lunas()->create();

    $this->actingAs(User::factory()->pemilik()->create());
    $html = htmlDasborUji($this->get('/dashboard')->assertOk()->getContent());
    $kamar = Livewire::test('pages::kamar.index')->instance()->hitungan();

    expect($kamar)->toBe(['semua' => 8, 'terisi' => 6, 'kosong' => 2])
        ->and(teksDasborUji($html, 'ringkasan-terisi'))->toBe((string) $kamar['terisi'])
        ->and(teksDasborUji($html, 'ringkasan-kosong'))->toBe((string) $kamar['kosong'])
        ->and(teksDasborUji($html, 'ringkasan-hunian'))->toBe('75%')
        ->and($html->evaluate('count(//a[starts-with(@data-test,"papan-kamar-")])'))->toBe(8.0);

    foreach ([
        '01' => 'Lunas', '02' => 'Menunggu', '03' => 'Belum Bayar', '04' => 'Telat 50 Hari',
        '05' => 'Belum Terbit', '06' => 'Belum Terbit', '07' => 'Kosong', '08' => 'Kosong',
    ] as $nomor => $status) {
        expect(teksDasborUji($html, "papan-kamar-{$nomor}"))->toContain($status);
    }

    foreach ([
        route('kamar.index', ['status' => 'terisi']), route('kamar.index', ['status' => 'kosong']), route('kamar.index'),
        route('tagihan.index', ['status' => 'telat']), route('tagihan.index', ['periode' => '2026-11', 'status' => 'lunas']),
        route('tagihan.index', ['periode' => '2026-11', 'status' => 'menunggu']),
        route('tagihan.index', ['periode' => '2026-11', 'status' => 'belum']), route('tagihan.index', ['periode' => '2026-11']),
    ] as $url) {
        expect($html->evaluate('count(//main//a[@href="'.$url.'"])'))->toBeGreaterThan(0.0);
        $this->get($url)->assertOk();
    }
});

it('menyamakan nominal dengan Tagihan dan menghitung tunggakan lintas periode sesuai ATB-05', function () {
    $terlambat = buatKontrakUji('01', 'Terlambat');
    $tepatWaktu = buatKontrakUji('02', 'Tepat Waktu');
    $lunas = buatKontrakUji('03', 'Lunas');
    $lain = buatKontrakUji('04', 'Lunas Lain');

    tagihanDasborUji($terlambat, '2026-09-01')->create(['nominal' => 600000]);
    $tagihanTelat = tagihanDasborUji($terlambat, '2026-10-01')->menungguVerifikasi()->create(['nominal' => 700000]);
    Pembayaran::factory()->for($tagihanTelat)->create(['diunggah_pada' => '2026-10-11 00:00:00+07']);
    $tagihanTepatWaktu = tagihanDasborUji($tepatWaktu, '2026-11-01')->menungguVerifikasi()->create(['nominal' => 800000]);
    Pembayaran::factory()->for($tagihanTepatWaktu)->create(['diunggah_pada' => '2026-11-10 23:59:59+07']);
    tagihanDasborUji($lunas, '2026-11-01')->lunas()->create(['nominal' => '1000000.50']);
    tagihanDasborUji($lain, '2026-11-01')->lunas()->create(['nominal' => '1100000.50']);

    $this->actingAs(User::factory()->pemilik()->create());
    $respons = $this->get('/dashboard')->assertOk()->assertSee('Bukti diunggah 11 Okt.');
    $html = htmlDasborUji($respons->getContent());
    $tagihan = Livewire::withQueryParams(['periode' => '2026-11', 'status' => 'telat'])->test('pages::tagihan.index')->instance();

    expect($tagihan->ringkasan())->toMatchArray([
        'total' => 2900002, 'lunas' => 2100002, 'menunggu' => 800000, 'tunggakan' => 1300000, 'jumlahTunggakan' => 2,
    ])
        ->and($tagihan->barisTersaring()->pluck('id')->all())->toBe([Tagihan::query()->whereDate('periode', '2026-09-01')->sole()->id, $tagihanTelat->id])
        ->and(teksDasborUji($html, 'ringkasan-masuk'))->toBe('Rp2.100.002')
        ->and(teksDasborUji($html, 'ringkasan-masuk-keterangan'))->toBe('dari Rp2.900.002 tagihan November')
        ->and(teksDasborUji($html, 'ringkasan-ditinjau'))->toBe('Rp800.000')
        ->and(teksDasborUji($html, 'ringkasan-ditinjau-keterangan'))->toBe('Kamar 02')
        ->and(teksDasborUji($html, 'ringkasan-tunggakan'))->toBe('Rp1.300.000')
        ->and(teksDasborUji($html, 'ringkasan-tunggakan-keterangan'))->toBe('1 penghuni, 2 tagihan');
});

it('menyamakan kontrak dalam batas dan kontrak yang lewat dengan peringatan Kontrak', function () {
    PengaturanOperasional::factory()->create(['batas_peringatan_kontrak_hari' => 7]);
    $lewat = buatKontrakUji('01', 'Sewa Lewat', ['tanggal_berakhir' => '2026-11-27']);
    $segera = buatKontrakUji('02', 'Sewa Segera', ['tanggal_berakhir' => '2026-12-06']);
    buatKontrakUji('03', 'Sewa Masih Lama', ['tanggal_berakhir' => '2026-12-07']);

    $this->actingAs(User::factory()->pemilik()->create());
    $respons = $this->get('/dashboard')->assertOk()
        ->assertSeeInOrder(['Kontrak Sewa Lewat, Kamar 01, berakhir 27 November', 'Lewat 2 Hari',
            'Kontrak Sewa Segera, Kamar 02, berakhir 6 Desember', '7 Hari Lagi'])
        ->assertDontSee('Kontrak Sewa Masih Lama');
    $html = htmlDasborUji($respons->getContent());
    $kontrak = Livewire::test('pages::kontrak.index')->instance()->akanBerakhir();

    expect($kontrak->pluck('id')->all())->toBe([$lewat->id, $segera->id])
        ->and(teksDasborUji($html, 'ringkasan-kontrak-berakhir'))->toBe((string) $kontrak->count())
        ->and($html->evaluate('count(//main//a[@href="'.route('kontrak.index').'"])'))->toBe(3.0);
    $this->get(route('kontrak.index'))->assertOk();

    PengaturanOperasional::aktif()->update(['batas_peringatan_kontrak_hari' => null]);
    $this->get('/dashboard')->assertOk()->assertSee('Batas belum diatur')->assertDontSee('Lewat 2 Hari');
});

it('menyamakan jumlah tiket semua bulan dengan Keluhan dan menghitung rata-rata dari riwayat lengkap', function () {
    $kontrak = buatKontrakUji('01', 'Pelapor');
    $fasilitas = Fasilitas::factory()->create(['kamar_id' => $kontrak->kamar_id, 'nama_fasilitas' => 'AC']);
    $factory = TiketKeluhan::factory()->for($kontrak->penghuni)->for($fasilitas)->state(['tanggal_lapor' => now()->subMonth()]);
    $baru = $factory->create();
    $ditugaskan = $factory->ditugaskan()->create();
    $dikerjakan = $factory->dikerjakan()->create();
    $selesai = $factory->selesai()->count(3)->create();
    foreach ([$baru, $ditugaskan, $dikerjakan, ...$selesai] as $tiket) {
        RiwayatStatusTiket::factory()->for($tiket, 'tiket')->create(['waktu_perubahan' => $tiket->tanggal_lapor]);
    }
    foreach ([12, 36] as $i => $jam) {
        RiwayatStatusTiket::factory()->for($selesai[$i], 'tiket')->perubahan(StatusTiket::Dikerjakan, StatusTiket::Selesai)
            ->create(['waktu_perubahan' => $selesai[$i]->tanggal_lapor->addHours($jam)]);
    }

    $this->actingAs(User::factory()->pemilik()->create());
    $html = htmlDasborUji($this->get('/dashboard')->assertOk()
        ->assertSee('AC Kamar 01 belum ditugaskan')->assertSee('Rata-rata selesai 1 hari.')->getContent());
    $keluhan = Livewire::test('pages::tiket-keluhan.index')->instance()->hitungan();

    foreach (['diajukan' => 1, 'ditugaskan' => 1, 'dikerjakan' => 1, 'selesai' => 3] as $status => $jumlah) {
        $url = route('tiket-keluhan.index', ['status' => $status]);
        expect($keluhan[$status])->toBe($jumlah)
            ->and(teksDasborUji($html, "tiket-{$status}"))->toBe((string) $keluhan[$status])
            ->and($html->evaluate('count(//main//a[@href="'.$url.'"])'))->toBe(1.0);
        $this->get($url)->assertOk();
    }
    $urlDetail = route('tiket-keluhan.index', ['tiket' => $baru->id]);
    expect($html->evaluate('count(//main//a[@href="'.$urlDetail.'"])'))->toBe(1.0);
    $this->get($urlDetail)->assertOk()->assertSee($baru->nomor_tiket);
});

it('langsung membaca pembayaran yang diterima dan kontrak baru pada request berikutnya', function () {
    Queue::fake();
    $kontrak = buatKontrakUji('01', 'Penghuni Lama');
    $tagihan = tagihanDasborUji($kontrak, '2026-11-01')->menungguVerifikasi()->create(['nominal' => 900000]);
    $bukti = Pembayaran::factory()->for($tagihan)->create();
    $pengelola = User::factory()->pengelola()->create();

    $this->actingAs(User::factory()->pemilik()->create());
    $awal = htmlDasborUji($this->get('/dashboard')->assertOk()->getContent());
    expect(teksDasborUji($awal, 'ringkasan-masuk'))->toBe('Rp0')
        ->and(teksDasborUji($awal, 'ringkasan-ditinjau'))->toBe('Rp900.000');

    $bukti->terima($pengelola);
    buatKontrakUji('02', 'Penghuni Baru');

    $terbaru = htmlDasborUji($this->get('/dashboard')->assertOk()->getContent());
    expect(teksDasborUji($terbaru, 'ringkasan-masuk'))->toBe('Rp900.000')
        ->and(teksDasborUji($terbaru, 'ringkasan-ditinjau'))->toBe('Rp0')
        ->and(teksDasborUji($terbaru, 'ringkasan-terisi'))->toBe('2');
});

it('menggunakan kalender Jakarta ketika waktu UTC masih berada pada bulan sebelumnya', function () {
    $kontrak = buatKontrakUji('01', 'Sewa Akhir Bulan');
    tagihanDasborUji($kontrak, '2026-12-01')->lunas()->create(['nominal' => 650000]);
    $data = (new DasborPemilik)->ringkasan(CarbonImmutable::parse('2026-11-30 17:00:00 UTC'));

    expect($data['tanggal'])->toBe('Selasa, 1 Desember 2026')
        ->and($data['periodeYm'])->toBe('2026-12')
        ->and($data['sudahMasuk'])->toBe(650000);
});

it('tidak menautkan URL laporan dengan protokol selain HTTP atau HTTPS', function () {
    config(['services.odoo.url' => 'ftp://localhost:8069']);
    $this->actingAs(User::factory()->pemilik()->create())->get('/dashboard')
        ->assertOk()->assertDontSee('Laporan Keuangan')->assertDontSee('ftp://localhost:8069');
});

it('menjalankan jumlah query yang sama untuk satu dan delapan kamar dengan relasi lengkap', function () {
    PengaturanOperasional::factory()->create(['batas_peringatan_kontrak_hari' => 7]);
    $this->actingAs(User::factory()->pemilik()->create());
    $siapkanKamar = function (int $i): void {
        $kontrak = buatKontrakUji("0{$i}", "Penghuni {$i}", ['tanggal_berakhir' => '2026-12-01']);
        $tagihan = tagihanDasborUji($kontrak, '2026-11-01')->menungguVerifikasi()->create();
        Pembayaran::factory()->for($tagihan)->create();
        $fasilitas = Fasilitas::factory()->create(['kamar_id' => $kontrak->kamar_id]);
        TiketKeluhan::factory()->for($kontrak->penghuni)->for($fasilitas)->create();
    };
    $jumlahQuery = function (string $kamarTerisi): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $respons = $this->get('/dashboard')->assertOk();
            $jumlah = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        expect(teksDasborUji(htmlDasborUji($respons->getContent()), 'ringkasan-terisi'))->toBe($kamarTerisi);

        return $jumlah;
    };

    $siapkanKamar(1);
    $satu = $jumlahQuery('1');
    foreach (range(2, 8) as $i) {
        $siapkanKamar($i);
    }
    expect($satu)->toBeGreaterThan(0)->and($jumlahQuery('8'))->toBe($satu);
});

function tagihanDasborUji(Kontrak $kontrak, string $periode): TagihanFactory
{
    return Tagihan::factory()->for($kontrak)->state([
        'periode' => $periode,
        'jatuh_tempo' => substr($periode, 0, 8).'10',
    ]);
}

function htmlDasborUji(string $isi): DOMXPath
{
    $dokumen = new DOMDocument;
    $dokumen->loadHTML($isi, LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($dokumen);
}

function teksDasborUji(DOMXPath $html, string $kunci): string
{
    return $html->evaluate('normalize-space(//*[@data-test="'.$kunci.'"])');
}
