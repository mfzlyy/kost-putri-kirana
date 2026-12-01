#!/usr/bin/env bash
# Memulihkan SATU set backup lengkap (web + Odoo + filestore + storage/app/private) agar pasangan web-Odoo
# tetap konsisten. Menimpa data saat ini. Pemakaian: deploy/pulihkan.sh deploy/backup/YYYY-MM-DD_HHMM
source "$(dirname "$0")/lib.sh"
wajib_env

[[ $# -eq 1 ]] || gagal "pemakaian: deploy/pulihkan.sh <direktori set backup>"
sumber="$(cd "$1" && pwd)" || gagal "direktori $1 tidak ada."
for berkas in web.dump odoo.dump odoo-filestore.tar.gz storage-private.tar.gz; do
    [[ -s "$sumber/$berkas" ]] || gagal "$sumber/$berkas tidak ada atau kosong; set backup tidak lengkap."
done

echo "PERINGATAN: data web, Odoo, filestore, dan bukti bayar saat ini akan DIGANTI dengan isi $sumber."
read -r -p "Ketik PULIHKAN untuk melanjutkan: " jawab
[[ "$jawab" == "PULIHKAN" ]] || gagal "dibatalkan."

dc up -d --wait --wait-timeout 300 db odoo-db
dc stop cloudflared cloudflared-named web queue scheduler app odoo >/dev/null 2>&1 || true

echo "Memulihkan basis data web..."
dc exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres \
    -c "DROP DATABASE IF EXISTS \"$POSTGRES_DB\" WITH (FORCE)" \
    -c "CREATE DATABASE \"$POSTGRES_DB\" OWNER \"$POSTGRES_USER\""'
dc exec -T db sh -c 'pg_restore --no-owner --role="$POSTGRES_USER" -U "$POSTGRES_USER" -d "$POSTGRES_DB" --exit-on-error' \
    < "$sumber/web.dump"

echo "Memulihkan basis data Odoo..."
dc exec -T odoo-db psql -v ON_ERROR_STOP=1 -U odoo -d postgres \
    -c 'DROP DATABASE IF EXISTS kpk_odoo WITH (FORCE)' -c 'CREATE DATABASE kpk_odoo OWNER odoo'
dc exec -T odoo-db pg_restore --no-owner --role=odoo -U odoo -d kpk_odoo --exit-on-error < "$sumber/odoo.dump"

echo "Memulihkan filestore Odoo..."
dc run --rm --no-deps -T --entrypoint sh odoo -c \
    'rm -rf /var/lib/odoo/filestore/kpk_odoo && mkdir -p /var/lib/odoo/filestore && tar -xzf - -C /var/lib/odoo/filestore' \
    < "$sumber/odoo-filestore.tar.gz"

echo "Memulihkan storage/app/private..."
dc run --rm --no-deps -T --entrypoint sh app -c \
    'rm -rf /var/www/html/storage/app/private && tar -xzf - -C /var/www/html/storage/app' \
    < "$sumber/storage-private.tar.gz"

dc up -d --wait --wait-timeout 600
dc exec -T app php artisan migrate --force
dc exec -T app php artisan optimize
dc exec -T app php artisan queue:restart
echo "Pemulihan dari $sumber selesai. Bila cloudflared dibuat ulang, jalankan deploy/perbarui-url.sh."
