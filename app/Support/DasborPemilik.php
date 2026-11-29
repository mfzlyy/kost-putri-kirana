<?php

namespace App\Support;

use App\Enums\StatusTagihan;
use App\Enums\StatusTiket;
use App\Enums\StatusVerifikasi;
use App\Models\Kamar;
use App\Models\Kontrak;
use App\Models\PengaturanOperasional;
use App\Models\Tagihan;
use App\Models\TiketKeluhan;
use Carbon\CarbonInterface;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type StatusKamar array{jenis: string, label: string}
 * @phpstan-type KartuKamar array{nomor: string, terisi: bool, tarifBulanan: string, namaPenghuni: ?string, status: ?StatusKamar, tautan: string}
 * @phpstan-type Perhatian array{kategori: string, ringkasan: string, label: string, jenis: ?string, tautan: string}
 * @phpstan-type Ringkasan array{tanggal: string, bulan: string, periodeYm: string, totalKamar: int, kamarTerisi: int, kamarKosong: int,
 *     tingkatHunian: int, papanKamar: list<KartuKamar>, nominalTunggakan: int, jumlahTagihanTunggakan: int,
 *     jumlahPenghuniMenunggak: int, totalTagihanBulanIni: int, sudahMasuk: int, menungguDicek: int, jumlahMenungguDicek: int,
 *     kamarMenungguDicek: list<string>, tanggalJatuhTempo: ?int, batasPeringatan: ?int, batasPeringatanDiatur: bool, jumlahKontrakBerakhir: int,
 *     adaKontrakLewat: bool, jumlahTiket: array<string, int>, rataRataSelesai: ?string, perluPerhatian: list<Perhatian>}
 */
class DasborPemilik
{
    /** @return Ringkasan */
    public function ringkasan(?CarbonInterface $sekarang = null): array
    {
        $sekarang ??= now();
        $hariIni = Kontrak::hariIni($sekarang);
        $bulanIni = $hariIni->startOfMonth();
        $periodeYm = $bulanIni->format('Y-m');
        $urlTagihan = route('tagihan.index', ['periode' => $periodeYm]);
        $urlTunggakan = route('tagihan.index', ['status' => 'telat']);
        $urlKontrak = route('kontrak.index');
        $urlKamarKosong = route('kamar.index', ['status' => 'kosong']);

        $kamar = Kamar::query()->with(['kontrakAktif.penghuni:id,user_id', 'kontrakAktif.penghuni.user:id,nama'])
            ->orderBy('nomor_kamar')->get();
        $totalKamar = $kamar->count();
        $kamarTerisi = $kamar->filter(fn (Kamar $unit): bool => $unit->kontrakAktif !== null)->count();

        $tunggakan = Tagihan::query()->tunggakan($sekarang)
            ->with(['kontrak:id,kamar_id,penghuni_id', 'kontrak.kamar:id,nomor_kamar', 'kontrak.penghuni:id,user_id',
                'kontrak.penghuni.user:id,nama', 'pembayaranTerakhir'])
            ->orderBy('jatuh_tempo')->orderBy('id')->get();
        $tagihanBulanIni = Tagihan::query()->where('periode', $bulanIni->toDateString())
            ->with(['kontrak:id,kamar_id,penghuni_id', 'kontrak.kamar:id,nomor_kamar'])->get();
        $menunggu = $tagihanBulanIni->where('status_tagihan', StatusTagihan::MenungguVerifikasi);
        $lunas = $tagihanBulanIni->where('status_tagihan', StatusTagihan::Lunas);
        $nominalPerBaris = fn (Tagihan $tagihan): int => (int) round((float) $tagihan->nominal);
        $kamarMenunggu = $menunggu->map(fn (Tagihan $tagihan) => $tagihan->kontrak?->kamar?->nomor_kamar)
            ->filter(fn (?string $nomor): bool => $nomor !== null)->unique()->sort(SORT_NATURAL)->values();

        $tagihanPerKontrak = $tagihanBulanIni->keyBy('kontrak_id');
        $tunggakanPerPenghuniKamar = $tunggakan->groupBy(fn (Tagihan $tagihan) => $tagihan->kontrak?->penghuni_id.':'.$tagihan->kontrak?->kamar_id);
        $papanKamar = [];

        foreach ($kamar as $unit) {
            $kontrak = $unit->kontrakAktif;
            $telat = $kontrak === null ? null : $tunggakanPerPenghuniKamar->get($kontrak->penghuni_id.':'.$unit->id)?->first();
            $tagihan = $kontrak === null ? null : $tagihanPerKontrak->get($kontrak->id);
            [$jenis, $label, $tautan] = match (true) {
                $kontrak === null => [null, null, $urlKamarKosong],
                $telat !== null => ['telat', 'Telat '.$this->hariLewat($telat, $hariIni).' Hari', $urlTunggakan],
                $tagihan?->status_tagihan === StatusTagihan::Lunas => ['ok', 'Lunas', route('tagihan.index', ['periode' => $periodeYm, 'status' => 'lunas'])],
                $tagihan?->status_tagihan === StatusTagihan::MenungguVerifikasi => ['tunggu', 'Menunggu', route('tagihan.index', ['periode' => $periodeYm, 'status' => 'menunggu'])],
                $tagihan?->status_tagihan === StatusTagihan::BelumDibayar => ['belum', 'Belum Bayar', route('tagihan.index', ['periode' => $periodeYm, 'status' => 'belum'])],
                default => ['kosong', 'Belum Terbit', $urlTagihan],
            };

            $papanKamar[] = [
                'nomor' => $unit->nomor_kamar,
                'terisi' => $kontrak !== null,
                'tarifBulanan' => $unit->tarif_bulanan,
                'namaPenghuni' => $kontrak?->penghuni?->user?->nama,
                'status' => $jenis === null ? null : ['jenis' => $jenis, 'label' => $label],
                'tautan' => $tautan,
            ];
        }

        $pengaturan = PengaturanOperasional::query()->find(PengaturanOperasional::ID_TETAP);
        $batasPeringatan = $pengaturan?->batas_peringatan_kontrak_hari;
        $kontrakBerakhir = $batasPeringatan === null ? collect() : Kontrak::query()->perluPeringatan($batasPeringatan, $hariIni)
            ->with(['kamar:id,nomor_kamar', 'penghuni:id,user_id', 'penghuni.user:id,nama'])
            ->orderBy('tanggal_berakhir')->orderBy('id')->get();

        $perStatus = TiketKeluhan::query()->selectRaw('status_tiket, count(*) as jumlah')
            ->groupBy('status_tiket')->pluck('jumlah', 'status_tiket');
        $jumlahTiket = [];
        foreach (StatusTiket::cases() as $status) {
            $jumlahTiket[$status->value] = (int) ($perStatus[$status->value] ?? 0);
        }

        $perluPerhatian = [];
        foreach ($tunggakan as $tagihan) {
            $nama = $tagihan->kontrak->penghuni->user->nama ?? '-';
            $nomor = $tagihan->kontrak->kamar->nomor_kamar ?? '-';
            $periode = $this->tanggalLokal($tagihan->periode, 'F');
            $ringkasan = "{$nama}, Kamar {$nomor}, belum melunasi {$periode}";
            $bukti = $tagihan->pembayaranTerakhir;
            if ($bukti?->status_verifikasi === StatusVerifikasi::Menunggu) {
                $diunggah = $this->tanggalLokal($bukti->diunggah_pada->setTimezone(config('app.timezone')), 'j M');
                $ringkasan .= ". Bukti diunggah {$diunggah}.";
            }

            $perluPerhatian[] = [
                'kategori' => 'Tagihan', 'ringkasan' => $ringkasan,
                'label' => 'Telat '.$this->hariLewat($tagihan, $hariIni).' Hari',
                'jenis' => 'telat', 'tautan' => $urlTunggakan,
            ];
        }

        $adaKontrakLewat = false;
        foreach ($kontrakBerakhir as $kontrak) {
            $nama = $kontrak->penghuni->user->nama ?? '-';
            $nomor = $kontrak->kamar->nomor_kamar ?? '-';
            $akhir = $this->tanggalLokal($kontrak->tanggal_berakhir, 'j F');
            $sisa = $kontrak->sisaHari($hariIni);
            $adaKontrakLewat = $adaKontrakLewat || $sisa < 0;

            $perluPerhatian[] = [
                'kategori' => 'Kontrak', 'ringkasan' => "Kontrak {$nama}, Kamar {$nomor}, berakhir {$akhir}",
                'label' => match (true) {
                    $sisa < 0 => 'Lewat '.abs($sisa).' Hari',
                    $sisa === 0 => 'Hari Ini',
                    default => "{$sisa} Hari Lagi",
                },
                'jenis' => $sisa < 0 ? 'telat' : 'tunggu', 'tautan' => $urlKontrak,
            ];
        }

        $belumDitugaskan = TiketKeluhan::query()->where('status_tiket', StatusTiket::Diajukan)
            ->with('fasilitas.kamar')->orderBy('tanggal_lapor')->orderBy('id')->get();

        foreach ($belumDitugaskan as $tiket) {
            $nomor = $tiket->fasilitas?->kamar?->nomor_kamar;
            $lokasi = $nomor === null ? 'Area Bersama' : "Kamar {$nomor}";
            $fasilitas = $tiket->fasilitas->nama_fasilitas ?? '-';
            $tanggal = $this->tanggalLokal($tiket->tanggal_lapor->setTimezone(config('app.timezone')), 'j M');

            $perluPerhatian[] = [
                'kategori' => 'Keluhan', 'ringkasan' => "{$fasilitas} {$lokasi} belum ditugaskan",
                'label' => "Sejak {$tanggal}", 'jenis' => null,
                'tautan' => route('tiket-keluhan.index', ['tiket' => $tiket->id]),
            ];
        }

        return [
            'tanggal' => $this->tanggalLokal($hariIni, 'l, j F Y'),
            'bulan' => $this->tanggalLokal($bulanIni, 'F'),
            'periodeYm' => $periodeYm,
            'totalKamar' => $totalKamar,
            'kamarTerisi' => $kamarTerisi,
            'kamarKosong' => $totalKamar - $kamarTerisi,
            'tingkatHunian' => $totalKamar === 0 ? 0 : (int) round($kamarTerisi / $totalKamar * 100),
            'papanKamar' => $papanKamar,
            'nominalTunggakan' => (int) round((float) $tunggakan->sum('nominal')),
            'jumlahTagihanTunggakan' => $tunggakan->count(),
            'jumlahPenghuniMenunggak' => $tunggakan->pluck('kontrak.penghuni_id')->filter()->unique()->count(),
            'totalTagihanBulanIni' => $tagihanBulanIni->sum($nominalPerBaris),
            'sudahMasuk' => $lunas->sum($nominalPerBaris),
            'menungguDicek' => $menunggu->sum($nominalPerBaris),
            'jumlahMenungguDicek' => $menunggu->count(),
            'kamarMenungguDicek' => array_values($kamarMenunggu->all()),
            'tanggalJatuhTempo' => $pengaturan?->tanggal_jatuh_tempo,
            'batasPeringatan' => $batasPeringatan,
            'batasPeringatanDiatur' => $batasPeringatan !== null,
            'jumlahKontrakBerakhir' => $kontrakBerakhir->count(),
            'adaKontrakLewat' => $adaKontrakLewat,
            'jumlahTiket' => $jumlahTiket,
            'rataRataSelesai' => $this->rataRataSelesai(),
            'perluPerhatian' => $perluPerhatian,
        ];
    }

    private function tanggalLokal(CarbonInterface $tanggal, string $format): string
    {
        $tanggal = $tanggal->copy();
        $tanggal->locale('id');

        return $tanggal->translatedFormat($format);
    }

    private function hariLewat(Tagihan $tagihan, CarbonInterface $hariIni): int
    {
        return (int) Kontrak::hariIni($tagihan->jatuh_tempo)->diffInDays($hariIni);
    }

    private function rataRataSelesai(): ?string
    {
        $waktuPerTiket = DB::table('riwayat_status_tiket')
            ->select('tiket_id')
            ->selectRaw('MIN(waktu_perubahan) FILTER (WHERE status_sesudah = ?) AS diajukan', [StatusTiket::Diajukan->value])
            ->selectRaw('MIN(waktu_perubahan) FILTER (WHERE status_sesudah = ?) AS selesai', [StatusTiket::Selesai->value])
            ->whereIn('status_sesudah', [StatusTiket::Diajukan->value, StatusTiket::Selesai->value])
            ->groupBy('tiket_id');

        $detik = DB::table('tiket_keluhan')
            ->joinSub($waktuPerTiket, 'waktu', 'waktu.tiket_id', '=', 'tiket_keluhan.id')
            ->where('tiket_keluhan.status_tiket', StatusTiket::Selesai->value)
            ->selectRaw('AVG(EXTRACT(EPOCH FROM (waktu.selesai - waktu.diajukan))) AS detik')
            ->value('detik');

        return is_numeric($detik) ? Format::durasi(CarbonInterval::seconds((int) $detik)) : null;
    }
}
