<?php

use App\Enums\JenisTransaksiErp;
use App\Enums\StatusSinkronisasi;
use App\Enums\StatusTagihan;
use App\Enums\StatusTiket;
use App\Jobs\KirimSinkronisasiErp;
use App\Models\Fasilitas;
use App\Models\SinkronisasiErp;
use App\Models\TiketKeluhan;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Odoo\IntegrasiErpService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    konfigurasiOdooUji();
    config(['services.odoo.db' => 'kpk_odoo']);
    $this->travelTo(Date::parse('2026-12-04 10:00', 'Asia/Jakarta'));
    Queue::fake();
});

dataset('transaksi KPK-53', [
    'T01' => ['T01', 1400000, '2026-11-10'],
    'T02' => ['T02', 1650000, '2026-11-10'],
    'T03' => ['T03', 750000, '2026-11-16'],
    'T04' => ['T04', 1450000, '2026-11-15'],
    'T05' => ['T05', 1550000, '2026-11-10'],
    'T06' => ['T06', 150000, '2026-12-04'],
    'T07' => ['T07', 275000, '2026-12-04'],
    'T08' => ['T08', 0, '2026-12-04'],
    'T09' => ['T09', 95000, '2026-12-03'],
    'T10' => ['T10', 125000, '2026-12-04'],
]);

it('mengirim transaksi uji dari aksi web melalui job tanpa membuat record kedua', function (string $no, int $nominal, string $tanggal) {
    $pembayaran = $no <= 'T05';
    $ujiGagal = in_array($no, ['T05', 'T10'], true);

    if ($pembayaran) {
        siapkanKpk53($ujiGagal);
        $baris = SinkronisasiErp::query()->whereHas('pembayaran.tagihan.kontrak.penghuni.user', fn ($user) => $user
            ->where('email', 'uji-kpk53-'.strtolower($no).'@example.invalid'))->sole();
        $referensi = sprintf('KPK-PAY-%06d', $baris->pembayaran_id);
        $statusWeb = fn () => expect($baris->pembayaran->tagihan->fresh()->status_tagihan)->toBe(StatusTagihan::Lunas);
        expect($baris->pembayaran->tagihan->nominal)->toBe(number_format($nominal, 2, '.', ''));
        if ($no === 'T03') {
            expect($baris->pembayaran->tagihan->kontrak->tanggal_mulai->day)->toBe(16);
        }
    } else {
        if ($no === 'T09') {
            $this->travelTo(Date::parse('2026-12-03 00:05', 'Asia/Jakarta'));
        }
        if ($no === 'T07') {
            Vendor::factory()->create(['nama_vendor' => 'UJI KPK-53 Vendor A']);
        }
        $vendor = Vendor::factory()->create(['nama_vendor' => $no === 'T07' ? 'UJI KPK-53 Vendor B' : 'UJI KPK-53 Vendor A']);
        $tiket = tiketErpUji($nominal, null, 'KLH-00'.substr($no, 1), $vendor);
        $baris = barisTiket($tiket, JenisTransaksiErp::BiayaPerbaikan);
        $referensi = 'KPK-TKT-00'.substr($no, 1).'-B';
        $statusWeb = fn () => expect($tiket->fresh()->status_tiket)->toBe(StatusTiket::Selesai);
        if ($no === 'T09') {
            expect($tiket->riwayatStatus()->latest('id')->firstOrFail()->waktu_perubahan->setTimezone('UTC')->toDateString())
                ->toBe('2026-12-02');
        }
    }

    expect($baris->referensi_unik)->toBe($referensi)
        ->and(SinkronisasiErp::query()->where('referensi_unik', $referensi)->count())->toBe(1);
    Queue::assertPushed(KirimSinkronisasiErp::class, fn (KirimSinkronisasiErp $job) => $job->sinkronisasi->is($baris) && $job->afterCommit === true);

    // Gunakan balasan pertama yang gagal lalu respons normal pada jalur partner yang sama.
    $timpa = $ujiGagal ? [
        'res.partner/search_read' => Http::sequence()->pushFailedConnection()->push([]),
    ] : [];
    $pembayaran ? fakeOdooPembayaran($timpa) : fakeOdooBiaya($timpa);

    $job = new KirimSinkronisasiErp($baris);
    if ($ujiGagal) {
        $job->handle(app(IntegrasiErpService::class));
        expect($baris->fresh()->status_sinkronisasi)->toBe(StatusSinkronisasi::Gagal);
        $statusWeb();

        Queue::fake();
        $baris->kirimUlang(User::factory()->pengelola()->create());
        expect($baris->status_sinkronisasi)->toBe(StatusSinkronisasi::Menunggu);
        Queue::assertPushed(KirimSinkronisasiErp::class, 1);
        Queue::assertPushed(KirimSinkronisasiErp::class, fn (KirimSinkronisasiErp $job) => $job->sinkronisasi->is($baris));
    }

    $job->handle(app(IntegrasiErpService::class));
    expect(kirimKeOdoo($baris)->status_sinkronisasi)->toBe(StatusSinkronisasi::Terkirim);
    $statusWeb();

    $faktur = bodyOdoo('account.move/create')['vals_list'][0];
    expect($faktur['ref'])->toBe($referensi)
        ->and($faktur['invoice_line_ids'][0][2]['price_unit'])->toEqual($nominal);
    if ($pembayaran) {
        expect($faktur['invoice_date'])->toBe('2026-11-01')
            ->and($faktur['invoice_date_due'])->toBe($no === 'T03' ? '2026-11-16' : '2026-11-10');
        $wizard = bodyOdoo('account.payment.register/create')['vals_list'][0];
        expect($wizard['payment_date'])->toBe($tanggal)
            ->and($wizard['amount'])->toEqual($nominal)
            ->and($wizard['communication'])->toBe($referensi);
    } else {
        expect($faktur['invoice_date'])->toBe($tanggal)
            ->and(bodyOdoo('res.partner/create')['vals_list'][0]['ref'])->toBe("VDR-{$vendor->id}");
        expect(panggilanOdoo())->not->toContain('account.payment.register/create');
    }
})->with('transaksi KPK-53');

it('mencatat dua permintaan pemeliharaan dari tiket selesai dengan peralatan tertaut', function (int $peralatan, string $nomor) {
    fakeOdooPemeliharaan();
    $tiket = tiketErpUji(idPeralatan: $peralatan, nomor: $nomor);
    $baris = barisTiket($tiket, JenisTransaksiErp::Pemeliharaan);
    Queue::assertPushed(KirimSinkronisasiErp::class, fn (KirimSinkronisasiErp $job) => $job->sinkronisasi->is($baris));

    (new KirimSinkronisasiErp($baris))->handle(app(IntegrasiErpService::class));

    expect($baris->fresh()->status_sinkronisasi)->toBe(StatusSinkronisasi::Terkirim);
    $permintaan = bodyOdoo('maintenance.request/create')['vals_list'][0];
    expect($permintaan['equipment_id'])->toBe($peralatan)
        ->and($permintaan['request_date'])->toBe('2026-12-04')
        ->and($permintaan['name'])->toStartWith($tiket->referensiErp('M').' ')
        ->and(bodyOdoo('maintenance.stage/search_read')['domain'])->toContain(['done', '=', true]);
})->with(['P01' => [42, 'KLH-0006'], 'P02' => [43, 'KLH-0007']]);

function siapkanKpk53(bool $ujiGagal = false): void
{
    if (! $ujiGagal || ! TiketKeluhan::query()->where('deskripsi', 'UJI KPK-53 T10')->exists()) {
        foreach (['UJI KPK-53 P01 Pompa', 'UJI KPK-53 P02 Kipas'] as $i => $nama) {
            Fasilitas::factory()->areaBersama()->create(['nama_fasilitas' => $nama, 'odoo_equipment_id' => 42 + $i]);
        }
        fakeCekReferensiTiketKpk53();
        expect(Artisan::call('odoo:uji-integrasi', ['--siapkan' => true]))->toBe(0);
    }

    if ($ujiGagal) {
        expect(Artisan::call('odoo:uji-integrasi', ['--siapkan' => true, '--uji-gagal' => true]))->toBe(0);
    }
}

function fakeCekReferensiTiketKpk53(?string $bentrok = null): void
{
    Http::fake(function (Request $request) use ($bentrok) {
        $tagihan = str_ends_with($request->url(), '/account.move/search_read');
        $pemeliharaan = str_ends_with($request->url(), '/maintenance.request/search_read');
        if ((! $tagihan && ! $pemeliharaan) || ($request->data()['fields'] ?? []) !== ['id']) {
            return null;
        }

        $domain = $request->data()['domain'];
        if ($tagihan) {
            expect($domain[1])->toBe(['move_type', '=', 'in_invoice']);
        } else {
            expect(array_slice($domain[0], 0, 2))->toBe(['name', '=like']);
        }

        return Http::response($bentrok !== null && Str::before($domain[0][2], ' ') === $bentrok ? [['id' => 11]] : []);
    });
}

it('melaporkan seluruh referensi dari pencarian Odoo tanpa menulis ke web atau Odoo', function (string $varian, int $exit, string $ringkasan) {
    siapkanKpk53();
    siapkanKpk53(ujiGagal: true);
    $baris = SinkronisasiErp::query()->with(['pembayaran.tagihan', 'tiket.fasilitas', 'tiket.vendor'])->get()->keyBy('referensi_unik');
    expect($baris)->toHaveCount(12);
    foreach ($baris as $erp) {
        $erp->forceFill([
            'status_sinkronisasi' => StatusSinkronisasi::Terkirim,
            'odoo_record_id' => $varian === 'id berbeda' && $erp->tiket?->biaya_perbaikan === '0.00' ? 999999 : null,
        ])->save();
    }

    Http::fake(function (Request $request) use ($baris, $varian) {
        $jalur = Str::after($request->url(), '/json/2/');
        $domain = $request->data()['domain'][0] ?? [];

        return Http::response(match ($jalur) {
            'res.users/context_get' => ['uid' => 1],
            'account.move/search_read' => (function () use ($baris, $domain, $varian, $request) {
                expect(array_slice($domain, 0, 2))->toBe(['ref', '=']);
                $erp = $baris[$domain[2]];
                $p = $erp->pembayaran;
                $t = $erp->tiket;
                $nol = $t?->biaya_perbaikan === '0.00';
                $lama = $varian === 'bentrok' && $t?->deskripsi === 'UJI KPK-53 T06';
                $faktur = [
                    'id' => $erp->id + 100,
                    'move_type' => $p ? 'out_invoice' : 'in_invoice',
                    'amount_total' => $lama ? 0 : ($varian === 'nominal' && $nol ? 1 : (float) ($p?->nominal_bayar ?? $t->biaya_perbaikan)),
                    'state' => 'posted',
                    'invoice_date' => $lama ? '2026-11-27' : ($p?->tagihan->periode->toDateString() ?? $t->tanggalSelesai()->toDateString()),
                    'invoice_date_due' => ($varian === 'false' && $p?->nominal_bayar === '1400000.00') ? false : $p?->tagihan->jatuh_tempo->toDateString(),
                    'payment_state' => $p?->nominal_bayar === '1400000.00' ? 'paid' : 'in_payment',
                    'reconciled_payment_ids' => [$erp->id + 200],
                    'partner_id' => [$t?->vendor_id, 'Vendor fiktif'],
                    'create_date' => $lama ? '2026-11-27 03:00:00' : '2026-12-04 03:00:00',
                ];

                $gerakan = match (true) {
                    $varian === 'ganda' && $nol => [$faktur, array_replace($faktur, ['id' => 77])],
                    $varian === 'menunggu' && $nol => [],
                    $p !== null => [array_replace($faktur, [
                        'id' => $erp->id + 500, 'move_type' => 'entry', 'invoice_date' => false,
                        'invoice_date_due' => false, 'payment_state' => false, 'reconciled_payment_ids' => [],
                    ]), $faktur],
                    default => [$faktur],
                };
                $filterJenis = $request->data()['domain'][1] ?? null;
                if ($filterJenis === null) {
                    return $gerakan;
                }
                expect($filterJenis)->toBe(['move_type', '=', $faktur['move_type']]);

                return array_values(array_filter($gerakan, fn (array $move) => $move['move_type'] === $filterJenis[2]));
            })(),
            'account.payment/search_read' => (function () use ($baris, $domain) {
                expect(array_slice($domain, 0, 2))->toBe(['memo', '=']);
                $erp = $baris[$domain[2]];

                return [['id' => $erp->id + 200, 'date' => $erp->pembayaran->tanggal_bayar->toDateString(), 'amount' => (float) $erp->pembayaran->nominal_bayar]];
            })(),
            'res.partner/search_read' => [['ref' => "VDR-{$domain[2]}"]],
            'maintenance.request/search_read' => (function () use ($baris, $domain, $varian) {
                expect(array_slice($domain, 0, 2))->toBe(['name', '=like']);
                $erp = $baris[Str::before($domain[2], ' ')];

                return [['id' => $erp->id + 300, 'equipment_id' => [$erp->tiket->fasilitas->odoo_equipment_id, 'Peralatan'],
                    'request_date' => $erp->tiket->tanggalSelesai()->toDateString(), 'stage_id' => [3, 'Selesai'],
                    'create_date' => $varian === 'bentrok' && $erp->tiket->deskripsi === 'UJI KPK-53 T07' ? '2026-11-27 03:00:00' : '2026-12-04 03:00:00']];
            })(),
            'maintenance.stage/search_read' => [['done' => true]],
            default => throw new LogicException("Panggilan tak terduga: {$jalur}"),
        });
    });

    $storageAsli = storage_path();
    $storageUji = storage_path('framework/testing/kpk53-'.Str::uuid());
    app()->useStoragePath($storageUji);
    try {
        if ($varian === 'menunggu') {
            $baris->first(fn (SinkronisasiErp $erp) => $erp->tiket?->biaya_perbaikan === '0.00')
                ->forceFill(['status_sinkronisasi' => StatusSinkronisasi::Menunggu])->save();
        }
        if ($varian === 'bentrok') {
            $baris->first(fn (SinkronisasiErp $erp) => $erp->tiket?->deskripsi === 'UJI KPK-53 T06')
                ->forceFill(['status_sinkronisasi' => StatusSinkronisasi::Gagal])->save();
        }
        $sebelum = SinkronisasiErp::query()->orderBy('id')->get()->toArray();
        $perintah = $this->artisan('odoo:uji-integrasi', $varian === 'cocok' ? ['--cocokkan' => true] : [])
            ->expectsOutputToContain($ringkasan);
        if ($exit !== 0) {
            $perintah->expectsOutputToContain(in_array($varian, ['bentrok', 'id berbeda'], true) ? 'BENTROK' : 'TIDAK COCOK');
        }
        $perintah->assertExitCode($exit)->run();

        $csv = File::get(storage_path('app/uji-integrasi/kpk53-2026-12-04.csv'));
        $markdown = File::get(storage_path('app/uji-integrasi/kpk53-2026-12-04.md'));
        expect($csv)->toContain('in_payment', $ringkasan, 'P02')->not->toContain('999999')
            ->and($markdown)->toContain('Matriks IV.4.3', 'SHA commit:', $ringkasan)
            ->and(SinkronisasiErp::query()->orderBy('id')->get()->toArray())->toBe($sebelum);
        $t01 = str_getcsv(Str::before(Str::after($csv, "\n"), "\n"), escape: '');
        expect($t01[6])->toBe('1400000; bayar 1400000')
            ->and($t01[8])->toBe('2026-11-01; jatuh tempo '.($varian === 'false' ? 'false' : '2026-11-10').'; bayar 2026-11-10')
            ->and($t01[10])->toBe('ERP web: terkirim; Odoo: posted; paid; 1 pembayaran')
            ->and($t01[11])->toBe('1')
            ->and($t01[12])->toBe($varian === 'false' ? 'TIDAK COCOK' : 'COCOK');
        if ($varian === 'bentrok') {
            expect(substr_count($csv, ',BENTROK,'))->toBe(2)
                ->and($csv)->toContain('catatan Odoo dibuat sebelum aksi web', '2026-11-27', 'Lihat bagian Bentrok referensi');
        }
        if ($varian === 'id berbeda') {
            expect($csv)->toContain('ID Odoo tidak sama dengan ID pada sinkronisasi web');
        }
        if ($varian === 'menunggu') {
            expect($csv)->toContain('ERP web: menunggu; Odoo: referensi belum ada');
        }
    } finally {
        app()->useStoragePath($storageAsli);
        File::deleteDirectory($storageUji);
    }
})->with([
    'cocok' => ['cocok', 0, '10/10 cocok; pemeliharaan 2/2 cocok'],
    'nominal berbeda' => ['nominal', 1, '9/10 cocok; pemeliharaan 2/2 cocok'],
    'ganda' => ['ganda', 1, '9/10 cocok; pemeliharaan 2/2 cocok'],
    'menunggu' => ['menunggu', 1, '9/10 cocok; pemeliharaan 2/2 cocok'],
    'field false' => ['false', 1, '9/10 cocok; pemeliharaan 2/2 cocok'],
    'bentrok' => ['bentrok', 1, '9/10 cocok; pemeliharaan 1/2 cocok'],
    'ID berbeda' => ['id berbeda', 1, '9/10 cocok; pemeliharaan 2/2 cocok'],
]);

it('menyiapkan fasilitas, tidak menggandakan data saat dijalankan ulang, dan mengantrekan dua kiriman ulang', function () {
    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true])->expectsOutputToContain('UJI KPK-53 P01 Pompa Area Bersama')->assertExitCode(1);
    expect(SinkronisasiErp::query()->count())->toBe(0);
    foreach (Fasilitas::query()->orderBy('id')->get() as $i => $fasilitas) {
        $fasilitas->update(['odoo_equipment_id' => 42 + $i]);
    }
    fakeCekReferensiTiketKpk53();
    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true])->assertSuccessful();
    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true])->assertSuccessful();
    expect(SinkronisasiErp::query()->count())->toBe(10);
    expect(TiketKeluhan::query()->where('deskripsi', 'UJI KPK-53 T10')->sole()->status_tiket)->toBe(StatusTiket::Dikerjakan);
    siapkanKpk53(ujiGagal: true);
    $opsiUlang = ['--siapkan' => true, '--kirim-ulang' => true];
    $this->artisan('odoo:uji-integrasi', $opsiUlang)->expectsOutputToContain('belum berstatus gagal')->assertExitCode(1);
    $gagal = SinkronisasiErp::query()->latest('id')->limit(2)->get();
    Http::fake(['*/json/2/res.partner/search_read' => Http::response('Odoo berhenti', 503)]);
    foreach ($gagal as $erp) {
        (new KirimSinkronisasiErp($erp))->handle(app(IntegrasiErpService::class));
    }
    Queue::fake();
    $this->artisan('odoo:uji-integrasi', $opsiUlang)->assertSuccessful();
    Queue::assertPushed(KirimSinkronisasiErp::class, 2);
    expect($gagal->every(fn (SinkronisasiErp $erp) => $erp->fresh()->status_sinkronisasi === StatusSinkronisasi::Menunggu))->toBeTrue();
});

it('menolak menyiapkan tiket bila nomor berikutnya sudah dipakai di Odoo', function (string $akhiran) {
    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true, '--uji-gagal' => true])
        ->expectsOutputToContain('Tiket T10 belum disiapkan')->assertExitCode(1);
    Http::assertNothingSent();
    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true])->assertExitCode(1);
    foreach (Fasilitas::query()->orderBy('id')->get() as $i => $fasilitas) {
        $fasilitas->update(['odoo_equipment_id' => 42 + $i]);
    }

    $ref = "KPK-TKT-0001-{$akhiran}";
    fakeCekReferensiTiketKpk53($ref);
    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true])
        ->expectsOutputToContain("BENTROK: referensi sudah dipakai di Odoo: {$ref}")->assertExitCode(1);
    expect(TiketKeluhan::query()->count())->toBe(0)
        ->and(SinkronisasiErp::query()->count())->toBe(0);
})->with(['tagihan' => 'B', 'pemeliharaan' => 'M']);

it('memberi petunjuk jika belum ada data atau Odoo tidak bisa dihubungi', function () {
    $this->artisan('odoo:uji-integrasi')->expectsOutputToContain('Belum ada data uji KPK-53. Jalankan --siapkan')->assertExitCode(1);
    Http::assertNothingSent();
    siapkanKpk53(ujiGagal: true);

    Http::fake(['*/json/2/res.users/context_get' => Http::failedConnection()]);
    $this->artisan('odoo:uji-integrasi')->expectsOutputToContain('Jalankan php artisan odoo:periksa')->assertExitCode(1);
});

it('menolak konfigurasi tidak aman kecuali dipaksa', function (string $env, string $db) {
    app()->instance('env', $env);
    config(['services.odoo.db' => $db]);

    $this->artisan('odoo:uji-integrasi', ['--siapkan' => true])->expectsOutputToContain('Uji ditolak')->assertExitCode(1);
    expect(Fasilitas::query()->count())->toBe(0);
    $this->artisan('odoo:uji-integrasi', ['--paksa' => true])->expectsOutputToContain('Belum ada data uji')->assertExitCode(1);

    Http::assertNothingSent();
})->with([
    'production' => ['production', 'kpk_odoo'],
    'basis data lain' => ['testing', 'kpk_uji'],
]);
