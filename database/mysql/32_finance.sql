-- Additional commercial terms, packaging units and financial links. No historical vouchers are edited.
USE hpos;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS customer_terms (
 customer_id CHAR(36) PRIMARY KEY,
 credit_days SMALLINT UNSIGNED, credit_limit DECIMAL(16,2),
 billing_address VARCHAR(255), place_state CHAR(2),
 FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE CASCADE,
 CHECK (credit_days IN (0,30,45,80)), CHECK (credit_limit>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS supplier_packs (
 item_id CHAR(36) PRIMARY KEY, pack_size DECIMAL(16,3) NOT NULL,
 FOREIGN KEY(item_id) REFERENCES items(id) ON DELETE CASCADE, CHECK(pack_size>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bill_sources (
 bill_id CHAR(36) PRIMARY KEY, receipt_id CHAR(36), actor_id CHAR(36) NOT NULL,
 request_key CHAR(32), UNIQUE(actor_id, request_key),
 FOREIGN KEY(bill_id) REFERENCES purchase_invoices(id),
 FOREIGN KEY(receipt_id) REFERENCES purchase_receipts(id)
) ENGINE=InnoDB;

-- A draft reserves its receipt quantities. Cancelling the draft releases them.
CREATE OR REPLACE VIEW v_unbilled_receipts AS
SELECT l.purchase_receipt_id AS receipt_id,l.item_id,l.rate,
       SUM(l.qty)-COALESCE(b.qty,0) AS qty
FROM purchase_receipt_items l
JOIN purchase_receipts r ON r.id=l.purchase_receipt_id AND r.status='SUBMITTED'
LEFT JOIN (
  SELECT s.receipt_id,i.item_id,i.rate,SUM(i.qty) AS qty FROM bill_sources s
  JOIN purchase_invoices p ON p.id=s.bill_id AND p.status<>'CANCELLED'
  JOIN purchase_invoice_items i ON i.purchase_invoice_id=p.id
  GROUP BY s.receipt_id,i.item_id,i.rate
) b ON b.receipt_id=l.purchase_receipt_id AND b.item_id=l.item_id AND b.rate=l.rate
GROUP BY l.purchase_receipt_id,l.item_id,l.rate,b.qty;

INSERT IGNORE INTO gl_accounts (code,name,acct_type,subtype,is_system) VALUES
('HP-CADV','Customer advances','LIABILITY','ADVANCE_RECEIVED',1),
('HP-SADV','Supplier advances','ASSET','ADVANCE_PAID',1);

CREATE TABLE IF NOT EXISTS payment_advances (
 payment_id CHAR(36) PRIMARY KEY, remaining DECIMAL(16,2) NOT NULL,
 FOREIGN KEY(payment_id) REFERENCES payment_entries(id), CHECK(remaining>=0)
) ENGINE=InnoDB;

-- A receipt explicitly attached to an order can only settle that order's invoices.
CREATE TABLE IF NOT EXISTS order_advances (
 payment_id CHAR(36) PRIMARY KEY, order_id CHAR(36) NOT NULL,
 FOREIGN KEY(payment_id) REFERENCES payment_advances(payment_id),
 FOREIGN KEY(order_id) REFERENCES sales_orders(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS advance_allocations (
 id CHAR(36) PRIMARY KEY, payment_id CHAR(36) NOT NULL,
 sales_invoice_id CHAR(36), purchase_invoice_id CHAR(36), amount DECIMAL(16,2) NOT NULL,
 reversed_at DATETIME(3), created_at DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3),
 FOREIGN KEY(payment_id) REFERENCES payment_advances(payment_id),
 FOREIGN KEY(sales_invoice_id) REFERENCES sales_invoices(id),
 FOREIGN KEY(purchase_invoice_id) REFERENCES purchase_invoices(id),
 CHECK((sales_invoice_id IS NULL)<>(purchase_invoice_id IS NULL)), CHECK(amount>0)
) ENGINE=InnoDB;

DELIMITER $$
DROP FUNCTION IF EXISTS fn_credit_days $$
CREATE FUNCTION fn_credit_days(p_customer CHAR(36)) RETURNS INT
READS SQL DATA
BEGIN
 RETURN COALESCE((SELECT credit_days FROM customer_terms WHERE customer_id=p_customer),
   (SELECT CAST(setting_value AS SIGNED) FROM system_settings WHERE setting_key='default_credit_days'),30);
END $$

DROP PROCEDURE IF EXISTS sp_customer_save_terms $$
CREATE PROCEDURE sp_customer_save_terms(IN a CHAR(36),IN cid CHAR(36),IN cname VARCHAR(190),
 IN gst VARCHAR(15),IN mail VARCHAR(190),IN tel VARCHAR(40),IN days_due INT,
 IN credit DECIMAL(16,2),IN addr VARCHAR(255),IN place CHAR(2),OUT saved CHAR(36))
BEGIN
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 IF days_due NOT IN (0,30,45,80) OR credit<0 OR place NOT REGEXP '^[0-9]{2}$' THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the credit terms, limit and two-digit place of supply.';
 END IF;
 START TRANSACTION;
 CALL sp_customer_save(a,cid,cname,gst,mail,tel,saved);
 INSERT INTO customer_terms(customer_id,credit_days,credit_limit,billing_address,place_state)
 VALUES(saved,days_due,credit,addr,place)
 ON DUPLICATE KEY UPDATE credit_days=days_due,credit_limit=credit,billing_address=addr,place_state=place;
 COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_buying_pack_save $$
CREATE PROCEDURE sp_buying_pack_save(IN a CHAR(36),IN item CHAR(36),IN lead_days INT,
 IN smallest DECIMAL(16,3),IN supplier CHAR(36),IN bag DECIMAL(16,3))
BEGIN
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 START TRANSACTION;
 CALL sp_item_buying_save(a,item,lead_days,smallest,supplier);
 IF bag IS NULL THEN DELETE FROM supplier_packs WHERE item_id=item;
 ELSE
   INSERT INTO supplier_packs(item_id,pack_size) VALUES(item,bag)
   ON DUPLICATE KEY UPDATE pack_size=bag;
 END IF;
 COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_bill_receipts $$
CREATE PROCEDURE sp_bill_receipts(IN a CHAR(36),IN target CHAR(36))
BEGIN
 CALL sp_require_permission(a,'Accounts','create');
 SELECT r.id,r.receipt_number,r.supplier_id,p.po_number,s.name
 FROM purchase_receipts r JOIN purchase_orders p ON p.id=r.purchase_order_id
 JOIN suppliers s ON s.id=r.supplier_id
 WHERE r.status='SUBMITTED' AND EXISTS (SELECT 1 FROM v_unbilled_receipts u WHERE u.receipt_id=r.id AND u.qty>0)
 ORDER BY r.receipt_date DESC;
 SELECT u.*,COALESCE((SELECT setting_value FROM system_settings WHERE setting_key='default_tax_rate'),'18') AS tax_rate
 FROM v_unbilled_receipts u WHERE receipt_id=target AND qty>0 ORDER BY item_id,rate;
END $$

-- Serialize allocations on the party and lock each invoice and advance before
-- using their balances. Only a single open invoice is an unambiguous match.
DROP PROCEDURE IF EXISTS sp_match_advances $$
CREATE PROCEDURE sp_match_advances(IN party CHAR(36), IN customer_side BOOLEAN,
 IN chosen_bill CHAR(36), IN chosen_payment CHAR(36), IN actor CHAR(36))
match_funds: BEGIN
 DECLARE bill CHAR(36); DECLARE locked_party CHAR(36); DECLARE pay CHAR(36);
 DECLARE aid CHAR(36); DECLARE vid CHAR(36); DECLARE bill_no VARCHAR(40); DECLARE pay_no VARCHAR(40);
 DECLARE due DECIMAL(16,2); DECLARE usable DECIMAL(16,2); DECLARE applied DECIMAL(16,2);
 DECLARE billed DATE; DECLARE paid_on DATE; DECLARE open_count INT;
 DECLARE finished BOOLEAN DEFAULT FALSE;
 DECLARE target_order CHAR(36);
 DECLARE allow_general BOOLEAN DEFAULT TRUE;
 DECLARE advances CURSOR FOR
   SELECT p.id,p.payment_number,p.payment_date FROM payment_entries p
   JOIN payment_advances b ON b.payment_id=p.id
   LEFT JOIN order_advances oa ON oa.payment_id=p.id
   WHERE ((oa.order_id IS NULL AND allow_general) OR oa.order_id=target_order)
     AND IF(customer_side,p.customer_id,p.supplier_id)=party AND b.remaining>0
     AND p.status='SUBMITTED' AND (chosen_payment IS NULL OR p.id=chosen_payment)
   ORDER BY oa.order_id IS NULL,p.payment_date,p.created_at,p.id FOR UPDATE;
 IF customer_side THEN
   SELECT id INTO locked_party FROM customers WHERE id=party FOR UPDATE;
   SELECT COUNT(*),MIN(id) INTO open_count,bill FROM sales_invoices
   WHERE customer_id=party AND status IN ('UNPAID','PARTIAL')
     AND (chosen_bill IS NULL OR id=chosen_bill) FOR UPDATE;
   IF open_count=1 THEN
     SELECT outstanding,invoice_number,invoice_date,sales_order_id INTO due,bill_no,billed,target_order
       FROM sales_invoices WHERE id=bill FOR UPDATE;
     IF chosen_bill IS NOT NULL AND chosen_payment IS NULL THEN
       -- On issue, only explicitly reserved funds may bypass ambiguity.
       SELECT COUNT(*)=1 INTO allow_general FROM sales_invoices
        WHERE customer_id=party AND status IN ('UNPAID','PARTIAL') FOR UPDATE;
     END IF;
     IF chosen_payment IS NOT NULL AND EXISTS(
       SELECT 1 FROM order_advances oa WHERE oa.payment_id=chosen_payment AND NOT (oa.order_id <=> target_order)
     ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This advance belongs to a different order.'; END IF;
   END IF;
 ELSE
   SELECT id INTO locked_party FROM suppliers WHERE id=party FOR UPDATE;
   SELECT COUNT(*),MIN(id) INTO open_count,bill FROM purchase_invoices
   WHERE supplier_id=party AND status IN ('UNPAID','PARTIAL')
     AND (chosen_bill IS NULL OR id=chosen_bill) FOR UPDATE;
   IF open_count=1 THEN
     SELECT outstanding,invoice_number,invoice_date INTO due,bill_no,billed FROM purchase_invoices WHERE id=bill FOR UPDATE;
   END IF;
 END IF;
 IF open_count<>1 OR COALESCE(due,0)<=0 THEN
   IF chosen_bill IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose an open invoice for this party.'; END IF;
   LEAVE match_funds;
 END IF;
 OPEN advances;
 funds: WHILE due>0 DO
   BEGIN
     DECLARE CONTINUE HANDLER FOR NOT FOUND SET finished=TRUE;
     FETCH advances INTO pay,pay_no,paid_on;
   END;
   IF finished THEN LEAVE funds; END IF;
   SELECT remaining INTO usable FROM payment_advances WHERE payment_id=pay FOR UPDATE;
   SET applied=LEAST(usable,due);
   SET aid=UUID();
   INSERT INTO advance_allocations(id,payment_id,sales_invoice_id,purchase_invoice_id,amount)
   VALUES(aid,pay,IF(customer_side,bill,NULL),IF(customer_side,NULL,bill),applied);
   UPDATE payment_advances SET remaining=remaining-applied WHERE payment_id=pay;
   CALL sp_gl_begin('JOURNAL',GREATEST(billed,paid_on),CONCAT('Apply ',pay_no,' to ',bill_no),bill_no,'ADVANCE',aid,actor,vid);
   IF customer_side THEN
     CALL sp_gl_line(vid,fn_gl_id('HP-CADV'),applied,0,'CUSTOMER',party,pay_no);
     CALL sp_gl_line(vid,fn_gl_id('1200'),0,applied,'CUSTOMER',party,bill_no);
   ELSE
     CALL sp_gl_line(vid,fn_gl_id('2000'),applied,0,'SUPPLIER',party,bill_no);
     CALL sp_gl_line(vid,fn_gl_id('HP-SADV'),0,applied,'SUPPLIER',party,pay_no);
   END IF;
   CALL sp_gl_end(vid);
   SET due=due-applied;
 END WHILE;
 CLOSE advances;
 IF applied IS NULL AND chosen_payment IS NOT NULL THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='There is no remaining advance to apply.';
 END IF;
 IF applied IS NOT NULL THEN
   IF customer_side THEN CALL sp_recalc_sales_invoice(bill);
   ELSE CALL sp_recalc_purchase_invoice(bill); END IF;
 END IF;
END $$

DROP PROCEDURE IF EXISTS sp_apply_advances $$
CREATE PROCEDURE sp_apply_advances(IN bill CHAR(36))
BEGIN
 DECLARE cid CHAR(36);
 SELECT customer_id INTO cid FROM sales_invoices WHERE id=bill FOR UPDATE;
 IF EXISTS(SELECT 1 FROM sales_invoices WHERE id=bill AND status IN ('UNPAID','PARTIAL') AND outstanding>0) THEN
   CALL sp_match_advances(cid,TRUE,bill,NULL,NULL);
 END IF;
END $$

DROP PROCEDURE IF EXISTS sp_advance_apply $$
CREATE PROCEDURE sp_advance_apply(IN a CHAR(36),IN pay CHAR(36),IN bill CHAR(36))
BEGIN
 DECLARE cust CHAR(36); DECLARE supp CHAR(36);
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(a,'Accounts','update');
 START TRANSACTION;
 SELECT customer_id,supplier_id INTO cust,supp FROM payment_entries WHERE id=pay AND status='SUBMITTED' FOR UPDATE;
 IF COALESCE(cust,supp) IS NULL OR bill IS NULL THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose an advance and invoice.';
 END IF;
 CALL sp_match_advances(COALESCE(cust,supp),cust IS NOT NULL,bill,pay,a);
 COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_return_advances $$
CREATE PROCEDURE sp_return_advances(IN pay CHAR(36),IN sale CHAR(36),IN purchase CHAR(36))
BEGIN
 DECLARE done BOOLEAN DEFAULT FALSE; DECLARE aid CHAR(36); DECLARE pid CHAR(36);
 DECLARE sid CHAR(36); DECLARE bid CHAR(36); DECLARE amt DECIMAL(16,2);
 DECLARE applied CURSOR FOR SELECT id,payment_id,sales_invoice_id,purchase_invoice_id,amount
   FROM advance_allocations WHERE reversed_at IS NULL AND
   (payment_id=pay OR sales_invoice_id=sale OR purchase_invoice_id=purchase) ORDER BY id FOR UPDATE;
 OPEN applied;
 reversals: LOOP
   BEGIN
     DECLARE CONTINUE HANDLER FOR NOT FOUND SET done=TRUE;
     FETCH applied INTO aid,pid,sid,bid,amt;
   END;
   IF done THEN LEAVE reversals; END IF;
   CALL sp_gl_unpost_source('ADVANCE',aid,'Advance released');
   UPDATE advance_allocations SET reversed_at=NOW(3) WHERE id=aid;
   UPDATE payment_advances SET remaining=remaining+amt WHERE payment_id=pid;
   IF pay IS NOT NULL THEN
     IF sid IS NOT NULL THEN CALL sp_recalc_sales_invoice(sid);
     ELSE CALL sp_recalc_purchase_invoice(bid); END IF;
   END IF;
 END LOOP;
 CLOSE applied;
END $$

DROP PROCEDURE IF EXISTS sp_bill_save $$
CREATE PROCEDURE sp_bill_save(
  IN p_actor CHAR(36), IN p_supplier_id CHAR(36), IN p_invoice_date DATETIME, IN p_due_date DATETIME,
  IN p_total_amount DECIMAL(16,2), IN p_items JSON, IN receipt CHAR(36), IN token_key CHAR(32), OUT p_out_id CHAR(36))
save_bill: BEGIN
  DECLARE confirmed CHAR(36);
  DECLARE locked_actor CHAR(36);
  DECLARE v_expected INT DEFAULT IFNULL(JSON_LENGTH(p_items), 0);
  DECLARE v_no VARCHAR(60);
  DECLARE v_days INT DEFAULT 30;
  DECLARE v_date DATETIME(3) DEFAULT IFNULL(p_invoice_date, NOW(3));
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

  CALL sp_require_permission(p_actor, 'Accounts', 'create');
  IF v_expected = 0 AND (p_total_amount IS NULL OR p_total_amount <= 0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Enter line items or a total amount';
  END IF;
  SELECT CAST(setting_value AS SIGNED) INTO v_days FROM system_settings WHERE setting_key = 'default_credit_days';

  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    IF token_key IS NOT NULL THEN
      -- A double tap can send both requests before either commits.
      SELECT id INTO locked_actor FROM users WHERE id=p_actor FOR UPDATE;
      SET p_out_id=(SELECT bill_id FROM bill_sources WHERE actor_id=p_actor AND request_key=token_key);
      IF p_out_id IS NOT NULL THEN
        -- A browser history edit must not post the first draft under different inputs.
        IF NOT EXISTS (
          SELECT 1 FROM purchase_invoices pi JOIN bill_sources b ON b.bill_id=pi.id
          WHERE pi.id=p_out_id AND pi.supplier_id=p_supplier_id AND (b.receipt_id <=> receipt)
            AND (p_invoice_date IS NULL OR pi.invoice_date=p_invoice_date)
            AND (p_due_date IS NULL OR pi.due_date=p_due_date)
            AND (v_expected>0 OR pi.total_amount=p_total_amount)
        ) OR EXISTS (
          SELECT 1 FROM (
            SELECT item_id,qty,rate,tax_rate,1 AS n FROM purchase_invoice_items WHERE purchase_invoice_id=p_out_id
            UNION ALL
            SELECT jt.item_id COLLATE utf8mb4_unicode_ci,jt.qty,jt.rate,COALESCE(jt.tax_rate,18),-1
            FROM JSON_TABLE(p_items,'$[*]' COLUMNS (
              item_id CHAR(36) PATH '$.itemId', qty DECIMAL(16,3) PATH '$.qty',
              rate DECIMAL(16,2) PATH '$.rate', tax_rate DECIMAL(5,2) PATH '$.taxRate'
            )) jt
          ) compared GROUP BY item_id,qty,rate,tax_rate HAVING SUM(n)<>0
        ) THEN
          SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This form was already saved with different values. Review the existing bill or open a new form.';
        END IF;
        COMMIT;
        LEAVE save_bill;
      END IF;
    END IF;
    IF receipt IS NOT NULL THEN
      SELECT id INTO confirmed FROM purchase_receipts
       WHERE id=receipt AND status='SUBMITTED' AND supplier_id=p_supplier_id FOR UPDATE;
      IF confirmed IS NULL OR v_expected=0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a submitted goods receipt for this supplier and include its accepted lines.';
      END IF;
    END IF;
    CALL sp_next_doc_no('PI', v_no);
    SET p_out_id = UUID();
    INSERT INTO purchase_invoices (id, invoice_number, supplier_id, invoice_date, due_date, status,
                                   subtotal_amount, total_amount, outstanding)
    VALUES (p_out_id, v_no, p_supplier_id, v_date,
            IFNULL(p_due_date, v_date + INTERVAL IFNULL(v_days,30) DAY), 'DRAFT',
            IF(v_expected = 0, p_total_amount, 0), IF(v_expected = 0, p_total_amount, 0),
            IF(v_expected = 0, p_total_amount, 0));

    IF v_expected > 0 THEN
      INSERT INTO purchase_invoice_items (purchase_invoice_id, item_id, qty, rate, tax_rate)
      SELECT p_out_id, i.id, jt.qty, jt.rate, IFNULL(jt.tax_rate, 18.00)
        FROM JSON_TABLE(p_items, '$[*]' COLUMNS (
               item_id  CHAR(36)      PATH '$.itemId',
               qty      DECIMAL(16,3) PATH '$.qty',
               rate     DECIMAL(16,2) PATH '$.rate',
               tax_rate DECIMAL(5,2)  PATH '$.taxRate')) jt
        JOIN items i ON i.id = (jt.item_id COLLATE utf8mb4_unicode_ci);
      IF ROW_COUNT() <> v_expected THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'One or more invoice items were not found';
      END IF;
      CALL sp_recalc_purchase_invoice(p_out_id);
    END IF;
  IF receipt IS NOT NULL AND EXISTS (
    SELECT 1 FROM purchase_invoice_items i LEFT JOIN v_unbilled_receipts u
      ON u.receipt_id=receipt AND i.item_id=u.item_id AND i.rate=u.rate
    WHERE i.purchase_invoice_id=p_out_id GROUP BY i.item_id,i.rate,u.qty
    HAVING u.qty IS NULL OR MIN(i.qty)<=0 OR SUM(i.qty)>u.qty
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the item, receipt rate and remaining accepted quantity. A draft may already cover these goods.';
  END IF;
  INSERT INTO bill_sources(bill_id,receipt_id,actor_id,request_key) VALUES(p_out_id,receipt,p_actor,token_key);
  COMMIT;
END $$

DELIMITER ;
