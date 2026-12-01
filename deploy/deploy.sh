#!/usr/bin/env bash
# Redeploy: tarik kode, build ulang, jalankan migrasi aman, muat ulang cache, dan mulai ulang worker.
# Skrip ini tidak pernah menjalankan migrate:fresh, db:wipe, db:seed, atau down -v.
source "$(dirname "$0")/lib.sh"
wajib_env

git -C "$AKAR_REPO" pull --ff-only
dc build
dc up -d --wait --wait-timeout 300 db app web odoo-db odoo
dc exec -T app php artisan migrate --force
dc exec -T app php artisan optimize
dc up -d --wait --wait-timeout 300
dc exec -T app php artisan queue:restart
dc ps
echo "Deploy selesai. URL tunnel tidak berubah kecuali container cloudflared dibuat ulang (cek: deploy/perbarui-url.sh)."
