<?php

use App\Enums\PeranPengguna;
use App\Enums\StatusTiket;
use App\Http\Middleware\PastikanPeran;
use App\Support\DasborPemilik;
use App\Support\Format;
use Illuminate\Support\Arr;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dasbor')] class extends Component
{
    public function mount(): void
    {
        abort_unless(auth()->user()?->peran === PeranPengguna::Pemilik, 403, PastikanPeran::PESAN_DITOLAK);
    }

    #[Computed]
    public function ringkasan(): array
    {
        return app(DasborPemilik::class)->ringkasan();
    }

    #[Computed]
    public function urlLaporanOdoo(): ?string
    {
        $url = config('services.odoo.url');

        return is_string($url) && (str_starts_with($url, 'http://') || str_starts_with($url, 'https://'))
            ? rtrim($url, '/').'/odoo'
            : null;
    }
};
?>

<div class="flex min-w-0 flex-col gap-5">
    @php
        $data = $this->ringkasan;
        $urlOdoo = $this->urlLaporanOdoo;
        $periode = $data['periodeYm'];
        $bulan = $data['bulan'];
        $kamarMenunggu = $data['kamarMenungguDicek'];
        $keteranganMenunggu = match (true) {
            $data['jumlahMenungguDicek'] === 0 => 'Tidak ada bukti menunggu',
            count($kamarMenunggu) > 3 => $data['jumlahMenungguDicek'].' tagihan',
            default => 'Kamar '.Arr::join($kamarMenunggu, ', ', ' dan '),
        };
    @endphp

    @if ($urlOdoo !== null)
        <x-judul-halaman judul="Dasbor">
            <x-tombol varian="sekunder" :href="$urlOdoo" target="_blank" rel="noopener noreferrer" class="max-sm:hidden!">Laporan Keuangan</x-tombol>
        </x-judul-halaman>
    @else
        <x-judul-halaman judul="Dasbor" />
    @endif

    <div class="flex flex-col gap-2">
        <p class="teks-bantuan">{{ $data['tanggal'] }}</p>
        <x-ringkasan-angka class="ringkasan-hunian" label="Ringkasan hunian" :items="[
            ['kunci' => 'terisi', 'label' => 'Kamar Terisi', 'nilai' => $data['kamarTerisi'], 'keterangan' => 'dari '.$data['totalKamar'].' kamar', 'href' => route('kamar.index', ['status' => 'terisi'])],
            ['kunci' => 'kosong', 'label' => 'Kamar Kosong', 'nilai' => $data['kamarKosong'], 'keterangan' => $data['kamarKosong'] ? 'siap disewa' : '-', 'href' => route('kamar.index', ['status' => 'kosong'])],
            ['kunci' => 'hunian', 'label' => 'Tingkat Hunian', 'nilai' => $data['tingkatHunian'].'%', 'keterangan' => $data['kamarTerisi'].' dari '.$data['totalKamar'].' kamar', 'href' => route('kamar.index')],
            ['kunci' => 'kontrak-berakhir', 'label' => 'Kontrak Berakhir', 'nilai' => $data['batasPeringatanDiatur'] ? $data['jumlahKontrakBerakhir'] : '-', 'keterangan' => $data['batasPeringatanDiatur'] ? 'dalam '.$data['batasPeringatan'].' hari' : 'Batas belum diatur', 'nada' => $data['adaKontrakLewat'] ? 'bahaya' : 'biasa', 'href' => $data['batasPeringatanDiatur'] ? route('kontrak.index') : route('pengaturan.index')],
        ]" />
    </div>

    <section aria-labelledby="tagihan-per-kamar">
        <div class="mb-2 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <h2 id="tagihan-per-kamar" class="teks-bagian">Tagihan {{ $bulan }} Per Kamar</h2>
            @if ($data['tanggalJatuhTempo'] === null)
                <a href="{{ route('pengaturan.index') }}" wire:navigate class="teks-bantuan underline">Jatuh Tempo Belum Diatur</a>
            @else
                <p class="teks-bantuan">Jatuh Tempo {{ $data['tanggalJatuhTempo'] }} {{ $bulan }}</p>
            @endif
        </div>
        @if ($data['papanKamar'] === [])
            <a href="{{ route('kamar.index') }}" wire:navigate class="kartu-klik teks-bantuan block rounded-2xl border border-border bg-surface p-4">Belum ada data kamar.</a>
        @else
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-[repeat(auto-fill,minmax(118px,1fr))] xl:gap-3">
                @foreach ($data['papanKamar'] as $kamar)
                    <a href="{{ $kamar['tautan'] }}" wire:navigate data-test="papan-kamar-{{ $kamar['nomor'] }}"
                        @class(['kunci-dasbor kartu-klik flex min-w-0 flex-col items-center gap-1 rounded-[10px] border px-2 pb-3 text-center', 'border-danger/40' => ($kamar['status']['jenis'] ?? null) === 'telat', 'border-border' => ($kamar['status']['jenis'] ?? null) !== 'telat', 'bg-surface' => $kamar['terisi'], 'bg-surface-muted' => ! $kamar['terisi']])>
                        <span aria-hidden="true" class="mb-1 size-2 rounded-full border border-border-strong bg-surface-muted"></span>
                        <span class="teks-nomor-kamar num">{{ $kamar['nomor'] }}</span>
                        <span class="teks-bantuan w-full wrap-anywhere">{{ $kamar['namaPenghuni'] ?? 'Kosong' }}</span>
                        @if ($kamar['status'] !== null)
                            <x-status :jenis="$kamar['status']['jenis']" class="max-w-full whitespace-normal!">{{ $kamar['status']['label'] }}</x-status>
                        @else
                            <span class="teks-status num">{{ Format::rupiah($kamar['tarifBulanan']) }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    <x-ringkasan-angka label="Ringkasan tagihan" :items="[
        ['kunci' => 'masuk', 'label' => 'Sudah Masuk', 'nilai' => Format::rupiah($data['sudahMasuk']), 'keterangan' => 'dari '.Format::rupiah($data['totalTagihanBulanIni']).' tagihan '.$bulan, 'href' => route('tagihan.index', ['periode' => $periode, 'status' => 'lunas'])],
        ['kunci' => 'ditinjau', 'label' => 'Menunggu Dicek', 'nilai' => Format::rupiah($data['menungguDicek']), 'keterangan' => $keteranganMenunggu, 'href' => route('tagihan.index', ['periode' => $periode, 'status' => 'menunggu'])],
        ['kunci' => 'tunggakan', 'label' => 'Tunggakan', 'nilai' => Format::rupiah($data['nominalTunggakan']), 'keterangan' => $data['jumlahTagihanTunggakan'] ? $data['jumlahPenghuniMenunggak'].' penghuni, '.$data['jumlahTagihanTunggakan'].' tagihan' : 'Tidak ada tunggakan', 'nada' => $data['nominalTunggakan'] > 0 ? 'bahaya' : 'biasa', 'href' => route('tagihan.index', ['status' => 'telat'])],
    ]" />

    <div class="grid min-w-0 gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
        <section aria-labelledby="perlu-perhatian" class="min-w-0 self-start overflow-hidden rounded-2xl border border-border bg-surface">
            <h2 id="perlu-perhatian" class="teks-bagian px-4 pt-4 pb-3 md:px-5">Perlu Perhatian</h2>
            @if ($data['perluPerhatian'] === [])
                <p class="teks-bantuan px-4 pb-4 md:px-5">Tidak ada hal yang perlu perhatian.</p>
            @else
                <ul class="daftar-klik divide-y divide-divider border-t border-divider">
                    @foreach ($data['perluPerhatian'] as $item)
                        <li>
                            <a href="{{ $item['tautan'] }}" wire:navigate
                                class="baris-klik grid min-w-0 grid-cols-[1fr_auto] items-center gap-x-3 gap-y-1 px-4 py-3 sm:grid-cols-[6.5rem_minmax(0,1fr)_auto] md:px-5">
                                <span class="teks-kolom col-start-1 row-start-1">{{ $item['kategori'] }}</span>
                                <span class="teks-isi col-span-2 col-start-1 row-start-2 wrap-anywhere sm:col-span-1 sm:col-start-2 sm:row-start-1">{{ $item['ringkasan'] }}</span>
                                @if ($item['jenis'] !== null)
                                    <x-status :jenis="$item['jenis']" class="col-start-2 row-start-1 justify-self-end sm:col-start-3">{{ $item['label'] }}</x-status>
                                @else
                                    <span class="teks-bantuan col-start-2 row-start-1 justify-self-end sm:col-start-3">{{ $item['label'] }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section aria-labelledby="ringkasan-keluhan" class="min-w-0 self-start rounded-2xl border border-border bg-surface p-4 md:p-5">
            <h2 id="ringkasan-keluhan" class="teks-bagian mb-2">Keluhan</h2>
            <ul>
                @foreach (StatusTiket::cases() as $status)
                    <li>
                        <a href="{{ route('tiket-keluhan.index', ['status' => $status->value]) }}" wire:navigate class="baris-klik flex items-center gap-2 rounded-lg py-2">
                            <x-meter-tiket :status="$status" />
                            <span class="teks-isi">{{ $status->label() }}</span>
                            <span class="teks-kolom num ml-auto" data-test="tiket-{{ $status->value }}">{{ $data['jumlahTiket'][$status->value] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
            <p class="teks-bantuan mt-2 border-t border-divider pt-3">
                {{ $data['rataRataSelesai'] === null ? 'Belum ada keluhan selesai.' : 'Rata-rata selesai '.lcfirst($data['rataRataSelesai']).'.' }}
            </p>
        </section>
    </div>

    @if ($urlOdoo !== null)
        <x-tombol varian="sekunder" :href="$urlOdoo" target="_blank" rel="noopener noreferrer" class="w-full sm:hidden!">Laporan Keuangan</x-tombol>
    @endif
</div>
