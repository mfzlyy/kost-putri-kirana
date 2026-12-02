#!/usr/bin/env bash
# Reset data operasional produksi, bukan konfigurasi atau volume.
# shellcheck source=deploy/lib.sh
source "$(dirname "$0")/lib.sh"
wajib_env
[[ $# -eq 0 ]] || gagal "pemakaian: deploy/reset-data.sh"
[[ -t 0 ]] || gagal "jalankan dari terminal interaktif."
command -v flock >/dev/null || gagal "flock tidak tersedia."
exec 9<"$DIR_DEPLOY"
flock -n 9 || gagal "reset data lain sedang berjalan."

layanan=(web queue scheduler)
aktif="$(dc ps --status running --services)"
for nama in db app odoo-db odoo "${layanan[@]}"; do
    [[ $'\n'"$aktif"$'\n' == *$'\n'"$nama"$'\n'* ]] || gagal "layanan $nama harus berjalan."
done

mulai_reset=false
selesai() {
    local status=$?
    if (( status != 0 )) && "$mulai_reset"; then
        echo "Reset belum selesai. Jangan buka akses sebelum memeriksa hasil atau memulihkan satu set backup." >&2
    else
        dc start "${layanan[@]}" || return 1
    fi
}
trap selesai EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
dc stop "${layanan[@]}"
"$DIR_DEPLOY/backup.sh"

echo "PERINGATAN: kamar, penghuni, transaksi, keluhan, antrean, dan catatan terkait di Odoo akan dihapus."
if ! IFS= read -r -p "Ketik RESET untuk melanjutkan: " jawab || [[ "$jawab" != "RESET" ]]; then
    gagal "dibatalkan."
fi

mulai_reset=true
echo "== Reset data Odoo =="
dc stop odoo
dc run --rm --no-deps -T odoo odoo shell --no-http -d kpk_odoo < "$DIR_DEPLOY/odoo/reset-data.py"

echo "== Reset data web =="
psql_web --single-transaction -f - < "$DIR_DEPLOY/reset-data-web.sql"
dc exec -T app rm -rf /var/www/html/storage/app/private/bukti-bayar

"$DIR_DEPLOY/cek-data-uji.sh"
echo "== Sisa baris operasional web =="
psql_web -F ' | ' <<'SQL'
select 'sinkronisasi_erp', count(*) from sinkronisasi_erp
union all select 'jobs', count(*) from jobs
union all select 'failed_jobs', count(*) from failed_jobs
union all select 'job_batches', count(*) from job_batches
union all select 'riwayat_status_tiket', count(*) from riwayat_status_tiket
union all select 'tiket_keluhan', count(*) from tiket_keluhan
union all select 'pembayaran', count(*) from pembayaran
union all select 'tagihan', count(*) from tagihan
union all select 'kontrak', count(*) from kontrak
union all select 'fasilitas kamar / uji', count(*) from fasilitas
    where kamar_id is not null or nama_fasilitas like 'UJI KPK-53%'
union all select 'kamar', count(*) from kamar
union all select 'penghuni', count(*) from penghuni
union all select 'vendor uji', count(*) from vendor join users on users.id = vendor.user_id
    where users.peran = 'vendor' and users.email like 'uji-kpk53-%@example.invalid'
union all select 'users penghuni / vendor uji', count(*) from users
    where peran = 'penghuni' or (peran = 'vendor' and email like 'uji-kpk53-%@example.invalid');
SQL

dc start --wait --wait-timeout 180 odoo
dc start "${layanan[@]}"
trap - EXIT
echo "Reset data selesai."
