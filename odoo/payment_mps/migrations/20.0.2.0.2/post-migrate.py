"""20.0.2.0.2: the provider and its payment method are called "Powered by MPS", the same in every language.

Their records (data/payment_provider_data.xml, data/payment_method_data.xml) are installed once (noupdate), so an
upgrade would leave the old name "MPS" in place. It is replaced here on the module's own two records only, and per
language only where it is still that default: a name the merchant gave the provider or the method is kept."""

OLD_NAME = "MPS"
NEW_NAME = "Powered by MPS"

RECORDS = (
    ("payment_provider", "payment.provider", "payment_provider_mps"),
    ("payment_method", "payment.method", "payment_method_mps"),
)


def migrate(cr, version):
    for table, model, xmlid in RECORDS:
        cr.execute(
            "SELECT data_type FROM information_schema.columns WHERE table_name = %s AND column_name = 'name'",
            (table,),
        )
        row = cr.fetchone()
        if not row:
            continue
        ours = f"id IN (SELECT res_id FROM ir_model_data WHERE module = 'payment_mps' AND name = %s AND model = %s)"
        if row[0] == "jsonb":
            # A translated name: {"en_US": "MPS", "nl_NL": ...}; each language is judged on its own.
            cr.execute(
                f"""
                UPDATE {table}
                   SET name = (SELECT jsonb_object_agg(lang, CASE WHEN value = to_jsonb(%s::text)
                                                                 THEN to_jsonb(%s::text) ELSE value END)
                                 FROM jsonb_each(name) AS t(lang, value))
                 WHERE {ours}
                   AND EXISTS (SELECT 1 FROM jsonb_each_text(name) AS t(lang, value) WHERE value = %s)
                """,
                (OLD_NAME, NEW_NAME, xmlid, model, OLD_NAME),
            )
        else:
            cr.execute(f"UPDATE {table} SET name = %s WHERE {ours} AND name = %s", (NEW_NAME, xmlid, model, OLD_NAME))
