DELETE FROM jobs;
DELETE FROM failed_jobs;
DELETE FROM job_batches;
DELETE FROM sinkronisasi_erp;
DELETE FROM riwayat_status_tiket;
DELETE FROM tiket_keluhan;
DELETE FROM pembayaran;
DELETE FROM tagihan;
DELETE FROM kontrak;
DELETE FROM fasilitas WHERE kamar_id IS NOT NULL OR nama_fasilitas LIKE 'UJI KPK-53%';
DELETE FROM kamar;
DELETE FROM penghuni;

CREATE TEMP TABLE akun_reset ON COMMIT DROP AS
SELECT id, email FROM users
WHERE peran = 'penghuni' OR (peran = 'vendor' AND email LIKE 'uji-kpk53-%@example.invalid');

DELETE FROM sessions WHERE user_id IN (SELECT id FROM akun_reset);
DELETE FROM password_reset_tokens WHERE email IN (SELECT email FROM akun_reset);
DELETE FROM vendor WHERE user_id IN (SELECT id FROM akun_reset);
DELETE FROM users WHERE id IN (SELECT id FROM akun_reset);
UPDATE vendor SET odoo_partner_id = NULL WHERE odoo_partner_id IS NOT NULL;

SELECT 'sessions akun reset | ' || count(*) FROM sessions WHERE user_id IN (SELECT id FROM akun_reset)
UNION ALL
SELECT 'password_reset_tokens akun reset | ' || count(*) FROM password_reset_tokens WHERE email IN (SELECT email FROM akun_reset);
