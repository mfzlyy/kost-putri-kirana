# Odoo Community 19 di Docker

Panduan memasang dan merawat Odoo untuk integrasi ERP Web Pengelolaan Kost Putri Kirana (F-22 s.d. F-28, KPK-49).

## 1. Ringkasan

| Item | Nilai |
|---|---|
| Proyek compose | `kpk-odoo` (terpisah dari proyek web) |
| Berkas compose | `docker/odoo/docker-compose.yml` |
| Container aplikasi | `kpk-odoo` (image `odoo:19.0`), port host `8069` |
| Container basis data | `kpk-odoo-db` (image `postgres:17`), tidak dibuka ke host |
| Volume | `kpk_odoo_pgdata` (data PostgreSQL), `kpk_odoo_data` (filestore dan sesi Odoo) |
| Konfigurasi | `docker/odoo/config/odoo.conf` (rahasia, tidak di-commit; contoh: `odoo.conf.example`) |
| Rahasia basis data | `docker/odoo/.env` (tidak di-commit; contoh: `.env.example`) |
| Modul tambahan | `docker/odoo/addons/` (kosong; dipasang ke `/mnt/extra-addons`) |
| Basis data Odoo | `kpk_odoo` (dibuat manual, lihat bagian 4) |

PostgreSQL web (`kpk-postgres`, port 5433) tidak berhubungan dengan Odoo dan tidak boleh diubah.

**Mengapa `odoo:19.0`, bukan `latest`?** Tag `latest` sekarang mengarah ke Odoo 20. Proyek ini dirancang untuk Odoo 19 dan JSON-2 API-nya, jadi image dikunci ke `odoo:19.0`. Jangan memakai `latest` atau `odoo:20`.

Konfigurasi koneksi basis data (`HOST`, `USER`, `PASSWORD`) diberikan lewat environment container, bukan lewat `odoo.conf`.

## 2. Perintah harian

Jalankan dari folder proyek (`kost-putri-kirana`):

```powershell
# menyalakan
docker compose -f docker/odoo/docker-compose.yml up -d

# mematikan (data tetap ada di volume)
docker compose -f docker/odoo/docker-compose.yml stop

# melihat log
docker compose -f docker/odoo/docker-compose.yml logs -f odoo

# status
docker compose -f docker/odoo/docker-compose.yml ps
```

Cek cepat: `http://localhost:8069/web/health` harus menjawab `{"status": "pass"}`. Versi: `docker exec kpk-odoo odoo --version`.

Perintah `docker compose ... down -v` menghapus volume dan seluruh data Odoo. Jangan dipakai kecuali memang ingin mengulang dari nol.

## 3. Backup dan pulihkan basis data Odoo

**Backup utama (termasuk filestore):** buka `http://localhost:8069/web/database/manager`, pilih basis data `kpk_odoo`, klik **Backup**, pilih format **zip**. Master password ada di baris `admin_passwd` pada `docker/odoo/config/odoo.conf`.

**Pulihkan:** halaman yang sama, tombol **Restore** dengan berkas zip tersebut.

**Alternatif (hanya basis data, tanpa filestore)** memakai `pg_dump` di dalam `kpk-odoo-db`. Jangan memakai pengalihan `>` di PowerShell karena merusak encoding berkas; simpan dulu di dalam container, lalu salin:

```powershell
docker exec kpk-odoo-db pg_dump -U odoo -d kpk_odoo -f /tmp/kpk_odoo.sql
docker cp kpk-odoo-db:/tmp/kpk_odoo.sql ..\backup_kpk_odoo.sql
docker exec kpk-odoo-db rm /tmp/kpk_odoo.sql
```

## 4. Langkah manual setelah instalasi

Langkah ini dikerjakan sendiri karena memakai password dan API key yang tidak boleh lewat chat.

1. Buka http://localhost:8069/web/database/manager, lalu isi:
   - Master Password: dari `docker/odoo/config/odoo.conf` (baris `admin_passwd`)
   - Database Name: `kpk_odoo`
   - Email: `admin@kostputrikirana.test`
   - Password: buat sendiri, minimal 12 karakter
   - Language: English (US)
   - Country: Indonesia
   - Demo data: tidak dicentang

   Klik **Create**.
2. Login sebagai admin. Buka **Apps**, lalu pasang: **Invoicing**, **Purchase**, **Maintenance**, **Contacts**.
3. Buka **Settings > Companies >** perusahaan utama:
   - Nama: `Kost Putri Kirana`
   - Negara: Indonesia
   - Mata uang: IDR

   Pastikan lokalisasi Indonesia (`l10n_id`) ikut terpasang.
4. Buat pengguna integrasi di **Settings > Users > New**:
   - Name: `Integrasi Web KPK`
   - Email/Login: `integrasi@kostputrikirana.test`
   - Tipe: Internal User
   - Hak akses:
     - Accounting/Invoicing: Invoicing
     - Purchase: User
     - Contact: Creation
     - Maintenance: Equipment Manager
   - Tidak diberi hak Administration/Settings.
   - Timezone: `Asia/Jakarta`
   - Simpan, lalu pilih **Actions > Change Password** dan buat password sementara.
5. Buka jendela privat browser. Login sebagai `integrasi@kostputrikirana.test`, lalu buka menu profil kanan atas > **My Preferences** > tab **Security** > **Add API Key**.
   - Description: `Web Kost Putri Kirana`
   - Duration: 3 bulan (pilihan terlama)
   - Konfirmasi dengan password pengguna integrasi.
   - Salin API key yang muncul. Key hanya tampil sekali.
6. Tempel key ke `.env` proyek Laravel: `ODOO_API_KEY=<key>`. Isi juga `ODOO_API_KEY_EXPIRES_AT=<tanggal kedaluwarsa, format YYYY-MM-DD>`. Jangan kirim key ke chat atau commit.
7. Uji koneksi dari PowerShell di folder proyek:

   ```powershell
   $key = (Select-String -Path .env -Pattern '^ODOO_API_KEY=(.+)$').Matches[0].Groups[1].Value
   Invoke-RestMethod -Method Post -Uri "http://localhost:8069/json/2/res.users/context_get" `
     -Headers @{ Authorization = "bearer $key"; "X-Odoo-Database" = "kpk_odoo" } `
     -ContentType "application/json" -Body "{}"
   ```

   Bila berhasil, keluar data `lang`, `tz` (`Asia/Jakarta`), dan `uid` milik pengguna integrasi. Bila muncul `401` atau `Invalid apikey`, ulangi langkah 5 dan 6.

## 5. Catatan keamanan

- Master password, password basis data (`docker/odoo/.env`), dan API key tidak di-commit dan tidak dikirim lewat chat. `.gitignore` sudah mengecualikan `docker/odoo/.env` dan `docker/odoo/config/odoo.conf`.
- API key berlaku maksimal 3 bulan. Catat tanggal kedaluwarsanya di `ODOO_API_KEY_EXPIRES_AT` dan buat ulang key sebelum tanggal itu.
- API key hanya disimpan di `.env`; tidak boleh dikirim ke browser, ditulis ke log, atau disimpan di basis data (NFR-03).
- `list_db = True` di `odoo.conf` diperlukan untuk membuat basis data lewat browser. Matikan (`list_db = False`) saat deployment, dan pasang `proxy_mode = True` bila Odoo berada di belakang reverse proxy.
- Pengguna integrasi sengaja tidak diberi hak Administration/Settings (hak minimum).

## 6. Konfigurasi modul F-26 sampai F-28

**Pemeriksaan awal [BELUM DICEK DI INSTANCE].** Jalankan `docker compose -f docker/odoo/docker-compose.yml ps` dan pastikan `kpk-odoo` serta `kpk-odoo-db` berstatus `healthy`. Jalankan `php artisan odoo:periksa` (hanya membaca) dan catat grup pengguna integrasi, tanpa mencatat API key atau password. Bila ada `GAGAL` atau masa berlaku API key tersisa kurang dari 14 hari, berhenti dan laporkan; jangan membuat key baru untuk verifikasi ini. Bila Odoo tidak berjalan atau API key belum diisi, gunakan panduan dan checklist ini tanpa menjalankan langkah di instance.

### 6.1 Keuangan dan Akuntansi (F-26)

Integrasi memakai perusahaan **Kost Putri Kirana**, mata uang **IDR**, dan lokalisasi Indonesia (`l10n_id`). Jurnal yang dipakai adalah **Customer Invoices** (`sale`), **Purchases** (`purchase`), dan **Bank**. Pajak bawaan penjualan dan pembelian perusahaan tetap 12%; integrasi mengosongkan `tax_ids` pada setiap baris faktur pelanggan dan tagihan vendor. Jangan mengubah pajak bawaan, jurnal, atau chart of accounts.

#### Laporan keuangan bulanan [BELUM DICEK DI INSTANCE]

1. Buka **Invoicing › Reporting › Invoice Analysis**. Pada verifikasi sebelumnya dengan pengguna integrasi, **Invoice Analysis** muncul di bawah **Management**.
2. Filter faktur berstatus **Posted**. Jika filter itu berlabel **Invoiced**, gunakan filter tersebut; keduanya memilih status `posted` pada laporan. Lepaskan filter **Customers** atau **Vendors** bila aktif agar kedua jenis faktur tampil, lalu pilih bulan laporan pada **Invoice Date**.
3. Pilih tampilan pivot. Kelompokkan baris menurut **Type** dan pilih ukuran **Total**. Untuk transaksi integrasi, ukuran tanpa pajak (**Untaxed Total** atau **Untaxed Amount**) sama dengan **Total** karena pajak per baris dikosongkan.
4. Baca **Customer Invoice** sebagai pemasukan dan **Vendor Bill** sebagai pengeluaran. Pivot Odoo 19 menampilkan **Vendor Bill** dengan tanda minus; baca besarnya sebagai pengeluaran positif. Hitung selisih = pemasukan − pengeluaran.
5. Bila perlu, klik tombol unduh pada pivot untuk mengekspor ke Excel.
6. Simpan filter dan pengelompokan lewat **Favorites** dengan nama **Laporan bulanan KPK**, lalu tandai sebagai **Shared**. Saat memakai ulang favorit, pastikan **Invoice Date** menunjuk ke bulan yang ingin dilaporkan.

**Verifikasi [BELUM DICEK DI INSTANCE].** Ulangi panduan untuk data uji November 2026 (`KPK-UJI-`). Bandingkan dengan [angka acuan ISU-10](../integrasi/dokumen-teknis-integrasi.md#5-keputusan-isu-10-laporan-keuangan): pemasukan Rp1.400.000, pengeluaran Rp150.000, selisih Rp1.250.000. Catat nama menu persis seperti yang terlihat dengan hak **Invoicing**. Bila angka berbeda, jangan ubah data; catat angka yang terbaca dan dugaan penyebabnya, lalu laporkan.

**Akses laporan (ISU-04 dan ISU-05 tetap Terbuka).** [ASUMSI] Sampai pemilik memutuskan, laporan dibuka oleh pemilik dengan akun Odoo sendiri. Pengelola tidak diberi akun Odoo sampai ISU-05 diputuskan. Jangan gunakan pengguna integrasi untuk membuka laporan secara manual.

**Panduan akun pemilik [BELUM DICEK DI INSTANCE].** Setelah akses disetujui, admin membuka **Settings › Users › New**, mengisi nama **Pemilik KPK** dan email/login milik pemilik, memilih **Internal User** serta **Accounting/Invoicing: Invoicing**, tanpa hak **Administration**, lalu menyimpan. Jangan membuat akun pemilik atau pengelola saat menjalankan checklist ini.

#### Waktu menyusun laporan bulanan (TB-05)

Isi saat pengukuran pada Sprint 4. Nilai awal: **1 jam**; target: **paling lama 30 menit**.

| Tanggal | Periode | Durasi (menit) | Pelaksana |
|---|---|---|---|
| | | | |

### 6.2 Pengadaan dan Hutang Vendor (F-27)

Pastikan aplikasi **Purchase** dan **Contacts** terpasang (bagian 4 langkah 2). Integrasi membuat partner vendor otomatis dengan ref `VDR-{id}` dan nama vendor dari web. Jangan membuat partner manual dengan ref `VDR-`.

[ASUMSI] Untuk F-27 butir 1, riwayat pekerjaan dan biaya vendor dibaca dari daftar **Vendor Bills** per partner (`account.move`, tipe `in_invoice`), bukan dari purchase order di **Purchase**. Perbaikan dipesan lewat tiket web, bukan lewat pengadaan di Odoo.

1. Buka **Contacts › vendor**, lalu klik smart button **Vendor Bills**. Alternatifnya, buka **Invoicing › Vendors › Bills** dan filter menurut **Vendor**.
2. Untuk melihat hutang vendor, gunakan filter **Posted** dan **Payment Status: Not Paid**. Integrasi tidak membayar tagihan vendor. Saat pembayaran dilakukan, operator ERP mencatatnya manual di Odoo dengan **Register Payment**.
3. Setiap baris tagihan memuat uraian `Perbaikan {jenis_kerusakan} - {lokasi}`. Gunakan nomor pada ref tagihan `KPK-TKT-{nomor}-B` untuk mencari tiket di halaman **Keluhan** di web (misalnya `KPK-TKT-0001-B` untuk `KLH-0001`).

**Verifikasi [BELUM DICEK DI INSTANCE].** Partner `VDR-9001` harus menampilkan tagihan uji `KPK-UJI-TKT-0001-B` (Rp150.000) dan `KPK-UJI-TKT-0002-B` (Rp0).

### 6.3 Aset dan Pemeliharaan (F-28)

**Konfigurasi dan verifikasi [BELUM DICEK DI INSTANCE].** Gunakan [checklist DEP-P01](checklist-dep-p01.md). Jalankan langkah yang mengubah data hanya di Odoo lokal sendiri setelah pemeriksaan awal lulus, `APP_ENV=local`, dan basis data Odoo (bagian 3) serta web sudah dicadangkan.

1. Buka **Maintenance › Configuration › Equipment Categories**. Buat kategori **Fasilitas Kamar** dan **Fasilitas Area Bersama** bila belum ada.
2. Gunakan **Maintenance Team** bawaan **Internal Maintenance**, yang sudah dipakai F-24.
3. Jalankan `php artisan erp:cocokkan-peralatan` untuk melihat kolom **nama yang dicari di Odoo**. Buka **Maintenance › Equipments › New** untuk setiap fasilitas yang belum memiliki peralatan. Isi **Equipment Name** persis seperti kolom tersebut, lalu pilih **Category** sesuai checklist dan **Maintenance Team**. Kolom lain boleh kosong. Jangan menghapus peralatan uji `KPK-UJI AC Kamar 03`.
4. Jalankan lagi `php artisan erp:cocokkan-peralatan` sebagai pratinjau. Bila semua baris `cocok`, jalankan `php artisan erp:cocokkan-peralatan --simpan`. Pada pengulangan, biarkan baris `sudah tertaut` yang sudah sesuai; simpan hanya setelah baris yang belum tertaut semuanya `cocok`. Jangan memakai `--timpa` kecuali baris `berbeda` sudah diperiksa manual.
5. Jalankan pratinjau sekali lagi untuk memastikan setiap baris `sudah tertaut` ke peralatan yang benar. Centang checklist hanya setelah peralatan dibuat dan tautannya diverifikasi.
6. Untuk melihat riwayat perawatan, buka peralatannya, lalu klik smart button **Maintenance**. Status pemeliharaan terlihat pada tahap (**Stage**) permintaan. Menautkan fasilitas setelah tiket selesai tidak membuat permintaan perawatan baru untuk tiket itu.

Penyusutan aset tidak termasuk karena hanya tersedia di Odoo Enterprise (PRD F-28 butir 1).
