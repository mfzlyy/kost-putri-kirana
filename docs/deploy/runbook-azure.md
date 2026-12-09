# Migrasi Prized → Azure

Tujuan: pindah VPS tanpa ganti domain `kostputrikirana.my.id`. Web Laravel, riwayat Odoo beserta lampirannya, dan bukti bayar tetap ikut. Pemilik menjalankan semua perintah sendiri. Siapkan waktu henti: jangan gunakan web atau Odoo selama perpindahan.

Jalankan **satu baris per kali**. Pada setiap terminal VPS, dari akar repo, set ulang `DC` bila membuka sesi baru:

```bash
cd ~/kost-putri-kirana
DC='docker compose -f deploy/compose.prod.yml --env-file deploy/.env'
```

## 1. Siapkan VM Azure (sebelum waktu henti)

- Aktifkan [Azure for Students](https://azure.microsoft.com/en-us/free/students/) dengan email kampus (kredit **US$100**, tanpa kartu). Di **Azure Portal → Virtual machines → Create**, pilih subscription tersebut, region **Southeast Asia (Singapura)**, image **Ubuntu Server 24.04 LTS x64**, dan **Standard_B2s (2 vCPU, 4 GiB)**. Jika ukuran itu tidak tersedia, cek kuota dan pilih misalnya **Standard_B2als_v2 (2 vCPU, 4 GiB)**. Gunakan **Standard SSD** dengan ruang untuk data, backup, dan image/build. Compose membutuhkan sekitar 3 GB untuk web, Odoo, dua PostgreSQL, antrean, dan tunnel; tambahkan swap 2 GB untuk lonjakan.
- Pilih pengguna admin non-root `kpk` dan autentikasi **SSH public key**. Untuk akses langsung dan SCP dari laptop, gunakan IP publik VM dan batasi aturan inbound **SSH (22)** pada NSG ke IP publik laptop (CIDR `/32`); jangan buka port lain. Cloudflare Tunnel membuat koneksi keluar, bukan menerima koneksi masuk. Di **Management**, pastikan **Auto-shutdown** mati agar VM berjalan 24/7.
- Cek [Azure Pricing Calculator](https://azure.microsoft.com/en-us/pricing/calculator/) dan pantau **Cost Management**; pasang peringatan anggaran. Contoh tarif Linux B2s Southeast Asia ([Azure Retail Prices API](https://learn.microsoft.com/en-us/rest/api/cost-management/retail-prices/azure-retail-prices)): sekitar US$0,0528/jam atau US$39 per 730 jam, **belum** termasuk SSD, IP publik, dan trafik keluar. Kredit cukup untuk sekitar dua bulan jika biaya tambahan rendah; cek angka aktual dan rencanakan kelanjutan sebelum kredit habis.

Dari laptop, tes `ssh kpk@IP_VM_AZURE`. Untuk terminal browser, gunakan **VM → Connect → Bastion**; SKU Developer gratis untuk akses sesekali bila tersedia di portal. Cek SKU sebelum membuatnya: SKU Bastion lain berbayar, dan Developer tidak mendukung SCP. **Serial console** adalah opsi pemulihan, bukan pengganti SSH harian; [cek prasyaratnya](https://learn.microsoft.com/en-us/troubleshoot/azure/virtual-machines/linux/serial-console-linux), termasuk akun lokal berpassword. Jalankan transfer di bagian 2 dan 4 lewat SCP dari laptop.

```bash
sudo ufw allow OpenSSH
sudo ufw enable
```

Di sesi pengguna `kpk`, pasang [Docker Engine + plugin Compose](https://docs.docker.com/engine/install/ubuntu/#install-using-the-apt-repository). Tambahkan pengguna ke grup Docker (setara akses root), lalu logout dan login kembali sebelum menjalankan `docker compose version`.

```bash
sudo usermod -aG docker "$USER"
docker compose version
swapon --show
```

Bila belum ada swap 2 GB dan `/swapfile` belum ada, jalankan:

```bash
sudo fallocate -l 2G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

## 2. Salin konfigurasi dan build (sebelum waktu henti)

Di Prized, catat revisi yang menjalankan produksi (cocokkan dengan deploy terakhir, jangan sekadar mengambil cabang terbaru). Di VM Azure, clone memakai akses GitHub milik sendiri. Pada clone baru, arahkan cabang lokal `master` ke revisi itu agar tetap melacak `origin/master` untuk deploy berikutnya. Tunda upgrade sampai migrasi berhasil.

```bash
git rev-parse HEAD
```

```bash
git clone https://github.com/mfzlyy/kost-putri-kirana.git ~/kost-putri-kirana
cd ~/kost-putri-kirana
git checkout -B master SHA_PRODUKSI
mkdir -p -m 700 deploy/backup
```

Di laptop, set tujuan SSH (ganti nama pengguna/IP). Pastikan fingerprint SSH kedua server benar. Gunakan direktori lokal privat pada disk terenkripsi; isinya termasuk rahasia dan data pribadi.

```bash
PRIZED=USER_PRIZED@HOST_PRIZED
AZURE=kpk@IP_VM_AZURE
mkdir -m 700 ~/kpk-migrasi
scp -p "$PRIZED:kost-putri-kirana/deploy/.env" ~/kpk-migrasi/.env
scp -p "$PRIZED:kost-putri-kirana/deploy/odoo/odoo.conf" ~/kpk-migrasi/odoo.conf
chmod 600 ~/kpk-migrasi/.env ~/kpk-migrasi/odoo.conf
scp -p ~/kpk-migrasi/.env "$AZURE:kost-putri-kirana/deploy/.env"
scp -p ~/kpk-migrasi/odoo.conf "$AZURE:kost-putri-kirana/deploy/odoo/odoo.conf"
```

Di VM Azure, pastikan `deploy/.env` mempertahankan `APP_KEY` (dibutuhkan untuk membaca data terenkripsi), password DB, Odoo API key, dan `TUNNEL_TOKEN` lama. Cek `APP_URL=https://kostputrikirana.my.id`, `COMPOSE_PROFILES=named`, `APP_MAINTENANCE_DRIVER=file`, dan `ODOO_URL=http://odoo:8069`. Jangan cetak atau kirim rahasia, jangan jalankan `buat-rahasia.sh` atau `init-sekali.sh`, dan jangan jalankan `deploy.sh` saat migrasi.

```bash
chmod 600 deploy/.env
chmod 644 deploy/odoo/odoo.conf
$DC config -q
$DC build
$DC pull db odoo-db odoo cloudflared-named
$DC up -d --wait --wait-timeout 300 app
$DC exec app php artisan down
$DC stop app
```

Odoo membaca berkas konfigurasinya sebagai pengguna container. Simpan salinan aslinya di direktori backup yang privat, lalu di `odoo.conf` **ubah sementara** `max_cron_threads` ke `0`. Jangan buka akses SSH port-forward ke Odoo di Azure sebelum cutover.

```bash
cp -p deploy/odoo/odoo.conf deploy/backup/odoo.conf.asli
nano deploy/odoo/odoo.conf
```

## 3. Hentikan penulisan di Prized, lalu backup

Umumkan waktu henti. Pastikan revisi dan konfigurasi produksi tidak berubah sejak langkah 2. Tutup sesi dan port-forward pengguna Odoo, dan tunda cron backup Prized agar tidak bertabrakan. Hentikan connector lama **sebelum** connector baru dinyalakan, karena dua connector pada tunnel yang sama bisa menerima trafik bergantian.

```bash
$DC stop cloudflared-named
$DC stop web scheduler
$DC stop queue
mkdir -p -m 700 deploy/backup
chmod 700 deploy/backup
cp -p deploy/odoo/odoo.conf deploy/backup/odoo.conf.asli
nano deploy/odoo/odoo.conf
```

Di `nano`, set `max_cron_threads = 0` sementara. Restart hanya Odoo untuk memastikan proses lama (termasuk cron) berhenti. App dan Odoo perlu hidup untuk membaca berkas; jangan layani trafik di keduanya.

```bash
$DC up -d --force-recreate --wait --wait-timeout 300 odoo
$DC ps
deploy/backup.sh
```

Lanjut **hanya** setelah muncul `OK backup`. Catat nama set yang dicetak (ganti `YYYY-MM-DD_HHMM`). Satu set menyimpan kedua PostgreSQL, filestore Odoo, dan `storage/app/private` (termasuk bukti bayar). Bila ada disk/volume tambahan di luar Compose repo, salin secara terpisah sebelum cutover.

```bash
SET=YYYY-MM-DD_HHMM
(cd deploy/backup && umask 077 && tar -czf "$SET.tar.gz" "$SET" && sha256sum "$SET.tar.gz" > "$SET.tar.gz.sha256")
$DC stop
```

## 4. Transfer dan pulihkan di Azure

Di laptop, pakai nama set tadi dan variabel SSH dari langkah 2. Jika Prized dan VM Azure dapat saling SSH, boleh transfer langsung; jangan unggah backup ke layanan publik.

```bash
SET=YYYY-MM-DD_HHMM
scp -p "$PRIZED:kost-putri-kirana/deploy/backup/$SET.tar.gz" "$PRIZED:kost-putri-kirana/deploy/backup/$SET.tar.gz.sha256" ~/kpk-migrasi/
scp -p ~/kpk-migrasi/"$SET.tar.gz" ~/kpk-migrasi/"$SET.tar.gz.sha256" "$AZURE:kost-putri-kirana/deploy/backup/"
```

Di VM Azure (bukan Prized), ganti nama set. Bila checksum tidak cocok, jangan pulihkan. `pulihkan.sh` menimpa isi DB dan berkas pada VM Azure; ketik `PULIHKAN` hanya bila target dan set sudah benar. Profil kosong mencegah tunnel ikut dinyalakan; Laravel masih maintenance sehingga antrean dan scheduler Laravel tidak memproses pekerjaan, dan cron Odoo masih dimatikan.

```bash
SET=YYYY-MM-DD_HHMM
(cd deploy/backup && sha256sum -c "$SET.tar.gz.sha256" && tar -xzf "$SET.tar.gz")
COMPOSE_PROFILES= deploy/pulihkan.sh "deploy/backup/$SET"
$DC ps
curl -fsS http://127.0.0.1:8080/up
curl -fsS http://127.0.0.1:8069/web/health
$DC exec app php artisan migrate:status
$DC exec app php artisan odoo:periksa
$DC exec app php artisan schedule:list
```

## 5. Cutover dan verifikasi

Periksa dahulu: layanan sehat, `odoo:periksa` berhasil, dan tidak ada migrasi tertunda. Di Cloudflare Zero Trust, pertahankan tunnel **`kpk-prized`**, hostname publik **`kostputrikirana.my.id` → `http://web:80`**, dan DNS yang sama. Compose memakai token connector dari `deploy/.env`; tidak perlu membuat tunnel/DNS baru, menjalankan cloudflared di host, atau menjalankan `perbarui-url.sh`. Pastikan connector Prized sudah tidak aktif. Mulai langkah di bawah, VM Azure menjadi sumber data utama (job Odoo dapat mulai berjalan saat restart).

Jika `odoo.kostputrikirana.my.id` sudah dipublikasikan, pertahankan rutenya ke `http://odoo:8069` dan
kebijakan Cloudflare Access. Sebelum cutover, pastikan salinan `deploy/backup/odoo.conf.asli` yang akan
dipulihkan di bawah berisi `proxy_mode = True` dan tetap memakai `list_db = False` agar perubahan berlaku
saat Odoo dibuat ulang.

```bash
cp -p deploy/backup/odoo.conf.asli deploy/odoo/odoo.conf
$DC up -d --force-recreate --wait --wait-timeout 300 odoo
$DC exec app php artisan up
$DC up -d --wait --wait-timeout 300 cloudflared-named
curl -fsS https://kostputrikirana.my.id/up
```

- Pastikan Cloudflare menampilkan connector Azure aktif; cek HTTPS, login pemilik/pengelola, riwayat tagihan, dan buka bukti bayar lama dari akun berhak.
- Jika hostname Odoo sudah dipublikasikan, uji bahwa hanya pengguna yang lolos Cloudflare Access dapat
  mencapai halaman login Odoo. Periksa [parameter sistem Odoo](runbook-prized.md#publikasikan-odoo-lewat-named-tunnel)
  dan pastikan laporan PDF yang sudah ada tampil dengan tata letak yang benar.
- Buka Odoo lewat hostname tersebut atau via SSH dari laptop, cek catatan dan lampiran yang sudah ada, lalu
  cek satu sinkronisasi sah (jangan buat data uji di produksi). Untuk SSH, gunakan port lokal lain jika 8069
  sudah dipakai.

```bash
ssh -N -L 8069:127.0.0.1:8069 "$AZURE"
```

## 6. Rollback atau pensiunkan Prized

**Sebelum cutover**: bila restore/verifikasi gagal dan belum ada aktivitas bisnis di Azure, hentikan stack Azure dengan `$DC stop`. Di Prized, kembalikan konfigurasi cron Odoo, hidupkan stack tanpa connector dulu, lalu hidupkan connector. Aktifkan lagi cron backup Prized.

```bash
cp -p deploy/backup/odoo.conf.asli deploy/odoo/odoo.conf
COMPOSE_PROFILES= $DC up -d --wait --wait-timeout 600
$DC up -d --wait --wait-timeout 300 cloudflared-named
```

**Setelah cutover**: jangan langsung menyalakan Prized. Hentikan akses/penulisan baru dan ambil backup konsisten dari Azure terlebih dahulu. Pulihkan data terbaru ke Prized atau perbaiki VM Azure sebelum membuka akses kembali; beralih ke backup lama begitu saja bisa menghilangkan transaksi baru.

**Bila berhasil**: jalankan backup baru di Azure dan salin ke lokasi aman di luar VPS. Atur zona waktu VM ke Jakarta dan pasang cron harian via `crontab -e`, lalu cek log esok pagi.

```bash
deploy/backup.sh
sudo timedatectl set-timezone Asia/Jakarta
crontab -e
```

```cron
0 2 * * * cd "$HOME/kost-putri-kirana" && deploy/backup.sh >> deploy/backup/backup.log 2>&1
```

Setelah backup luar VM terverifikasi, matikan Prized sesuai masa retensi yang disepakati dan hapus salinan sementara di laptop. Jangan pakai `down -v`, `docker volume rm`, `migrate:fresh`, atau skrip reset untuk migrasi.
