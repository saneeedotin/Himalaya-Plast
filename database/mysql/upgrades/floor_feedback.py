"""Render the floor feedback upgrade for an existing install with files 01–30."""
import sys
from hardening import render

OBJECTS = {
    2: "v_order_inventory",
    26: ("carton_materials sp_carton_material_save sp_run_carton sp_run_transfers sp_run_transfer sp_production_cartons_page "
         "sp_production_cartons sp_run_detail_page sp_run_detail"),
    4: ("sp_check_party_phone sp_customer_save sp_supplier_save sp_sales_order_create "
        "sp_bom_save sp_item_save"),
    11: "v_books_totals sp_books_dashboard",
    15: "sp_customer_lead_save",
    16: "v_rm_usage v_rm_advice sp_buying_create_po",
    19: "fn_qc_choices sp_qc_sheet_add_row sp_qc_sheet_get",
    22: "sp_order_step sp_order_journey_page sp_order_journey",
    23: "sp_check_open_enquiry sp_enquiry_create sp_quote_order",
    24: "sp_enquiry_update",
    27: "sp_qc_batch sp_qc_decide",
    29: ("v_pack_batches sp_packing_get_page sp_packing_get sp_packing_check "
         "sp_packing_shipment sp_packing_finish"),
    7: ("sp_order_detail_page sp_order_detail sp_dashboard sp_inventory_status sp_item_list sp_item_get sp_delivery_note_page sp_delivery_note_get "
        "sp_search_records sp_search sp_search_suggest"),
}

if __name__ == "__main__":
    sys.stdout.buffer.write(("\n".join(render(OBJECTS)) + "\n").encode("utf-8"))
