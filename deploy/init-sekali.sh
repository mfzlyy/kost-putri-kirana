#!/usr/bin/env bash
# Inisialisasi pertama: migrasi + seeder akun awal web, dan pembuatan basis data Odoo kpk_odoo lewat CLI
# (list_db = False menonaktifkan pembuatan basis data dari browser). Menolak berjalan bila data sudah ada.
source "$(dirname "$0")/lib.sh"
wajib_env

for kunci in SEED_PEMILIK_NAMA SEED_PEMILIK_EMAIL SEED_PENGELOLA_NAMA SEED_PEMILIK_PASSWORD SEED_PENGELOLA_EMAIL SEED_PENGELOLA_PASSWORD; do
    [[ -n "$(nilai_env "$kunci")" ]] || gagal "$kunci kosong di $BERKAS_ENV."
done

dc up -d --wait --wait-timeout 300 db odoo-db

ada_users="$(psql_web -c "select to_regclass('public.users') is not null")"
if [[ "$ada_users" == "t" ]]; then
    jumlah="$(psql_web -c 'select count(*) from users')"
    [[ "$jumlah" == "0" ]] || gagal "tabel users sudah berisi $jumlah baris; init-sekali hanya untuk instalasi baru. Gunakan deploy/deploy.sh."
fi

ada_odoo="$(dc exec -T odoo-db psql -U odoo -d postgres -tAc "select 1 from pg_database where datname = 'kpk_odoo'")"
[[ -z "$ada_odoo" ]] || gagal "basis data Odoo kpk_odoo sudah ada; init-sekali tidak menimpanya."

dc up -d --wait --wait-timeout 300 app
dc exec -T app php artisan migrate --force
dc exec -T app php artisan db:seed --force

# Modul dari docs/setup/odoo.md: Invoicing (account), Purchase, Maintenance, Contacts, lokalisasi Indonesia.
dc stop odoo >/dev/null 2>&1 || true
dc run --rm --no-deps odoo odoo -d kpk_odoo \
    -i account,purchase,maintenance,contacts,l10n_id \
    --without-demo=all --stop-after-init

dc up -d --wait --wait-timeout 600
dc exec -T app php artisan optimize
echo "Inisialisasi selesai. Lanjutkan konfigurasi Odoo di docs/deploy/runbook-prized.md bagian 7."
