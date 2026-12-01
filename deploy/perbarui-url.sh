#!/usr/bin/env bash
# Mengambil URL Quick Tunnel terbaru dari log cloudflared, menulisnya ke APP_URL, dan memuat ulang aplikasi.
# Jalankan setiap kali container cloudflared dibuat ulang atau di-restart.
source "$(dirname "$0")/lib.sh"
wajib_env

url=""
for _ in $(seq 1 30); do
    url="$(dc logs --no-color cloudflared 2>/dev/null \
        | grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' | tail -n 1 || true)"
    [[ -n "$url" ]] && break
    sleep 2
done
[[ -n "$url" ]] || gagal "URL trycloudflare.com tidak ditemukan di log cloudflared (lihat: docker compose ... logs cloudflared)."

if [[ "$(nilai_env APP_URL)" == "$url" ]]; then
    echo "APP_URL sudah $url; tidak ada perubahan."
    exit 0
fi

atur_env APP_URL "$url"
# Container dibuat ulang agar env_file terbaru terbaca; entrypoint menjalankan php artisan optimize.
dc up -d --force-recreate --no-deps app queue scheduler
dc exec -T app php artisan optimize
echo "APP_URL diperbarui: $url"
