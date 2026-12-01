#!/usr/bin/env bash
# Backup harian satu set lengkap ke deploy/backup/YYYY-MM-DD_HHMM/:
#   web.dump (pg_dump -Fc kost_putri_kirana), odoo.dump (pg_dump -Fc kpk_odoo),
#   odoo-filestore.tar.gz (/var/lib/odoo/filestore/kpk_odoo), storage-private.tar.gz (storage/app/private).
# Set hanya dianggap jadi bila keempat langkah berhasil; set yang gagal dihapus. Menyimpan 7 hari.
source "$(dirname "$0")/lib.sh"
wajib_env

DIR_BACKUP="$DIR_DEPLOY/backup"
cap="$(TZ=Asia/Jakarta date +%Y-%m-%d_%H%M)"
tujuan="$DIR_BACKUP/$cap"
sementara="$DIR_BACKUP/.sedang-$cap"
umask 077
mkdir -p "$DIR_BACKUP"
[[ ! -e "$tujuan" ]] || gagal "$tujuan sudah ada."
mkdir "$sementara"
trap 'rm -rf "$sementara"; echo "$(date -Is) GAGAL backup $cap" >&2' ERR

dc exec -T db sh -c 'pg_dump -Fc -U "$POSTGRES_USER" "$POSTGRES_DB"' > "$sementara/web.dump"
dc exec -T odoo-db pg_dump -Fc -U odoo kpk_odoo > "$sementara/odoo.dump"
dc exec -T odoo tar -czf - -C /var/lib/odoo/filestore kpk_odoo > "$sementara/odoo-filestore.tar.gz"
dc exec -T app tar -czf - -C /var/www/html/storage/app private > "$sementara/storage-private.tar.gz"

for berkas in web.dump odoo.dump odoo-filestore.tar.gz storage-private.tar.gz; do
    [[ -s "$sementara/$berkas" ]] || gagal "$berkas kosong."
done
gzip -t "$sementara/odoo-filestore.tar.gz" "$sementara/storage-private.tar.gz"

mv "$sementara" "$tujuan"
trap - ERR
find "$DIR_BACKUP" -mindepth 1 -maxdepth 1 -type d -name '20??-??-??_????' -mtime +6 -exec rm -rf {} +
echo "$(date -Is) OK backup $cap ($(du -sh "$tujuan" | cut -f1))"
