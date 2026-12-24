-- Load alongside the revised 04 and 17. Only the assigned owner may decide customer POs.
USE hpos;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS workflow_owner (
  singleton TINYINT NOT NULL PRIMARY KEY CHECK (singleton = 1),
  user_id CHAR(36) NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- New installs have a single administrator. Existing sites with several admins must
-- explicitly select one before approvals are enabled.
INSERT IGNORE INTO workflow_owner (singleton,user_id)
SELECT 1, MIN(u.id) FROM users u JOIN user_roles ur ON u.id=ur.user_id
JOIN roles r ON ur.role_id=r.id WHERE r.name='Admin' AND u.is_active=1 HAVING COUNT(*)=1;

CREATE TABLE IF NOT EXISTS customer_po_files (
  id CHAR(36) PRIMARY KEY DEFAULT (UUID()),
  uploaded_by CHAR(36) NOT NULL,
  original_name VARCHAR(200) NOT NULL,
  mime VARCHAR(50) NOT NULL,
  digest CHAR(64) NOT NULL UNIQUE,
  content MEDIUMBLOB NOT NULL,
  extracted JSON NOT NULL,
  created_at DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3),
  FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS customer_pos (
  order_id CHAR(36) PRIMARY KEY,
  customer_id CHAR(36) NOT NULL,
  po_number VARCHAR(100) NOT NULL,
  po_date DATE NOT NULL,
  file_id CHAR(36) UNIQUE,
  revision INT NOT NULL DEFAULT 1,
  priority VARCHAR(15) NULL,
  plan_note VARCHAR(500) NULL,
  UNIQUE KEY uq_customer_po (customer_id,po_number),
  FOREIGN KEY (order_id) REFERENCES sales_orders(id),
  FOREIGN KEY (customer_id) REFERENCES customers(id),
  FOREIGN KEY (file_id) REFERENCES customer_po_files(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id CHAR(36) NOT NULL,
  actor_id CHAR(36) NOT NULL,
  action VARCHAR(40) NOT NULL,
  detail VARCHAR(500),
  snapshot JSON,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY ix_order_events (order_id,id)
) ENGINE=InnoDB;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_order_journey $$
CREATE PROCEDURE sp_order_journey(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_order_journey_page(p_actor,p_id,NULL);
END $$

DROP PROCEDURE IF EXISTS sp_order_journey_page $$
CREATE PROCEDURE sp_order_journey_page(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_offset INT)
BEGIN
  DECLARE v_limit BIGINT DEFAULT IF(p_offset IS NULL,4294967295,101);
  SET p_offset=GREATEST(0,COALESCE(p_offset,0));
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT u.name AS owner_name, COALESCE(u.id=p_actor,0) AS is_owner,
         p.po_number,p.po_date,p.revision,p.priority,p.plan_note,
         EXISTS(SELECT 1 FROM order_events WHERE order_id=o.id AND action='CREATED') AS has_creation,
         (SELECT IF(action='RETURN',detail,NULL) FROM order_events WHERE order_id=o.id
           ORDER BY created_at DESC,id DESC LIMIT 1) AS return_reason,
         NOT EXISTS(SELECT 1 FROM work_orders wo LEFT JOIN v_dispatch_batch_balance b ON b.batch_number=wo.fg_batch_number
           WHERE wo.sales_order_id=o.id AND wo.status<>'CANCELLED' AND NOT (b.qc_status <=> 'PASS')) AS batches_released,
         IF(fn_can(p_actor,'SalesOrders','update'),p.file_id,NULL) AS file_id
    FROM sales_orders o LEFT JOIN customer_pos p ON p.order_id=o.id
    LEFT JOIN workflow_owner w ON w.singleton=1 LEFT JOIN users u ON u.id=w.user_id AND u.is_active=1
   WHERE o.id=p_id;
  SELECT action,detail,created_at,name FROM (
    SELECT e.id,e.action,e.detail,e.created_at,u.name FROM order_events e
      LEFT JOIN users u ON u.id=e.actor_id WHERE e.order_id=p_id
    UNION ALL
    SELECT 0,'Work order created',work_order_number,created_at,NULL FROM work_orders WHERE sales_order_id=p_id
    UNION ALL
    SELECT 0,'Production output',CONCAT(w.work_order_number,' · ',l.quantity,' ',i.uom),l.created_at,NULL
      FROM work_orders w JOIN stock_ledger_entries l ON l.reference_id=w.id AND l.movement_type='PRODUCTION_OUTPUT'
      JOIN items i ON i.id=l.item_id WHERE w.sales_order_id=p_id
    UNION ALL
    SELECT 0,'Quality inspection',CONCAT(q.batch_number,' · ',q.status),q.inspected_at,q.inspector_name
      FROM quality_inspections q WHERE fn_can(p_actor,'QC','read') AND EXISTS(
        SELECT 1 FROM work_orders w LEFT JOIN job_cards j ON j.work_order_id=w.id
        WHERE w.sales_order_id=p_id AND (q.batch_number=w.fg_batch_number OR j.id=q.job_card_id))
    UNION ALL
    SELECT 0,'Delivery note created',dn_number,created_at,NULL FROM delivery_notes WHERE sales_order_id=p_id
    UNION ALL
    SELECT 0,'Dispatched',dn_number,dispatched_at,NULL FROM delivery_notes WHERE sales_order_id=p_id AND dispatched_at IS NOT NULL
    UNION ALL
    SELECT 0,'Invoice recorded',invoice_number,created_at,NULL FROM sales_invoices
      WHERE sales_order_id=p_id AND fn_can(p_actor,'Accounts','read')
    UNION ALL
    SELECT 0,'Payment record',CONCAT(p.payment_number,' · ',p.status),p.created_at,NULL
      FROM payment_entries p JOIN sales_invoices i ON p.sales_invoice_id=i.id
      WHERE i.sales_order_id=p_id AND fn_can(p_actor,'Accounts','read')
  ) history ORDER BY created_at DESC, id DESC, action, detail LIMIT v_limit OFFSET p_offset;
END $$

DROP PROCEDURE IF EXISTS sp_order_queue $$
CREATE PROCEDURE sp_order_queue(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT o.id,o.order_number,o.status,o.customer_name,o.delivery_date,p.po_number,p.priority,
         u.name AS owner_name, (u.id=p_actor) AS is_owner,
         EXISTS(SELECT 1 FROM v_order_material_check m WHERE m.sales_order_id=o.id AND m.status='DEFICIT') AS shortage
    FROM sales_orders o JOIN customer_pos p ON o.id=p.order_id
    LEFT JOIN workflow_owner w ON w.singleton=1 LEFT JOIN users u ON u.id=w.user_id AND u.is_active=1
   WHERE o.status IN ('PENDING_APPROVAL','PO_APPROVED','PLANNED','DRAFT','PROFORMA_SENT')
   ORDER BY o.status='PENDING_APPROVAL' DESC, p.priority='Urgent' DESC, o.delivery_date,o.order_number LIMIT 8;
END $$

DROP PROCEDURE IF EXISTS sp_order_step $$
CREATE PROCEDURE sp_order_step(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_action VARCHAR(20),
  IN p_ref VARCHAR(100), IN p_date DATE, IN p_file CHAR(36), IN p_revision INT, IN p_note VARCHAR(500))
BEGIN
  DECLARE v_status VARCHAR(30);
  DECLARE v_customer CHAR(36);
  DECLARE v_revision INT DEFAULT 0;
  DECLARE v_snapshot JSON;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  IF p_action='PLAN' THEN
    CALL sp_require_permission(p_actor,'WorkOrders','create');
  ELSE
    CALL sp_require_permission(p_actor,'SalesOrders','update');
  END IF;
  SET p_note=NULLIF(TRIM(p_note),'');
  SET p_ref=NULLIF(TRIM(p_ref),'');
  START TRANSACTION;
    SELECT status,customer_id INTO v_status,v_customer FROM sales_orders WHERE id=p_id FOR UPDATE;
    IF v_status IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Order not found'; END IF;
    SELECT COALESCE(MAX(revision),0) INTO v_revision FROM customer_pos WHERE order_id=p_id;
    IF NOT (p_revision <=> v_revision) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This PO has changed. Reload to review the latest revision.';
    END IF;
    IF p_action='SUBMIT' AND v_status IN ('DRAFT','PROFORMA_SENT') THEN
      IF p_ref IS NULL OR p_date IS NULL OR v_customer IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a customer and supply the customer PO number and date.';
      END IF;
      IF p_date>CURDATE() THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer PO date cannot be in the future.';
      END IF;
      CALL sp_check_po_reference(v_customer,p_ref,p_id);
      IF EXISTS(SELECT 1 FROM customer_pos WHERE customer_id=v_customer AND po_number=p_ref AND order_id<>p_id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This customer PO is already linked to another order.';
      END IF;
      IF p_file IS NULL AND EXISTS(SELECT 1 FROM customer_pos WHERE order_id=p_id AND file_id IS NOT NULL
          AND (po_number<>p_ref OR po_date<>p_date OR customer_id<>v_customer)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Attach the revised customer PO and verify it before changing these details.';
      END IF;
      IF v_revision=0 THEN
        INSERT INTO customer_pos(order_id,customer_id,po_number,po_date,file_id) VALUES(p_id,v_customer,p_ref,p_date,p_file);
      ELSE
        UPDATE customer_pos SET customer_id=v_customer,po_number=p_ref,po_date=p_date,
          file_id=COALESCE(p_file,file_id),revision=revision+1 WHERE order_id=p_id;
      END IF;
      SELECT JSON_OBJECT('customer',o.customer_id,'delivery',o.delivery_date,'notes',o.notes,
        'po',p.po_number,'date',p.po_date,'file',p.file_id,'revision',p.revision,'items',
        (SELECT JSON_ARRAYAGG(JSON_OBJECT('line',i.id,'item',i.item_id,'qty',i.qty,'rate',i.rate))
         FROM sales_order_items i WHERE i.sales_order_id=o.id)) INTO v_snapshot
        FROM sales_orders o JOIN customer_pos p ON p.order_id=o.id WHERE o.id=p_id;
      SET p_note=CONCAT(p_ref,' · Revision ',v_revision+1);
      UPDATE sales_orders SET status='PENDING_APPROVAL' WHERE id=p_id;
    ELSEIF (p_action IN ('APPROVE','RETURN','REJECT') AND v_status='PENDING_APPROVAL')
        OR (p_action='REOPEN' AND v_status='PO_APPROVED') THEN
      IF NOT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=p_actor) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Forbidden: only the assigned owner can decide a customer PO.';
      END IF;
      IF p_action<>'APPROVE' AND p_note IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Give a reason for returning or rejecting this PO.';
      END IF;
      IF p_action='APPROVE' THEN
        INSERT INTO order_terms(order_id,credit_days) VALUES(p_id,fn_credit_days(v_customer))
          ON DUPLICATE KEY UPDATE credit_days=fn_credit_days(v_customer);
      END IF;
      UPDATE sales_orders SET status=CASE p_action WHEN 'APPROVE' THEN 'PO_APPROVED'
        WHEN 'RETURN' THEN 'DRAFT' WHEN 'REOPEN' THEN 'DRAFT' ELSE 'CANCELLED' END WHERE id=p_id;
    ELSEIF p_action='PLAN' AND v_status='PO_APPROVED' THEN
      IF p_ref IS NULL OR p_ref NOT IN ('Normal','Urgent') OR p_note IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Record priority and the proposed machine and schedule.';
      END IF;
      UPDATE customer_pos SET priority=p_ref,plan_note=p_note WHERE order_id=p_id;
      UPDATE sales_orders SET status='PLANNED' WHERE id=p_id;
      SET p_note=LEFT(CONCAT(p_ref,' · ',p_note),500);
    ELSE
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This action is no longer available. Refresh the order.';
    END IF;
    INSERT INTO order_events(order_id,actor_id,action,detail,snapshot) VALUES(p_id,p_actor,p_action,p_note,v_snapshot);
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_customer_po_file_add $$
CREATE PROCEDURE sp_customer_po_file_add(IN p_actor CHAR(36), IN p_name VARCHAR(200), IN p_mime VARCHAR(50),
  IN p_content MEDIUMBLOB, IN p_extracted JSON)
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','create');
  INSERT INTO customer_po_files(uploaded_by,original_name,mime,digest,content,extracted)
  VALUES(p_actor,p_name,p_mime,SHA2(p_content,256),p_content,p_extracted)
  ON DUPLICATE KEY UPDATE digest=SHA2(p_content,256);
  SELECT f.id,p.order_id FROM customer_po_files f LEFT JOIN customer_pos p ON p.file_id=f.id
  WHERE f.digest=SHA2(p_content,256);
END $$

DROP PROCEDURE IF EXISTS sp_customer_po_file_get $$
CREATE PROCEDURE sp_customer_po_file_get(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_content TINYINT)
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT f.id,f.original_name,f.mime,f.extracted,p.order_id,IF(p_content,f.content,NULL) AS content
    FROM customer_po_files f LEFT JOIN customer_pos p ON p.file_id=f.id
   WHERE f.id=p_id AND (f.uploaded_by=p_actor OR fn_can(p_actor,'SalesOrders','update'));
END $$
DELIMITER ;
