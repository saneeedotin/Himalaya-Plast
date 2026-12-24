"""Render the 5d7a2b7 upgrade from canonical definitions. Pipe to a reviewed SQL file."""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1]
OBJECTS = {
    25: "replacement_runs v_released_work v_schedule_busy sp_order_schedule",
    26: "v_original_targets v_run_targets v_run_summary sp_run_transfers sp_run_transfer",
    14: "sp_check_booking sp_job_card_plan sp_job_card_unplan",
    4: ("sp_shortage_draft sp_po_create_for_shortage sp_note_transport sp_work_order_update "
        "sp_work_order_delete sp_job_card_create sp_job_card_set_status sp_job_card_delete sp_production_record"),
    5: "sp_dispatch_scan",
    6: ("sp_recalc_sales_invoice sp_recalc_purchase_invoice sp_sales_invoice_cancel sp_purchase_invoice_cancel "
        "sp_payment_cancel push_delivered sp_push_record sp_push_pending sp_push_targets"),
    7: "sp_work_order_list sp_work_order_get",
    22: "sp_order_step",
    27: "sp_qc_report sp_replace_scrap",
    30: "collection_archive sp_collection_archive sp_collection_page sp_collection_lookup",
}


def render(objects=OBJECTS):
    yield "SET NAMES utf8mb4;\nDELIMITER $$"
    for number, names in objects.items():
        sql = next(ROOT.glob(f"{number:02}_*.sql")).read_text(encoding="utf-8")
        for name in names.split():
            kind = ("PROCEDURE" if name.startswith("sp_") else
                    "TRIGGER" if name.startswith("trg_") else
                    "FUNCTION" if name.startswith("fn_") else
                    "OR REPLACE VIEW" if name.startswith("v_") else "TABLE IF NOT EXISTS")
            end = r"\$\$" if kind in ("PROCEDURE", "FUNCTION", "TRIGGER") else r"(?:;|\$\$)$"
            pattern = rf"^CREATE {kind} {name}\b.*?{end}"
            definition, = re.findall(pattern, sql, re.MULTILINE | re.DOTALL)
            if kind in ("PROCEDURE", "FUNCTION", "TRIGGER"):
                yield f"DROP {kind} IF EXISTS {name} $$"
            yield definition.rstrip(";$ ") + " $$"
    yield "DELIMITER ;"


if __name__ == "__main__":
    import sys
    sys.stdout.buffer.write(("\n".join(render()) + "\n").encode("utf-8"))
