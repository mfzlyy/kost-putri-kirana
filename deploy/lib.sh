# Fungsi bersama skrip deploy. Di-source, bukan dijalankan langsung.
# shellcheck shell=bash
set -Eeuo pipefail

AKAR_REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR_DEPLOY="$AKAR_REPO/deploy"
BERKAS_ENV="$DIR_DEPLOY/.env"
cd "$AKAR_REPO"

dc() {
    docker compose -f "$DIR_DEPLOY/compose.prod.yml" --env-file "$BERKAS_ENV" "$@"
}

gagal() {
    echo "GAGAL: $*" >&2
    exit 1
}

wajib_env() {
    [[ -f "$BERKAS_ENV" ]] || gagal "$BERKAS_ENV belum ada. Jalankan deploy/buat-rahasia.sh dulu."
}

# Membaca satu nilai dari deploy/.env tanpa men-source berkas (nilai bisa berisi spasi atau tanda kutip).
nilai_env() {
    local baris
    baris="$(grep -E "^$1=" "$BERKAS_ENV" | tail -n 1 || true)"
    baris="${baris#*=}"
    baris="${baris%\"}"
    baris="${baris#\"}"
    printf '%s' "$baris"
}

# Mengganti (atau menambah) KUNCI=nilai di deploy/.env tanpa mencetak nilainya.
atur_env() {
    local kunci="$1" nilai="$2" sementara
    sementara="$(mktemp "$DIR_DEPLOY/.env.XXXXXX")"
    awk -v k="$kunci" -v v="$nilai" '
        BEGIN { ganti = 0 }
        index($0, k "=") == 1 { print k "=" v; ganti = 1; next }
        { print }
        END { if (!ganti) print k "=" v }
    ' "$BERKAS_ENV" > "$sementara"
    chmod 600 "$sementara"
    mv "$sementara" "$BERKAS_ENV"
}

psql_web() {
    dc exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -tA "$@"' psql "$@"
}

psql_odoo() {
    dc exec -T odoo-db psql -v ON_ERROR_STOP=1 -U odoo -d "$@"
}
