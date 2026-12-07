# Migrasi Prized → DigitalOcean

Tujuan: pindah VPS tanpa ganti domain `kostputrikirana.my.id`. Web Laravel, riwayat Odoo beserta lampirannya, dan bukti bayar tetap ikut. Pemilik menjalankan semua perintah sendiri. Siapkan waktu henti: jangan gunakan web atau Odoo selama perpindahan.

Jalankan **satu baris per kali**. Pada setiap terminal VPS, dari akar repo, set ulang `DC` bila membuka sesi baru:

```bash
cd ~/kost-putri-kirana
DC='docker compose -f deploy/compose.prod.yml --env-file deploy/.env'
```

## 1. Siapkan Droplet (sebelum waktu henti)

- Di DigitalOcean, cek kredit GitHub Student Developer Pack sudah aktif, masa berlakunya, dan biaya bulanan setelah kredit habis. Pilih **Ubuntu 24.04 LTS x86-64, Singapore, minimal 2 vCPU dan 4 GB RAM**. Batas memori layanan Compose sekitar 3 GB (Odoo, dua PostgreSQL, web, antrean, dan tunnel); swap 2 GB memberi ruang saat build. Pilih disk yang cukup untuk data lama, satu set backup, dan image/build.
- Pasang SSH key laptop saat membuat Droplet. Buat pengguna sudo non-root, pasang public key yang sama untuknya, lalu tes login dari terminal baru sebelum menutup sesi awal. Batasi inbound ke SSH saja (dari IP sendiri bila memungkinkan); jangan buka HTTP, HTTPS, Postgres, atau Odoo ke publik.

```bash
sudo adduser kpk
sudo usermod -aG sudo kpk
sudo install -d -m 700 -o kpk -g kpk /home/kpk/.ssh
sudo install -m 600 -o kpk -g kpk /root/.ssh/authorized_keys /home/kpk/.ssh/authorized_keys
sudo ufw allow OpenSSH
sudo ufw enable
```

Di atas, sumber `authorized_keys` mengasumsikan login awal DigitalOcean sebagai `root`. Tes dari laptop dengan `ssh kpk@IP_DROPLET`. Di sesi pengguna `kpk`, pasang [Docker Engine + plugin Compose](https://docs.docker.com/engine/install/ubuntu/#install-using-the-apt-repository). Tambahkan pengguna ke grup Docker (setara akses root), lalu logout dan login kembali sebelum menjalankan `docker compose version`.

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

Di Prized, catat revisi yang menjalankan produksi (cocokkan dengan deploy terakhir, jangan sekadar mengambil cabang terbaru). Di Droplet, clone memakai akses GitHub milik sendiri. Pakai revisi yang sama; tunda upgrade sampai migrasi berhasil.

```bash
git rev-parse HEAD
```

```bash
git clone https://github.com/mfzlyy/kost-putri-kirana.git ~/kost-putri-kirana
cd ~/kost-putri-kirana
git checkout --detach SHA_PRODUKSI
mkdir -p -m 700 deploy/backup
```

Di laptop, set tujuan SSH (ganti nama pengguna/IP). Pastikan fingerprint SSH kedua server benar. Gunakan direktori lokal privat pada disk terenkripsi; isinya termasuk rahasia dan data pribadi.

```bash
PRIZED=USER_PRIZED@HOST_PRIZED
DO=kpk@IP_DROPLET
mkdir -m 700 ~/kpk-migrasi
scp -p "$PRIZED:kost-putri-kirana/deploy/.env" ~/kpk-migrasi/.env
scp -p "$PRIZED:kost-putri-kirana/deploy/odoo/odoo.conf" ~/kpk-migrasi/odoo.conf
chmod 600 ~/kpk-migrasi/.env ~/kpk-migrasi/odoo.conf
scp -p ~/kpk-migrasi/.env "$DO:kost-putri-kirana/deploy/.env"
scp -p ~/kpk-migrasi/odoo.conf "$DO:kost-putri-kirana/deploy/odoo/odoo.conf"
```

Di Droplet, pastikan `deploy/.env` mempertahankan `APP_KEY` (dibutuhkan untuk membaca data terenkripsi), password DB, Odoo API key, dan `TUNNEL_TOKEN` lama. Cek `APP_URL=https://kostputrikirana.my.id`, `COMPOSE_PROFILES=named`, `APP_MAINTENANCE_DRIVER=file`, dan `ODOO_URL=http://odoo:8069`. Jangan cetak atau kirim rahasia, jangan jalankan `buat-rahasia.sh` atau `init-sekali.sh`, dan jangan jalankan `deploy.sh` saat migrasi.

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

Odoo membaca berkas konfigurasinya sebagai pengguna container. Simpan salinan aslinya di direktori backup yang privat, lalu di `odoo.conf` **ubah sementara** `max_cron_threads` ke `0`. Jangan buka akses SSH port-forward ke Odoo Droplet sebelum cutover.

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

## 4. Transfer dan pulihkan di Droplet

Di laptop, pakai nama set tadi dan variabel SSH dari langkah 2. Jika Prized dan Droplet dapat saling SSH, boleh transfer langsung; jangan unggah backup ke layanan publik.

```bash
SET=YYYY-MM-DD_HHMM
scp -p "$PRIZED:kost-putri-kirana/deploy/backup/$SET.tar.gz" "$PRIZED:kost-putri-kirana/deploy/backup/$SET.tar.gz.sha256" ~/kpk-migrasi/
scp -p ~/kpk-migrasi/"$SET.tar.gz" ~/kpk-migrasi/"$SET.tar.gz.sha256" "$DO:kost-putri-kirana/deploy/backup/"
```

Di Droplet (bukan Prized), ganti nama set. Bila checksum tidak cocok, jangan pulihkan. `pulihkan.sh` menimpa isi DB dan berkas pada Droplet; ketik `PULIHKAN` hanya bila target dan set sudah benar. Profil kosong mencegah tunnel ikut dinyalakan; Laravel masih maintenance sehingga antrean dan scheduler Laravel tidak memproses pekerjaan, dan cron Odoo masih dimatikan.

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

Periksa dahulu: layanan sehat, `odoo:periksa` berhasil, dan tidak ada migrasi tertunda. Di Cloudflare Zero Trust, pertahankan tunnel **`kpk-prized`**, hostname publik **`kostputrikirana.my.id` → `http://web:80`**, dan DNS yang sama. Compose memakai token connector dari `deploy/.env`; tidak perlu membuat tunnel/DNS baru, menjalankan cloudflared di host, atau menjalankan `perbarui-url.sh`. Pastikan connector Prized sudah tidak aktif. Mulai baris pertama di bawah, Droplet menjadi sumber data utama (job Odoo dapat mulai berjalan saat restart).

```bash
cp -p deploy/backup/odoo.conf.asli deploy/odoo/odoo.conf
$DC up -d --force-recreate --wait --wait-timeout 300 odoo
$DC exec app php artisan up
$DC up -d --wait --wait-timeout 300 cloudflared-named
curl -fsS https://kostputrikirana.my.id/up
```

- Pastikan Cloudflare menampilkan connector Droplet aktif; cek HTTPS, login pemilik/pengelola, riwayat tagihan, dan buka bukti bayar lama dari akun berhak.
- Buka Odoo via SSH dari laptop, cek catatan dan lampiran yang sudah ada, lalu cek satu sinkronisasi sah (jangan buat data uji di produksi). Gunakan port lokal lain jika 8069 sudah dipakai.

```bash
ssh -N -L 8069:127.0.0.1:8069 "$DO"
```

## 6. Rollback atau pensiunkan Prized

**Sebelum cutover**: bila restore/verifikasi gagal dan belum ada aktivitas bisnis di Droplet, hentikan Droplet dengan `$DC stop`. Di Prized, kembalikan konfigurasi cron Odoo, hidupkan stack tanpa connector dulu, lalu hidupkan connector. Aktifkan lagi cron backup Prized.

```bash
cp -p deploy/backup/odoo.conf.asli deploy/odoo/odoo.conf
COMPOSE_PROFILES= $DC up -d --wait --wait-timeout 600
$DC up -d --wait --wait-timeout 300 cloudflared-named
```

**Setelah cutover**: jangan langsung menyalakan Prized. Hentikan akses/penulisan baru dan ambil backup konsisten dari Droplet terlebih dahulu. Pulihkan data terbaru ke Prized atau perbaiki Droplet sebelum membuka akses kembali; beralih ke backup lama begitu saja bisa menghilangkan transaksi baru.

**Bila berhasil**: jalankan backup baru di Droplet dan salin ke lokasi aman di luar VPS. Atur zona waktu Droplet ke Jakarta dan pasang cron harian via `crontab -e`, lalu cek log esok pagi.

```bash
deploy/backup.sh
sudo timedatectl set-timezone Asia/Jakarta
crontab -e
```

```cron
0 2 * * * cd "$HOME/kost-putri-kirana" && deploy/backup.sh >> deploy/backup/backup.log 2>&1
```

Setelah backup luar Droplet terverifikasi, matikan Prized sesuai masa retensi yang disepakati dan hapus salinan sementara di laptop. Jangan pakai `down -v`, `docker volume rm`, `migrate:fresh`, atau skrip reset untuk migrasi.
