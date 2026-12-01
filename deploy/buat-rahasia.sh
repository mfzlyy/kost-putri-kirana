#!/usr/bin/env bash
# Membuat deploy/.env dan deploy/odoo/odoo.conf berisi rahasia acak. Tidak pernah menimpa berkas yang sudah ada
# dan tidak pernah mencetak isi rahasia.
source "$(dirname "$0")/lib.sh"

KONF_ODOO="$DIR_DEPLOY/odoo/odoo.conf"
umask 077

if [[ -f "$BERKAS_ENV" ]]; then
    echo "$BERKAS_ENV sudah ada; tidak diubah."
else
    sementara="$(mktemp "$DIR_DEPLOY/.env.XXXXXX")"
    cp "$DIR_DEPLOY/.env.production.example" "$sementara"
    mv "$sementara" "$BERKAS_ENV"
    chmod 600 "$BERKAS_ENV"
    atur_env DB_PASSWORD "$(openssl rand -hex 24)"
    atur_env ODOO_DB_PASSWORD "$(openssl rand -hex 24)"
    atur_env SEED_PEMILIK_PASSWORD "$(openssl rand -base64 18 | tr -d '/+=\n')"
    atur_env SEED_PENGELOLA_PASSWORD "$(openssl rand -base64 18 | tr -d '/+=\n')"
    echo "Dibuat: $BERKAS_ENV (chmod 600)."
fi
chmod 600 "$BERKAS_ENV"

if [[ -f "$KONF_ODOO" ]]; then
    echo "$KONF_ODOO sudah ada; tidak diubah."
else
    rahasia="$(openssl rand -hex 24)"
    sed "s/^admin_passwd = GANTI_DENGAN_RAHASIA$/admin_passwd = $rahasia/" \
        "$DIR_DEPLOY/odoo/odoo.conf.example" > "$KONF_ODOO"
    grep -q '^admin_passwd = GANTI_DENGAN_RAHASIA' "$KONF_ODOO" && gagal "admin_passwd Odoo tidak terganti."
    # Container Odoo berjalan sebagai uid 100 (odoo); berkas hanya perlu terbaca.
    chmod 644 "$KONF_ODOO"
    echo "Dibuat: $KONF_ODOO (admin_passwd acak)."
fi

if [[ -z "$(nilai_env APP_KEY)" ]]; then
    if ! docker image inspect kpk-prod-app:latest >/dev/null 2>&1; then
        echo "Membangun image aplikasi untuk membuat APP_KEY..."
        dc build app
    fi
    kunci="$(dc run --rm --no-deps -T --entrypoint php app artisan key:generate --show --no-ansi | tr -d '\r\n')"
    [[ "$kunci" == base64:* ]] || gagal "APP_KEY tidak terbentuk."
    atur_env APP_KEY "$kunci"
    echo "APP_KEY diisi di $BERKAS_ENV."
fi

echo "Lengkapi manual di $BERKAS_ENV: APP_URL (setelah tunnel), SEED_PEMILIK_EMAIL, SEED_PENGELOLA_EMAIL, TUNNEL_ALLOWED_MAIL."
