-- Checked cartons are still physical stock until the dispatch scan.
USE hpos;
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS packing_checks (
 serial VARCHAR(60) PRIMARY KEY, disposition VARCHAR(8) NOT NULL,
 checked_m DECIMAL(16,3) NOT NULL, checked_kg DECIMAL(12,3) NOT NULL,
 checked_by CHAR(36) NOT NULL, checked_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 label_id CHAR(36) UNIQUE,
 FOREIGN KEY (serial) REFERENCES production_cartons(serial),
 FOREIGN KEY (checked_by) REFERENCES users(id),
 FOREIGN KEY (label_id) REFERENCES carton_labels(id),
 CHECK(disposition IN ('PACK','KEEP') AND checked_m>0 AND checked_kg>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS packing_slips (
 note_id CHAR(36) PRIMARY KEY, packed_by CHAR(36) NOT NULL,
 packed_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 carton_count INT NOT NULL, metres DECIMAL(23,3) NOT NULL, weight_kg DECIMAL(23,3) NOT NULL,
 leftover_m DECIMAL(23,3) NOT NULL, storage_note VARCHAR(240), split_reason VARCHAR(240), balances JSON NOT NULL,
 FOREIGN KEY (note_id) REFERENCES delivery_notes(id), FOREIGN KEY (packed_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_pack_cartons AS
SELECT w.sales_order_id,w.fg_item_id AS item_id,p.serial,p.job_id,p.batch_id,p.printed_ref,p.metres,p.weight_kg,
 b.batch_number,x.checked_by,x.checked_at,x.checked_m,x.checked_kg,x.disposition,x.label_id,c.carton_code,
 c.delivery_note_id,c.scanned,u.name AS checker,
 CASE WHEN x.label_id IS NOT NULL OR x.disposition='KEEP' THEN x.disposition
      WHEN q.verdict='PASS' AND p.metres<=COALESCE(cs.max_m,900) THEN 'PACK' END AS effective,
 p.metres>COALESCE(cs.max_m,900) AS oversize
FROM production_cartons p JOIN job_cards j ON j.id=p.job_id JOIN work_orders w ON w.id=j.work_order_id
JOIN batches b ON b.id=p.batch_id AND b.batch_number=w.fg_batch_number AND b.item_id=w.fg_item_id
LEFT JOIN v_qc_batches q ON q.batch_id=p.batch_id AND q.wo_id=w.id
LEFT JOIN carton_standards cs ON cs.product_id=w.fg_item_id
LEFT JOIN packing_checks x ON x.serial=p.serial LEFT JOIN carton_labels c ON c.id=x.label_id
LEFT JOIN users u ON u.id=x.checked_by WHERE p.void_at IS NULL;

CREATE OR REPLACE VIEW v_pack_batches AS
SELECT q.sales_order_id,q.batch_id,q.batch_number,q.item_id,q.wo_id,q.work_order_number,q.name,q.code,q.quantity,
 q.verdict,q.previous_id,q.report_number,q.physical_stock,q.packed_stock,
 COALESCE(t.unchecked_m,0) AS unchecked_m,COALESCE(t.boxes,0) AS boxes,COALESCE(t.unchecked,0) AS unchecked,
 COALESCE(t.ready_count,0) AS ready_count,COALESCE(t.ready_m,0) AS ready_m,COALESCE(t.ready_kg,0) AS ready_kg,
 COALESCE(t.kept_m,0) AS kept_m, q.physical_stock-q.packed_stock-COALESCE(t.boxed_m,0) AS loose_m
FROM v_qc_batches q LEFT JOIN (
 SELECT batch_id,COUNT(*) AS boxes,SUM(metres) AS boxed_m,SUM(effective IS NULL) AS unchecked,SUM(IF(effective IS NULL,metres,0)) AS unchecked_m,
 SUM(IF(effective='PACK',1,0)) AS ready_count,SUM(IF(effective='PACK',metres,0)) AS ready_m,
 SUM(IF(effective='PACK',weight_kg,0)) AS ready_kg,SUM(IF(effective='KEEP',metres,0)) AS kept_m
 FROM v_pack_cartons WHERE label_id IS NULL GROUP BY batch_id
) t ON t.batch_id=q.batch_id WHERE q.sales_order_id IS NOT NULL AND q.verdict<>'SCRAP';

CREATE OR REPLACE VIEW v_pack_lines AS
SELECT l.sales_order_id,l.item_id,i.code,i.name,l.ordered_m,COALESCE(a.allocated_m,0) AS allocated_m,
 COALESCE(b.made_m,0) AS made_m,COALESCE(b.boxes,0) AS boxes,COALESCE(b.unchecked,0) AS unchecked,
 COALESCE(b.ready_count,0) AS ready_count,COALESCE(b.ready_m,0) AS ready_m,COALESCE(b.ready_kg,0) AS ready_kg,
 COALESCE(b.loose_m,0) AS loose_m,COALESCE(b.kept_m,0) AS kept_m,COALESCE(b.blocked,0) AS blocked,
 l.ordered_m-COALESCE(a.allocated_m,0)-COALESCE(b.ready_m,0) AS remaining_m
FROM (SELECT sales_order_id,item_id,SUM(qty) AS ordered_m FROM sales_order_items GROUP BY sales_order_id,item_id) l
JOIN items i ON i.id=l.item_id
LEFT JOIN (SELECT n.sales_order_id,b.item_id,SUM(c.quantity) AS allocated_m FROM carton_labels c
 JOIN delivery_notes n ON n.id=c.delivery_note_id JOIN batches b ON b.id=c.batch_id GROUP BY n.sales_order_id,b.item_id
) a ON a.sales_order_id=l.sales_order_id AND a.item_id=l.item_id
LEFT JOIN (SELECT sales_order_id,item_id,SUM(quantity) AS made_m,SUM(boxes) AS boxes,SUM(unchecked) AS unchecked,
 SUM(ready_count) AS ready_count,SUM(ready_m) AS ready_m,SUM(ready_kg) AS ready_kg,SUM(loose_m) AS loose_m,
 SUM(kept_m) AS kept_m,SUM(verdict<>'PASS' AND physical_stock>packed_stock) AS blocked
 FROM v_pack_batches GROUP BY sales_order_id,item_id
) b ON b.sales_order_id=l.sales_order_id AND b.item_id=l.item_id;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_packing_queue $$
CREATE PROCEDURE sp_packing_queue(IN p_actor CHAR(36))
BEGIN
 CALL sp_require_permission(p_actor,'Dispatch','read');
 SELECT o.id,o.order_number,o.customer_name,o.delivery_date,o.status,
   SUM(l.ordered_m) AS ordered_m,SUM(l.made_m) AS made_m,SUM(l.boxes) AS boxes,SUM(l.ready_count) AS ready_count,
   SUM(l.loose_m) AS loose_m,SUM(l.kept_m) AS kept_m,SUM(l.blocked) AS blocked,SUM(l.unchecked) AS unchecked,
   SUM(ABS(l.remaining_m)) AS difference_m,
   (SELECT n.id FROM delivery_notes n WHERE n.sales_order_id=o.id AND n.status='DRAFT' LIMIT 1) AS draft_id
 FROM sales_orders o JOIN v_pack_lines l ON l.sales_order_id=o.id
 WHERE o.status IN ('CONFIRMED','APPROVED','IN_PRODUCTION','READY_TO_DISPATCH','DISPATCH_PREP')
 GROUP BY o.id ORDER BY o.delivery_date,o.order_number;
 SELECT n.sales_order_id,n.dn_number,n.status,o.order_number,o.customer_name,p.*,u.name AS packer
   FROM packing_slips p JOIN delivery_notes n ON n.id=p.note_id JOIN users u ON u.id=p.packed_by
   JOIN sales_orders o ON o.id=n.sales_order_id ORDER BY p.packed_at DESC LIMIT 100;
END $$

DROP PROCEDURE IF EXISTS sp_packing_get $$
CREATE PROCEDURE sp_packing_get(IN p_actor CHAR(36),IN p_order CHAR(36))
BEGIN
  CALL sp_packing_get_page(p_actor,p_order,0);
END $$

DROP PROCEDURE IF EXISTS sp_packing_get_page $$
CREATE PROCEDURE sp_packing_get_page(IN p_actor CHAR(36),IN p_order CHAR(36),IN p_offset INT)
BEGIN
  SET p_offset=GREATEST(0,COALESCE(p_offset,0));
 CALL sp_require_permission(p_actor,'Dispatch','read');
 SELECT o.id,o.status,o.order_number,o.customer_name,o.delivery_date,
   EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=p_actor) AS is_owner,
   (SELECT id FROM delivery_notes WHERE sales_order_id=o.id AND status='DRAFT' LIMIT 1) AS draft_id
 FROM sales_orders o WHERE o.id=p_order;
 SELECT * FROM v_pack_lines WHERE sales_order_id=p_order ORDER BY code;
 SELECT * FROM v_pack_batches WHERE sales_order_id=p_order ORDER BY batch_number;
 SELECT c.* FROM v_pack_cartons c JOIN v_pack_batches b ON b.batch_id=c.batch_id
 WHERE c.sales_order_id=p_order ORDER BY c.label_id IS NOT NULL,c.effective IS NOT NULL,c.effective='PACK',c.serial LIMIT 101 OFFSET p_offset;
 SELECT j.job_card_id,j.workstation_code,j.good_qty,j.fg_batch_number,j.fg_name,j.boxed,j.status,j.cartons_locked
 FROM v_run_summary j WHERE j.sales_order_id=p_order ORDER BY j.workstation_code;
 SELECT n.id,n.dn_number,n.status,p.carton_count,p.metres,p.weight_kg,p.leftover_m,p.storage_note,p.split_reason,
   p.packed_at,p.balances,u.name AS packer FROM delivery_notes n LEFT JOIN packing_slips p ON p.note_id=n.id
   LEFT JOIN users u ON u.id=p.packed_by WHERE n.sales_order_id=p_order ORDER BY n.created_at DESC;
END $$

DROP PROCEDURE IF EXISTS sp_packing_lock $$
CREATE PROCEDURE sp_packing_lock(IN p_actor CHAR(36),IN p_order CHAR(36))
BEGIN
 DECLARE v_status VARCHAR(30);
 CALL sp_require_permission(p_actor,'Dispatch','create');
 SELECT status INTO v_status FROM sales_orders WHERE id=p_order FOR UPDATE;
 IF v_status IS NULL OR v_status NOT IN ('CONFIRMED','APPROVED','IN_PRODUCTION','READY_TO_DISPATCH','DISPATCH_PREP')
   OR EXISTS(SELECT 1 FROM delivery_notes WHERE sales_order_id=p_order AND status='DRAFT') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Use the existing delivery note or choose an open order.';
 END IF;
END $$

DROP PROCEDURE IF EXISTS sp_packing_check $$
CREATE PROCEDURE sp_packing_check(IN p_actor CHAR(36),IN p_order CHAR(36),IN p_code VARCHAR(60),
 IN p_m DECIMAL(16,3),IN p_kg DECIMAL(12,3),IN p_action VARCHAR(8),IN p_reason VARCHAR(200))
BEGIN
 DECLARE v_pc VARCHAR(60); DECLARE v_m DECIMAL(16,3); DECLARE v_kg DECIMAL(12,3);
 DECLARE v_batch CHAR(36); DECLARE v_existing VARCHAR(8); DECLARE v_n INT;
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
 START TRANSACTION;
 CALL sp_packing_lock(p_actor,p_order);
 SET p_code=NULLIF(TRIM(p_code),'');
 SELECT COUNT(*),MIN(serial) INTO v_n,v_pc FROM v_pack_cartons
   WHERE sales_order_id=p_order AND (serial=p_code OR printed_ref=p_code);
 IF v_n>1 AND NOT EXISTS(SELECT 1 FROM v_pack_cartons WHERE sales_order_id=p_order AND serial=p_code) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Printed serial repeats across batches. Scan the unique HPOS serial.';
 END IF;
 IF v_n>1 THEN SET v_pc=p_code; END IF;
 SELECT batch_id,metres,weight_kg,disposition INTO v_batch,v_m,v_kg,v_existing FROM v_pack_cartons
 WHERE serial=v_pc AND sales_order_id=p_order AND label_id IS NULL FOR UPDATE;
 IF v_batch IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Serial is missing, voided, already packed or belongs to another order.'; END IF;
 IF p_action='DEFER' AND v_existing IS NULL THEN
   INSERT INTO packing_checks(serial,disposition,checked_m,checked_kg,checked_by) VALUES(v_pc,'KEEP',v_m,v_kg,p_actor);
 ELSEIF p_action='DEFER' AND v_existing='PACK' THEN
   UPDATE packing_checks SET disposition='KEEP' WHERE serial=v_pc AND label_id IS NULL;
 ELSEIF p_action='INCLUDE' AND v_existing='KEEP' THEN
   CALL sp_dispatch_check_batch(p_order,v_batch,v_m,1);
   IF NOT EXISTS(SELECT 1 FROM v_pack_lines l JOIN batches b ON b.item_id=l.item_id
       WHERE l.sales_order_id=p_order AND b.id=v_batch AND l.remaining_m>=v_m) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This carton exceeds the remaining product quantity.';
   END IF;
   UPDATE packing_checks SET disposition='PACK' WHERE serial=v_pc AND label_id IS NULL;
 ELSEIF p_action='RESET' THEN
   IF v_existing IS NULL OR COALESCE(TRIM(p_reason),'')='' THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Give a reason to reopen a checked carton.';
   END IF;
   DELETE FROM packing_checks WHERE serial=v_pc AND label_id IS NULL;
 ELSE
   IF v_existing IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Serial already verified. Reopen it to make a correction.'; END IF;
   IF NOT (v_m <=> p_m) OR NOT (v_kg <=> p_kg) OR v_m<=0 OR v_kg<=0 THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Length or weight differs from production. Recheck the carton before packing.';
   END IF;
   IF p_action IS NULL OR p_action NOT IN ('PACK','KEEP') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose pack or set aside.'; END IF;
   IF p_action='PACK' THEN
     CALL sp_dispatch_check_batch(p_order,v_batch,v_m,1);
     IF NOT EXISTS(SELECT 1 FROM v_pack_lines l JOIN batches b ON b.item_id=l.item_id
       WHERE l.sales_order_id=p_order AND b.id=v_batch AND l.remaining_m>=0) THEN
       SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This carton exceeds the remaining product quantity. Set it aside or correct the carton.';
     END IF;
   END IF;
   INSERT INTO packing_checks(serial,disposition,checked_m,checked_kg,checked_by) VALUES(v_pc,p_action,v_m,v_kg,p_actor);
 END IF;
 INSERT INTO order_events(order_id,actor_id,action,detail,snapshot) VALUES(p_order,p_actor,
   CASE p_action WHEN 'DEFER' THEN 'Carton deferred' WHEN 'INCLUDE' THEN 'Carton included' WHEN 'PACK' THEN 'Carton verified' WHEN 'KEEP' THEN 'Carton set aside' ELSE 'Carton reopened' END,
   CONCAT(v_pc,' / ',v_m,' m / ',v_kg,' kg',IF(p_action='RESET',CONCAT(' / ',p_reason),'')),
   JSON_OBJECT('serial',v_pc,'previous',v_existing,'action',p_action));
 COMMIT;
 SELECT v_pc AS serial;
END $$

DROP TRIGGER IF EXISTS trg_packing_carton_guard $$
CREATE TRIGGER trg_packing_carton_guard BEFORE UPDATE ON production_cartons FOR EACH ROW
BEGIN
 IF EXISTS(SELECT 1 FROM packing_checks WHERE serial=OLD.serial) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This carton is verified. Reopen the check before correcting it. Packed cartons are locked.';
 END IF;
END $$

DROP PROCEDURE IF EXISTS sp_packing_finish $$
CREATE PROCEDURE sp_packing_finish(IN p_actor CHAR(36),IN p_order CHAR(36),IN p_count INT,
 IN p_storage VARCHAR(240),IN p_split VARCHAR(240),OUT p_note CHAR(36))
BEGIN
 CALL sp_packing_shipment(p_actor,p_order,p_count,p_storage,p_split,0,p_note);
END $$

DROP PROCEDURE IF EXISTS sp_packing_shipment $$
CREATE PROCEDURE sp_packing_shipment(IN p_actor CHAR(36),IN p_order CHAR(36),IN p_count INT,
 IN p_storage VARCHAR(240),IN p_split VARCHAR(240),IN p_partial BOOLEAN,OUT p_note CHAR(36))
BEGIN
 DECLARE v_n INT; DECLARE v_m DECIMAL(23,3); DECLARE v_kg DECIMAL(23,3); DECLARE v_left DECIMAL(23,3);
 DECLARE v_dn VARCHAR(60); DECLARE v_code VARCHAR(60); DECLARE v_serial VARCHAR(60); DECLARE v_label CHAR(36);
 DECLARE v_batch CHAR(36); DECLARE v_qty DECIMAL(16,3); DECLARE v_done BOOLEAN DEFAULT FALSE;
 DECLARE v_balances JSON; DECLARE v_created INT DEFAULT 0;
 DECLARE boxes CURSOR FOR SELECT c.serial,c.batch_id,c.metres FROM v_pack_cartons c
   JOIN v_pack_batches b ON b.batch_id=c.batch_id
   WHERE c.sales_order_id=p_order AND c.effective='PACK' AND c.label_id IS NULL ORDER BY c.batch_id,c.serial;
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
 START TRANSACTION;
 CALL sp_packing_lock(p_actor,p_order);
 SET p_storage=NULLIF(TRIM(p_storage),''); SET p_split=NULLIF(TRIM(p_split),'');
 SELECT SUM(ready_count),SUM(ready_m),SUM(ready_kg),SUM(loose_m+kept_m+unchecked_m),
   JSON_ARRAYAGG(JSON_OBJECT('batch',batch_number,'loose',loose_m,'kept',kept_m,'unchecked',unchecked_m,'packed',ready_m,'qc',report_number))
 INTO v_n,v_m,v_kg,v_left,v_balances FROM v_pack_batches WHERE sales_order_id=p_order;
 IF COALESCE(v_n,0)=0 AND EXISTS(SELECT 1 FROM v_pack_batches WHERE sales_order_id=p_order AND verdict<>'PASS') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QC must pass this batch before dispatch.';
 END IF;
 IF COALESCE(v_n,0)=0 OR NOT (p_count <=> v_n) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Physical carton count must match the verified cartons to ship.';
 END IF;
 IF EXISTS(SELECT 1 FROM v_pack_batches WHERE sales_order_id=p_order AND (loose_m<0 OR (unchecked>0 AND NOT COALESCE(p_partial,0))))
    OR EXISTS(SELECT 1 FROM v_pack_cartons WHERE sales_order_id=p_order AND label_id IS NULL
       AND (checked_m<>metres OR checked_kg<>weight_kg)) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check all cartons and resolve any stock discrepancy before packing.';
 END IF;
 IF EXISTS(SELECT 1 FROM v_pack_lines WHERE sales_order_id=p_order AND remaining_m<0) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Packed metres exceed the order for this product.';
 END IF;
 IF EXISTS(SELECT 1 FROM v_pack_lines WHERE sales_order_id=p_order AND remaining_m>0)
    OR EXISTS(SELECT 1 FROM v_pack_batches WHERE sales_order_id=p_order AND unchecked>0) THEN
   IF p_split IS NULL OR NOT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=p_actor) THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Incomplete order. Only the assigned owner can approve a split shipment with a reason.';
   END IF;
 ELSE SET p_split=NULL;
 END IF;
 IF v_left>0 AND p_storage IS NULL THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Record where the remaining production is being stored.';
 END IF;
 -- Only materialise automatic selections at shipment time. Until this point a
 -- hold, void or additional output immediately removes the affected readiness.
 INSERT INTO packing_checks(serial,disposition,checked_m,checked_kg,checked_by)
 SELECT serial,'PACK',metres,weight_kg,p_actor FROM v_pack_cartons
 WHERE sales_order_id=p_order AND label_id IS NULL AND disposition IS NULL AND effective='PACK';
 CALL sp_next_doc_no('DN',v_dn);
 SET p_note=UUID();
 INSERT INTO delivery_notes(id,dn_number,sales_order_id,customer_name,status)
   SELECT p_note,v_dn,id,customer_name,'DRAFT' FROM sales_orders WHERE id=p_order;
 OPEN boxes;
 pack_loop: LOOP
   BEGIN
     DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done=TRUE;
     FETCH boxes INTO v_serial,v_batch,v_qty;
   END;
   IF v_done THEN LEAVE pack_loop; END IF;
   CALL sp_dispatch_check_batch(p_order,v_batch,v_qty,1);
   CALL sp_next_doc_no('CTN',v_code);
   SET v_label=UUID();
   INSERT INTO carton_labels(id,carton_code,delivery_note_id,batch_id,quantity) VALUES(v_label,v_code,p_note,v_batch,v_qty);
   UPDATE packing_checks SET label_id=v_label WHERE serial=v_serial AND label_id IS NULL;
   IF ROW_COUNT()<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Carton was already assigned.'; END IF;
   SET v_created=v_created+1;
 END LOOP;
 CLOSE boxes;
 IF v_created<>v_n THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Packing changed. Reload the carton list.'; END IF;
 INSERT INTO packing_slips(note_id,packed_by,carton_count,metres,weight_kg,leftover_m,storage_note,split_reason,balances)
 VALUES(p_note,p_actor,v_n,v_m,v_kg,v_left,p_storage,p_split,v_balances);
 UPDATE sales_orders SET status='DISPATCH_PREP' WHERE id=p_order;
 INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
 VALUES(p_order,p_actor,IF(p_split IS NULL,'Packing verified','Split shipment approved'),
 CONCAT(v_dn,' / ',v_n,' cartons / ',v_m,' m / ',v_kg,' kg / ',v_left,' m left',IFNULL(CONCAT(' / ',p_split),'')),v_balances);
 CALL sp_audit(p_actor,'PACKING_VERIFIED',NULL,JSON_OBJECT('order',p_order,'note',p_note,'split',p_split,'storage',p_storage));
 COMMIT;
END $$
DELIMITER ;
