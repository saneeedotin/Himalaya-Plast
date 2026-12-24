"""Upgrade the floor-feedback release. Use the selected database, never a hardcoded USE."""
import sys
from hardening import ROOT, render
from factory import OBJECTS as FACTORY

OBJECTS = {
    2: "v_downtime_30d v_kpi_dashboard v_export_bookkeeper_sales v_export_tally_sales",
    4: "sp_note_transport sp_sales_order_create",
    5: "sp_qc_submit sp_dispatch_scan",
    6: ("sp_recalc_sales_invoice sp_recalc_purchase_invoice sp_sales_invoice_create sp_sales_invoice_submit "
        "sp_sales_invoice_cancel sp_purchase_invoice_create sp_purchase_invoice_submit sp_purchase_invoice_cancel "
        "sp_payment_submit sp_payment_cancel"),
    7: ("sp_order_detail_page sp_dashboard sp_customer_get sp_workstation_get sp_order_list sp_export_tally sp_delivery_note_page "
        "sp_sales_invoice_get sp_purchase_invoice_get sp_payment_list"),
    8: "trg_soi_calc_ins trg_soi_calc_upd",
    10: "sp_gl_post_payment",
    11: "sp_books_dashboard sp_gst_sales_register",
    14: "factory_holidays sp_calendar_save sp_plan_board sp_job_card_plan_get sp_check_booking",
    16: "sp_buying_advice",
    19: "fn_qc_colour_key fn_qc_choices sp_qc_sheet_add_row sp_qc_sheet_get",
    22: "sp_order_step",
    23: "sp_pipeline_detail sp_quote_order",
    25: "sp_order_schedule sp_schedule_detail sp_validate_slots",
    27: "qc_capa sp_qc_batch sp_qc_report sp_rework_step sp_qc_release_check sp_qc_decide",
    28: "sp_qc_daily_open",
    30: "v_collection_orders v_collection_queue sp_collection_reminders sp_collection_save sp_collection_page",
}


def upgrade():
    yield from render({2: "shipment_invoices", 30: "training_orders"})
    for number in (32, 34, 35):
        sql = next(ROOT.glob(f"{number}_*.sql")).read_text(encoding="utf-8")
        yield sql.replace("USE hpos;", "")
    yield from render(FACTORY)
    yield from render(OBJECTS)


if __name__ == "__main__":
    sys.stdout.buffer.write(("\n".join(upgrade()) + "\n").encode("utf-8"))
