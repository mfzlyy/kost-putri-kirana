# Runbook deploy produksi UAT di box Prized

Panduan ini dijalankan sendiri oleh pemilik box, berurutan. Semua perintah dari akar repo
(`~/kost-putri-kirana`). Singkatan yang dipakai di bawah:

```bash
DC="docker compose -f deploy/compose.prod.yml --env-file deploy/.env"
```

## 1. Peringatan data (baca dulu)

Volume `kpk_prod_pgdata`, `kpk_prod_odoo_pgdata`, `kpk_prod_odoo_data`, dan `kpk_prod_storage` berisi basis data
web, basis data dan filestore Odoo, serta bukti bayar penghuni. Jangan pernah menjalankan:

- `docker compose ... down -v` atau `docker volume rm kpk_prod_*`
- `php artisan migrate:fresh`, `php artisan db:wipe`, atau `php artisan db:seed` setelah inisialisasi
- `php artisan odoo:uji-integrasi` dan `php artisan odoo:uji-alur` (hanya untuk local; membuat data uji di Odoo)

`$DC down` (tanpa `-v`) aman: container dihapus, volume tetap. Lingkungan dev (`docker-compose.yml` dan
`docker/odoo/docker-compose.yml`) terpisah dan tidak dipakai di box ini.

## 2. Prasyarat

- Ubuntu dengan Docker Engine dan plugin Compose (`docker compose version`), 2 CPU, RAM 3,8 GB, disk 47 GB.
- Pengguna box masuk grup `docker` (`groups` memuat `docker`) agar skrip dan cron jalan tanpa `sudo`.
- `git` dan `openssl` terpasang. Tidak perlu membuka port masuk; akses publik lewat Cloudflare Tunnel.
- Akses ke repo `mfzlyy/kost-putri-kirana`.

## 3. Swap 2 GB

Total `mem_limit` layanan sekitar 3 GB (Odoo 1 GB, dua PostgreSQL masing-masing 512 MB, app 384 MB,
queue 256 MB, scheduler 192 MB, nginx 64 MB, cloudflared 64 MB). Swap menahan lonjakan build dan Odoo.

```bash
sudo fallocate -l 2G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
echo 'vm.swappiness=10' | sudo tee /etc/sysctl.d/99-kpk-swap.conf
sudo sysctl -p /etc/sysctl.d/99-kpk-swap.conf
free -h
```

Lewati `fallocate` sampai `tee -a /etc/fstab` bila `swapon --show` sudah menampilkan swap 2 GB.

## 4. Clone

```bash
git clone https://github.com/mfzlyy/kost-putri-kirana.git ~/kost-putri-kirana
cd ~/kost-putri-kirana
```

## 5. Rahasia

```bash
deploy/buat-rahasia.sh
```

Skrip membuat `deploy/.env` (dari `deploy/.env.production.example`, chmod 600) dan `deploy/odoo/odoo.conf`,
mengisi `DB_PASSWORD`, `ODOO_DB_PASSWORD`, `admin_passwd` Odoo, dan password seed dengan `openssl rand`,
lalu membangun image aplikasi dan mengisi `APP_KEY` dengan `php artisan key:generate --show`. Berkas yang
sudah ada tidak pernah ditimpa, dan isi rahasia tidak dicetak.

Lalu sunting `deploy/.env` (misalnya `nano deploy/.env`):

- `SEED_PEMILIK_EMAIL`, `SEED_PEMILIK_NAMA`, `SEED_PENGELOLA_EMAIL`, `SEED_PENGELOLA_NAMA`.
- `TUNNEL_ALLOWED_MAIL`: email penguji UAT (disarankan, lihat bagian 9).
- `APP_URL` diisi otomatis di bagian 9.

Password akun pemilik dan pengelola ada di `SEED_PEMILIK_PASSWORD` dan `SEED_PENGELOLA_PASSWORD`; baca langsung
di box (`grep ^SEED_ deploy/.env`) dan simpan di pengelola password. Jangan kirim lewat chat.

## 6. Build dan inisialisasi pertama

```bash
$DC build
deploy/init-sekali.sh
```

`init-sekali.sh` menolak berjalan bila tabel `users` sudah berisi baris atau basis data `kpk_odoo` sudah ada.
Ia menjalankan `migrate --force` dan `db:seed --force` (akun pemilik dan pengelola saja; data contoh hanya
untuk local), lalu membuat basis data Odoo `kpk_odoo` lewat CLI dengan modul `account` (Invoicing), `purchase`,
`maintenance`, `contacts`, dan `l10n_id`, tanpa data demo. Pembuatan basis data dari browser dimatikan
(`list_db = False`).

Cek: `$DC ps` menampilkan semua layanan `healthy` atau `running`.

## 7. Odoo: perusahaan, pengguna integrasi, API key

Port Odoo di host tetap terikat ke `127.0.0.1:8069`. Untuk setup awal atau saat hostname Odoo belum
dipublikasikan lewat named tunnel (bagian 9), buka terowongan SSH dari laptop:

```bash
ssh -L 8069:127.0.0.1:8069 <pengguna>@<box>
```

lalu buka `http://localhost:8069` dan login sebagai `admin` / `admin` (pengguna awal Odoo). Segera ganti
password admin di **My Preferences > Security**.

1. **Settings > Companies**: nama `Kost Putri Kirana`, negara Indonesia, mata uang IDR. Jangan ubah pajak
   bawaan, jurnal, atau chart of accounts ([docs/setup/odoo.md](../setup/odoo.md) bagian 6).
2. Buat pengguna integrasi sesuai [docs/setup/odoo.md](../setup/odoo.md) bagian 4 langkah 4 (Invoicing,
   Purchase: User, Contact: Creation, Maintenance: Equipment Manager, tanpa Administration).
3. Login sebagai pengguna integrasi (jendela privat), **My Preferences > Security > Add API Key**, durasi
   paling lama 3 bulan. Key ini khusus produksi; jangan memakai ulang key dev.
4. Tulis ke `deploy/.env`: `ODOO_API_KEY=<key>` dan `ODOO_API_KEY_EXPIRES_AT=YYYY-MM-DD`. Lalu:

   ```bash
   $DC up -d --force-recreate --no-deps app queue scheduler
   $DC exec app php artisan odoo:periksa
   ```

5. Bila fasilitas web sudah ada dan peralatan sudah dibuat di Odoo, tautkan:
   `$DC exec app php artisan erp:cocokkan-peralatan` (pratinjau), lalu tambah `--simpan` bila hasilnya benar.

Catat tanggal kedaluwarsa API key; buat key baru sebelum tanggal itu dan ulangi langkah 4.

## 8. Antrean dan scheduler

Layanan `queue` menjalankan tepat satu worker:
`queue:work --sleep=3 --max-time=3600 --timeout=320`.

- Satu pengiriman sinkronisasi ERP terburuk: 10 panggilan Odoo x 30 detik = 300 detik.
- `--timeout=320` memberi 20 detik di atas itu, dan tetap di bawah umur kunci sinkronisasi (330 detik) sehingga
  tidak ada dua proses yang mengirim baris yang sama.
- `DB_QUEUE_RETRY_AFTER=360` di `deploy/.env` (dev memakai 300). Laravel mensyaratkan `retry_after` lebih
  besar dari `--timeout`; dengan 300 worker bisa membunuh job yang masih sah. Jangan turunkan di bawah 330.
- Job memakai `#[Tries(1)]`: job yang mati karena timeout ditandai `gagal` dan dapat dikirim ulang dari web (F-25).
- Worker berhenti sendiri setiap jam (`--max-time`) dan setelah `queue:restart`, lalu dimulai lagi oleh
  `restart: unless-stopped`. `stop_grace_period` 330 detik memberi job berjalan waktu selesai saat restart.

Layanan `scheduler` menjalankan `schedule:work`; satu-satunya jadwal adalah `kontrak:akhiri-kedaluwarsa`
setiap hari 00:10 Asia/Jakarta.

## 9. Tunnel dan URL

Bawaan memakai Cloudflare Quick Tunnel (`COMPOSE_PROFILES=quick`). Bila `TUNNEL_ALLOWED_MAIL` diisi,
cloudflared dijalankan dengan `--allowed-mail` untuk email itu.

```bash
deploy/perbarui-url.sh
```

Skrip mengambil URL `https://*.trycloudflare.com` terbaru dari log cloudflared, menulis `APP_URL`, membuat ulang
`app`, `queue`, `scheduler`, dan menjalankan `php artisan optimize`. URL Quick Tunnel berganti setiap container
cloudflared dibuat ulang atau box reboot; jalankan skrip ini lagi setiap kali itu terjadi.

Named tunnel (domain sendiri, URL tetap): buat tunnel di Cloudflare Zero Trust dengan hostname publik ke
`http://web:80`, isi `TUNNEL_TOKEN` dan `COMPOSE_PROFILES=named` di `deploy/.env`, set `APP_URL` ke domain
tersebut, lalu `$DC up -d --remove-orphans` dan `$DC exec app php artisan optimize`. `perbarui-url.sh` tidak
dipakai untuk named tunnel.

### Publikasikan Odoo lewat named tunnel

Untuk box yang sudah menjalankan named tunnel, jalankan:

```bash
cd ~/kost-putri-kirana
git pull --ff-only
nano deploy/odoo/odoo.conf
```

Di bagian `[options]`, ubah atau tambahkan `proxy_mode = True` dan pertahankan `list_db = False`.
Jangan timpa berkas konfigurasi dari contoh karena berkas di box berisi rahasia. Simpan, lalu buat ulang
kedua layanan tanpa membuat ulang dependensinya:

```bash
docker compose -f deploy/compose.prod.yml --env-file deploy/.env up -d --no-deps --force-recreate odoo cloudflared-named
```

Di Cloudflare Zero Trust, buat aplikasi **Access** untuk `odoo.kostputrikirana.my.id` dan izinkan hanya
pengguna yang berhak **sebelum** menambahkan rute hostname tersebut ke `http://odoo:8069` pada named tunnel
yang sama. Quick Tunnel tetap hanya meneruskan aplikasi web. Tidak perlu membuka port 8069 pada box.

Masuk ke Odoo sebagai admin, aktifkan mode pengembang, lalu buka **Settings > Technical > System Parameters**.
Atur parameter berikut agar tautan Odoo tetap memakai HTTPS dan pembuat PDF mengambil aset langsung dari Odoo
tanpa melewati Cloudflare Access:

| Parameter | Nilai |
| --- | --- |
| `web.base.url` | `https://odoo.kostputrikirana.my.id` |
| `web.base.url.freeze` | `True` |
| `report.url` | `http://localhost:8069` |

Unduh satu laporan PDF yang sudah ada dan periksa tata letaknya.

## 10. Backup harian

```bash
deploy/backup.sh
ls deploy/backup/
```

Satu set di `deploy/backup/YYYY-MM-DD_HHMM/` berisi empat berkas dari waktu yang sama: `web.dump`, `odoo.dump`,
`odoo-filestore.tar.gz`, `storage-private.tar.gz`. Set yang gagal di tengah dihapus; set lebih tua dari 7 hari
dihapus. Pasang cron 02:00 Asia/Jakarta (`crontab -e`):

```cron
CRON_TZ=Asia/Jakarta
0 2 * * * cd $HOME/kost-putri-kirana && deploy/backup.sh >> deploy/backup/backup.log 2>&1
```

Cek tiap pagi: baris terakhir `deploy/backup/backup.log` harus `OK backup ...`. Salin set backup ke luar box
secara berkala (box tunggal bukan backup).

## 11. Checklist verifikasi

- [ ] `$DC ps`: db, app, web, odoo-db, odoo `healthy`; queue, scheduler, cloudflared `running`.
- [ ] `curl -fsS http://127.0.0.1:8080/up` dan `curl -fsS http://127.0.0.1:8069/web/health` di box.
- [ ] URL tunnel terbuka lewat HTTPS, halaman login tampil, aset CSS/JS termuat, tanpa peringatan mixed content.
- [ ] Jika hostname Odoo dipublikasikan, `https://odoo.kostputrikirana.my.id` meminta autentikasi Cloudflare
  Access dan hanya pengguna yang diizinkan dapat mencapai halaman login Odoo.
- [ ] Login pemilik dan pengelola berhasil; logout dan login lagi (cookie aman).
- [ ] Unggah bukti bayar JPG/PDF di bawah 5 MB berhasil; berkas di atas 5 MB ditolak dengan pesan validasi.
- [ ] Bukti bayar hanya terbuka untuk pengguna yang berhak (bukan URL publik).
- [ ] `$DC exec app php artisan odoo:periksa` berhasil; satu sinkronisasi nyata berstatus `terkirim`.
- [ ] `$DC exec app php artisan schedule:list` menampilkan `kontrak:akhiri-kedaluwarsa` 00:10.
- [ ] `deploy/backup.sh` menghasilkan empat berkas; cron terpasang.
- [ ] `deploy/cek-data-uji.sh` semua 0.
- [ ] `free -h`, `swapon --show`, dan `docker stats --no-stream` tercatat untuk laporan.
- [ ] Port 5432/8069/8080 tidak terbuka ke luar: `ss -tlnp` menunjukkan 8080 dan 8069 hanya di `127.0.0.1`.

## 12. Redeploy

```bash
deploy/deploy.sh
```

Menjalankan `git pull --ff-only`, build, `up -d`, `migrate --force`, `optimize`, dan `queue:restart`. Tidak
menjalankan seeder atau perintah destruktif. Sebelum redeploy yang membawa migrasi, jalankan `deploy/backup.sh`.

## 13. Pemulihan

```bash
deploy/pulihkan.sh deploy/backup/YYYY-MM-DD_HHMM
```

Skrip meminta mengetik `PULIHKAN`, lalu mengganti basis data web, basis data Odoo, filestore, dan
`storage/app/private` dari SATU set backup sehingga pasangan web dan Odoo tetap konsisten. Jangan
memulihkan web dan Odoo dari waktu yang berbeda. Setelah itu jalankan `deploy/perbarui-url.sh` bila memakai
Quick Tunnel.

## 14. Reset sebelum dipakai sungguhan

Jalankan **sekali setelah uji ulang selesai**, sebelum memasukkan data sungguhan. Pastikan tidak ada yang sedang
menggunakan web atau Odoo. Ambil versi terbaru repo, lalu jalankan dari terminal di akar repo:

```bash
deploy/reset-data.sh
```

Skrip menjeda web dan antrean, menjalankan `deploy/backup.sh`, lalu meminta konfirmasi `RESET`. Jika backup gagal
atau konfirmasi tidak cocok, data tidak dihapus. Reset mengosongkan kamar, penghuni, kontrak, tagihan, pembayaran
beserta bukti bayar, keluhan, dan antrean ERP. Akun pemilik, pengelola, dan vendor non-uji serta pengaturan web
tetap ada. Di Odoo, hanya faktur, pembayaran, permintaan perawatan, dan partner berpenanda integrasi web yang
dihapus. Perusahaan, jurnal Cash, pengguna integrasi, API key, dan peralatan tetap ada.

Periksa hitungan sisa data operasional dan hasil `deploy/cek-data-uji.sh`. Jika ada data uji langsung di Odoo
(`KPK-UJI-*`) atau peralatan uji yang masih terlapor, jangan pakai data itu untuk produksi; laporkan untuk diperiksa.
Jika reset gagal setelah konfirmasi, jangan buka akses atau lanjut memasukkan data: periksa galat, atau gunakan
`deploy/pulihkan.sh` dengan **satu set backup** yang baru dicetak skrip.

## 15. Pindah ke Azure

Ikuti [runbook migrasi Azure](runbook-azure.md) untuk memindahkan data dan domain yang sama, termasuk langkah cutover dan rollback.

## 16. Pemecahan masalah

- **OOM / container restart terus**: `docker stats --no-stream`, `dmesg -T | grep -i oom`, `$DC ps`. Pastikan swap
  aktif. Naikkan `mem_limit` layanan yang terbunuh sedikit demi sedikit; jangan menambah worker antrean.
- **URL tunnel berubah / halaman 404 Cloudflare**: jalankan `deploy/perbarui-url.sh`.
- **Sinkronisasi `gagal`**: `$DC logs --tail=200 queue`, `$DC exec app php artisan odoo:periksa`. Penyebab umum:
  API key kedaluwarsa (`ODOO_API_KEY_EXPIRES_AT`), Odoo belum `healthy`, atau timeout. Setelah penyebab
  diperbaiki, kirim ulang dari web; baris `menunggu` yang tertinggal: `$DC exec app php artisan erp:kirim-tertunda`.
- **Quick Tunnel 429 Too Many Requests**: Cloudflare membatasi pembuatan Quick Tunnel. Tunggu beberapa menit
  sebelum `$DC up -d cloudflared` lagi, jangan restart berulang; untuk pemakaian rutin pindah ke named tunnel.
- **Perubahan `deploy/.env` tidak terbaca**: `$DC up -d --force-recreate --no-deps app queue scheduler`.
