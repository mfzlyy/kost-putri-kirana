<?php

use App\Models\Fasilitas;
use App\Models\Pembayaran;
use App\Models\PengaturanOperasional;
use App\Models\RiwayatStatusTiket;
use App\Models\SinkronisasiErp;
use App\Models\TiketKeluhan;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;

it('menghapus data operasional dan uji tanpa menghapus akun serta pengaturan yang dipakai kembali', function () {
    $pemilik = User::factory()->pemilik()->create();
    $pengelola = User::factory()->pengelola()->create();
    $vendor = Vendor::factory()->create(['odoo_partner_id' => 123]);
    Vendor::factory()->create(['user_id' => User::factory()->vendor()->create([
        'email' => 'uji-kpk53-v01@example.invalid',
    ])->id]);
    $pengaturan = PengaturanOperasional::factory()->lengkap()->create(['diperbarui_oleh' => $pemilik->id]);
    $kontrak = buatKontrakUji('UJI53-T01', 'Penghuni uji');
    $kamar = Fasilitas::factory()->create(['kamar_id' => $kontrak->kamar_id]);
    $bersama = Fasilitas::factory()->create(['kamar_id' => null, 'odoo_equipment_id' => 456]);
    Fasilitas::factory()->create(['kamar_id' => null, 'nama_fasilitas' => 'UJI KPK-53 Pompa']);
    $tiket = TiketKeluhan::factory()->create(['fasilitas_id' => $kamar->id, 'vendor_id' => $vendor->id]);
    RiwayatStatusTiket::factory()->create(['tiket_id' => $tiket->id]);
    SinkronisasiErp::factory()->untukPembayaran(Pembayaran::factory()->create())->createQuietly();

    $penghuni = $kontrak->penghuni->user;
    foreach ([$penghuni, $pengelola] as $akun) {
        DB::table('sessions')->insert(['id' => (string) $akun->id, 'user_id' => $akun->id, 'payload' => '', 'last_activity' => 0]);
        DB::table('password_reset_tokens')->insert(['email' => $akun->email, 'token' => 'uji']);
    }
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    DB::table('failed_jobs')->insert(['uuid' => 'uji', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => '']);
    DB::table('job_batches')->insert(['id' => 'uji', 'name' => 'uji', 'total_jobs' => 1, 'pending_jobs' => 1, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'created_at' => 0]);

    DB::unprepared(file_get_contents(base_path('deploy/reset-data-web.sql')));

    foreach (['jobs', 'failed_jobs', 'job_batches', 'sinkronisasi_erp', 'riwayat_status_tiket', 'tiket_keluhan', 'pembayaran', 'tagihan', 'kontrak', 'kamar', 'penghuni'] as $tabel) {
        $this->assertDatabaseEmpty($tabel);
    }
    expect(User::query()->orderBy('id')->pluck('id')->all())->toBe([$pemilik->id, $pengelola->id, $vendor->user_id])
        ->and($pengaturan->fresh()->getAttributes())->toBe($pengaturan->getAttributes());
    $this->assertDatabaseCount('vendor', 1);
    expect($vendor->fresh()->odoo_partner_id)->toBeNull();
    $this->assertDatabaseCount('fasilitas', 1);
    expect($bersama->fresh()->odoo_equipment_id)->toBe(456);
    expect(DB::table('sessions')->pluck('user_id')->all())->toBe([$pengelola->id])
        ->and(DB::table('password_reset_tokens')->pluck('email')->all())->toBe([$pengelola->email]);
});
