-- Receiving photos, hourly handovers, miscellaneous items and production progress.
-- Apply after 01-20 on both fresh and existing HPOS databases.
USE hpos;

UPDATE notifications SET status = 'RESOLVED'
 WHERE source_type = 'CUSTOMER' AND source_id = 'reminders' AND status <> 'RESOLVED';

CREATE TABLE IF NOT EXISTS purchase_receipt_photos (
  id                  CHAR(36) NOT NULL DEFAULT (UUID()),
  purchase_receipt_id CHAR(36) NOT NULL,
  position            TINYINT UNSIGNED NOT NULL,
  mime                VARCHAR(20) NOT NULL,
  photo_data          MEDIUMBLOB NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_prp_position (purchase_receipt_id, position),
  CONSTRAINT fk_prp_receipt FOREIGN KEY (purchase_receipt_id) REFERENCES purchase_receipts(id) ON DELETE CASCADE,
  CONSTRAINT ck_prp_mime CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp')),
  CONSTRAINT ck_prp_size CHECK (OCTET_LENGTH(photo_data) BETWEEN 1 AND 2097152)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS receipt_allocations (
  receipt_id CHAR(36) NOT NULL,
  po_line_id CHAR(36) NOT NULL,
  accepted DECIMAL(16,3) NOT NULL,
  rejected DECIMAL(16,3) NOT NULL,
  PRIMARY KEY(receipt_id,po_line_id),
  FOREIGN KEY(receipt_id) REFERENCES purchase_receipts(id),
  FOREIGN KEY(po_line_id) REFERENCES purchase_order_items(id),
  CHECK(accepted>=0 AND rejected>=0)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_receipt_balance AS
SELECT l.id,l.purchase_order_id,l.item_id,l.rate,l.qty,
       l.qty-COALESCE((SELECT SUM(a.accepted) FROM receipt_allocations a
         JOIN purchase_receipts r ON r.id=a.receipt_id AND r.status='SUBMITTED' WHERE a.po_line_id=l.id),0) AS remaining
FROM purchase_order_items l;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_receipt_balance $$
CREATE PROCEDURE sp_receipt_balance(IN p_actor CHAR(36),IN p_po CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'PurchaseOrders','update');
  SELECT b.id,b.remaining,i.code,i.name,i.uom,b.rate,
    (SELECT COUNT(*) FROM purchase_receipts WHERE purchase_order_id=p_po AND status='SUBMITTED') AS receipt_count
  FROM v_receipt_balance b JOIN items i ON i.id=b.item_id JOIN purchase_orders p ON p.id=b.purchase_order_id
  WHERE p.id=p_po AND p.status IN ('SUBMITTED','PARTIAL') AND b.remaining>0 ORDER BY i.code,b.id;
END $$

DROP PROCEDURE IF EXISTS sp_receipt_allocations $$
CREATE PROCEDURE sp_receipt_allocations(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'PurchaseOrders','read');
  SELECT i.code,i.uom,a.accepted,a.rejected FROM receipt_allocations a JOIN purchase_order_items l ON l.id=a.po_line_id
    JOIN items i ON i.id=l.item_id WHERE a.receipt_id=p_id ORDER BY i.code,l.id;
END $$

DROP PROCEDURE IF EXISTS sp_migrate_misc_items $$
CREATE PROCEDURE sp_migrate_misc_items()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND CONSTRAINT_NAME = 'ck_items_category') THEN
    ALTER TABLE items DROP CHECK ck_items_category,
      ADD CONSTRAINT ck_items_category_with_misc CHECK (category IN ('RAW_MATERIAL','FINISHED_GOODS','PACKAGING','SCRAP','MISCELLANEOUS'));
  END IF;
END $$
CALL sp_migrate_misc_items() $$
DROP PROCEDURE sp_migrate_misc_items $$

DROP PROCEDURE IF EXISTS sp_po_set_status $$
CREATE PROCEDURE sp_po_set_status(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_status VARCHAR(20))
BEGIN
  CALL sp_require_permission(p_actor, 'PurchaseOrders', 'update');
  IF p_status = 'SUBMITTED' THEN
    UPDATE purchase_orders SET status = p_status WHERE id = p_id AND status = 'DRAFT';
  ELSEIF p_status = 'CLOSED' THEN
    UPDATE purchase_orders SET status = p_status WHERE id = p_id AND status IN ('DRAFT', 'SUBMITTED', 'PARTIAL');
  ELSE
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid purchase order status';
  END IF;
  IF ROW_COUNT() = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase order status has changed. Reload it before trying again';
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_grn_record $$
CREATE PROCEDURE sp_grn_record(
  IN p_actor CHAR(36), IN p_po_id CHAR(36), IN p_draft_id CHAR(36), IN p_photos JSON, OUT p_id CHAR(36))
BEGIN
  DECLARE v_po CHAR(36);
  DECLARE v_supplier CHAR(36);
  DECLARE v_po_status VARCHAR(20);
  DECLARE v_parts JSON;
  DECLARE v_previous INT DEFAULT 0;
  DECLARE v_no VARCHAR(40);
  DECLARE v_line CHAR(36);
  DECLARE v_item CHAR(36);
  DECLARE v_qty DECIMAL(16,3);
  DECLARE v_uom VARCHAR(20);
  DECLARE v_batch CHAR(36);
  DECLARE v_n INT DEFAULT 0;
  DECLARE v_done TINYINT DEFAULT 0;
  DECLARE cur CURSOR FOR
    SELECT pri.id, pri.item_id, pri.qty, i.uom
      FROM purchase_receipt_items pri JOIN items i ON i.id = pri.item_id
     WHERE pri.purchase_receipt_id = p_id ORDER BY pri.id;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'PurchaseOrders', 'update');
  SET v_po = p_po_id;
  IF JSON_TYPE(p_photos)='OBJECT' THEN
    SET v_parts=JSON_EXTRACT(p_photos,'$.lines');
    SET v_previous=JSON_UNQUOTE(JSON_EXTRACT(p_photos,'$.previous'));
    SET p_photos=JSON_EXTRACT(p_photos,'$.photos');
    IF v_parts IS NULL OR JSON_TYPE(v_parts)<>'ARRAY' OR JSON_LENGTH(v_parts)=0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enter the received quantities.';
    END IF;
  END IF;
  IF p_draft_id IS NOT NULL THEN
    SELECT purchase_order_id INTO v_po FROM purchase_receipts WHERE id = p_draft_id;
  ELSEIF COALESCE(JSON_TYPE(p_photos), '') <> 'ARRAY' OR JSON_LENGTH(p_photos) NOT BETWEEN 1 AND 3 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Add between one and three receipt photos';
  END IF;

  START TRANSACTION;
    -- Serialize all receipts against the order, including attempts to submit an old draft twice.
    SELECT supplier_id, status INTO v_supplier, v_po_status FROM purchase_orders WHERE id = v_po FOR UPDATE;
    IF v_po_status IS NULL OR v_po_status IN ('RECEIVED', 'CLOSED') OR NOT (v_previous <=> (
      SELECT COUNT(*) FROM purchase_receipts WHERE purchase_order_id = v_po AND status = 'SUBMITTED'
    )) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase order is missing or already received or closed';
    END IF;

    IF p_draft_id IS NULL THEN
      IF v_po_status NOT IN ('SUBMITTED','PARTIAL') OR (v_po_status='PARTIAL' AND v_parts IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select a submitted order and check the remaining quantities.';
      END IF;
      CALL sp_next_doc_no('GRN', v_no);
      SET p_id = UUID();
      INSERT INTO purchase_receipts (id, receipt_number, purchase_order_id, supplier_id)
      VALUES (p_id, v_no, v_po, v_supplier);
      IF v_parts IS NULL THEN
        INSERT INTO purchase_receipt_items (purchase_receipt_id, item_id, qty, rate)
        SELECT p_id,item_id,qty,rate FROM purchase_order_items WHERE purchase_order_id=v_po;
      ELSE
        -- Check the balance before inserting allocations. Stock entries only use accepted material.
        IF (SELECT COUNT(*) FROM JSON_TABLE(v_parts,'$[*]' COLUMNS(
          line_id CHAR(36) PATH '$.id',ok DECIMAL(16,3) PATH '$.accepted',bad DECIMAL(16,3) PATH '$.rejected')) j
          JOIN v_receipt_balance b ON b.id=(j.line_id COLLATE utf8mb4_unicode_ci)
          WHERE b.purchase_order_id=v_po AND j.ok>=0 AND j.bad>=0 AND j.ok+j.bad<=b.remaining) <> JSON_LENGTH(v_parts) THEN
          SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check quantities against the remaining PO balance.';
        END IF;
        INSERT INTO receipt_allocations(receipt_id,po_line_id,accepted,rejected)
        SELECT p_id,j.line_id,j.ok,j.bad FROM JSON_TABLE(v_parts,'$[*]' COLUMNS(
          line_id CHAR(36) PATH '$.id',ok DECIMAL(16,3) PATH '$.accepted',bad DECIMAL(16,3) PATH '$.rejected')) j
          WHERE j.ok+j.bad>0;
        INSERT INTO purchase_receipt_items(purchase_receipt_id,item_id,qty,rate)
        SELECT p_id,l.item_id,a.accepted,l.rate FROM receipt_allocations a JOIN purchase_order_items l ON l.id=a.po_line_id
          WHERE a.receipt_id=p_id AND a.accepted>0;
      END IF;
      INSERT INTO purchase_receipt_photos (purchase_receipt_id, position, mime, photo_data)
      SELECT p_id, photo_no, mime, FROM_BASE64(photo_base64)
        FROM JSON_TABLE(p_photos, '$[*]' COLUMNS (
          photo_no FOR ORDINALITY, mime VARCHAR(20) PATH '$.mime' ERROR ON EMPTY,
          photo_base64 LONGTEXT PATH '$.data' ERROR ON EMPTY
        )) AS uploads;
    ELSE
      SELECT receipt_number INTO v_no FROM purchase_receipts
       WHERE id = p_draft_id AND purchase_order_id = v_po AND status = 'DRAFT' FOR UPDATE;
      IF v_no IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid receipt or already submitted';
      END IF;
      SET p_id = p_draft_id;
    END IF;

    SET v_done = 0;
    OPEN cur;
    grn_loop: LOOP
      FETCH cur INTO v_line, v_item, v_qty, v_uom;
      IF v_done = 1 THEN LEAVE grn_loop; END IF;
      SET v_n = v_n + 1;
      SET v_batch = UUID();
      INSERT INTO batches (id, batch_number, item_id, quantity, uom, source)
      VALUES (v_batch, CONCAT('BATCH-', v_no, '-', LPAD(v_n, GREATEST(2, CHAR_LENGTH(v_n)), '0')), v_item, v_qty, v_uom, 'PURCHASE');
      UPDATE purchase_receipt_items SET batch_id = v_batch WHERE id = v_line;
      INSERT INTO stock_ledger_entries (item_id, batch_id, warehouse, quantity, movement_type, reference_id, notes)
      VALUES (v_item, v_batch, 'MAIN', v_qty, 'RECEIPT', p_id, CONCAT('Purchase Receipt: ', v_no));
    END LOOP;
    CLOSE cur;

    IF v_n = 0 AND NOT EXISTS(SELECT 1 FROM receipt_allocations WHERE receipt_id=p_id AND rejected>0) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Purchase receipt has no line items';
    END IF;
    UPDATE purchase_receipts SET status = 'SUBMITTED' WHERE id = p_id;
    IF v_parts IS NOT NULL AND EXISTS(SELECT 1 FROM v_receipt_balance WHERE purchase_order_id=v_po AND remaining>0) THEN
      UPDATE purchase_orders SET status='PARTIAL' WHERE id=v_po;
    ELSE
      UPDATE purchase_orders SET status='CLOSED' WHERE id=v_po;
    END IF;
    CALL sp_audit(p_actor, 'GRN_SUBMITTED', NULL, JSON_OBJECT('receiptId', p_id));
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_grn_submit $$
CREATE PROCEDURE sp_grn_submit(IN p_actor CHAR(36), IN p_grn_id CHAR(36))
BEGIN
  DECLARE v_id CHAR(36);
  CALL sp_grn_record(p_actor, NULL, p_grn_id, NULL, v_id);
END $$

DROP PROCEDURE IF EXISTS sp_receipt_photo_list $$
CREATE PROCEDURE sp_receipt_photo_list(IN p_actor CHAR(36), IN p_receipt_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'PurchaseOrders', 'read');
  SELECT id, position FROM purchase_receipt_photos WHERE purchase_receipt_id = p_receipt_id ORDER BY position;
END $$

DROP PROCEDURE IF EXISTS sp_receipt_photo_get $$
CREATE PROCEDURE sp_receipt_photo_get(IN p_actor CHAR(36), IN p_receipt_id CHAR(36), IN p_photo_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'PurchaseOrders', 'read');
  SELECT mime, photo_data FROM purchase_receipt_photos WHERE purchase_receipt_id = p_receipt_id AND id = p_photo_id;
END $$

DROP PROCEDURE IF EXISTS sp_hourly_handover_create $$
CREATE PROCEDURE sp_hourly_handover_create(
  IN p_actor CHAR(36), IN p_hour DATETIME, IN p_workstation_id CHAR(36), IN p_scrap_qty DECIMAL(16,3), IN p_notes TEXT)
BEGIN
  CALL sp_require_permission(p_actor, 'Production', 'create');
  IF p_hour IS NULL OR MINUTE(p_hour) <> 0 OR SECOND(p_hour) <> 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Choose the start of an hour';
  END IF;
  IF p_scrap_qty < 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Scrap quantity cannot be negative';
  END IF;
  INSERT INTO shift_handovers
    (shift_date, shift_type, workstation_id, outgoing_operator_id, scrap_generated_qty, notes)
  VALUES (p_hour, 'HOURLY', p_workstation_id, p_actor, COALESCE(p_scrap_qty, 0), p_notes);
END $$

DROP PROCEDURE IF EXISTS sp_workstation_active_dies $$
CREATE PROCEDURE sp_workstation_active_dies(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'Workstations', 'read');
  SELECT DISTINCT jc.workstation_id, d.code, d.name
    FROM job_cards jc JOIN dies d ON d.id = jc.die_id
   WHERE jc.status = 'ACTIVE' ORDER BY d.code;
END $$

DROP PROCEDURE IF EXISTS sp_planning_progress $$
CREATE PROCEDURE sp_planning_progress(IN p_actor CHAR(36), IN p_jobs JSON)
BEGIN
  DECLARE v_qc TINYINT;
  DECLARE v_dispatch TINYINT;
  CALL sp_require_permission(p_actor, 'WorkOrders', 'read');
  SET v_qc = fn_can(p_actor, 'QC', 'read');
  SET v_dispatch = fn_can(p_actor, 'Dispatch', 'read');

  SELECT wo.work_order_number, ws.code AS workstation_code, ws.id AS workstation_id,
         q.id AS inspection_id,
         CASE WHEN q.status = 'PASS' AND b.batch_id IS NOT NULL AND b.qc_status IS NULL THEN 'REINSPECT' ELSE q.status END AS quality_status,
         s.id AS qc_sheet_id, s.status AS qc_sheet_status,
         IF(v_dispatch, wo.sales_order_id, NULL) AS sales_order_id,
         IF(v_dispatch, (SELECT COUNT(*) FROM delivery_notes dn WHERE dn.sales_order_id = wo.sales_order_id), NULL) AS notes_total,
         IF(v_dispatch, (SELECT COUNT(*) FROM delivery_notes dn WHERE dn.sales_order_id = wo.sales_order_id AND dn.status IN ('DISPATCHED', 'DELIVERED')), NULL) AS notes_sent
    FROM JSON_TABLE(p_jobs, '$[*]' COLUMNS (job_id CHAR(36) PATH '$')) picked
    JOIN job_cards jc ON jc.id = (picked.job_id COLLATE utf8mb4_unicode_ci)
    JOIN workstations ws ON ws.id = jc.workstation_id
    JOIN work_orders wo ON wo.id = jc.work_order_id
    LEFT JOIN quality_inspections q ON v_qc = 1 AND q.id = (
      SELECT qi.id FROM quality_inspections qi WHERE qi.batch_number = wo.fg_batch_number AND qi.status <> 'DRAFT'
       ORDER BY qi.inspected_at DESC, qi.report_number DESC LIMIT 1)
    LEFT JOIN v_dispatch_batch_balance b ON v_qc = 1 AND b.batch_number = wo.fg_batch_number
    LEFT JOIN qc_sheets s ON v_qc = 1 AND s.id = (
      SELECT sh.id FROM qc_sheets sh WHERE sh.job_card_id = jc.id ORDER BY sh.created_at DESC, sh.id DESC LIMIT 1)
   ORDER BY ws.code, wo.work_order_number, jc.id;
END $$

DELIMITER ;
