USE hpos;
SET NAMES utf8mb4;
DELIMITER $$
DROP PROCEDURE IF EXISTS sp_operations_report $$
CREATE PROCEDURE sp_operations_report(IN p_actor CHAR(36), IN p_area VARCHAR(20), IN p_from DATE, IN p_to DATE)
BEGIN
 IF p_from IS NULL OR p_to IS NULL OR p_to<p_from THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a valid report period.';
 END IF;
 CASE p_area
 WHEN 'production' THEN
   CALL sp_require_permission(p_actor,'Production','read');
   SELECT e.logged_at AS recorded,o.order_number AS order_no,j.work_order_number AS work_order,
     j.workstation_code AS machine,j.fg_name AS product,u.name AS operator_name,
     IF(e.kind='METERS',e.amount,0) AS good_m,IF(e.kind='SCRAP',e.amount,0) AS scrap_kg
   FROM production_entries e JOIN v_job_card_live j ON e.job_id=j.job_card_id
   JOIN users u ON u.id=e.actor_id LEFT JOIN sales_orders o ON o.id=j.sales_order_id
   WHERE e.logged_at>=p_from AND e.logged_at<p_to+INTERVAL 1 DAY ORDER BY e.logged_at DESC,e.id DESC;
 WHEN 'quality' THEN
   CALL sp_require_permission(p_actor,'QC','read');
   SELECT q.inspected_at AS recorded,q.report_number AS report,q.batch_number AS batch,
     j.workstation_code AS machine,j.fg_name AS product,q.inspector_name AS inspector,
     q.sample_size AS samples,IF(q.status='PENDING','HOLD',q.status) AS decision,q.rework_notes AS action_taken
   FROM quality_inspections q LEFT JOIN v_job_card_live j ON j.job_card_id=q.job_card_id
   WHERE q.inspected_at>=p_from AND q.inspected_at<p_to+INTERVAL 1 DAY ORDER BY q.inspected_at DESC,q.id;
 WHEN 'dispatch' THEN
   CALL sp_require_permission(p_actor,'Dispatch','read');
   SELECT d.dispatched_at AS recorded,d.dn_number AS delivery_note,o.order_number AS order_no,
     d.customer_name AS customer,d.vehicle_number AS vehicle,p.scanned_cartons AS cartons,p.total_qty AS metres,
     s.invoice_number AS invoice,s.eway_bill_number AS eway_bill,x.pod
   FROM delivery_notes d JOIN sales_orders o ON o.id=d.sales_order_id
   JOIN v_carton_scan_progress p ON p.delivery_note_id=d.id
   LEFT JOIN sales_invoices s ON s.delivery_note_id=d.id AND s.status IN ('UNPAID','PARTIAL','PAID')
   LEFT JOIN shipment_details x ON x.note_id=d.id
   WHERE d.dispatched_at>=p_from AND d.dispatched_at<p_to+INTERVAL 1 DAY ORDER BY d.dispatched_at DESC,d.id;
 ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a factory report.';
 END CASE;
END $$
DELIMITER ;

-- Freeze credit days at approval. Existing orders use the current customer default.
CREATE TABLE IF NOT EXISTS order_terms (
  order_id CHAR(36) PRIMARY KEY, credit_days SMALLINT UNSIGNED NOT NULL,
  FOREIGN KEY(order_id) REFERENCES sales_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;
DELIMITER $$
DROP PROCEDURE IF EXISTS sp_training_order $$
CREATE PROCEDURE sp_training_order(IN p_actor CHAR(36),IN p_order CHAR(36),IN p_hide BOOLEAN,IN p_reason VARCHAR(255))
BEGIN
 DECLARE phase VARCHAR(30);
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(p_actor,'SalesOrders','delete');
 START TRANSACTION;
 IF NOT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=p_actor) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Forbidden: only the assigned owner may archive test orders.';
 END IF;
 SELECT status INTO phase FROM sales_orders WHERE id=p_order FOR UPDATE;
 IF p_hide=1 THEN
   IF phase NOT IN ('CANCELLED','DRAFT','DISPATCHED','COMPLETED') OR NULLIF(TRIM(p_reason),'') IS NULL
      OR EXISTS(SELECT 1 FROM sales_invoices WHERE sales_order_id=p_order AND status<>'CANCELLED')
      OR EXISTS(SELECT 1 FROM collection_history h JOIN collection_current x ON x.entry_id=h.id WHERE h.order_id=p_order)
      OR EXISTS(SELECT 1 FROM work_orders WHERE sales_order_id=p_order AND status<>'CANCELLED')
      OR EXISTS(SELECT 1 FROM delivery_notes WHERE sales_order_id=p_order)
      OR EXISTS(SELECT 1 FROM stock_reservations WHERE sales_order_id=p_order AND status IN ('RESERVED','CONSUMED')) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Give a reason. Reconcile linked production, shipments and financial records before archiving.';
   END IF;
   INSERT INTO training_orders(order_id,actor,reason) VALUES(p_order,p_actor,TRIM(p_reason));
 ELSE
   DELETE FROM training_orders WHERE order_id=p_order;
 END IF;
 INSERT INTO order_events(order_id,actor_id,action,detail) VALUES(p_order,p_actor,IF(p_hide,'Test order archived','Test order restored'),p_reason);
 COMMIT;
END $$

DROP TRIGGER IF EXISTS trg_training_locked $$
CREATE TRIGGER trg_training_locked BEFORE UPDATE ON sales_orders FOR EACH ROW
BEGIN
 IF EXISTS(SELECT 1 FROM training_orders WHERE order_id=NEW.id) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Restore the archived test order before editing.';
 END IF;
END $$

DROP PROCEDURE IF EXISTS sp_check_po_reference $$
CREATE PROCEDURE sp_check_po_reference(IN party CHAR(36),IN ref VARCHAR(100),IN current_order CHAR(36))
BEGIN
 DECLARE locked_id CHAR(36);
 SELECT id INTO locked_id FROM customers WHERE id=party FOR UPDATE;
 IF EXISTS(SELECT 1 FROM customer_pos cp WHERE cp.customer_id=party AND cp.order_id<>current_order
    AND REGEXP_REPLACE(UPPER(cp.po_number),'[[:space:]]+','')=REGEXP_REPLACE(UPPER(ref),'[[:space:]]+','') FOR UPDATE) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This customer PO is already linked to an order. Review the existing order instead.';
 END IF;
END $$
DELIMITER ;
