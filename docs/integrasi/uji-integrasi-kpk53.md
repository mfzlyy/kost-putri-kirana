# KPK-53: Uji integrasi web dan Odoo

Target TB-02 ([PRD, Bagian 10](../PRD.md#10-kriteria-sukses--penerimaan-rilis)): sekurang-kurangnya 10 transaksi web harus tercatat di Odoo dengan nominal, tanggal, dan status yang sesuai. Satu referensi dihitung satu kali: faktur dan pembayaran F-22 bersama-sama, tagihan vendor F-23 sendiri, dan Kirim Ulang F-25 tidak menambah hitungan. P01 dan P02 menguji F-24 di luar hitungan keuangan. Empat referensi `KPK-UJI-*` dari `odoo:uji-alur` hanya uji API, bukan hasil KPK-53.

## Prasyarat dan backup

- Gunakan salinan basis data lokal khusus uji, bukan basis data operasional. Siapkan web (`APP_ENV=local`, `QUEUE_CONNECTION=database`) dan Odoo 19 (`ODOO_DB=kpk_odoo`) sesuai [panduan Odoo](../setup/odoo.md). Pertahankan zona waktu `Asia/Jakarta`. Jangan gunakan `--paksa` untuk runbook ini.
- Jalankan `docker compose up -d` dan `docker compose -f docker/odoo/docker-compose.yml up -d`. Sebelum memasukkan data uji, cadangkan kedua basis data. Contoh backup web dari akar repo (berkas disalin ke luar repo):

  ```sh
  docker exec kpk-postgres pg_dump -Fc -U kpk -d kost_putri_kirana -f /tmp/backup-kpk53-web.dump
  docker cp kpk-postgres:/tmp/backup-kpk53-web.dump ../backup-kpk53-web.dump
  docker exec kpk-postgres rm /tmp/backup-kpk53-web.dump
  ```

- Cadangkan `kpk_odoo` lewat **Database Manager › Backup** sebagai ZIP (termasuk filestore) atau dengan `pg_dump` di `kpk-odoo-db`, sesuai [panduan backup Odoo](../setup/odoo.md#3-backup-dan-pulihkan-basis-data-odoo). Simpan dump, kredensial, dan bukti mentah di luar repo.
- Jalankan `php artisan odoo:periksa`; lanjutkan hanya jika lulus. Catat versi dengan `docker exec kpk-odoo odoo --version`. Jalankan satu worker saja. Contoh di bawah memakai `php artisan queue:work --stop-when-empty` per tahap; hentikan worker `composer run dev` atau worker lain lebih dulu agar tidak ada yang berjalan bersamaan. Pastikan tidak ada transaksi non-uji dalam antrean sebelum mensimulasikan kegagalan.

## Langkah uji nyata di laptop M

1. Jalankan `php artisan odoo:uji-integrasi --siapkan`. Jika fasilitas belum tertaut, perintah hanya membuat dua fasilitas fiktif dan mencetak nama peralatannya: **UJI KPK-53 P01 Pompa Area Bersama** dan **UJI KPK-53 P02 Kipas Area Bersama**. Buat keduanya dengan nama persis di **Maintenance › Equipments**. Pratinjau dengan `php artisan erp:cocokkan-peralatan`, lalu jalankan `php artisan erp:cocokkan-peralatan --simpan` dan pastikan kedua fasilitas tertaut. Jangan gunakan `--timpa`.
2. Saat Odoo masih menyala, jalankan kembali `php artisan odoo:uji-integrasi --siapkan` lalu `php artisan queue:work --stop-when-empty`. Perintah memeriksa referensi Odoo untuk setiap nomor tiket baru, termasuk T10. T10 dibuat dalam status `dikerjakan`, belum dikirim. Perintah tidak menambahkan ulang skenario yang sudah ada. Transaksi dibuat lewat aksi terima pembayaran dan selesai tiket yang juga dipakai web. Pembayaran menggunakan bukti uji tanpa berkas; tidak ada bukti bayar atau data pribadi asli.
3. Di **Verifikasi Pembayaran** dan **Sinkronisasi ERP**, salin referensi T01–T04. Periksa faktur dan pembayaran di Odoo: T01 tepat waktu, T02 nominal berbeda, T03 kontrak mulai tanggal 16 dan nominal prarata web, T04 tanggal bayar lima hari setelah jatuh tempo. Tanggal faktur semuanya tanggal 1 periode tagihan; catat jatuh tempo dan tanggal bayar secara terpisah.
4. Di **Sinkronisasi ERP**, salin referensi T06–T09 dan P01–P02. Periksa tagihan vendor T06/T07 (vendor berbeda), T08 (Rp0 dan tetap `posted`), T09 (selesai pukul 00.05 WIB, yang tanggal UTC-nya sehari sebelumnya), dan pastikan integrasi tidak mencatat pembayaran tagihan vendor. Periksa permintaan pemeliharaan P01/P02, ID peralatan, tanggal permintaan dan tahap selesai (`done = true`).
5. Setelah antrean normal kosong, hentikan hanya layanan aplikasi Odoo: `docker compose -f docker/odoo/docker-compose.yml stop odoo`. Jalankan `php artisan odoo:uji-integrasi --siapkan --uji-gagal` untuk menerima pembayaran T05 dan menyelesaikan tiket T10 yang sudah disiapkan. Lalu jalankan `php artisan queue:work --stop-when-empty` selagi Odoo berhenti. Pastikan T05 dan T10 menjadi `gagal`; tagihan web T05 tetap `lunas`, tiket T10 tetap `selesai`. Ambil bukti sebelum menyalakan lagi Odoo.
6. Nyalakan Odoo dengan `docker compose -f docker/odoo/docker-compose.yml up -d odoo` dan tunggu `php artisan odoo:periksa` lulus. Jalankan `php artisan odoo:uji-integrasi --siapkan --kirim-ulang` **atau** klik **Kirim Ulang** pada kedua baris gagal di web, jangan keduanya. Periksa status kembali ke `menunggu`. Jalankan `php artisan queue:work --stop-when-empty` dan periksa keduanya menjadi `terkirim` serta masing-masing hanya menghasilkan satu faktur/tagihan di Odoo.
7. Jalankan `php artisan odoo:uji-integrasi --cocokkan` (atau tanpa opsi). Perintah hanya membaca web dan Odoo; laporan ditulis di `storage/app/uji-integrasi/kpk53-<tanggal>.csv` dan `.md`. Salin kedua berkas jika akan menjalankan ulang pada hari yang sama. Bandingkan beberapa baris secara manual di Odoo, termasuk T05, T08, T09, T10, dan satu permintaan pemeliharaan. Hitungan faktur tidak mencakup entri jurnal pembayaran yang memakai referensi yang sama. Perintah juga mensyaratkan tepat satu `account.payment` dengan memo referensi tersebut yang terhubung ke faktur. Jangan ubah label Odoo `paid` / `in_payment` menjadi status web. Jika ada selisih atau duplikasi, catat apa adanya; kode keluar bukan 0.
8. Isi matriks dan ringkasan dari hasil nyata. Untuk pengulangan penuh, mulai dari salinan basis data uji web dan Odoo yang sepasang. Jangan publikasikan screenshot atau CSV tanpa menyamarkan data non-uji yang ikut terlihat.

### Bentrok referensi

Untuk hasil awal M, T06/T07 memakai KLH-0005/0006 yang bentrok, sementara T08–T10 sudah memakai KLH-0007–0009. Biarkan Odoo menyala, lalu:

1. Jalankan `php artisan odoo:uji-integrasi --cocokkan` untuk membaca ulang faktur dan pembayaran T01–T05 tanpa mengirim ulang. Kode keluar masih bisa bukan 0 karena tiket lama bentrok. Salin matriks awal bila ingin menyimpannya.
2. Jalankan `php artisan odoo:uji-integrasi --siapkan --ulang=T06,T07`. Hanya dua tiket pengganti yang dibuat dan diselesaikan lewat alur web. Nomor mengikuti urutan web (KLH-0010/0011 bila belum ada tiket lain); P01/P02 mengikuti tiket pengganti T06/T07. Jangan ulangi perintah ini setelah berhasil, karena setiap pemanggilan membuat tiket pengganti baru.
3. Jalankan `php artisan queue:work --stop-when-empty`, lalu `php artisan odoo:uji-integrasi --cocokkan`. Matriks memakai tiket terbaru serta mencantumkan referensi yang diganti, misalnya `menggantikan KPK-TKT-0005-B`. T01–T05 dan T08–T10 tidak dibuat ulang.

Jika `--siapkan --ulang` menampilkan `BENTROK`, salah satu referensi berikutnya sudah ada di Odoo dan tidak ada tiket pengganti yang dibuat. Catat referensinya. Jangan klik **Kirim Ulang** pada baris lama, mengedit referensi, atau menghapus dokumen Odoo yang sudah `posted`. Baris lama tetap utuh, termasuk yang berstatus `gagal`.

Jika nomor berikutnya masih bentrok atau seluruh uji perlu diulang dari awal, gunakan salinan uji terisolasi dari backup web dan Odoo yang sepasang sebelum skenario dibuat, atau siapkan kedua basis data uji baru bersama. Jangan pulihkan web saja terhadap Odoo lama dan jangan menimpa instance yang sedang digunakan.

## Matriks IV.4.3

| No | Fitur | Skenario | Referensi web (ID + `referensi_unik`) | Model Odoo + ID | Nominal diharapkan | Nominal aktual | Tanggal diharapkan | Tanggal aktual | Status diharapkan | Status aktual | Jumlah record di Odoo | Hasil (Cocok/Tidak cocok) | Bukti (screenshot/CSV) |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| T01 | F-22 | Bayar penuh tepat waktu | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp1.400.000 | [BELUM DICEK DI INSTANCE] | Periode; jatuh tempo; bayar tepat waktu | [BELUM DICEK DI INSTANCE] | posted; paid atau in_payment | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T02 | F-22 | Bayar penuh, nominal berbeda | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp1.650.000 | [BELUM DICEK DI INSTANCE] | Periode; jatuh tempo; bayar tepat waktu | [BELUM DICEK DI INSTANCE] | posted; paid atau in_payment | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T03 | F-22 | Bayar tagihan prarata | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Prarata tarif Rp1.500.000 | [BELUM DICEK DI INSTANCE] | Periode; jatuh tempo dan bayar pada tanggal 16 | [BELUM DICEK DI INSTANCE] | posted; paid atau in_payment | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T04 | F-22 | Bayar terlambat | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp1.450.000 | [BELUM DICEK DI INSTANCE] | Periode; jatuh tempo; bayar 5 hari setelah jatuh tempo | [BELUM DICEK DI INSTANCE] | posted; paid atau in_payment | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T05 | F-22 + F-25 | Pembayaran gagal lalu Kirim Ulang | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp1.550.000 | [BELUM DICEK DI INSTANCE] | Periode; jatuh tempo; bayar tepat waktu | [BELUM DICEK DI INSTANCE] | posted; paid atau in_payment; web tetap lunas | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T06 | F-23 | Biaya vendor A | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp150.000 | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB | [BELUM DICEK DI INSTANCE] | posted; vendor A | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T07 | F-23 | Biaya berbeda, vendor B | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp275.000 | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB | [BELUM DICEK DI INSTANCE] | posted; vendor B | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T08 | F-23 | Biaya nol | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp0 | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB | [BELUM DICEK DI INSTANCE] | posted | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T09 | F-23 | Selesai pukul 00.05 WIB | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp95.000 | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB, berbeda dengan UTC | [BELUM DICEK DI INSTANCE] | posted | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| T10 | F-23 + F-25 | Biaya gagal lalu Kirim Ulang | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Rp125.000 | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB | [BELUM DICEK DI INSTANCE] | posted; tiket tetap selesai | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| P01 | F-24 | Perawatan dari T06 | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Tidak berlaku | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB | [BELUM DICEK DI INSTANCE] | done = true; peralatan P01 | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |
| P02 | F-24 | Perawatan dari T07 | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | Tidak berlaku | [BELUM DICEK DI INSTANCE] | Tanggal selesai WIB | [BELUM DICEK DI INSTANCE] | done = true; peralatan P02 | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] | [BELUM DICEK DI INSTANCE] |

### Ringkasan uji nyata

| Ukuran | Hasil |
|---|---|
| Total transaksi keuangan cocok (X/10) | [BELUM DICEK DI INSTANCE] |
| Pemeliharaan cocok (X/2, di luar total keuangan) | [BELUM DICEK DI INSTANCE] |
| Tanggal uji | [BELUM DICEK DI INSTANCE] |
| SHA commit (`git rev-parse --short HEAD`) | [BELUM DICEK DI INSTANCE] |
| Versi Odoo | [BELUM DICEK DI INSTANCE] |
| Penyimpangan dan tindak lanjut | [BELUM DICEK DI INSTANCE] |

### Bukti yang diambil M

- `kpk53-web-verifikasi.png`: Verifikasi Pembayaran, termasuk status T05 saat Odoo gagal.
- `kpk53-erp-gagal.png`, `kpk53-erp-menunggu.png`, dan `kpk53-erp-terkirim.png`: halaman Sinkronisasi ERP saat gagal, setelah Kirim Ulang, dan setelah worker selesai, dengan referensi T05/T10.
- `kpk53-odoo-faktur-pembayaran.png`, `kpk53-odoo-tagihan.png`, dan `kpk53-odoo-pemeliharaan.png`: catatan Odoo dengan referensi, tanggal, nominal/status atau peralatan/tahap terlihat.
- Berkas CSV/Markdown dari langkah 7. Simpan hasil di luar repo; screenshot hanya boleh masuk ke `docs/integrasi/bukti-kpk53/` jika sudah disamarkan.
