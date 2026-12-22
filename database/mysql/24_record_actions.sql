USE hpos;
SET NAMES utf8mb4;
DELIMITER $$

DROP PROCEDURE IF EXISTS sp_enquiry_update $$
CREATE PROCEDURE sp_enquiry_update(IN p_actor CHAR(36),IN p_id CHAR(36),IN p_customer CHAR(36),IN p_contact VARCHAR(190),
  IN p_channel VARCHAR(30),IN p_requirement VARCHAR(1500),IN p_metres DECIMAL(16,3),IN p_date DATE)
BEGIN
  DECLARE v_rev INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','update');
  IF NULLIF(TRIM(p_contact),'') IS NULL OR NULLIF(TRIM(p_requirement),'') IS NULL OR NULLIF(TRIM(p_channel),'') IS NULL
    OR p_metres<=0 OR NOT EXISTS(SELECT 1 FROM customers WHERE id=p_customer) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the customer, contact, source, requirement and estimated metres.';
  END IF;
  START TRANSACTION;
  CALL sp_check_open_enquiry(p_actor,p_id,p_customer,p_contact,p_channel,p_requirement,p_metres,p_date);
  SELECT revision INTO v_rev FROM sales_enquiries WHERE id=p_id AND order_id IS NULL FOR UPDATE;
  IF v_rev IS NULL OR v_rev<>0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This enquiry is already quoted. Revise the quotation instead.';
  END IF;
  UPDATE sales_enquiries SET customer_id=p_customer,contact=p_contact,channel=p_channel,requirement=p_requirement,
    metres=p_metres,requested_date=p_date WHERE id=p_id;
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_enquiry_delete $$
CREATE PROCEDURE sp_enquiry_delete(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','delete');
  DELETE FROM sales_enquiries WHERE id=p_id AND revision=0 AND order_id IS NULL;
  IF ROW_COUNT()<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only enquiries without quotations can be deleted.'; END IF;
END $$

DROP PROCEDURE IF EXISTS sp_quote_discard $$
CREATE PROCEDURE sp_quote_discard(IN p_actor CHAR(36),IN p_id CHAR(36),IN p_number VARCHAR(60))
BEGIN
  DECLARE v_rev INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','delete');
  START TRANSACTION;
  SELECT revision INTO v_rev FROM sales_enquiries WHERE id=p_id AND order_id IS NULL FOR UPDATE;
  IF NOT EXISTS(SELECT 1 FROM sales_quotations WHERE enquiry_id=p_id AND revision=v_rev
                AND quote_number=p_number AND sent_at IS NULL) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only the latest unsent quotation draft can be deleted.';
  END IF;
  DELETE FROM sales_quote_lines WHERE enquiry_id=p_id AND revision=v_rev;
  DELETE FROM sales_quotations WHERE enquiry_id=p_id AND revision=v_rev;
  UPDATE sales_enquiries SET revision=v_rev-1 WHERE id=p_id;
  CALL sp_audit(p_actor,'QUOTE_DISCARDED',NULL,JSON_OBJECT('enquiry',p_id,'number',p_number));
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_customer_lead_delete $$
CREATE PROCEDURE sp_customer_lead_delete(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'Customers','delete');
  DELETE FROM customer_leads WHERE id=p_id AND converted_customer_id IS NULL AND status<>'WON';
  IF ROW_COUNT()<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Converted customer leads are retained.'; END IF;
END $$

DROP PROCEDURE IF EXISTS sp_supplier_lead_delete $$
CREATE PROCEDURE sp_supplier_lead_delete(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'Suppliers','delete');
  DELETE FROM supplier_leads WHERE id=p_id;
END $$
DELIMITER ;
