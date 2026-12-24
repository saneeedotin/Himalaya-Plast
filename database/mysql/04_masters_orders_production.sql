-- =============================================================================
-- HPOS Factory OS  |  04_masters_orders_production.sql
-- Masters (customers, suppliers, items, workstations, BOM), sales orders with the
-- strict material gate, work orders, job cards, shop-floor logging.
-- Error messages stay under 128 characters (MySQL limit for MESSAGE_TEXT).
-- =============================================================================
USE hpos;

DELIMITER $$

-- =============================================================================
-- MASTERS
-- =============================================================================

DROP PROCEDURE IF EXISTS sp_check_party_phone $$
CREATE PROCEDURE sp_check_party_phone(IN p_phone VARCHAR(40))
BEGIN
  IF NULLIF(TRIM(p_phone),'') IS NOT NULL AND
    (TRIM(p_phone) NOT REGEXP '^[+]?[0-9() -]+$' OR
     CHAR_LENGTH(REGEXP_REPLACE(p_phone,'[^0-9]','')) NOT BETWEEN 7 AND 15) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Use 7 to 15 phone digits, with optional spaces, parentheses, hyphens and a leading +.';
  END IF;
END $$

-- Create (p_id NULL) or update (p_id set).  Returns the id in p_out_id.
DROP PROCEDURE IF EXISTS sp_customer_save $$
CREATE PROCEDURE sp_customer_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_name VARCHAR(190), IN p_gstin VARCHAR(15),
  IN p_email VARCHAR(190), IN p_phone VARCHAR(40), OUT p_out_id CHAR(36))
BEGIN
  IF p_id IS NULL THEN
    CALL sp_require_permission(p_actor, 'Customers', 'create');
    CALL sp_check_party_phone(p_phone);
    SET p_out_id = UUID();
    INSERT INTO customers (id, name, gstin, email, phone)
    VALUES (p_out_id, p_name, NULLIF(p_gstin,''), NULLIF(p_email,''), NULLIF(p_phone,''));
    CALL sp_audit(p_actor, 'CUSTOMER_CREATED', NULL, JSON_OBJECT('customerId', p_out_id));
  ELSE
    CALL sp_require_permission(p_actor, 'Customers', 'update');
    CALL sp_check_party_phone(p_phone);
    UPDATE customers SET name = p_name, gstin = NULLIF(p_gstin,''),
           email = NULLIF(p_email,''), phone = NULLIF(p_phone,'')
     WHERE id = p_id;
    SET p_out_id = p_id;
    CALL sp_audit(p_actor, 'CUSTOMER_UPDATED', NULL, JSON_OBJECT('customerId', p_id));
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_customer_delete $$
CREATE PROCEDURE sp_customer_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Customers', 'delete');
  IF EXISTS (SELECT 1 FROM sales_orders WHERE customer_id = p_id)
     OR EXISTS (SELECT 1 FROM sales_invoices WHERE customer_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer has orders or invoices and cannot be deleted';
  END IF;
  DELETE FROM customers WHERE id = p_id;
  CALL sp_audit(p_actor, 'CUSTOMER_DELETED', NULL, JSON_OBJECT('customerId', p_id));
END $$

DROP PROCEDURE IF EXISTS sp_customer_follow_up_log $$
CREATE PROCEDURE sp_customer_follow_up_log(
  IN p_actor CHAR(36), IN p_customer_id CHAR(36), IN p_notes TEXT,
  IN p_expected_next DATETIME, IN p_reminder DATETIME, OUT p_out_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Customers', 'update');
  SET p_out_id = UUID();
  INSERT INTO customer_follow_ups
    (id, customer_id, notes, expected_next_order_date, reminder_date, assigned_user_id,
     last_order_date)
  VALUES
    (p_out_id, p_customer_id, p_notes, p_expected_next, p_reminder, p_actor,
     (SELECT MAX(transaction_date) FROM sales_orders WHERE customer_id = p_customer_id));
END $$

DROP PROCEDURE IF EXISTS sp_customer_follow_up_set_status $$
CREATE PROCEDURE sp_customer_follow_up_set_status(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_status VARCHAR(20))
BEGIN
  CALL sp_require_permission(p_actor, 'Customers', 'update');
  IF p_status NOT IN ('PENDING','COMPLETED','DISMISSED') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid follow-up status';
  END IF;
  UPDATE customer_follow_ups SET reminder_status = p_status WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_customer_follow_up_delete $$
CREATE PROCEDURE sp_customer_follow_up_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Customers', 'update');
  DELETE FROM customer_follow_ups WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_supplier_save $$
CREATE PROCEDURE sp_supplier_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_name VARCHAR(190), IN p_gstin VARCHAR(15),
  IN p_email VARCHAR(190), IN p_phone VARCHAR(40), IN p_status VARCHAR(20), OUT p_out_id CHAR(36))
BEGIN
  IF p_id IS NULL THEN
    CALL sp_require_permission(p_actor, 'Suppliers', 'create');
    CALL sp_check_party_phone(p_phone);
    SET p_out_id = UUID();
    INSERT INTO suppliers (id, name, gstin, email, phone, status)
    VALUES (p_out_id, p_name, NULLIF(p_gstin,''), NULLIF(p_email,''), NULLIF(p_phone,''), IFNULL(p_status,'ACTIVE'));
  ELSE
    CALL sp_require_permission(p_actor, 'Suppliers', 'update');
    CALL sp_check_party_phone(p_phone);
    UPDATE suppliers SET name = p_name, gstin = NULLIF(p_gstin,''), email = NULLIF(p_email,''),
           phone = NULLIF(p_phone,''), status = IFNULL(p_status, status)
     WHERE id = p_id;
    SET p_out_id = p_id;
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_supplier_delete $$
CREATE PROCEDURE sp_supplier_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Suppliers', 'delete');
  IF EXISTS (SELECT 1 FROM purchase_orders WHERE supplier_id = p_id)
     OR EXISTS (SELECT 1 FROM purchase_invoices WHERE supplier_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Supplier has purchase records; mark it INACTIVE instead';
  END IF;
  DELETE FROM suppliers WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_supplier_lead_save $$
CREATE PROCEDURE sp_supplier_lead_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_company VARCHAR(190), IN p_contact VARCHAR(190),
  IN p_material VARCHAR(190), IN p_source VARCHAR(100), IN p_status VARCHAR(20),
  IN p_next_follow_up DATETIME, IN p_notes TEXT, OUT p_out_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Suppliers', IF(p_id IS NULL, 'create', 'update'));
  IF p_id IS NULL THEN
    SET p_out_id = UUID();
    INSERT INTO supplier_leads (id, company_name, contact_name, material, source, status, next_follow_up, notes, owner_id)
    VALUES (p_out_id, p_company, p_contact, p_material, p_source, IFNULL(p_status,'NEW'), p_next_follow_up, p_notes, p_actor);
  ELSE
    UPDATE supplier_leads SET company_name = p_company, contact_name = p_contact, material = p_material,
           source = p_source, status = IFNULL(p_status, status), next_follow_up = p_next_follow_up, notes = p_notes
     WHERE id = p_id;
    SET p_out_id = p_id;
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_item_save $$
CREATE PROCEDURE sp_item_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_code VARCHAR(60), IN p_name VARCHAR(255),
  IN p_category VARCHAR(30), IN p_uom VARCHAR(20), IN p_hsn VARCHAR(12),
  IN p_standard_cost DECIMAL(16,2), IN p_min_stock DECIMAL(16,3), IN p_qc_template JSON,
  OUT p_out_id CHAR(36))
BEGIN
  IF p_id IS NULL THEN
    CALL sp_require_permission(p_actor, 'Items', 'create');
    SET p_out_id = UUID();
    INSERT INTO items (id, code, name, category, uom, hsn_code, standard_cost, min_stock_level, qc_template)
    VALUES (p_out_id, p_code, p_name, p_category, p_uom, NULLIF(p_hsn,''),
            IFNULL(p_standard_cost,0), IFNULL(p_min_stock,0), p_qc_template);
  ELSE
    CALL sp_require_permission(p_actor, 'Items', 'update');
    IF EXISTS(SELECT 1 FROM carton_materials m JOIN items i ON i.id=m.item_id
        WHERE (m.product_id=p_id AND p_category<>'FINISHED_GOODS')
           OR (m.item_id=p_id AND (p_category<>'PACKAGING' OR i.uom<>p_uom))) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Remove the carton material setup before changing its category or stock unit.';
    END IF;
    UPDATE items SET code = p_code, name = p_name, category = p_category, uom = p_uom,
           hsn_code = NULLIF(p_hsn,''), standard_cost = IFNULL(p_standard_cost,0),
           min_stock_level = IFNULL(p_min_stock,0), qc_template = p_qc_template
     WHERE id = p_id;
    SET p_out_id = p_id;
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_item_delete $$
CREATE PROCEDURE sp_item_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Items', 'delete');
  IF EXISTS (SELECT 1 FROM stock_ledger_entries WHERE item_id = p_id)
     OR EXISTS (SELECT 1 FROM sales_order_items WHERE item_id = p_id)
     OR EXISTS (SELECT 1 FROM purchase_order_items WHERE item_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Item is used in transactions and cannot be deleted';
  END IF;
  DELETE FROM items WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_workstation_save $$
CREATE PROCEDURE sp_workstation_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_code VARCHAR(40), IN p_name VARCHAR(190),
  IN p_hourly_rate DECIMAL(16,2), IN p_status VARCHAR(20), OUT p_out_id CHAR(36))
BEGIN
  IF p_id IS NULL THEN
    CALL sp_require_permission(p_actor, 'Workstations', 'create');
    SET p_out_id = UUID();
    INSERT INTO workstations (id, code, name, hourly_rate, status)
    VALUES (p_out_id, p_code, p_name, IFNULL(p_hourly_rate,0), IFNULL(p_status,'IDLE'));
  ELSE
    CALL sp_require_permission(p_actor, 'Workstations', 'update');
    UPDATE workstations SET code = p_code, name = p_name, hourly_rate = IFNULL(p_hourly_rate,0),
           status = IFNULL(p_status, status)
     WHERE id = p_id;
    SET p_out_id = p_id;
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_workstation_delete $$
CREATE PROCEDURE sp_workstation_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Workstations', 'delete');
  IF EXISTS (SELECT 1 FROM job_cards WHERE workstation_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Workstation has job cards and cannot be deleted';
  END IF;
  DELETE FROM workstations WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_die_save $$
CREATE PROCEDURE sp_die_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_code VARCHAR(40), IN p_name VARCHAR(190),
  IN p_threshold DECIMAL(12,2), IN p_status VARCHAR(20), OUT p_out_id CHAR(36))
BEGIN
  IF p_id IS NULL THEN
    CALL sp_require_permission(p_actor, 'Workstations', 'create');
    SET p_out_id = UUID();
    INSERT INTO dies (id, code, name, maintenance_threshold_hours, status)
    VALUES (p_out_id, p_code, p_name, IFNULL(p_threshold, 5000), IFNULL(p_status, 'ACTIVE'));
  ELSE
    CALL sp_require_permission(p_actor, 'Workstations', 'update');
    UPDATE dies SET code = p_code, name = p_name,
           maintenance_threshold_hours = IFNULL(p_threshold, maintenance_threshold_hours),
           status = IFNULL(p_status, status)
     WHERE id = p_id;
    SET p_out_id = p_id;
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_die_delete $$
CREATE PROCEDURE sp_die_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Workstations', 'delete');
  IF EXISTS (SELECT 1 FROM job_cards WHERE die_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Die is used on job cards and cannot be deleted';
  END IF;
  DELETE FROM dies WHERE id = p_id;
END $$

-- p_materials: '[{"rmItemId":"...","qtyPerUnit":0.052}, ...]'
DROP PROCEDURE IF EXISTS sp_bom_save $$
CREATE PROCEDURE sp_bom_save(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_name VARCHAR(190), IN p_fg_item_id CHAR(36),
  IN p_output_qty DECIMAL(16,3), IN p_scrap_factor DECIMAL(6,4), IN p_materials JSON,
  OUT p_out_id CHAR(36))
BEGIN
  DECLARE v_expected INT DEFAULT IFNULL(JSON_LENGTH(p_materials), 0);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'BOMs', IF(p_id IS NULL, 'create', 'update'));
  IF v_expected = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A BOM needs at least one raw material';
  END IF;

  START TRANSACTION;
    IF NOT EXISTS(SELECT 1 FROM items WHERE id=p_fg_item_id FOR UPDATE) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a finished product.';
    END IF;
    IF p_id IS NULL THEN
      SET p_out_id = UUID();
      INSERT INTO boms (id, name, fg_item_id, output_qty, scrap_factor)
      VALUES (p_out_id, p_name, p_fg_item_id, IFNULL(p_output_qty,1), IFNULL(p_scrap_factor,0.025));
    ELSE
      SET p_out_id = p_id;
      UPDATE boms SET name = p_name, fg_item_id = p_fg_item_id,
             output_qty = IFNULL(p_output_qty,1), scrap_factor = IFNULL(p_scrap_factor,0.025)
       WHERE id = p_id;
      DELETE FROM bom_items WHERE bom_id = p_id;
    END IF;

    INSERT INTO bom_items (bom_id, rm_item_id, qty_per_unit)
    SELECT p_out_id, i.id, jt.qty_per_unit
      FROM JSON_TABLE(p_materials, '$[*]' COLUMNS (
             rm_item_id   CHAR(36)      PATH '$.rmItemId',
             qty_per_unit DECIMAL(14,6) PATH '$.qtyPerUnit')) jt
      JOIN items i ON i.id = (jt.rm_item_id COLLATE utf8mb4_unicode_ci);
    IF ROW_COUNT() <> v_expected THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'One or more BOM raw materials were not found';
    END IF;
    IF EXISTS(SELECT 1 FROM bom_items b JOIN carton_materials m ON m.item_id=b.rm_item_id
      WHERE b.bom_id=p_out_id AND m.product_id=p_fg_item_id) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A carton material cannot also be consumed through the production recipe.';
    END IF;
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_bom_delete $$
CREATE PROCEDURE sp_bom_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'BOMs', 'delete');
  DELETE FROM boms WHERE id = p_id;
END $$

-- =============================================================================
-- SALES ORDERS
-- p_items = '[{"itemId":"...","qty":500,"rate":34.5}, ...]'
-- Line amounts and the order total are maintained by triggers (08). The "only DRAFT orders
-- are editable" rule is enforced in the procedures below.
-- =============================================================================
DROP PROCEDURE IF EXISTS sp_sales_order_create $$
CREATE PROCEDURE sp_sales_order_create(
  IN p_actor CHAR(36), IN p_customer_id CHAR(36), IN p_customer_name VARCHAR(190),
  IN p_customer_gstin VARCHAR(15), IN p_delivery_date DATETIME, IN p_approval_method VARCHAR(20),
  IN p_notes TEXT, IN p_items JSON, OUT p_out_id CHAR(36))
BEGIN
  DECLARE v_expected INT DEFAULT IFNULL(JSON_LENGTH(p_items), 0);
  DECLARE v_no VARCHAR(60);
  DECLARE v_name VARCHAR(190);
  DECLARE v_intake JSON;
  DECLARE v_file CHAR(36);
  DECLARE v_ref VARCHAR(100);
  DECLARE v_date DATE;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'SalesOrders', 'create');
  -- Manual and uploaded POs commit the order and approval request together. The unique
  -- file and customer PO keys roll back a competing submission, including its SO.
  IF JSON_TYPE(p_items)='OBJECT' THEN
    CALL sp_require_permission(p_actor,'SalesOrders','update');
    SET v_intake=JSON_EXTRACT(p_items,'$.po');
    SET v_file=JSON_UNQUOTE(JSON_EXTRACT(v_intake,'$.file'));
    SET v_ref=NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(v_intake,'$.number'))),'');
    SET v_date=JSON_UNQUOTE(JSON_EXTRACT(v_intake,'$.date'));
    SET p_items=JSON_EXTRACT(p_items,'$.lines');
    SET v_expected=COALESCE(JSON_LENGTH(p_items),0);
    IF v_ref IS NULL OR v_date IS NULL OR p_customer_id IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A customer PO needs a customer, number and date.';
    END IF;
    IF (v_file IS NOT NULL OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(v_intake,'$.source')),'')<>'manual')
        AND NOT EXISTS(SELECT 1 FROM customer_po_files WHERE id=v_file) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a valid customer PO document.';
    END IF;
    IF v_date>CURDATE() THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer PO date cannot be in the future.';
    END IF;
    IF EXISTS(SELECT 1 FROM customer_pos WHERE customer_id=p_customer_id AND po_number=v_ref) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This customer PO is already linked to an order. Review the existing order instead.';
    END IF;
  END IF;
  IF v_expected = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An order needs at least one line item';
  END IF;

  SET v_name = NULLIF(p_customer_name, '');
  IF v_name IS NULL AND p_customer_id IS NOT NULL THEN
    SELECT name INTO v_name FROM customers WHERE id = p_customer_id;
  END IF;
  IF v_name IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer name is required';
  END IF;

  START TRANSACTION;
    CALL sp_next_doc_no('SO', v_no);
    SET p_out_id = UUID();
    INSERT INTO sales_orders
      (id, order_number, customer_id, customer_name, customer_gstin, delivery_date,
       approval_method, status, notes)
    VALUES
      (p_out_id, v_no, p_customer_id, v_name, NULLIF(p_customer_gstin,''), p_delivery_date,
       IFNULL(p_approval_method,'WHATSAPP'), 'DRAFT', p_notes);

    INSERT INTO sales_order_items (sales_order_id, item_id, qty, rate)
    SELECT p_out_id, i.id, jt.qty, jt.rate
      FROM JSON_TABLE(p_items, '$[*]' COLUMNS (
             item_id CHAR(36) PATH '$.itemId',
             qty     DECIMAL(16,3) PATH '$.qty',
             rate    DECIMAL(16,2) PATH '$.rate')) jt
      JOIN items i ON i.id = (jt.item_id COLLATE utf8mb4_unicode_ci);
    IF ROW_COUNT() <> v_expected THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'One or more order items were not found';
    END IF;
    INSERT INTO order_events(order_id,actor_id,action) VALUES(p_out_id,p_actor,'CREATED');
    IF v_intake IS NOT NULL THEN
      CALL sp_check_po_reference(p_customer_id,v_ref,p_out_id);
      INSERT INTO customer_pos(order_id,customer_id,po_number,po_date,file_id)
      VALUES(p_out_id,p_customer_id,v_ref,v_date,v_file);
      UPDATE sales_orders SET status='PENDING_APPROVAL' WHERE id=p_out_id;
      INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
      VALUES(p_out_id,p_actor,'SUBMIT',CONCAT(v_ref,' · Revision 1'),
        JSON_OBJECT('document',v_intake,'customer',p_customer_id,'delivery',p_delivery_date,'items',p_items,'notes',p_notes));
    END IF;
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_sales_order_update $$
CREATE PROCEDURE sp_sales_order_update(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_customer_id CHAR(36), IN p_customer_name VARCHAR(190),
  IN p_customer_gstin VARCHAR(15), IN p_delivery_date DATETIME, IN p_approval_method VARCHAR(20),
  IN p_notes TEXT, IN p_items JSON)
BEGIN
  DECLARE v_expected INT DEFAULT IFNULL(JSON_LENGTH(p_items), 0);
  DECLARE v_status VARCHAR(30);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'SalesOrders', 'update');
  IF v_expected = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An order needs at least one line item';
  END IF;

  START TRANSACTION;
    SELECT status INTO v_status FROM sales_orders WHERE id = p_id FOR UPDATE;
    IF v_status IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order not found';
    END IF;
    IF v_status NOT IN ('DRAFT','PROFORMA_SENT') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only drafts and open quotations can be edited';
    END IF;

    INSERT INTO order_events(order_id,actor_id,action) VALUES(p_id,p_actor,'EDITED');
    UPDATE sales_orders
       SET customer_id = p_customer_id, customer_name = p_customer_name,
           customer_gstin = NULLIF(p_customer_gstin,''), delivery_date = p_delivery_date,
           approval_method = IFNULL(p_approval_method, approval_method), notes = p_notes
     WHERE id = p_id;

    DELETE FROM sales_order_items WHERE sales_order_id = p_id;
    INSERT INTO sales_order_items (sales_order_id, item_id, qty, rate)
    SELECT p_id, i.id, jt.qty, jt.rate
      FROM JSON_TABLE(p_items, '$[*]' COLUMNS (
             item_id CHAR(36) PATH '$.itemId',
             qty     DECIMAL(16,3) PATH '$.qty',
             rate    DECIMAL(16,2) PATH '$.rate')) jt
      JOIN items i ON i.id = (jt.item_id COLLATE utf8mb4_unicode_ci);
    IF ROW_COUNT() <> v_expected THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'One or more order items were not found';
    END IF;
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_sales_order_delete $$
CREATE PROCEDURE sp_sales_order_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  DECLARE v_status VARCHAR(30);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor, 'SalesOrders', 'delete');
  SELECT status INTO v_status FROM sales_orders WHERE id = p_id;
  IF v_status IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order not found';
  END IF;
  IF v_status NOT IN ('DRAFT','PROFORMA_SENT','CANCELLED') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only draft or cancelled orders can be deleted';
  END IF;
  IF EXISTS (SELECT 1 FROM customer_pos WHERE order_id=p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Orders with a submitted customer PO are retained for history';
  END IF;
  IF EXISTS (SELECT 1 FROM delivery_notes WHERE sales_order_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order has delivery notes and cannot be deleted';
  END IF;
  START TRANSACTION;
    DELETE FROM stock_reservations WHERE sales_order_id = p_id;
    DELETE FROM sales_orders WHERE id = p_id;
    CALL sp_audit(p_actor, 'SALES_ORDER_DELETED', NULL, JSON_OBJECT('orderId', p_id));
  COMMIT;
END $$

-- Material check for the order cockpit (also the "why was my confirm refused" detail)
DROP PROCEDURE IF EXISTS sp_check_material_availability $$
CREATE PROCEDURE sp_check_material_availability(IN p_actor CHAR(36), IN p_order_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'SalesOrders', 'read');
  SELECT rm_item_id, rm_code, rm_name, rm_uom,
         ROUND(required_qty, 2)      AS required_qty,
         ROUND(physical_stock, 2)    AS physical_stock,
         ROUND(reserved_by_others,2) AS reserved_stock,
         ROUND(available_stock, 2)   AS available_stock,
         deficit_qty, status
    FROM v_order_material_check
   WHERE sales_order_id = p_order_id
   ORDER BY rm_code;
END $$

-- -----------------------------------------------------------------------------
-- Production release: reserve stock only when 100 % of the raw material exists.
-- Everything happens in one transaction; the raw-material item rows are locked
-- first, so two people confirming orders that need the same compound cannot both
-- succeed on the same stock (the old app could double-allocate).
-- -----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS sp_sales_order_confirm $$
CREATE PROCEDURE sp_sales_order_confirm(
  IN p_actor CHAR(36), IN p_order_id CHAR(36), IN p_approval_method VARCHAR(20), IN p_notes TEXT)
BEGIN
  CALL sp_release_order(p_actor,p_order_id,NULL);
END $$

DROP PROCEDURE IF EXISTS sp_release_order $$
CREATE PROCEDURE sp_release_order(IN p_actor CHAR(36),IN p_order_id CHAR(36),IN p_version INT)
BEGIN
  DECLARE v_status   VARCHAR(30);
  DECLARE v_number   VARCHAR(40);
  DECLARE v_missing_bom_code VARCHAR(60);
  DECLARE v_deficits INT DEFAULT 0;
  DECLARE v_locked   INT DEFAULT 0;
  DECLARE v_reserved INT DEFAULT 0;
  DECLARE v_item_id  CHAR(36);
  DECLARE v_qty      DECIMAL(16,3);
  DECLARE v_wo_no    VARCHAR(60);
  DECLARE v_wo_id CHAR(36);
  DECLARE v_line CHAR(36);
  DECLARE v_scheduled BOOLEAN DEFAULT FALSE;
  DECLARE v_done     TINYINT DEFAULT 0;
  DECLARE v_msg      VARCHAR(255);
  DECLARE cur_fg CURSOR FOR
    SELECT soi.id, soi.item_id, soi.qty
      FROM sales_order_items soi JOIN items i ON i.id = soi.item_id
     WHERE soi.sales_order_id = p_order_id AND i.category = 'FINISHED_GOODS';
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'SalesOrders', 'update');

  -- Read stock and reservations after the item locks, even if earlier reads have run.
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    SELECT status, order_number INTO v_status, v_number
      FROM sales_orders WHERE id = p_order_id FOR UPDATE;
    IF v_status IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Order not found';
    END IF;
    IF v_status <> 'PLANNED' OR NOT EXISTS (SELECT 1 FROM customer_pos WHERE order_id=p_order_id) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Owner approval and production planning are required before release';
    END IF;

    SET v_scheduled=EXISTS(SELECT 1 FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id
      WHERE l.sales_order_id=p_order_id);
    IF v_scheduled THEN
      IF NOT (p_version <=> (SELECT COUNT(*) FROM order_events WHERE order_id=p_order_id AND action='PLAN')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Schedule changed. Review the latest plan before release.';
      END IF;
      CALL sp_validate_slots(p_order_id);
      IF EXISTS(SELECT 1 FROM sales_order_items l JOIN production_slots s ON s.line_id=l.id
        LEFT JOIN v_line_recipe r ON r.fg_item_id=l.item_id
        WHERE l.sales_order_id=p_order_id AND NOT (s.recipe <=> r.recipe)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Recipe changed. Check material needs and save the updated plan.';
      END IF;
    END IF;

    SELECT MIN(i.code) INTO v_missing_bom_code
      FROM sales_order_items soi JOIN items i ON i.id = soi.item_id
     WHERE soi.sales_order_id = p_order_id AND i.category = 'FINISHED_GOODS'
       AND NOT EXISTS (SELECT 1 FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id
                        WHERE b.fg_item_id = i.id);
    IF v_missing_bom_code IS NOT NULL THEN
      SET v_msg = CONCAT('Set up a bill of materials with at least one ingredient for ', v_missing_bom_code, ' before confirming this order.');
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
    END IF;

    -- lock every raw material this order needs (serialises competing confirmations)
    SELECT COUNT(*) INTO v_locked FROM items
     WHERE id IN (SELECT rm_item_id FROM v_order_material_requirement WHERE sales_order_id = p_order_id)
     FOR UPDATE;

    SELECT COUNT(*) INTO v_deficits FROM v_order_material_check
     WHERE sales_order_id = p_order_id AND status = 'DEFICIT';
    IF v_deficits > 0 THEN
      SET v_msg = CONCAT('Strict Hard Gate: raw material deficit on ', v_deficits,
                         ' item(s). Create a Purchase Order first.');
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
    END IF;

    IF v_scheduled AND EXISTS (SELECT 1 FROM v_schedule_material WHERE sales_order_id=p_order_id AND short_qty>0) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Earlier plans need the same material. Review priority or receive the shortage before release.';
    END IF;
    UPDATE sales_orders
       SET status = 'CONFIRMED',
           confirmed_at = NOW(3), confirmed_by_id = p_actor
     WHERE id = p_order_id;

    -- fresh reservations for this order
    DELETE FROM stock_reservations WHERE sales_order_id = p_order_id;
    INSERT INTO stock_reservations (item_id, sales_order_id, quantity, status)
    SELECT rm_item_id, p_order_id, ROUND(required_qty, 3), 'RESERVED'
      FROM v_order_material_check
     WHERE sales_order_id = p_order_id AND required_qty > 0;
    SET v_reserved = ROW_COUNT();

    -- auto-create one work order per finished-good line (if none exist yet)
    IF NOT EXISTS (SELECT 1 FROM work_orders WHERE sales_order_id = p_order_id) THEN
      SET v_done = 0;
      OPEN cur_fg;
      fg_loop: LOOP
        FETCH cur_fg INTO v_line, v_item_id, v_qty;
        IF v_done = 1 THEN LEAVE fg_loop; END IF;
        CALL sp_next_doc_no('PROD-WO', v_wo_no);
        SET v_wo_id=UUID();
        INSERT INTO work_orders (id, work_order_number, sales_order_id, fg_item_id, planned_qty, status)
        VALUES (v_wo_id,v_wo_no, p_order_id, v_item_id, v_qty, 'PENDING');
        IF v_scheduled THEN
          UPDATE production_slots SET work_order_id=v_wo_id WHERE line_id=v_line;
          INSERT INTO job_cards(work_order_id,workstation_id,die_id,planned_start,planned_end)
            SELECT v_wo_id,machine_id,die_id,start_day,end_day FROM production_slots WHERE line_id=v_line;
        END IF;
      END LOOP;
      CLOSE cur_fg;
    END IF;

    INSERT INTO order_events(order_id,actor_id,action) VALUES(p_order_id,p_actor,'RELEASED');
    CALL sp_audit(p_actor, 'SALES_ORDER_CONFIRMED', NULL,
      JSON_OBJECT('orderId', p_order_id, 'orderNumber', v_number, 'reservedItemsCount', v_reserved));
  COMMIT;

  SELECT * FROM v_order_summary WHERE id = p_order_id;
END $$

-- Create a draft Purchase Order covering the shortage of an order
DROP PROCEDURE IF EXISTS sp_po_create_for_shortage $$
CREATE PROCEDURE sp_po_create_for_shortage(IN p_actor CHAR(36), IN p_order_id CHAR(36), OUT p_po_id CHAR(36))
BEGIN
  CALL sp_shortage_draft(p_actor,p_order_id,NULL,p_po_id);
END $$

DROP PROCEDURE IF EXISTS sp_shortage_draft $$
CREATE PROCEDURE sp_shortage_draft(IN p_actor CHAR(36), IN p_order_id CHAR(36), IN p_choice CHAR(36), OUT p_po_id CHAR(36))
BEGIN
  DECLARE v_lines JSON;
  DECLARE v_supplier CHAR(36);
  DECLARE v_so_no VARCHAR(40);
  DECLARE v_po_no VARCHAR(60);
  DECLARE v_count INT DEFAULT 0;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'PurchaseOrders', 'create');

  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
  SELECT order_number INTO v_so_no FROM sales_orders WHERE id = p_order_id AND status='PLANNED' FOR UPDATE;
  IF v_so_no IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Complete approval and planning before buying for a shortage';
  END IF;
  SELECT COUNT(*) INTO v_count FROM items WHERE id IN
    (SELECT rm_item_id FROM v_order_material_requirement WHERE sales_order_id=p_order_id) FOR UPDATE;
  IF NOT EXISTS(SELECT 1 FROM v_schedule_material WHERE sales_order_id=p_order_id AND buy_qty>0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='No uncovered shortage. Check stock, incoming orders and existing drafts.';
  END IF;
  SELECT id INTO v_supplier FROM suppliers WHERE id=p_choice AND status='ACTIVE' FOR UPDATE;
  IF v_supplier IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose an active supplier for this shortage.';
  END IF;
  SELECT COUNT(*), JSON_ARRAYAGG(JSON_OBJECT('item',m.rm_item_id,'qty',m.buy_qty,'rate',m.standard_cost))
    INTO v_count,v_lines FROM v_schedule_material m JOIN items i ON i.id=m.rm_item_id
    LEFT JOIN suppliers s ON s.id=i.preferred_supplier_id AND s.status='ACTIVE'
    WHERE m.sales_order_id=p_order_id AND m.buy_qty>0 AND (s.id=v_supplier OR s.id IS NULL);
  IF v_count=0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='No uncovered materials for this supplier.'; END IF;

    CALL sp_next_doc_no('BUY-PO', v_po_no);
    SET p_po_id = UUID();
    INSERT INTO purchase_orders (id, po_number, supplier_id, status, notes)
    VALUES (p_po_id, v_po_no, v_supplier, 'DRAFT',
            CONCAT('Auto-generated shortage replenishment for Sales Order ', v_so_no,
                   ' (', v_count, ' deficit items)'));

    INSERT INTO purchase_order_items (purchase_order_id, item_id, qty, rate)
    SELECT p_po_id,j.item_id,j.qty,j.rate FROM JSON_TABLE(v_lines,'$[*]' COLUMNS(
      item_id CHAR(36) PATH '$.item',qty DECIMAL(16,3) PATH '$.qty',rate DECIMAL(16,2) PATH '$.rate')) j;
    INSERT INTO shortage_orders(po_id,order_id) VALUES(p_po_id,p_order_id);
    INSERT INTO order_events(order_id,actor_id,action,detail) VALUES(p_order_id,p_actor,'Shortage PO drafted',v_po_no);
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_sales_order_set_status $$
CREATE PROCEDURE sp_sales_order_set_status(
  IN p_actor CHAR(36), IN p_order_id CHAR(36), IN p_status VARCHAR(30),
  IN p_proforma_ref VARCHAR(80), IN p_notes TEXT)
BEGIN
  CALL sp_require_permission(p_actor, 'SalesOrders', 'update');

  BEGIN
    DECLARE v_status VARCHAR(30);
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
    START TRANSACTION;
    SELECT status INTO v_status FROM sales_orders WHERE id=p_order_id FOR UPDATE;
    IF v_status IS NULL OR p_status IS NULL OR NOT (
      (p_status='PROFORMA_SENT' AND v_status IN ('DRAFT','PROFORMA_SENT')) OR
      (p_status='CANCELLED' AND v_status IN ('DRAFT','PROFORMA_SENT','PO_APPROVED','PLANNED','CONFIRMED'))
    ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invalid order status transition'; END IF;
    IF p_status='CANCELLED' THEN
      IF EXISTS(SELECT 1 FROM work_orders w LEFT JOIN job_cards j ON j.work_order_id=w.id
          WHERE w.sales_order_id=p_order_id AND (w.produced_qty>0 OR w.status<>'PENDING' OR j.id IS NOT NULL))
         OR EXISTS(SELECT 1 FROM delivery_notes WHERE sales_order_id=p_order_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Orders with jobs, output or deliveries cannot be cancelled here';
      END IF;
      UPDATE work_orders SET status='CANCELLED' WHERE sales_order_id=p_order_id;
      UPDATE stock_reservations SET status='CANCELLED' WHERE sales_order_id=p_order_id AND status='RESERVED';
    END IF;
    UPDATE sales_orders SET status=p_status,
      proforma_sent_at=IF(p_status='PROFORMA_SENT',NOW(3),proforma_sent_at),
      proforma_ref=IF(p_status='PROFORMA_SENT',p_proforma_ref,proforma_ref)
      WHERE id=p_order_id;
    INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
    SELECT p_order_id,p_actor,p_status,p_proforma_ref,
      IF(p_status='PROFORMA_SENT',JSON_ARRAYAGG(JSON_OBJECT('item',item_id,'qty',qty,'rate',rate)),NULL)
      FROM sales_order_items WHERE sales_order_id=p_order_id;
    COMMIT;
    SELECT * FROM v_order_summary WHERE id=p_order_id;
  END;
END $$

-- Transporter / vehicle / LR details; creates the delivery note if needed
DROP PROCEDURE IF EXISTS sp_note_transport $$
CREATE PROCEDURE sp_note_transport(IN p_actor CHAR(36),IN p_note CHAR(36),IN carrier VARCHAR(190),IN vehicle VARCHAR(40),IN lr VARCHAR(60))
BEGIN
 DECLARE ord CHAR(36); DECLARE prior JSON;
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(p_actor,'Dispatch','create');
 START TRANSACTION;
 SELECT sales_order_id,JSON_OBJECT('carrier',transporter_name,'vehicle',vehicle_number,'lr',lr_number)
 INTO ord,prior FROM delivery_notes WHERE id=p_note FOR UPDATE;
 IF ord IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Delivery note missing'; END IF;
 IF NOT EXISTS(SELECT 1 FROM delivery_notes WHERE id=p_note AND status='DRAFT') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Transport is locked after dispatch.';
 END IF;
 UPDATE delivery_notes SET transporter_name=carrier,vehicle_number=vehicle,lr_number=lr WHERE id=p_note;
 INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
 SELECT ord,p_actor,'Transport updated',dn_number,JSON_OBJECT('before',prior,'carrier',carrier,'vehicle',vehicle,'lr',lr)
 FROM delivery_notes WHERE id=p_note;
 COMMIT;
END $$

-- =============================================================================
-- WORK ORDERS / JOB CARDS
-- =============================================================================
DROP PROCEDURE IF EXISTS sp_work_order_create $$
CREATE PROCEDURE sp_work_order_create(
  IN p_actor CHAR(36), IN p_sales_order_id CHAR(36), IN p_fg_item_id CHAR(36),
  IN p_planned_qty DECIMAL(16,3), IN p_fg_batch_number VARCHAR(80), OUT p_out_id CHAR(36))
BEGIN
  DECLARE v_no VARCHAR(60);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor, 'WorkOrders', 'create');
  START TRANSACTION;
    IF NULLIF(p_sales_order_id,'') IS NOT NULL AND NOT EXISTS(
      SELECT 1 FROM sales_orders WHERE id=p_sales_order_id AND status IN ('CONFIRMED','IN_PRODUCTION') FOR UPDATE
    ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Release the sales order before adding production work'; END IF;
    IF EXISTS(SELECT 1 FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id WHERE l.sales_order_id=p_sales_order_id) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Use the released work order for the scheduled line.';
    END IF;
    CALL sp_next_doc_no('PROD-WO', v_no);
    SET p_out_id = UUID();
    INSERT INTO work_orders (id, work_order_number, sales_order_id, fg_item_id, planned_qty, fg_batch_number)
    VALUES (p_out_id, v_no, NULLIF(p_sales_order_id,''), p_fg_item_id, p_planned_qty, NULLIF(p_fg_batch_number,''));
  COMMIT;
END $$

-- NOTE: the old app wrote a second PRODUCTION ledger entry when a work order was
-- completed. Output is already posted as PRODUCTION_OUTPUT on every meter log, so
-- that doubled finished-goods stock. This version does NOT post it again.
DROP PROCEDURE IF EXISTS sp_work_order_update $$
CREATE PROCEDURE sp_work_order_update(
  IN p_actor CHAR(36), IN p_id CHAR(36), IN p_planned_qty DECIMAL(16,3),
  IN p_status VARCHAR(20), IN p_fg_batch_number VARCHAR(80))
BEGIN
  CALL sp_require_permission(p_actor, 'WorkOrders', 'update');
  IF p_status IS NOT NULL AND p_status NOT IN ('PENDING','IN_PROGRESS','COMPLETED','CANCELLED') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid work order status';
  END IF;
  IF EXISTS(SELECT 1 FROM v_released_work WHERE work_order_id=p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Manage this released work order from its production run.';
  END IF;
  IF EXISTS(SELECT 1 FROM work_orders WHERE id=p_id AND produced_qty>0 AND NULLIF(p_fg_batch_number,'') IS NOT NULL
    AND NOT (fg_batch_number <=> p_fg_batch_number)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='The batch cannot change after production.';
  END IF;
  IF p_status='COMPLETED' AND EXISTS(SELECT 1 FROM v_run_summary WHERE work_order_id=p_id AND good_qty>boxed+retained) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unboxed metres remain. Box them or record storage on the production run first.';
  END IF;
  UPDATE work_orders
     SET planned_qty     = IFNULL(p_planned_qty, planned_qty),
         status          = IFNULL(p_status, status),
         fg_batch_number = IFNULL(NULLIF(p_fg_batch_number,''), fg_batch_number),
         start_date      = IF(p_status = 'IN_PROGRESS' AND start_date IS NULL, NOW(3), start_date),
         end_date        = IF(p_status = 'COMPLETED' AND end_date IS NULL, NOW(3), end_date)
   WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_work_order_delete $$
CREATE PROCEDURE sp_work_order_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'WorkOrders', 'delete');
  IF EXISTS (SELECT 1 FROM v_released_work WHERE work_order_id = p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This work order is linked to a released production plan and cannot be deleted';
  END IF;
  IF EXISTS (SELECT 1 FROM work_orders WHERE id = p_id AND produced_qty > 0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Work order already has production and cannot be deleted';
  END IF;
  DELETE FROM work_orders WHERE id = p_id;
END $$

DROP PROCEDURE IF EXISTS sp_job_card_create $$
CREATE PROCEDURE sp_job_card_create(
  IN p_actor CHAR(36), IN p_work_order_id CHAR(36), IN p_workstation_id CHAR(36),
  IN p_assigned_user CHAR(36), IN p_die_id CHAR(36), OUT p_out_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'WorkOrders', 'create');
  IF EXISTS(SELECT 1 FROM v_released_work WHERE work_order_id=p_work_order_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This scheduled work order already has a job.';
  END IF;
  SET p_out_id = UUID();
  INSERT INTO job_cards (id, work_order_id, workstation_id, assigned_user_id, die_id)
  VALUES (p_out_id, p_work_order_id, p_workstation_id, NULLIF(p_assigned_user,''), NULLIF(p_die_id,''));
END $$

DROP PROCEDURE IF EXISTS sp_job_card_set_status $$
CREATE PROCEDURE sp_job_card_set_status(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_status VARCHAR(20))
BEGIN
  DECLARE v_ws CHAR(36);
  DECLARE v_wo CHAR(36);
  DECLARE v_before VARCHAR(20); DECLARE v_machine VARCHAR(20); DECLARE v_die CHAR(36);
  DECLARE v_order CHAR(36); DECLARE v_state VARCHAR(30); DECLARE v_tool VARCHAR(20);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor, 'Production', 'update');
  IF p_status NOT IN ('QUEUED','ACTIVE','COMPLETED') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid job card status';
  END IF;
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    SELECT workstation_id,work_order_id,status,die_id INTO v_ws,v_wo,v_before,v_die FROM job_cards WHERE id=p_id FOR UPDATE;
    SELECT status INTO v_machine FROM workstations WHERE id=v_ws FOR UPDATE;
    IF v_die IS NOT NULL THEN SELECT status INTO v_tool FROM dies WHERE id=v_die FOR UPDATE; END IF;
    IF EXISTS(SELECT 1 FROM v_released_work WHERE work_order_id=v_wo) THEN
      SELECT o.id,o.status INTO v_order,v_state FROM sales_orders o JOIN work_orders w ON w.sales_order_id=o.id
        WHERE w.id=v_wo FOR UPDATE;
      IF v_state IS NULL OR (v_state NOT IN ('CONFIRMED','IN_PRODUCTION','READY_TO_DISPATCH')
          AND NOT (p_status='COMPLETED' AND v_state IN ('DISPATCH_PREP','DISPATCHED','COMPLETED')))
        OR NOT ((v_before='QUEUED' AND p_status='ACTIVE') OR (v_before='ACTIVE' AND p_status='COMPLETED')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the current released job status.';
      END IF;
      IF v_machine='MAINTENANCE' OR (v_die IS NOT NULL AND v_tool<>'ACTIVE')
        OR EXISTS(SELECT 1 FROM downtime_logs WHERE workstation_id=v_ws AND end_time IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check machine downtime and die availability first.';
      END IF;
      IF p_status='ACTIVE' THEN
        IF EXISTS(SELECT 1 FROM job_cards WHERE status='ACTIVE' AND (workstation_id=v_ws OR die_id=v_die)) THEN
          SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Machine or die is already running another job.';
        END IF;
        IF EXISTS(SELECT 1 FROM v_run_need WHERE job_id=p_id AND target>0 AND held=0)
          OR NOT EXISTS(SELECT 1 FROM v_run_need WHERE job_id=p_id) THEN
          SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Issue each required material to this job before starting.';
        END IF;
        IF (SELECT COUNT(*) FROM job_card_steps WHERE job_card_id=p_id AND step_key IN
            ('MATERIAL_VERIFY','MATERIAL_CHANGE','HOPPER_LOADING','DIE_CHANGE','AIR_PRESSURE'))<5 THEN
          SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Complete the first five setup checks before starting.';
        END IF;
      ELSEIF EXISTS(SELECT 1 FROM work_orders WHERE id=v_wo AND produced_qty<planned_qty) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Record the remaining planned output before completing this job.';
      END IF;
      INSERT INTO order_events(order_id,actor_id,action,detail)
        SELECT v_order,p_actor,IF(p_status='ACTIVE','Job started','Job completed'),work_order_number FROM work_orders WHERE id=v_wo;
    ELSEIF p_status='ACTIVE' AND EXISTS(SELECT 1 FROM job_cards j JOIN v_released_work s ON s.work_order_id=j.work_order_id
      WHERE j.status='ACTIVE' AND (j.workstation_id=v_ws OR j.die_id=v_die)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A scheduled job is using this machine or die.';
    END IF;
    IF p_status='COMPLETED' AND EXISTS(SELECT 1 FROM v_run_summary WHERE job_card_id=p_id AND good_qty>boxed+retained) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unboxed metres remain. Box them or record storage on the production run first.';
    END IF;
    UPDATE job_cards
       SET status = p_status,
           started_at   = IF(p_status = 'ACTIVE' AND started_at IS NULL, NOW(3), started_at),
           completed_at = IF(p_status = 'COMPLETED', NOW(3), completed_at)
     WHERE id = p_id;
    SELECT workstation_id, work_order_id INTO v_ws, v_wo FROM job_cards WHERE id = p_id;
    IF p_status = 'ACTIVE' THEN
      UPDATE workstations SET status = 'RUNNING' WHERE id = v_ws;
      UPDATE work_orders SET status = 'IN_PROGRESS', start_date = IFNULL(start_date, NOW(3))
       WHERE id = v_wo AND status = 'PENDING';
    ELSEIF p_status = 'COMPLETED' THEN
      UPDATE workstations SET status = 'IDLE'
       WHERE id = v_ws AND NOT EXISTS (SELECT 1 FROM job_cards WHERE workstation_id = v_ws AND status = 'ACTIVE');
      -- the last job card is done and the planned quantity is made: the work order is complete
      UPDATE work_orders SET status = 'COMPLETED', end_date = IFNULL(end_date, NOW(3))
       WHERE id = v_wo AND status IN ('PENDING','IN_PROGRESS') AND produced_qty >= planned_qty
         AND NOT EXISTS (SELECT 1 FROM job_cards WHERE work_order_id = v_wo AND status IN ('QUEUED','ACTIVE'));
    END IF;
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_job_card_delete $$
CREATE PROCEDURE sp_job_card_delete(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'WorkOrders', 'delete');
  IF EXISTS(SELECT 1 FROM job_cards j JOIN v_released_work s ON s.work_order_id=j.work_order_id WHERE j.id=p_id) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A released job must stay with its order line.';
  END IF;
  IF EXISTS (SELECT 1 FROM job_cards WHERE id = p_id AND (good_qty > 0 OR scrap_qty > 0)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Job card already has production and cannot be deleted';
  END IF;
  DELETE FROM job_cards WHERE id = p_id;
END $$

-- =============================================================================
-- SHOP FLOOR: production log (METERS / SCRAP)
--   METERS -> consumes raw material per BOM, posts finished-goods output, releases
--             the order's reservations, advances job card / work order / order status.
--   Negative-stock protection: the whole call fails if ANY ingredient is short.
--   p_job_card_id NULL = use the first ACTIVE job card.
--   Formula (unchanged): consumed = qty_per_unit * (meters / output_qty) / (1 - scrap_factor)
-- =============================================================================
DROP PROCEDURE IF EXISTS sp_production_log $$
CREATE PROCEDURE sp_production_log(
  IN p_actor CHAR(36), IN p_job_card_id CHAR(36), IN p_type VARCHAR(10), IN p_amount DECIMAL(16,3))
BEGIN
  CALL sp_production_record(p_actor,p_job_card_id,p_type,p_amount,NULL);
END $$

DROP PROCEDURE IF EXISTS sp_production_record $$
CREATE PROCEDURE sp_production_record(
  IN p_actor CHAR(36), IN p_job_card_id CHAR(36), IN p_type VARCHAR(10), IN p_amount DECIMAL(16,3),
  IN p_previous DECIMAL(16,3))
BEGIN
  DECLARE v_run BOOLEAN;
  DECLARE v_state VARCHAR(20); DECLARE v_previous DECIMAL(16,3); DECLARE v_machine VARCHAR(20);
  DECLARE v_jc CHAR(36);
  DECLARE v_wo CHAR(36);
  DECLARE v_so CHAR(36);
  DECLARE v_fg CHAR(36);
  DECLARE v_locked INT DEFAULT 0;
  DECLARE v_short_code VARCHAR(60);
  DECLARE v_msg        VARCHAR(255);
  DECLARE v_scrap_item CHAR(36);
  DECLARE v_fg_batch_no VARCHAR(80);
  DECLARE v_fg_batch    CHAR(36);
  DECLARE v_fg_batch_item CHAR(36);
  DECLARE v_fg_uom      VARCHAR(20);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'Production', 'create');
  IF p_type NOT IN ('METERS','SCRAP') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid type. Must be METERS or SCRAP';
  END IF;
  IF p_amount IS NULL OR p_amount <= 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A positive amount is required';
  END IF;

  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    IF p_job_card_id IS NULL OR p_job_card_id = '' THEN
      SELECT id INTO v_jc FROM job_cards WHERE status = 'ACTIVE' ORDER BY started_at, created_at LIMIT 1 FOR UPDATE;
    ELSE
      SELECT id INTO v_jc FROM job_cards WHERE id = p_job_card_id FOR UPDATE;
    END IF;
    IF v_jc IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No active job card found';
    END IF;

    SELECT wo.id, wo.sales_order_id, wo.fg_item_id INTO v_wo, v_so, v_fg
      FROM job_cards jc JOIN work_orders wo ON wo.id = jc.work_order_id WHERE jc.id = v_jc;

    IF v_so IS NOT NULL AND NOT EXISTS(
      SELECT 1 FROM sales_orders WHERE id=v_so AND status IN ('CONFIRMED','IN_PRODUCTION','READY_TO_DISPATCH','DISPATCH_PREP') FOR UPDATE
    ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Production requires an open, released order'; END IF;
    SET v_run=EXISTS(SELECT 1 FROM v_released_work WHERE work_order_id=v_wo);
    SELECT j.status,IF(p_type='METERS',j.good_qty,j.scrap_qty),ws.status INTO v_state,v_previous,v_machine
      FROM job_cards j JOIN workstations ws ON ws.id=j.workstation_id WHERE j.id=v_jc FOR UPDATE;
    IF (v_run OR p_previous IS NOT NULL) AND (v_state<>'ACTIVE' OR v_machine='MAINTENANCE'
      OR EXISTS(SELECT 1 FROM downtime_logs d JOIN job_cards j ON j.workstation_id=d.workstation_id
        WHERE j.id=v_jc AND d.end_time IS NULL)) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Start the job and clear downtime before posting production.';
    END IF;
    IF (v_run OR p_previous IS NOT NULL) AND NOT (p_previous <=> v_previous) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Use the current production run. Reload to check the latest total.';
    END IF;
    IF v_run AND p_type='METERS' AND (SELECT COUNT(*) FROM job_card_steps WHERE job_card_id=v_jc)<>8 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Finish the trial and quality checklist before recording metres.';
    END IF;
    IF p_type = 'METERS' THEN
      IF EXISTS(SELECT 1 FROM delivery_notes n JOIN packing_slips p ON p.note_id=n.id
        WHERE n.sales_order_id=v_so AND n.status='DRAFT' AND p.split_reason IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='The complete order is packed. Check the delivery note before recording more production.';
      END IF;
      IF EXISTS(SELECT 1 FROM work_orders wo JOIN quality_inspections q ON q.batch_number=wo.fg_batch_number
        WHERE wo.id=v_wo AND q.status IN ('PENDING','REJECT','REWORK','SCRAP')
          AND q.id=(SELECT qi.id FROM quality_inspections qi WHERE qi.batch_number=wo.fg_batch_number
                    AND qi.status<>'DRAFT' ORDER BY qi.inspected_at DESC,qi.report_number DESC LIMIT 1)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This batch is blocked by QC. Resolve the decision before adding good metres.';
      END IF;
      IF v_run THEN
        CALL sp_run_consume(p_actor,v_jc,p_amount);
      ELSE
      -- lock the raw-material rows, then verify every ingredient has enough stock
      SELECT COUNT(*) INTO v_locked FROM items
       WHERE id IN (SELECT bi.rm_item_id FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id
                     WHERE b.fg_item_id = v_fg)
       FOR UPDATE;

      SELECT i.code INTO v_short_code
        FROM v_default_bom b
        JOIN bom_items bi ON bi.bom_id = b.id
        JOIN items i ON i.id = bi.rm_item_id
        LEFT JOIN v_stock_balance sb ON sb.item_id = bi.rm_item_id
       WHERE b.fg_item_id = v_fg
         AND COALESCE(sb.physical_stock, 0) -
             (SELECT COALESCE(SUM(sr.quantity), 0) FROM stock_reservations sr
               WHERE sr.item_id = bi.rm_item_id AND sr.status = 'RESERVED'
                 AND NOT (sr.sales_order_id <=> v_so)) <
             ROUND(bi.qty_per_unit * (p_amount / b.output_qty) / (1 - b.scrap_factor), 2)
       LIMIT 1;
      IF v_short_code IS NOT NULL THEN
        SET v_msg = CONCAT('Strict Negative Stock Protection: not enough ', v_short_code,
                           ' after reservations for other orders.');
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
      END IF;

      -- 1. raw-material consumption
      INSERT INTO stock_ledger_entries (item_id, warehouse, quantity, movement_type, reference_id, notes)
      SELECT bi.rm_item_id, 'MAIN',
             ROUND(bi.qty_per_unit * (p_amount / b.output_qty) / (1 - b.scrap_factor), 2),
             'CONSUMPTION', v_wo,
             CONCAT('BOM consumption for +', p_amount, 'm extrusion on job card ', v_jc)
        FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id
       WHERE b.fg_item_id = v_fg;
      IF ROW_COUNT() = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Set up a bill of materials with at least one ingredient for this product before recording output.';
      END IF;

      -- 1b. what the machine used from its own stock (material issued next to it), up to what it holds; the rest was
      --     simply taken from the store. Skipped where machine stock is not set up (table missing, error 1146).
      BEGIN
        DECLARE CONTINUE HANDLER FOR 1146 BEGIN END;
        INSERT INTO machine_stock_moves (workstation_id, item_id, kind, qty, reference_id, note, by_user_id, by_name)
        SELECT jc.workstation_id, c.rm_item_id, 'CONSUME', LEAST(c.consumed, ms.on_machine), v_jc,
               CONCAT('Used for +', p_amount, 'm extrusion'), p_actor, (SELECT name FROM users WHERE id = p_actor)
          FROM job_cards jc
          JOIN (SELECT bi.rm_item_id, ROUND(bi.qty_per_unit * (p_amount / b.output_qty) / (1 - b.scrap_factor), 2) AS consumed
                  FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id WHERE b.fg_item_id = v_fg) c ON 1 = 1
          JOIN (SELECT m.item_id, m.workstation_id, SUM(CASE m.kind WHEN 'ISSUE' THEN m.qty ELSE -m.qty END) AS on_machine
                  FROM machine_stock_moves m LEFT JOIN run_material_moves r ON r.move_id=m.id
                  WHERE r.move_id IS NULL GROUP BY m.item_id, m.workstation_id) ms ON ms.item_id = c.rm_item_id AND ms.workstation_id = jc.workstation_id
         WHERE jc.id = v_jc AND LEAST(c.consumed, ms.on_machine) > 0;
      END;

      -- 2. release the sales order's reservations by the amount consumed
      IF v_so IS NOT NULL THEN
        UPDATE stock_reservations sr
          JOIN (SELECT bi.rm_item_id,
                       ROUND(bi.qty_per_unit * (p_amount / b.output_qty) / (1 - b.scrap_factor), 2) AS consumed
                  FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id
                 WHERE b.fg_item_id = v_fg) c ON c.rm_item_id = sr.item_id
           SET sr.status   = IF(sr.quantity <= c.consumed, 'CONSUMED', sr.status),
               sr.quantity = IF(sr.quantity <= c.consumed, 0, ROUND(sr.quantity - c.consumed, 3))
         WHERE sr.sales_order_id = v_so AND sr.status = 'RESERVED';
      END IF;

      END IF;
      -- 3. finished-goods output, into the work order's FG batch (named here if nobody named it yet)
      SELECT uom INTO v_fg_uom FROM items WHERE id = v_fg FOR UPDATE;
      SELECT fg_batch_number INTO v_fg_batch_no FROM work_orders WHERE id = v_wo;
      IF EXISTS(SELECT 1 FROM work_orders WHERE fg_batch_number=v_fg_batch_no AND id<>v_wo AND v_fg_batch_no<>'') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a unique batch number for this work order.';
      END IF;
      IF v_fg_batch_no IS NULL OR v_fg_batch_no = '' THEN
        CALL sp_next_doc_no('BATCH-FG', v_fg_batch_no);
        UPDATE work_orders SET fg_batch_number = v_fg_batch_no WHERE id = v_wo;
      END IF;

      SELECT id, item_id INTO v_fg_batch, v_fg_batch_item FROM batches
       WHERE batch_number = v_fg_batch_no FOR UPDATE;
      IF v_fg_batch IS NULL THEN
        SET v_fg_batch = UUID();
        INSERT INTO batches (id, batch_number, item_id, quantity, uom, source)
        VALUES (v_fg_batch, v_fg_batch_no, v_fg, 0, v_fg_uom, 'EXTRUSION');
      ELSEIF v_fg_batch_item <> v_fg THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The work order batch number belongs to a different item';
      END IF;
      UPDATE batches SET quantity = quantity + p_amount WHERE id = v_fg_batch;

      INSERT INTO stock_ledger_entries (item_id, batch_id, warehouse, quantity, movement_type, reference_id, notes)
      VALUES (v_fg, v_fg_batch, 'MAIN', p_amount, 'PRODUCTION_OUTPUT', v_wo,
              CONCAT('Extruded +', p_amount, ' meters on job card ', v_jc));

      -- 4. counters and statuses
      UPDATE job_cards SET good_qty = good_qty + p_amount,
             status = IF(status = 'QUEUED', 'ACTIVE', status),
             started_at = IFNULL(started_at, NOW(3))
       WHERE id = v_jc;
      UPDATE work_orders SET produced_qty = produced_qty + p_amount,
             status = IF(status = 'PENDING', 'IN_PROGRESS', status),
             start_date = IFNULL(start_date, NOW(3))
       WHERE id = v_wo;
      IF v_so IS NOT NULL THEN
        UPDATE sales_orders SET status = 'IN_PRODUCTION'
         WHERE id = v_so AND status IN ('CONFIRMED','APPROVED');
      END IF;

    ELSE  -- SCRAP (kg of purge / trim)
      UPDATE job_cards SET scrap_qty = scrap_qty + p_amount WHERE id = v_jc;

      -- Post scrap against a SCRAP-category item when one exists (kg). With none, the kg
      -- stay on the job card only: posting them against the finished-good item (metres)
      -- would take metres out of stock for every kilo of scrap.
      SELECT id INTO v_scrap_item FROM items WHERE category = 'SCRAP' ORDER BY created_at LIMIT 1;
      IF v_scrap_item IS NOT NULL THEN
        INSERT INTO stock_ledger_entries (item_id, warehouse, quantity, movement_type, reference_id, notes)
        VALUES (v_scrap_item, 'QC_HOLD', p_amount, 'RECOVERY', v_wo,
                CONCAT('Logged ', p_amount, 'kg purge/trim scrap on job card ', v_jc));
      END IF;
    END IF;
    INSERT INTO production_entries(job_id,kind,amount,actor_id) VALUES(v_jc,p_type,p_amount,p_actor);
    -- Order history already reads good output directly from the stock ledger.
    IF v_so IS NOT NULL AND p_type='SCRAP' THEN
      INSERT INTO order_events(order_id,actor_id,action,detail)
        SELECT v_so,p_actor,'Scrap recorded',CONCAT(work_order_number,' / ',p_amount,' kg')
        FROM work_orders WHERE id=v_wo;
    END IF;
  COMMIT;

  SELECT good_qty, scrap_qty FROM job_cards WHERE id = v_jc;
END $$

-- Order-cockpit shortcut: "+100 m" on an order. Uses the order's first work order
-- and job card; creates the job card on the first free line if none exists.
-- (The old app silently invented work orders and fake item ids here; this one
--  raises an error instead.)
DROP PROCEDURE IF EXISTS sp_production_quick_log $$
CREATE PROCEDURE sp_production_quick_log(
  IN p_actor CHAR(36), IN p_order_id CHAR(36), IN p_meters DECIMAL(16,3), IN p_scrap_kg DECIMAL(16,3))
BEGIN
  DECLARE v_wo CHAR(36);
  DECLARE v_jc CHAR(36);
  DECLARE v_ws CHAR(36);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'Production', 'create');

  SELECT id INTO v_wo FROM work_orders WHERE sales_order_id = p_order_id ORDER BY created_at LIMIT 1;
  IF v_wo IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This order has no work order. Confirm the order first';
  END IF;

  SELECT id INTO v_jc FROM job_cards WHERE work_order_id = v_wo ORDER BY created_at LIMIT 1;
  IF v_jc IS NULL THEN
    SELECT id INTO v_ws FROM workstations ORDER BY (status = 'RUNNING') DESC, code LIMIT 1;
    IF v_ws IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No workstation defined';
    END IF;
    SET v_jc = UUID();
    INSERT INTO job_cards (id, work_order_id, workstation_id, status, started_at)
    VALUES (v_jc, v_wo, v_ws, 'ACTIVE', NOW(3));
  END IF;

  IF p_meters IS NOT NULL AND p_meters > 0 THEN
    CALL sp_production_log(p_actor, v_jc, 'METERS', p_meters);
  END IF;
  IF p_scrap_kg IS NOT NULL AND p_scrap_kg > 0 THEN
    CALL sp_production_log(p_actor, v_jc, 'SCRAP', p_scrap_kg);
  END IF;
END $$

-- Downtime ------------------------------------------------------------------
DROP PROCEDURE IF EXISTS sp_downtime_start $$
CREATE PROCEDURE sp_downtime_start(
  IN p_actor CHAR(36), IN p_workstation_id CHAR(36), IN p_job_card_id CHAR(36),
  IN p_reason_code VARCHAR(60), IN p_notes TEXT, OUT p_out_id CHAR(36))
BEGIN
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor, 'Production', 'create');
  START TRANSACTION;
    SET p_out_id = UUID();
    INSERT INTO downtime_logs (id, workstation_id, job_card_id, reason_code, notes, logged_by_id)
    VALUES (p_out_id, p_workstation_id, NULLIF(p_job_card_id,''), p_reason_code, p_notes, p_actor);
    UPDATE workstations SET status = 'MAINTENANCE' WHERE id = p_workstation_id;
  COMMIT;
END $$

-- The old app never closed a stop; the machine stayed in MAINTENANCE for ever.
DROP PROCEDURE IF EXISTS sp_downtime_end $$
CREATE PROCEDURE sp_downtime_end(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  DECLARE v_ws CHAR(36);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor, 'Production', 'update');
  START TRANSACTION;
    SELECT workstation_id INTO v_ws FROM downtime_logs WHERE id = p_id AND end_time IS NULL FOR UPDATE;
    IF v_ws IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Downtime record not found or already closed';
    END IF;
    UPDATE downtime_logs
       SET end_time = NOW(3), duration_mins = TIMESTAMPDIFF(MINUTE, start_time, NOW(3))
     WHERE id = p_id;
    IF NOT EXISTS (SELECT 1 FROM downtime_logs WHERE workstation_id = v_ws AND end_time IS NULL) THEN
      UPDATE workstations
         SET status = IF(EXISTS (SELECT 1 FROM job_cards WHERE workstation_id = v_ws AND status = 'ACTIVE'),
                         'RUNNING', 'IDLE')
       WHERE id = v_ws;
    END IF;
  COMMIT;
END $$

-- Shift handover --------------------------------------------------------------
DROP PROCEDURE IF EXISTS sp_shift_handover_create $$
CREATE PROCEDURE sp_shift_handover_create(
  IN p_actor CHAR(36), IN p_shift_type VARCHAR(20), IN p_workstation_id CHAR(36),
  IN p_scrap_qty DECIMAL(16,3), IN p_notes TEXT, OUT p_out_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Production', 'create');
  IF p_scrap_qty IS NOT NULL AND p_scrap_qty < 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Scrap quantity cannot be negative';
  END IF;
  SET p_out_id = UUID();
  INSERT INTO shift_handovers
    (id, shift_date, shift_type, workstation_id, outgoing_operator_id, scrap_generated_qty, notes, status)
  VALUES (p_out_id, NOW(3), p_shift_type, p_workstation_id, p_actor, IFNULL(p_scrap_qty,0), p_notes, 'PENDING');
END $$

DROP PROCEDURE IF EXISTS sp_shift_handover_accept $$
CREATE PROCEDURE sp_shift_handover_accept(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Production', 'create');
  UPDATE shift_handovers
     SET incoming_operator_id = p_actor, status = 'ACCEPTED', accepted_at = NOW(3)
   WHERE id = p_id AND status = 'PENDING';
  IF ROW_COUNT() = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Handover not found or already accepted';
  END IF;
END $$

-- Tablet raw-material scanning (replaces the Laravel receive-rm / verify-mixing-bom stubs)
-- Receives one scanned bag/lot of a raw material into stock.
DROP PROCEDURE IF EXISTS sp_stock_receive_rm_bag $$
CREATE PROCEDURE sp_stock_receive_rm_bag(
  IN p_actor CHAR(36), IN p_barcode VARCHAR(60), IN p_item_code VARCHAR(60), IN p_qty DECIMAL(16,3))
BEGIN
  DECLARE v_item CHAR(36);
  DECLARE v_uom  VARCHAR(20);
  DECLARE v_name VARCHAR(255);
  DECLARE v_batch CHAR(36);
  DECLARE v_batch_no VARCHAR(80);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'Stock', 'create');
  SELECT id, uom, name INTO v_item, v_uom, v_name FROM items
   WHERE code = IFNULL(NULLIF(p_item_code,''), 'RM-PVC-K67') AND category IN ('RAW_MATERIAL','PACKAGING');
  IF v_item IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Raw material or packaging item not found';
  END IF;
  IF COALESCE(p_qty,0)<=0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Enter a positive receipt quantity';
  END IF;
  IF p_barcode IS NULL OR p_barcode = '' THEN
    -- no barcode on the bag (the usual case): the lot gets the next serial number, BATCH-RM-<year>-<n>
    CALL sp_next_doc_no('BATCH-RM', v_batch_no);
    SET p_barcode = v_batch_no;
  ELSE
    -- a barcode or the supplier's own lot reference names the lot, and cannot be received twice
    SET v_batch_no = CONCAT('BATCH-RM-', p_barcode);
    IF EXISTS (SELECT 1 FROM batches WHERE batch_number = v_batch_no) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This lot reference has already been received';
    END IF;
  END IF;

  START TRANSACTION;
    SET v_batch = UUID();
    INSERT INTO batches (id, batch_number, item_id, quantity, uom, source)
    VALUES (v_batch, v_batch_no, v_item, IFNULL(p_qty, 25), v_uom, 'PURCHASE');
    INSERT INTO stock_ledger_entries (item_id, batch_id, warehouse, quantity, movement_type, reference_id, notes)
    VALUES (v_item, v_batch, 'MAIN', IFNULL(p_qty, 25), 'RECEIPT', p_barcode, 'Received into stock');
  COMMIT;

  SELECT TRUE AS success, v_batch_no AS batch_number, v_name AS material, IFNULL(p_qty,25) AS qty, NOW(3) AS received_at;
END $$

-- Stock adjustment: opening stock, a count correction, or damage and loss. The only way to
-- change stock without a purchase, production run or dispatch, so it always leaves a ledger
-- entry (ADJUSTMENT_IN / ADJUSTMENT_OUT) and an audit row. Adding makes a new BATCH-ADJ lot so
-- the stock can be traced and inspected; removing never takes more than the free (unreserved) stock.
DROP PROCEDURE IF EXISTS sp_stock_adjust $$
CREATE PROCEDURE sp_stock_adjust(
  IN p_actor CHAR(36), IN p_item_id CHAR(36), IN p_direction VARCHAR(3), IN p_qty DECIMAL(16,3),
  IN p_reason VARCHAR(20), IN p_notes VARCHAR(400), IN p_ip VARCHAR(64), OUT p_batch_no VARCHAR(80))
BEGIN
  DECLARE v_uom VARCHAR(20);
  DECLARE v_phys DECIMAL(16,3) DEFAULT 0;
  DECLARE v_res  DECIMAL(16,3) DEFAULT 0;
  DECLARE v_batch CHAR(36);
  DECLARE v_note VARCHAR(500);
  DECLARE v_msg VARCHAR(200);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'Stock', 'create');

  IF p_direction IS NULL OR p_direction NOT IN ('IN','OUT') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Choose whether stock is being added or removed';
  END IF;
  IF p_qty IS NULL OR p_qty <= 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The quantity must be above zero';
  END IF;
  IF p_reason IS NULL OR p_reason NOT IN ('OPENING','COUNT','DAMAGE','OTHER') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Choose a reason for the adjustment';
  END IF;
  IF p_reason = 'OTHER' AND IFNULL(TRIM(p_notes), '') = '' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Describe the reason in the note';
  END IF;
  SET v_note = LEFT(CONCAT(CASE p_reason WHEN 'OPENING' THEN 'Opening stock' WHEN 'COUNT' THEN 'Stock count correction'
                                          WHEN 'DAMAGE' THEN 'Damage or loss' ELSE 'Adjustment' END,
                           IF(IFNULL(TRIM(p_notes), '') = '', '', CONCAT(': ', TRIM(p_notes)))), 500);

  START TRANSACTION;
    SELECT uom INTO v_uom FROM items WHERE id = p_item_id FOR UPDATE;
    IF v_uom IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Item not found';
    END IF;
    IF p_direction = 'IN' THEN
      CALL sp_next_doc_no('BATCH-ADJ', p_batch_no);
      SET v_batch = UUID();
      INSERT INTO batches (id, batch_number, item_id, quantity, uom, source)
      VALUES (v_batch, p_batch_no, p_item_id, p_qty, v_uom, 'ADJUSTMENT');
      INSERT INTO stock_ledger_entries (item_id, batch_id, warehouse, quantity, movement_type, reference_id, notes, is_opening)
      VALUES (p_item_id, v_batch, 'MAIN', p_qty, 'ADJUSTMENT_IN', 'ADJUSTMENT', v_note, IF(p_reason = 'OPENING', 1, 0));
    ELSE
      SELECT IFNULL(MAX(physical_stock), 0) INTO v_phys FROM v_stock_balance WHERE item_id = p_item_id;
      SELECT IFNULL(MAX(reserved_stock), 0) INTO v_res  FROM v_stock_reserved WHERE item_id = p_item_id;
      SET v_res = v_res + (SELECT COALESCE(SUM(packed_stock), 0)
                           FROM v_dispatch_batch_balance WHERE item_id = p_item_id);
      IF p_qty > v_phys - v_res THEN
        SET v_msg = CONCAT('Only ', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM FORMAT(GREATEST(v_phys - v_res, 0), 3))),
                           ' ', v_uom, ' is free to remove (the rest is reserved for orders or not in stock)');
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_msg;
      END IF;
      INSERT INTO stock_ledger_entries (item_id, warehouse, quantity, movement_type, reference_id, notes)
      VALUES (p_item_id, 'MAIN', p_qty, 'ADJUSTMENT_OUT', 'ADJUSTMENT', v_note);
    END IF;
    CALL sp_audit(p_actor, 'STOCK_ADJUSTED', p_ip,
                  JSON_OBJECT('item', p_item_id, 'direction', p_direction, 'qty', p_qty, 'reason', p_reason));
  COMMIT;
END $$

-- The raw-material lots to choose from on the mixing check (newest first). Needs Production:create, not Stock:read,
-- because the operator at the machine does the check.
DROP PROCEDURE IF EXISTS sp_mixing_lot_pick $$
CREATE PROCEDURE sp_mixing_lot_pick(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Production', 'create');
  SELECT b.batch_number, b.quantity, b.uom, b.created_at, i.code AS item_code, i.name AS item_name
    FROM batches b JOIN items i ON i.id = b.item_id
   WHERE i.category = 'RAW_MATERIAL'
   ORDER BY b.created_at DESC LIMIT 300;
END $$

-- Mixing check: both lots (chosen from the list, or scanned) must be raw materials listed in the job card's BOM.
-- Every scan is logged (MATCH / MISMATCH). Returns success + error text.
-- (The old Laravel version was a stub that only looked for the text "ERR".)
DROP PROCEDURE IF EXISTS sp_material_verify_mixing $$
CREATE PROCEDURE sp_material_verify_mixing(
  IN p_actor CHAR(36), IN p_job_card_id CHAR(36), IN p_barcode_1 VARCHAR(80), IN p_barcode_2 VARCHAR(80))
BEGIN
  DECLARE v_fg CHAR(36);
  DECLARE v_ok TINYINT DEFAULT 1;
  DECLARE v_b1 CHAR(36);  DECLARE v_i1 CHAR(36);
  DECLARE v_b2 CHAR(36);  DECLARE v_i2 CHAR(36);
  DECLARE v_in1 TINYINT DEFAULT 0;
  DECLARE v_in2 TINYINT DEFAULT 0;
  DECLARE v_msg VARCHAR(200) DEFAULT NULL;

  CALL sp_require_permission(p_actor, 'Production', 'create');

  SELECT wo.fg_item_id INTO v_fg FROM job_cards jc JOIN work_orders wo ON wo.id = jc.work_order_id
   WHERE jc.id = p_job_card_id;
  IF v_fg IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Job card not found';
  END IF;

  -- A lot is found by its batch number, or by the bag barcode it was received under
  -- (receiving a bag names its batch BATCH-RM-<barcode>), so either label can be scanned.
  SELECT id, item_id INTO v_b1, v_i1 FROM batches
   WHERE batch_number IN (p_barcode_1, CONCAT('BATCH-RM-', p_barcode_1)) ORDER BY (batch_number = p_barcode_1) DESC LIMIT 1;
  SELECT id, item_id INTO v_b2, v_i2 FROM batches
   WHERE batch_number IN (p_barcode_2, CONCAT('BATCH-RM-', p_barcode_2)) ORDER BY (batch_number = p_barcode_2) DESC LIMIT 1;

  IF v_b1 IS NOT NULL THEN
    SELECT EXISTS (SELECT 1 FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id
                    WHERE b.fg_item_id = v_fg AND bi.rm_item_id = v_i1) INTO v_in1;
    INSERT INTO material_scan_logs (job_card_id, scanned_batch_id, expected_item_id, status, scanned_by_id)
    VALUES (p_job_card_id, v_b1, v_i1, IF(v_in1 = 1, 'MATCH', 'MISMATCH'), p_actor);
  END IF;
  IF v_b2 IS NOT NULL THEN
    SELECT EXISTS (SELECT 1 FROM v_default_bom b JOIN bom_items bi ON bi.bom_id = b.id
                    WHERE b.fg_item_id = v_fg AND bi.rm_item_id = v_i2) INTO v_in2;
    INSERT INTO material_scan_logs (job_card_id, scanned_batch_id, expected_item_id, status, scanned_by_id)
    VALUES (p_job_card_id, v_b2, v_i2, IF(v_in2 = 1, 'MATCH', 'MISMATCH'), p_actor);
  END IF;

  IF v_b1 IS NULL OR v_b2 IS NULL OR v_in1 = 0 OR v_in2 = 0 OR v_i1 = v_i2 THEN
    SET v_ok = 0;
  END IF;

  -- say which lot is wrong, not just "mismatch"
  SET v_msg = CASE
    WHEN v_ok = 1 THEN NULL
    WHEN v_b1 IS NULL THEN CONCAT('Mismatch Detected! The first lot "', p_barcode_1, '" was not found. Check the label and scan it again.')
    WHEN v_b2 IS NULL THEN CONCAT('Mismatch Detected! The second lot "', p_barcode_2, '" was not found. Check the label and scan it again.')
    WHEN v_in1 = 0 THEN CONCAT('Mismatch Detected! The first lot (', (SELECT code FROM items WHERE id = v_i1), ') is not on this job''s bill of materials.')
    WHEN v_in2 = 0 THEN CONCAT('Mismatch Detected! The second lot (', (SELECT code FROM items WHERE id = v_i2), ') is not on this job''s bill of materials.')
    ELSE 'Mismatch Detected! Both lots are the same material. Scan two different raw materials.'
  END;
  SELECT v_ok AS success, v_msg AS error;
END $$

DELIMITER ;
