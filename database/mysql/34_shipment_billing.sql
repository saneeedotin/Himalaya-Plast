-- Called inside the last scan transaction. No independent commit here.
USE hpos;
SET NAMES utf8mb4;
INSERT IGNORE INTO system_settings(setting_key,setting_value,description)
VALUES('company_address','','Registered address printed on invoices');

CREATE TABLE IF NOT EXISTS shipment_details (
  note_id CHAR(36) PRIMARY KEY,
  freight DECIMAL(16,2), pod VARCHAR(160),
  FOREIGN KEY(note_id) REFERENCES delivery_notes(id),
  CHECK(freight>=0)
) ENGINE=InnoDB;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_bill_shipment $$
CREATE PROCEDURE sp_bill_shipment(IN actor CHAR(36), IN note CHAR(36))
bill: BEGIN
  DECLARE ord,customer,inv CHAR(36);
  DECLARE doc VARCHAR(60);
  DECLARE seller_tax VARCHAR(15);
  DECLARE tax DECIMAL(5,2);
  DECLARE shipped_at DATETIME;
  DECLARE terms_days INT;
  IF actor IS NULL OR NOT (fn_can(actor,'Dispatch','scan') OR fn_can(actor,'Accounts','update')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Forbidden: dispatch or billing permission required.';
  END IF;
  SELECT sales_order_id,dispatched_at INTO ord,shipped_at FROM delivery_notes
    WHERE id=note AND status IN ('DISPATCHED','DELIVERED');
  IF ord IS NULL OR shipped_at IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a confirmed shipment.';
  END IF;
  SELECT customer_id INTO customer FROM sales_orders WHERE id=ord FOR UPDATE;
  IF EXISTS(SELECT 1 FROM sales_invoices WHERE delivery_note_id=note AND status<>'CANCELLED' FOR UPDATE) THEN LEAVE bill; END IF;
  SELECT NULLIF(TRIM(setting_value),'') INTO seller_tax FROM system_settings WHERE setting_key='company_gstin';
  -- Preserve pre-configuration shipments in the missing invoice queue, never invent a GSTIN.
  IF seller_tax IS NULL THEN LEAVE bill; END IF;
  IF customer IS NULL OR LEFT(seller_tax,2)<>(SELECT setting_value FROM system_settings WHERE setting_key='company_state_code') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the linked customer and company GSTIN/state before billing.';
  END IF;
  IF EXISTS(SELECT 1 FROM sales_invoices WHERE sales_order_id=ord AND delivery_note_id IS NULL AND status<>'CANCELLED')
    OR EXISTS(SELECT 1 FROM collection_history h JOIN collection_current x ON x.entry_id=h.id WHERE h.order_id=ord) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An order invoice or BookKeeper entry exists. Reconcile it before billing this shipment.';
  END IF;
  IF NOT EXISTS(SELECT 1 FROM carton_labels WHERE delivery_note_id=note)
    OR EXISTS(SELECT 1 FROM carton_labels WHERE delivery_note_id=note AND scanned=0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Finish loading before creating the invoice.';
  END IF;
  SELECT setting_value INTO tax FROM system_settings WHERE setting_key='default_tax_rate';
  SET terms_days=COALESCE((SELECT credit_days FROM order_terms WHERE order_id=ord),fn_credit_days(customer));
  CALL sp_next_doc_no('INV',doc);
  SET inv=UUID();
  INSERT INTO sales_invoices(id,invoice_number,sales_order_id,delivery_note_id,customer_id,invoice_date,due_date,status)
    VALUES(inv,doc,ord,note,customer,shipped_at,DATE(shipped_at)+INTERVAL terms_days DAY,'DRAFT');
  -- A product with several prices cannot be apportioned to a partial shipment by guessing.
  INSERT INTO sales_invoice_items(sales_invoice_id,item_id,qty,rate,tax_rate)
    SELECT inv,l.item_id,IF(l.ordered_m=s.metres,l.qty,s.metres),l.rate,tax
    FROM (SELECT b.item_id,SUM(c.quantity) metres FROM carton_labels c JOIN batches b ON b.id=c.batch_id
          WHERE c.delivery_note_id=note GROUP BY b.item_id) s
    JOIN (SELECT item_id,rate,SUM(qty) qty,SUM(SUM(qty)) OVER(PARTITION BY item_id) ordered_m,
           COUNT(*) OVER(PARTITION BY item_id) prices
          FROM sales_order_items WHERE sales_order_id=ord GROUP BY item_id,rate) l ON l.item_id=s.item_id
    WHERE l.rate>0 AND (l.ordered_m=s.metres OR (l.ordered_m>s.metres AND l.prices=1));
  IF (SELECT COALESCE(SUM(qty),0) FROM sales_invoice_items WHERE sales_invoice_id=inv)
     <> (SELECT SUM(quantity) FROM carton_labels WHERE delivery_note_id=note) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Shipment quantity or price is ambiguous. Review the order lines before billing.';
  END IF;
  INSERT INTO shipment_invoices
    SELECT inv,(SELECT setting_value FROM system_settings WHERE setting_key='company_name'),seller_tax,
      (SELECT setting_value FROM system_settings WHERE setting_key='company_address'),
      c.name,c.gstin,t.billing_address,COALESCE(NULLIF(t.place_state,''),LEFT(NULLIF(c.gstin,''),2),LEFT(seller_tax,2))
    FROM customers c LEFT JOIN customer_terms t ON t.customer_id=c.id WHERE c.id=customer;
  CALL sp_recalc_sales_invoice(inv);
  UPDATE sales_invoices SET status='UNPAID',outstanding=total_amount WHERE id=inv AND total_amount>0;
  IF ROW_COUNT()<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cannot post a zero value shipment.'; END IF;
  CALL sp_apply_advances(inv);
  INSERT INTO order_events(order_id,actor_id,action,detail) VALUES(ord,actor,'Shipment invoiced',doc);
  CALL sp_audit(actor,'SALES_INVOICE_SUBMITTED',NULL,JSON_OBJECT('invoiceId',inv,'note',note));
END $$

DROP PROCEDURE IF EXISTS sp_bill_missing_note $$
CREATE PROCEDURE sp_bill_missing_note(IN actor CHAR(36), IN note CHAR(36))
BEGIN
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(actor,'Accounts','update');
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
  IF NOT EXISTS(SELECT 1 FROM system_settings WHERE setting_key='company_gstin' AND setting_value<>'') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Set the company GSTIN before issuing invoices.';
  END IF;
  CALL sp_bill_shipment(actor,note);
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_shipment_details $$
CREATE PROCEDURE sp_shipment_details(IN actor CHAR(36), IN note CHAR(36), IN cost DECIMAL(16,2), IN proof VARCHAR(160))
BEGIN
  DECLARE ord CHAR(36);
  DECLARE phase VARCHAR(20);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(actor,'Dispatch','create');
  START TRANSACTION;
  SELECT sales_order_id,status INTO ord,phase FROM delivery_notes WHERE id=note FOR UPDATE;
  IF phase='DRAFT' AND proof IS NULL THEN
    INSERT INTO shipment_details(note_id,freight) VALUES(note,cost) ON DUPLICATE KEY UPDATE freight=cost;
  ELSEIF phase IN ('DISPATCHED','DELIVERED') AND cost IS NULL AND NULLIF(TRIM(proof),'') IS NOT NULL THEN
    INSERT INTO shipment_details(note_id,pod) VALUES(note,proof) ON DUPLICATE KEY UPDATE pod=proof;
  ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enter freight before dispatch and proof of delivery after dispatch.';
  END IF;
  INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
    VALUES(ord,actor,IF(phase='DRAFT','Freight updated','Proof of delivery'),COALESCE(proof,CAST(cost AS CHAR)),JSON_OBJECT('deliveryNote',note));
  COMMIT;
END $$
DELIMITER ;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_shipment_references $$
CREATE PROCEDURE sp_shipment_references(IN actor CHAR(36),IN inv CHAR(36),IN ref_no VARCHAR(100),IN eway VARCHAR(20))
BEGIN
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(actor,'Accounts','update');
 IF (ref_no IS NULL AND eway IS NULL) OR ref_no NOT REGEXP '^[[:xdigit:]]{64}$' OR eway NOT REGEXP '^[0-9]{12}$' THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the official e-way bill number or IRN.';
 END IF;
 START TRANSACTION;
 UPDATE sales_invoices SET irn=COALESCE(ref_no,irn),eway_bill_number=COALESCE(eway,eway_bill_number)
 WHERE id=inv AND status IN ('UNPAID','PARTIAL','PAID') AND delivery_note_id IS NOT NULL
   AND (irn IS NULL OR ref_no IS NULL) AND (eway_bill_number IS NULL OR eway IS NULL);
 IF ROW_COUNT()<>1 THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the posted invoice. Existing references cannot be overwritten.';
 END IF;
 CALL sp_audit(actor,'SHIPMENT_REFERENCES',NULL,JSON_OBJECT('invoiceId',inv,'irn',ref_no,'eway',eway));
 COMMIT;
END $$
DELIMITER ;
