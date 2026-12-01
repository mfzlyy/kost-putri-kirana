#!/usr/bin/env bash
# Hanya membaca: menghitung sisa data uji KPK-53 di web dan referensi KPK-UJI- di Odoo.
# Sebelum dipakai sungguhan, semua angka harus 0.
source "$(dirname "$0")/lib.sh"
wajib_env

echo "== Basis data web =="
psql_web -F ' | ' <<'SQL'
select 'users email uji-kpk53-%', count(*) from users where email like 'uji-kpk53-%'
union all select 'users nama UJI KPK-53%', count(*) from users where nama like 'UJI KPK-53%'
union all select 'kamar UJI53-%', count(*) from kamar where nomor_kamar like 'UJI53-%'
union all select 'fasilitas UJI KPK-53%', count(*) from fasilitas where nama_fasilitas like 'UJI KPK-53%'
union all select 'tiket_keluhan UJI KPK-53%', count(*) from tiket_keluhan where deskripsi like 'UJI KPK-53%';
SQL

echo "== Odoo kpk_odoo =="
psql_odoo kpk_odoo -tA -F ' | ' <<'SQL'
select 'res_partner ref KPK-UJI-%', count(*) from res_partner where ref like 'KPK-UJI-%'
union all select 'account_move ref KPK-UJI-%', count(*) from account_move where ref like 'KPK-UJI-%'
union all select 'maintenance_equipment KPK-UJI%', count(*) from maintenance_equipment where name::text like '%KPK-UJI%'
union all select 'maintenance_request KPK-UJI-%', count(*) from maintenance_request where name::text like 'KPK-UJI-%';
SQL
