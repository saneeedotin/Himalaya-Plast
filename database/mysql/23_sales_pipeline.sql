-- Enquiries and quotations stay outside the order book until a PO is submitted.
USE hpos;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS sales_enquiries (
  id CHAR(36) PRIMARY KEY DEFAULT (UUID()),
  enquiry_number VARCHAR(60) NOT NULL UNIQUE,
  customer_id CHAR(36) NOT NULL,
  contact VARCHAR(190) NOT NULL,
  channel VARCHAR(30) NOT NULL,
  requirement VARCHAR(1500) NOT NULL,
  metres DECIMAL(16,3),
  requested_date DATE,
  created_by CHAR(36) NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  revision INT NOT NULL DEFAULT 0,
  order_id CHAR(36) UNIQUE,
  FOREIGN KEY (customer_id) REFERENCES customers(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (order_id) REFERENCES sales_orders(id),
  CHECK (metres IS NULL OR metres>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sales_quotations (
  enquiry_id CHAR(36) NOT NULL,
  revision INT NOT NULL,
  quote_number VARCHAR(60) NOT NULL UNIQUE,
  customer_name VARCHAR(190) NOT NULL,
  gstin VARCHAR(15),
  delivery_date DATE NOT NULL,
  valid_until DATE NOT NULL,
  terms VARCHAR(1000) NOT NULL,
  created_by CHAR(36) NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  sent_at DATETIME(3),
  sent_by CHAR(36),
  PRIMARY KEY (enquiry_id,revision),
  FOREIGN KEY (enquiry_id) REFERENCES sales_enquiries(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (sent_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sales_quote_lines (
  enquiry_id CHAR(36) NOT NULL,
  revision INT NOT NULL,
  line_no INT NOT NULL,
  item_id CHAR(36) NOT NULL,
  code VARCHAR(60) NOT NULL,
  name VARCHAR(255) NOT NULL,
  specification VARCHAR(500) NOT NULL,
  qty DECIMAL(16,3) NOT NULL,
  rate DECIMAL(16,2) NOT NULL,
  amount DECIMAL(16,2) GENERATED ALWAYS AS (ROUND(qty*rate,2)) STORED,
  PRIMARY KEY(enquiry_id,revision,line_no),
  FOREIGN KEY (enquiry_id,revision) REFERENCES sales_quotations(enquiry_id,revision),
  FOREIGN KEY (item_id) REFERENCES items(id),
  CHECK (qty>0 AND rate>0)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_sales_pipeline AS
SELECT e.*,c.name AS customer,c.gstin AS customer_gstin,u.name AS creator,
       q.quote_number,q.valid_until,q.delivery_date,q.sent_at,o.order_number,
       CASE WHEN o.status='CANCELLED' THEN 'CANCELLED'
            WHEN e.order_id IS NOT NULL THEN 'ORDERED'
            WHEN q.revision IS NULL THEN 'OPEN'
            WHEN LEAST(q.valid_until,q.delivery_date)<CURDATE() THEN 'EXPIRED'
            WHEN q.sent_at IS NULL THEN 'DRAFT' ELSE 'SENT' END AS stage
  FROM sales_enquiries e JOIN customers c ON c.id=e.customer_id JOIN users u ON u.id=e.created_by
  LEFT JOIN sales_quotations q ON q.enquiry_id=e.id AND q.revision=e.revision
  LEFT JOIN sales_orders o ON o.id=e.order_id;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_pipeline_list $$
CREATE PROCEDURE sp_pipeline_list(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT * FROM v_sales_pipeline ORDER BY order_id IS NOT NULL,created_at DESC;
END $$

DROP PROCEDURE IF EXISTS sp_pipeline_detail $$
CREATE PROCEDURE sp_pipeline_detail(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_revision INT)
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT p.*,fn_credit_days(p.customer_id) AS credit_days FROM v_sales_pipeline p WHERE p.id=p_id;
  SELECT q.*,u.name AS author,s.name AS sender,
         (SELECT SUM(amount) FROM sales_quote_lines l WHERE l.enquiry_id=q.enquiry_id AND l.revision=q.revision) AS total
    FROM sales_quotations q JOIN users u ON u.id=q.created_by LEFT JOIN users s ON s.id=q.sent_by
    WHERE q.enquiry_id=p_id ORDER BY revision DESC;
  SELECT l.* FROM sales_quote_lines l JOIN sales_enquiries e ON e.id=l.enquiry_id
    WHERE e.id=p_id AND l.revision=COALESCE(p_revision,e.revision) ORDER BY line_no;
END $$

-- Serialize duplicate checks for a customer, including concurrent submissions.
DROP PROCEDURE IF EXISTS sp_check_open_enquiry $$
CREATE PROCEDURE sp_check_open_enquiry(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_customer CHAR(36), IN p_contact VARCHAR(190),
  IN p_channel VARCHAR(30), IN p_requirement VARCHAR(1500), IN p_metres DECIMAL(16,3), IN p_requested DATE)
BEGIN
  DECLARE v_customer CHAR(36);
  CALL sp_require_permission(p_actor,'SalesOrders',IF(p_id IS NULL,'create','update'));
  IF TRIM(p_contact) REGEXP '^[+0-9() -]+$' THEN
    IF CHAR_LENGTH(TRIM(p_contact))>40 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the phone number.'; END IF;
    CALL sp_check_party_phone(TRIM(p_contact));
  END IF;
  SELECT id INTO v_customer FROM customers WHERE id=p_customer FOR UPDATE;
  IF EXISTS(SELECT 1 FROM sales_enquiries WHERE customer_id=v_customer AND order_id IS NULL
    AND NOT (id <=> p_id) AND TRIM(contact)=TRIM(p_contact) AND TRIM(channel)=TRIM(p_channel)
    AND TRIM(requirement)=TRIM(p_requirement) AND (metres <=> p_metres) AND (requested_date <=> p_requested)) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An identical open enquiry already exists. Open it from Enquiries.';
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_enquiry_create $$
CREATE PROCEDURE sp_enquiry_create(IN p_actor CHAR(36), IN p_customer CHAR(36), IN p_contact VARCHAR(190),
  IN p_channel VARCHAR(30), IN p_requirement VARCHAR(1500), IN p_metres DECIMAL(16,3), IN p_requested DATE)
BEGIN
  DECLARE v_id CHAR(36) DEFAULT UUID();
  DECLARE v_no VARCHAR(60);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','create');
  IF NOT EXISTS(SELECT 1 FROM customers WHERE id=p_customer) OR NULLIF(TRIM(p_contact),'') IS NULL
     OR NULLIF(TRIM(p_channel),'') IS NULL OR NULLIF(TRIM(p_requirement),'') IS NULL OR p_metres<=0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a customer and enter the contact, source and requirement. Estimated metres must be positive.';
  END IF;
  START TRANSACTION;
    CALL sp_check_open_enquiry(p_actor,NULL,p_customer,p_contact,p_channel,p_requirement,p_metres,p_requested);
    CALL sp_next_doc_no('ENQ',v_no);
    INSERT INTO sales_enquiries(id,enquiry_number,customer_id,contact,channel,requirement,metres,requested_date,created_by)
      VALUES(v_id,v_no,p_customer,p_contact,p_channel,p_requirement,p_metres,p_requested,p_actor);
  COMMIT;
  SELECT v_id AS id;
END $$

DROP PROCEDURE IF EXISTS sp_quote_save $$
CREATE PROCEDURE sp_quote_save(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_previous INT,
  IN p_delivery DATE, IN p_valid DATE, IN p_terms VARCHAR(1000), IN p_lines JSON)
BEGIN
  DECLARE v_rev INT;
  DECLARE v_no VARCHAR(60);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','create');
  IF p_previous>0 THEN CALL sp_require_permission(p_actor,'SalesOrders','update'); END IF;
  IF p_delivery IS NULL OR p_valid IS NULL OR LEAST(p_delivery,p_valid)<CURDATE()
     OR NULLIF(TRIM(p_terms),'') IS NULL OR p_lines IS NULL OR JSON_TYPE(p_lines)<>'ARRAY' OR JSON_LENGTH(p_lines)=0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Include products, terms and current or future delivery and validity dates.';
  END IF;
  START TRANSACTION;
    SELECT revision INTO v_rev FROM sales_enquiries WHERE id=p_id AND order_id IS NULL FOR UPDATE;
    IF v_rev IS NULL OR NOT (v_rev <=> p_previous) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This enquiry has changed or already has an order. Reopen it to see the latest version.';
    END IF;
    SET v_rev=v_rev+1;
    CALL sp_next_doc_no('QT',v_no);
    INSERT INTO sales_quotations(enquiry_id,revision,quote_number,customer_name,gstin,delivery_date,valid_until,terms,created_by)
      SELECT e.id,v_rev,v_no,c.name,c.gstin,p_delivery,p_valid,p_terms,p_actor
      FROM sales_enquiries e JOIN customers c ON c.id=e.customer_id WHERE e.id=p_id;
    INSERT INTO sales_quote_lines(enquiry_id,revision,line_no,item_id,code,name,specification,qty,rate)
      SELECT p_id,v_rev,j.n,i.id,i.code,i.name,TRIM(j.spec),j.qty,j.rate
      FROM JSON_TABLE(p_lines,'$[*]' COLUMNS(n FOR ORDINALITY, item_id CHAR(36) PATH '$.item_id',
        spec VARCHAR(500) PATH '$.specification',qty VARCHAR(40) PATH '$.qty',rate VARCHAR(40) PATH '$.rate')) j
      JOIN items i ON i.id=(j.item_id COLLATE utf8mb4_unicode_ci)
      WHERE i.category='FINISHED_GOODS' AND LOWER(TRIM(i.uom)) IN ('m','mtr','mtrs','metre','meter','metres','meters')
        AND TRIM(j.spec)<>'' AND j.qty REGEXP '^[0-9]{1,13}([.][0-9]{1,3})?$'
        AND j.rate REGEXP '^[0-9]{1,14}([.][0-9]{1,2})?$' AND j.qty>0 AND j.rate>0;
    IF ROW_COUNT()<>JSON_LENGTH(p_lines) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Each line needs a metre-based product, specification, positive metres and a positive rate with up to two decimals.';
    END IF;
    UPDATE sales_enquiries SET revision=v_rev WHERE id=p_id;
  COMMIT;
  SELECT v_rev AS revision;
END $$

DROP PROCEDURE IF EXISTS sp_quote_sent $$
CREATE PROCEDURE sp_quote_sent(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_revision INT)
BEGIN
  DECLARE v_rev INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','update');
  START TRANSACTION;
    SELECT revision INTO v_rev FROM sales_enquiries WHERE id=p_id AND order_id IS NULL FOR UPDATE;
    UPDATE sales_quotations SET sent_at=NOW(3),sent_by=p_actor
      WHERE enquiry_id=p_id AND revision=p_revision AND revision=v_rev AND sent_at IS NULL
        AND LEAST(valid_until,delivery_date)>=CURDATE();
    IF ROW_COUNT()<>1 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only the latest unexpired draft can be marked sent.';
    END IF;
  COMMIT;
END $$

-- Lock the enquiry before checking the revision. A competing save, second PO
-- submission or duplicate upload must never create a second order.
DROP PROCEDURE IF EXISTS sp_quote_order $$
CREATE PROCEDURE sp_quote_order(IN p_actor CHAR(36), IN p_id CHAR(36), IN p_revision INT,
  IN p_ref VARCHAR(100), IN p_date DATE, IN p_file CHAR(36))
BEGIN
  DECLARE v_rev INT;
  DECLARE v_customer CHAR(36);
  DECLARE v_no VARCHAR(60);
  DECLARE v_id CHAR(36) DEFAULT UUID();
  DECLARE EXIT HANDLER FOR 1062 BEGIN ROLLBACK;
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This PO number or document is already linked to an order.';
  END;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','create');
  CALL sp_require_permission(p_actor,'SalesOrders','update');
  IF NULLIF(TRIM(p_ref),'') IS NULL OR p_date IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enter the customer PO number and date.';
  END IF;
  IF p_date>CURDATE() THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer PO date cannot be in the future.';
  END IF;
  START TRANSACTION;
    SELECT revision,customer_id INTO v_rev,v_customer FROM sales_enquiries WHERE id=p_id AND order_id IS NULL FOR UPDATE;
    IF v_rev IS NULL OR NOT (v_rev <=> p_revision) OR NOT EXISTS(
      SELECT 1 FROM sales_quotations q JOIN customers c ON c.id=v_customer
      WHERE q.enquiry_id=p_id AND q.revision=v_rev AND q.sent_at IS NOT NULL
      AND LEAST(q.valid_until,q.delivery_date)>=CURDATE() AND (q.gstin <=> c.gstin) AND q.customer_name=c.name) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Use the latest sent quotation for this customer. Check its validity, customer details and order link.';
    END IF;
    IF p_file IS NOT NULL AND NOT EXISTS(SELECT 1 FROM customer_po_files WHERE id=p_file) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='PO file unavailable. Upload the original again.';
    END IF;
    IF EXISTS(SELECT 1 FROM sales_quote_lines l JOIN items i ON i.id=l.item_id
      WHERE l.enquiry_id=p_id AND l.revision=v_rev AND (i.code<>l.code OR i.name<>l.name
        OR i.category<>'FINISHED_GOODS' OR LOWER(TRIM(i.uom)) NOT IN ('m','mtr','mtrs','metre','meter','metres','meters'))) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Product details changed since quotation. Review the items and prepare a new version.';
    END IF;
    CALL sp_next_doc_no('SO',v_no);
    INSERT INTO sales_orders(id,order_number,customer_id,customer_name,customer_gstin,delivery_date,
      approval_method,status,notes,proforma_ref,proforma_sent_at)
      SELECT v_id,v_no,v_customer,customer_name,gstin,delivery_date,'DOCUMENT','PENDING_APPROVAL',terms,quote_number,sent_at
      FROM sales_quotations WHERE enquiry_id=p_id AND revision=v_rev;
    INSERT INTO sales_order_items(sales_order_id,item_id,qty,rate)
      SELECT v_id,item_id,qty,rate FROM sales_quote_lines WHERE enquiry_id=p_id AND revision=v_rev;
    CALL sp_check_po_reference(v_customer,p_ref,v_id);
    INSERT INTO customer_pos(order_id,customer_id,po_number,po_date,file_id)
      VALUES(v_id,v_customer,TRIM(p_ref),p_date,p_file);
    UPDATE sales_enquiries SET order_id=v_id WHERE id=p_id;
    INSERT INTO order_events(order_id,actor_id,action,detail,created_at)
      SELECT v_id,created_by,'Enquiry received',enquiry_number,created_at FROM sales_enquiries WHERE id=p_id
      UNION ALL SELECT v_id,created_by,'Quotation prepared',CONCAT(quote_number,' / v',revision),created_at
        FROM sales_quotations WHERE enquiry_id=p_id
      UNION ALL SELECT v_id,sent_by,'Quotation sent',CONCAT(quote_number,' / v',revision),sent_at
        FROM sales_quotations WHERE enquiry_id=p_id AND sent_at IS NOT NULL;
    INSERT INTO order_events(order_id,actor_id,action,detail) VALUES(v_id,p_actor,'CREATED',v_no);
    INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
      SELECT v_id,p_actor,'SUBMIT',CONCAT(TRIM(p_ref),' / ',quote_number,' v',v_rev),
        JSON_OBJECT('enquiry',p_id,'quote',quote_number,'version',v_rev,'customer',v_customer,'delivery',delivery_date,
                    'po',TRIM(p_ref),'date',p_date,'file',p_file,'revision',1)
      FROM sales_quotations WHERE enquiry_id=p_id AND revision=v_rev;
  COMMIT;
  SELECT v_id AS id;
END $$

DROP PROCEDURE IF EXISTS sp_order_quote $$
CREATE PROCEDURE sp_order_quote(IN p_actor CHAR(36), IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT e.id,e.enquiry_number,e.revision,q.quote_number,q.gstin,q.delivery_date,q.customer_name,q.terms
    FROM sales_enquiries e JOIN sales_quotations q ON q.enquiry_id=e.id AND q.revision=e.revision
    WHERE e.order_id=p_id;
  SELECT l.* FROM sales_enquiries e JOIN sales_quote_lines l ON l.enquiry_id=e.id AND l.revision=e.revision
    WHERE e.order_id=p_id ORDER BY l.line_no;
END $$
DELIMITER ;
