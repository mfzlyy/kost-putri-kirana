import re


def reset(env):
    move = env["account.move"]
    payment = env["account.payment"]
    request = env["maintenance.request"].with_context(active_test=False)
    partner = env["res.partner"].with_context(active_test=False)

    faktur = move.search([
        "|",
        "&", ("move_type", "=", "out_invoice"), ("ref", "=like", "KPK-PAY-%"),
        "&", ("move_type", "=", "in_invoice"), ("ref", "=like", "KPK-TKT-%-B"),
    ]).filtered(lambda m: re.fullmatch(
        r"KPK-PAY-[0-9]{6,}" if m.move_type == "out_invoice" else r"KPK-TKT-[0-9]{4,}-B", m.ref
    ))
    pembayaran = payment.search([
        ("payment_type", "=", "inbound"), ("memo", "=like", "KPK-PAY-%"),
    ]).filtered(lambda p: re.fullmatch(r"KPK-PAY-[0-9]{6,}", p.memo))
    perawatan = request.search([
        ("name", "=like", "KPK-TKT-%-M %"),
    ]).filtered(lambda t: re.match(r"KPK-TKT-[0-9]{4,}-M ", t.name))
    mitra = partner.search([
        "|", ("ref", "=like", "PNH-%"), ("ref", "=like", "VDR-%"),
    ]).filtered(lambda p: re.fullmatch(r"(PNH|VDR)-[0-9]+", p.ref))

    entri = faktur | pembayaran.move_id
    rekonsiliasi = entri.line_ids.matched_debit_ids | entri.line_ids.matched_credit_ids
    terhubung = (rekonsiliasi.debit_move_id | rekonsiliasi.credit_move_id).move_id
    if (
        terhubung - entri
        or pembayaran.invoice_ids - faktur
        or faktur.matched_payment_ids - pembayaran
    ):
        raise RuntimeError("Ada rekonsiliasi dengan transaksi di luar cakupan reset.")
    if mitra and (
        env["res.users"].with_context(active_test=False).search_count([("partner_id", "in", mitra.ids)])
        or env["res.company"].with_context(active_test=False).search_count([("partner_id", "in", mitra.ids)])
        or move.search([("partner_id", "in", mitra.ids)]) - entri
        or payment.search([("partner_id", "in", mitra.ids)]) - pembayaran
        or partner.search([("parent_id", "in", mitra.ids)]) - mitra
    ):
        raise RuntimeError("Ada partner berpenanda web yang masih terkait dengan data di luar cakupan reset.")

    pembayaran.filtered(lambda p: p.state != "draft").action_draft()
    pembayaran.unlink()
    faktur.filtered(lambda m: m.state != "draft").button_draft()
    faktur.unlink()

    if perawatan:
        tahap_awal = env["maintenance.stage"].search([("done", "=", False)], limit=1)
        if not tahap_awal:
            raise RuntimeError("Tahap awal pemeliharaan tidak ditemukan.")
        perawatan.write({"stage_id": tahap_awal.id})
        perawatan.unlink()

    wizard = env["account.payment.register"].search([("partner_id", "in", mitra.ids)])
    if mitra:
        wizard.unlink()
        mitra.unlink()
    sisa = [(rec._name, len(rec.exists())) for rec in (faktur, pembayaran, perawatan, mitra, wizard)]
    if any(jumlah for _, jumlah in sisa):
        raise RuntimeError("Masih ada catatan Odoo dalam cakupan reset.")

    env.cr.commit()
    for model, jumlah in sisa:
        print(f"{model} | {jumlah}", flush=True)


if env.cr.dbname != "kpk_odoo":
    raise RuntimeError("Basis data Odoo untuk reset harus kpk_odoo.")
reset(env)
