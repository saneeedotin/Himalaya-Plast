"""Render the carton, retained production and packing changes from canonical SQL."""
from hardening import render

OBJECTS = {
    26: ("run_retained carton_standards v_run_summary sp_run_detail_page sp_carton_standard_save "
         "sp_run_retain sp_run_carton"),
    29: "v_pack_cartons v_pack_batches sp_packing_get_page sp_packing_check sp_packing_shipment",
    4: "sp_job_card_set_status sp_work_order_update sp_stock_receive_rm_bag",
    5: "sp_delivery_note_create_and_pack sp_carton_serialize",
    7: "sp_item_get",
}

if __name__ == "__main__":
    import sys
    sys.stdout.buffer.write(("\n".join(render(OBJECTS)) + "\n").encode("utf-8"))
