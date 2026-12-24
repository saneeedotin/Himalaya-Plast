-- Lot-specific production on released order lines. Physical stock moves only on consumption.
USE hpos;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS run_material_moves (
  move_id CHAR(36) PRIMARY KEY,
  job_id CHAR(36) NOT NULL,
  batch_id CHAR(36),
  FOREIGN KEY (move_id) REFERENCES machine_stock_moves(id),
  FOREIGN KEY (job_id) REFERENCES job_cards(id),
  FOREIGN KEY (batch_id) REFERENCES batches(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS production_entries (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  job_id CHAR(36) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  amount DECIMAL(16,3) NOT NULL,
  actor_id CHAR(36) NOT NULL,
  logged_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  FOREIGN KEY (job_id) REFERENCES job_cards(id),
  FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS production_cartons (
  serial VARCHAR(60) PRIMARY KEY,
  job_id CHAR(36) NOT NULL,
  batch_id CHAR(36) NOT NULL,
  printed_ref VARCHAR(60),
  metres DECIMAL(16,3) NOT NULL,
  weight_kg DECIMAL(12,3) NOT NULL,
  actor_id CHAR(36) NOT NULL,
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  void_by CHAR(36), void_reason VARCHAR(200), void_at DATETIME(3),
  live_ref VARCHAR(60) GENERATED ALWAYS AS (IF(void_at IS NULL,printed_ref,NULL)) STORED,
  UNIQUE (batch_id,live_ref),
  FOREIGN KEY (job_id) REFERENCES job_cards(id),
  FOREIGN KEY (batch_id) REFERENCES batches(id),
  FOREIGN KEY (actor_id) REFERENCES users(id),
  FOREIGN KEY (void_by) REFERENCES users(id),
  CHECK (metres>0 AND weight_kg>0)
) ENGINE=InnoDB;

-- Optional box, tape and other consumables in each item's stock unit.
CREATE TABLE IF NOT EXISTS carton_materials (
  product_id CHAR(36) NOT NULL, item_id CHAR(36) NOT NULL,
  per_carton DECIMAL(16,3) NOT NULL CHECK (per_carton>0),
  PRIMARY KEY(product_id,item_id),
  FOREIGN KEY(product_id) REFERENCES items(id),
  FOREIGN KEY(item_id) REFERENCES items(id)
) ENGINE=InnoDB;

-- A hold partitions already-posted output. Never add a second stock receipt.
CREATE TABLE IF NOT EXISTS run_retained (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 job_id CHAR(36) NOT NULL, batch_id CHAR(36) NOT NULL, kind VARCHAR(12) NOT NULL,
 metres DECIMAL(16,3) NOT NULL, location VARCHAR(150) NOT NULL,
 stored_by CHAR(36) NOT NULL, stored_at DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3),
 released_by CHAR(36), released_at DATETIME(3),
 FOREIGN KEY(job_id) REFERENCES job_cards(id), FOREIGN KEY(batch_id) REFERENCES batches(id),
 FOREIGN KEY(stored_by) REFERENCES users(id), FOREIGN KEY(released_by) REFERENCES users(id),
 CHECK(metres>0 AND kind IN ('SURPLUS','REMNANT') AND CHAR_LENGTH(TRIM(location))>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS carton_standards (
 product_id CHAR(36) PRIMARY KEY, max_m DECIMAL(16,3) NOT NULL,
 standard_kg DECIMAL(12,3) NOT NULL, FOREIGN KEY(product_id) REFERENCES items(id),
 CHECK(max_m>0 AND max_m<=900 AND standard_kg>0)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_run_lots AS
SELECT r.job_id,m.workstation_id,m.item_id,r.batch_id,MIN(m.created_at) AS issued_at,
 SUM(IF(m.kind='ISSUE',m.qty,-m.qty)) AS held,
 SUM(IF(m.kind='CONSUME',m.qty,0)) AS used_qty,COUNT(*) AS moves
FROM run_material_moves r JOIN machine_stock_moves m ON m.id=r.move_id
GROUP BY r.job_id,m.workstation_id,m.item_id,r.batch_id;

-- Use the frozen recipe. Round cumulative line totals to the precision of the order reservation.
CREATE OR REPLACE VIEW v_run_recipe AS
SELECT w.id AS wo,w.sales_order_id,w.planned_qty,i.id AS item_id,
 SUM(j.qty / CAST(s.recipe->>'$.output' AS DECIMAL(18,6)) /
   (1-CAST(s.recipe->>'$.scrap' AS DECIMAL(10,6)))) AS per_m
FROM production_slots s JOIN work_orders w ON w.id=s.work_order_id
JOIN JSON_TABLE(s.recipe,'$.ingredients.*' COLUMNS(
  material CHAR(36) PATH '$.material',qty DECIMAL(18,6) PATH '$.qty')) j
JOIN items i ON i.id=(j.material COLLATE utf8mb4_unicode_ci)
GROUP BY w.id,w.sales_order_id,w.planned_qty,i.id;

CREATE OR REPLACE VIEW v_original_targets AS
SELECT t.*,ROUND(cumulative,3)-ROUND(cumulative-per_m*planned_qty,3) AS target
FROM (SELECT r.*,SUM(per_m*planned_qty) OVER(PARTITION BY sales_order_id,item_id ORDER BY wo) AS cumulative
  FROM v_run_recipe r) t;

CREATE OR REPLACE VIEW v_run_targets AS
SELECT * FROM v_original_targets
UNION ALL
SELECT x.replacement_wo,t.sales_order_id,t.planned_qty,t.item_id,t.per_m,t.cumulative,t.target
FROM replacement_runs x JOIN production_slots s ON s.line_id=x.line_id
JOIN v_original_targets t ON t.wo=s.work_order_id;

CREATE OR REPLACE VIEW v_run_need AS
SELECT j.id AS job_id,t.item_id,t.target,t.planned_qty,j.good_qty,
 COALESCE(a.used_qty,0) AS used_qty,COALESCE(a.held,0) AS held,COALESCE(a.moves,0) AS moves,
 -- Only charge the increase in cumulative output. Older metres were already posted.
 ROUND(t.target*j.good_qty/t.planned_qty,3) AS prior_requirement,
 GREATEST(0,t.target-ROUND(t.target*j.good_qty/t.planned_qty,3)-COALESCE(a.held,0)) AS to_issue
FROM v_run_targets t JOIN job_cards j ON j.work_order_id=t.wo
LEFT JOIN (SELECT job_id,item_id,SUM(held) AS held,SUM(used_qty) AS used_qty,SUM(moves) AS moves
 FROM v_run_lots GROUP BY job_id,item_id) a ON a.job_id=j.id AND a.item_id=t.item_id;

-- Only positive balances are selectable. Older inventory may have no recorded receipt lot.
CREATE OR REPLACE VIEW v_run_store AS
SELECT b.item_id,b.id AS batch_id,b.batch_number,
 SUM(IF(l.movement_type IN ('RECEIPT','PRODUCTION_OUTPUT','PRODUCTION','RECOVERY','ADJUSTMENT_IN'),l.quantity,-l.quantity))
 -COALESCE((SELECT SUM(held) FROM v_run_lots WHERE batch_id=b.id),0) AS remaining
FROM batches b JOIN stock_ledger_entries l ON l.batch_id=b.id AND l.item_id=b.item_id
WHERE b.source<>'EXTRUSION' GROUP BY b.item_id,b.id,b.batch_number
UNION ALL
SELECT l.item_id,NULL,'Unbatched stock',
 SUM(IF(l.movement_type IN ('RECEIPT','PRODUCTION_OUTPUT','PRODUCTION','RECOVERY','ADJUSTMENT_IN'),l.quantity,-l.quantity))
 -COALESCE((SELECT SUM(held) FROM v_run_lots WHERE item_id=l.item_id AND batch_id IS NULL),0)
FROM stock_ledger_entries l WHERE l.batch_id IS NULL GROUP BY l.item_id;

CREATE OR REPLACE VIEW v_run_summary AS
SELECT c.*,s.line_id,w.fg_batch_number,b.id AS batch_id,o.order_number,j.planned_start,j.planned_end,
 (COALESCE(o.status NOT IN ('CONFIRMED','IN_PRODUCTION','READY_TO_DISPATCH'),0)
   OR EXISTS(SELECT 1 FROM carton_labels cl JOIN delivery_notes dn ON dn.id=cl.delivery_note_id
      WHERE cl.batch_id=b.id AND dn.status='DRAFT')) AS cartons_locked,
 COALESCE(k.metres,0) AS boxed,COALESCE(k.cartons,0) AS cartons,COALESCE(k.weight,0) AS weight_kg,COALESCE(k.revision,0)+COALESCE(h.revision,0) AS revision,
 COALESCE(h.retained,0) AS retained,w.fg_item_id,cs.max_m,cs.standard_kg,
 EXISTS(SELECT 1 FROM carton_materials cm WHERE cm.product_id=w.fg_item_id) AS uses_packaging,
 (SELECT COUNT(*) FROM job_card_steps WHERE job_card_id=c.job_card_id) AS steps,
 (SELECT COUNT(*) FROM v_run_need WHERE job_id=c.job_card_id AND to_issue>0 AND held=0) AS missing
FROM v_job_card_live c JOIN job_cards j ON j.id=c.job_card_id JOIN work_orders w ON w.id=c.work_order_id
LEFT JOIN carton_standards cs ON cs.product_id=w.fg_item_id
LEFT JOIN (SELECT job_id,SUM(IF(released_at IS NULL,metres,0)) AS retained,COUNT(*)+COUNT(released_at) AS revision
 FROM run_retained GROUP BY job_id) h ON h.job_id=c.job_card_id
LEFT JOIN sales_orders o ON o.id=w.sales_order_id LEFT JOIN v_released_work s ON s.work_order_id=w.id
LEFT JOIN batches b ON b.batch_number=w.fg_batch_number AND b.item_id=w.fg_item_id
LEFT JOIN (SELECT job_id,SUM(void_at IS NULL) AS cartons,SUM(IF(void_at IS NULL,metres,0)) AS metres,
 SUM(IF(void_at IS NULL,weight_kg,0)) AS weight,COUNT(*)+COUNT(void_at) AS revision
 FROM production_cartons GROUP BY job_id) k ON k.job_id=c.job_card_id;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_production_cartons $$
CREATE PROCEDURE sp_production_cartons(IN p_actor CHAR(36),IN p_query VARCHAR(100))
BEGIN
  CALL sp_production_cartons_page(p_actor,p_query,0);
END $$

DROP PROCEDURE IF EXISTS sp_production_cartons_page $$
CREATE PROCEDURE sp_production_cartons_page(IN p_actor CHAR(36),IN p_query VARCHAR(100),IN p_offset INT)
BEGIN
  SET p_offset=GREATEST(0,COALESCE(p_offset,0));
  CALL sp_require_permission(p_actor,'Production','read');
  SELECT pc.serial,pc.printed_ref,pc.created_at,pc.metres,pc.weight_kg,pc.void_at,pc.job_id,
         b.batch_number,j.workstation_code,j.work_order_number,j.fg_code,o.order_number,u.name,j.sales_order_id,
         x.disposition,c.carton_code,c.delivery_note_id
    FROM production_cartons pc JOIN batches b ON b.id=pc.batch_id
    LEFT JOIN packing_checks x ON x.serial=pc.serial LEFT JOIN carton_labels c ON c.id=x.label_id
    JOIN v_job_card_live j ON j.job_card_id=pc.job_id LEFT JOIN sales_orders o ON o.id=j.sales_order_id
    JOIN users u ON u.id=pc.actor_id
    WHERE p_query='' OR LOCATE(p_query,pc.serial)>0 OR LOCATE(p_query,pc.printed_ref)>0 OR LOCATE(p_query,c.carton_code)>0
      OR LOCATE(p_query,b.batch_number)>0 OR LOCATE(p_query,o.order_number)>0
      OR LOCATE(p_query,j.work_order_number)>0 OR LOCATE(p_query,j.fg_code)>0
    ORDER BY pc.created_at DESC,pc.serial DESC LIMIT 101 OFFSET p_offset;
END $$

DROP PROCEDURE IF EXISTS sp_run_queue $$
CREATE PROCEDURE sp_run_queue(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'Stock','read');
  SELECT * FROM v_run_summary WHERE line_id IS NOT NULL AND (status IN ('QUEUED','ACTIVE')
    OR EXISTS(SELECT 1 FROM v_run_lots WHERE job_id=job_card_id AND held>0))
  ORDER BY planned_start,workstation_code;
END $$

DROP PROCEDURE IF EXISTS sp_run_detail $$
CREATE PROCEDURE sp_run_detail(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_store BOOLEAN)
BEGIN
  CALL sp_run_detail_page(p_actor,p_job,p_store,0,NULL);
END $$

DROP PROCEDURE IF EXISTS sp_run_detail_page $$
CREATE PROCEDURE sp_run_detail_page(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_store BOOLEAN,IN p_offset INT,IN p_serial VARCHAR(60))
BEGIN
  SET p_offset=GREATEST(0,COALESCE(p_offset,0));
  IF p_store THEN CALL sp_require_permission(p_actor,'Stock','read');
  ELSE CALL sp_require_permission(p_actor,'Production','read'); END IF;
  SELECT * FROM v_run_summary WHERE job_card_id=p_job AND (NOT p_store OR line_id IS NOT NULL);
  SELECT n.*,i.code,i.name,i.uom,GREATEST(0,COALESCE(v.physical_stock,0)-COALESCE(
    (SELECT SUM(IF(kind='ISSUE',qty,-qty)) FROM machine_stock_moves WHERE item_id=n.item_id),0)) AS in_store
    FROM v_run_need n JOIN items i ON i.id=n.item_id LEFT JOIN v_stock_balance v ON v.item_id=i.id
    WHERE n.job_id=p_job ORDER BY i.code;
  SELECT l.* FROM v_run_store l JOIN v_run_need n ON n.item_id=l.item_id
    LEFT JOIN batches b ON b.id=l.batch_id
    WHERE n.job_id=p_job AND l.remaining>0 AND fn_can(p_actor,'Stock','create')
    ORDER BY l.batch_id IS NULL,b.created_at,l.batch_number,l.batch_id;
  SELECT l.*,b.batch_number FROM v_run_lots l LEFT JOIN batches b ON b.id=l.batch_id
    WHERE l.job_id=p_job AND l.held>0 ORDER BY l.issued_at;
  SELECT m.created_at,m.by_name,m.kind,m.qty,i.code,i.uom,b.batch_number
    FROM run_material_moves r JOIN machine_stock_moves m ON m.id=r.move_id
    JOIN items i ON i.id=m.item_id LEFT JOIN batches b ON b.id=r.batch_id
    WHERE r.job_id=p_job ORDER BY m.created_at DESC,m.id DESC;
  IF NOT p_store THEN
    SELECT c.*,u.name,v.name AS void_name FROM production_cartons c JOIN users u ON u.id=c.actor_id
      LEFT JOIN users v ON v.id=c.void_by WHERE c.job_id=p_job AND (p_serial IS NULL OR c.serial=p_serial)
      ORDER BY c.created_at DESC,c.serial DESC LIMIT 101 OFFSET p_offset;
    SELECT e.*,u.name FROM production_entries e JOIN users u ON u.id=e.actor_id WHERE e.job_id=p_job ORDER BY e.id DESC;
    SELECT metres,printed_ref,weight_kg FROM production_cartons WHERE job_id=p_job AND void_at IS NULL
      ORDER BY created_at DESC,serial DESC LIMIT 1;
    SELECT id,kind,metres,location,stored_at FROM run_retained WHERE job_id=p_job AND released_at IS NULL ORDER BY id;
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_run_transfer $$
CREATE PROCEDURE sp_run_transfer(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_kind VARCHAR(10),
 IN p_item CHAR(36),IN p_batch CHAR(36),IN p_qty DECIMAL(16,3),IN p_version INT)
BEGIN
  CALL sp_run_transfers(p_actor,p_job,p_kind,JSON_ARRAY(JSON_OBJECT(
    'item',p_item,'batch',p_batch,'qty',p_qty,'version',p_version)));
END $$

-- A whole job issue uses the same checks as the single-lot form. If a lot
-- changed after review, none of the proposed transfers should be posted.
DROP PROCEDURE IF EXISTS sp_run_transfers $$
CREATE PROCEDURE sp_run_transfers(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_kind VARCHAR(10),IN p_lines JSON)
BEGIN
  DECLARE v_ws CHAR(36); DECLARE v_status VARCHAR(20); DECLARE v_order CHAR(36);
  DECLARE v_move CHAR(36); DECLARE v_code VARCHAR(80); DECLARE v_lot VARCHAR(100);
  DECLARE v_moves INT; DECLARE v_left DECIMAL(16,3); DECLARE v_store DECIMAL(16,3);
  DECLARE v_kind VARCHAR(10);
  DECLARE p_item CHAR(36); DECLARE p_batch CHAR(36); DECLARE p_qty DECIMAL(16,3); DECLARE p_version INT;
  DECLARE v_done BOOLEAN DEFAULT FALSE;
  DECLARE lines_cur CURSOR FOR SELECT item_id,batch_id,qty,rev FROM JSON_TABLE(p_lines,'$[*]' COLUMNS(
    item_id CHAR(36) PATH '$.item',batch_id CHAR(36) PATH '$.batch',
    qty DECIMAL(16,3) PATH '$.qty',rev INT PATH '$.version')) j;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'Stock','create');
  IF COALESCE(p_kind,'') NOT IN ('ISSUE','ISSUE_ALL','RETURN') OR COALESCE(JSON_TYPE(p_lines),'')<>'ARRAY'
      OR JSON_LENGTH(p_lines)=0 OR (p_kind<>'ISSUE_ALL' AND JSON_LENGTH(p_lines)<>1) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose an issue or return and enter a positive quantity.';
  END IF;
  SET v_kind=IF(p_kind='ISSUE_ALL','ISSUE',p_kind);
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
  SELECT j.workstation_id,j.status,w.sales_order_id INTO v_ws,v_status,v_order
    FROM job_cards j JOIN work_orders w ON w.id=j.work_order_id JOIN v_released_work s ON s.work_order_id=w.id
    WHERE j.id=p_job FOR UPDATE;
  IF v_ws IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the released job and material. Reload the current balance.';
  END IF;
  OPEN lines_cur;
  transfer_loop: LOOP
    BEGIN
      DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done=TRUE;
      FETCH lines_cur INTO p_item,p_batch,p_qty,p_version;
    END;
    IF v_done THEN LEAVE transfer_loop; END IF;
    IF COALESCE(p_qty,0)<=0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose an issue or return and enter a positive quantity.';
    END IF;
    SET v_moves=NULL;
    SELECT code INTO v_code FROM items WHERE id=p_item FOR UPDATE;
    SELECT moves,to_issue INTO v_moves,v_left FROM v_run_need WHERE job_id=p_job AND item_id=p_item;
    IF v_moves IS NULL OR NOT (v_moves <=> p_version) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the released job and material. Reload the current balance.';
    END IF;
    IF v_kind='ISSUE' THEN
      IF v_status='COMPLETED' OR NOT EXISTS(SELECT 1 FROM sales_orders WHERE id=v_order AND status IN ('CONFIRMED','IN_PRODUCTION','READY_TO_DISPATCH') FOR UPDATE)
        OR p_qty>v_left THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Issue only the remaining requirement for an open job.'; END IF;
      SELECT physical_stock-COALESCE((SELECT SUM(IF(kind='ISSUE',qty,-qty)) FROM machine_stock_moves WHERE item_id=p_item),0)
        INTO v_store FROM v_stock_balance WHERE item_id=p_item;
      IF p_qty>COALESCE(v_store,0) OR NOT EXISTS(SELECT 1 FROM v_run_store
        WHERE item_id=p_item AND batch_id <=> p_batch AND remaining>=p_qty) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='The selected lot or store balance cannot cover this issue.';
      END IF;
    ELSEIF NOT EXISTS(SELECT 1 FROM v_run_lots WHERE job_id=p_job AND item_id=p_item
      AND batch_id <=> p_batch AND workstation_id=v_ws AND held>=p_qty) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Return only unused material from this job and lot.';
    END IF;
    SET v_move=UUID();
    SET v_lot=COALESCE((SELECT batch_number FROM batches WHERE id=p_batch),'Unbatched stock');
    INSERT INTO machine_stock_moves(id,workstation_id,item_id,kind,qty,reference_id,note,by_user_id,by_name)
      SELECT v_move,v_ws,p_item,v_kind,p_qty,p_job,CONCAT(w.work_order_number,' / ',v_lot),p_actor,u.name
      FROM users u JOIN job_cards j ON j.id=p_job JOIN work_orders w ON w.id=j.work_order_id WHERE u.id=p_actor;
    INSERT INTO run_material_moves VALUES(v_move,p_job,p_batch);
    INSERT INTO order_events(order_id,actor_id,action,detail)
      SELECT v_order,p_actor,IF(v_kind='ISSUE','Material issued','Material returned'),
        CONCAT(code,' / ',v_code,' / ',v_lot,' / ',p_qty,' ',(SELECT uom FROM items WHERE id=p_item)) FROM workstations WHERE id=v_ws;
  END LOOP;
  CLOSE lines_cur;
  IF p_kind='ISSUE_ALL' AND EXISTS(SELECT 1 FROM v_run_need WHERE job_id=p_job AND to_issue>0) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Material needs changed. Reload the job and review the remaining quantities.';
  END IF;
  COMMIT;
END $$

-- Called inside the production transaction with the job and order locked.
DROP PROCEDURE IF EXISTS sp_run_consume $$
CREATE PROCEDURE sp_run_consume(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_qty DECIMAL(16,3))
BEGIN
  DECLARE v_wo CHAR(36); DECLARE v_order CHAR(36); DECLARE v_ws CHAR(36);
  DECLARE v_item CHAR(36); DECLARE v_batch CHAR(36); DECLARE v_move CHAR(36);
  DECLARE v_lock INT; DECLARE v_done BOOLEAN DEFAULT FALSE; DECLARE v_take DECIMAL(16,3);
  DECLARE cur CURSOR FOR
    SELECT item_id,batch_id,LEAST(held,required_now-prior_qty)
    FROM (SELECT l.item_id,l.batch_id,l.held,
      ROUND(n.target*(n.good_qty+p_qty)/n.planned_qty,3)-n.prior_requirement AS required_now,
      COALESCE(SUM(l.held) OVER(PARTITION BY l.item_id ORDER BY l.issued_at,l.batch_id
        ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0) AS prior_qty
      FROM v_run_lots l JOIN v_run_need n ON n.job_id=l.job_id AND n.item_id=l.item_id
      WHERE l.job_id=p_job AND l.held>0) x WHERE required_now>prior_qty;
  DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done=TRUE;

  SELECT work_order_id,sales_order_id,workstation_id INTO v_wo,v_order,v_ws FROM v_job_card_live WHERE job_card_id=p_job;
  SELECT COUNT(*) INTO v_lock FROM items WHERE id IN(SELECT item_id FROM v_run_need WHERE job_id=p_job) FOR UPDATE;
  IF v_lock=0 OR EXISTS(SELECT 1 FROM v_run_need n LEFT JOIN v_stock_balance b ON b.item_id=n.item_id
    WHERE n.job_id=p_job AND (n.good_qty+p_qty>n.planned_qty
    OR ROUND(n.target*(n.good_qty+p_qty)/n.planned_qty,3)>n.held+n.prior_requirement
    OR COALESCE(b.physical_stock,0)<(SELECT SUM(IF(kind='ISSUE',qty,-qty)) FROM machine_stock_moves WHERE item_id=n.item_id)
    OR COALESCE(b.physical_stock,0)<ROUND(n.target*(n.good_qty+p_qty)/n.planned_qty,3)-n.prior_requirement+
      (SELECT COALESCE(SUM(quantity),0) FROM stock_reservations WHERE item_id=n.item_id AND status='RESERVED' AND sales_order_id<>v_order))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the remaining metres and issue enough of each material to this job.';
  END IF;
  SET v_done=FALSE;
  OPEN cur;
  take_loop: LOOP
    FETCH cur INTO v_item,v_batch,v_take;
    IF v_done THEN LEAVE take_loop; END IF;
    SET v_move=UUID();
    INSERT INTO machine_stock_moves(id,workstation_id,item_id,kind,qty,reference_id,note,by_user_id,by_name)
      SELECT v_move,v_ws,v_item,'CONSUME',v_take,p_job,CONCAT('Used for ',p_qty,' m'),p_actor,name FROM users WHERE id=p_actor;
    INSERT INTO run_material_moves VALUES(v_move,p_job,v_batch);
    INSERT INTO stock_ledger_entries(item_id,batch_id,warehouse,quantity,movement_type,reference_id,notes)
      VALUES(v_item,v_batch,'MAIN',v_take,'CONSUMPTION',v_wo,CONCAT('Issued lot used on job ',p_job));
    UPDATE stock_reservations SET status=IF(quantity<=v_take,'CONSUMED',status),quantity=GREATEST(0,quantity-v_take)
      WHERE sales_order_id=v_order AND item_id=v_item AND status='RESERVED';
  END LOOP;
  CLOSE cur;
END $$

DROP PROCEDURE IF EXISTS sp_carton_material_save $$
CREATE PROCEDURE sp_carton_material_save(IN p_actor CHAR(36), IN p_product CHAR(36),
 IN p_item CHAR(36), IN p_qty DECIMAL(16,3))
BEGIN
  DECLARE v_product CHAR(36);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'Items','update');
  START TRANSACTION;
  SELECT id INTO v_product FROM items WHERE id=p_product AND category='FINISHED_GOODS' FOR UPDATE;
  IF v_product IS NULL OR p_qty IS NULL OR p_qty<0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a finished product and a quantity per carton.';
  END IF;
  IF p_qty=0 THEN
    DELETE FROM carton_materials WHERE product_id=p_product AND item_id=p_item;
  ELSE
    IF NOT EXISTS(SELECT 1 FROM items WHERE id=p_item AND category='PACKAGING' FOR UPDATE) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a packaging material.';
    END IF;
    IF EXISTS(SELECT 1 FROM boms b JOIN bom_items i ON i.bom_id=b.id WHERE b.fg_item_id=p_product AND i.rm_item_id=p_item) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This material is already in the production recipe.';
    END IF;
    INSERT INTO carton_materials(product_id,item_id,per_carton) VALUES(p_product,p_item,p_qty)
      ON DUPLICATE KEY UPDATE per_carton=p_qty;
  END IF;
  CALL sp_audit(p_actor,'CARTON_MATERIAL_SET',NULL,JSON_OBJECT('product',p_product,'item',p_item,'qty',p_qty));
  COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_carton_standard_save $$
CREATE PROCEDURE sp_carton_standard_save(IN p_actor CHAR(36),IN p_product CHAR(36),IN p_m DECIMAL(16,3),IN p_kg DECIMAL(12,3))
BEGIN
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(p_actor,'Items','update');
 START TRANSACTION;
 IF COALESCE(p_m,0)<=0 OR p_m>900 OR COALESCE(p_kg,0)<=0
    OR NOT EXISTS(SELECT 1 FROM items WHERE id=p_product AND category='FINISHED_GOODS' FOR UPDATE) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a finished product, carton length up to 900 m and positive weight.';
 END IF;
 INSERT INTO carton_standards(product_id,max_m,standard_kg) VALUES(p_product,p_m,p_kg)
 ON DUPLICATE KEY UPDATE max_m=p_m,standard_kg=p_kg;
 CALL sp_audit(p_actor,'CARTON_STANDARD_SET',NULL,JSON_OBJECT('product',p_product,'metres',p_m,'kg',p_kg));
 COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_run_retain $$
CREATE PROCEDURE sp_run_retain(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_revision INT,IN p_kind VARCHAR(12),
 IN p_metres DECIMAL(16,3),IN p_location VARCHAR(150),IN p_release BIGINT UNSIGNED)
BEGIN
 DECLARE v_batch CHAR(36); DECLARE v_order CHAR(36); DECLARE v_open DECIMAL(16,3); DECLARE v_revision INT;
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(p_actor,'Production','update');
 SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
 START TRANSACTION;
 SELECT b.id,w.sales_order_id INTO v_batch,v_order FROM job_cards j JOIN work_orders w ON w.id=j.work_order_id
 JOIN batches b ON b.batch_number=w.fg_batch_number AND b.item_id=w.fg_item_id AND b.source='EXTRUSION'
 WHERE j.id=p_job AND j.status IN ('ACTIVE','COMPLETED') FOR UPDATE;
 SELECT good_qty-boxed-retained,revision INTO v_open,v_revision FROM v_run_summary
 WHERE job_card_id=p_job AND NOT cartons_locked;
 IF v_batch IS NULL OR v_revision IS NULL OR NOT (p_revision <=> v_revision)
    OR EXISTS(SELECT 1 FROM v_qc_batches WHERE batch_id=v_batch AND verdict='SCRAP') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Reload the run. Check the batch, remaining quantity and dispatch status.';
 END IF;
 IF p_release IS NULL THEN
   IF p_kind IS NULL OR p_kind NOT IN ('SURPLUS','REMNANT') OR COALESCE(p_metres,0)<=0 OR p_metres>v_open
      OR COALESCE(TRIM(p_location),'')='' THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select surplus or remnant, available unboxed metres and a storage location.';
   END IF;
   INSERT INTO run_retained(job_id,batch_id,kind,metres,location,stored_by)
   VALUES(p_job,v_batch,p_kind,p_metres,TRIM(p_location),p_actor);
 ELSE
   UPDATE run_retained SET released_at=NOW(3),released_by=p_actor
     WHERE id=p_release AND job_id=p_job AND batch_id=v_batch AND released_at IS NULL;
   IF ROW_COUNT()<>1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose an available lot on this run.'; END IF;
   SELECT kind,metres,location INTO p_kind,p_metres,p_location FROM run_retained WHERE id=p_release;
 END IF;
 IF v_order IS NOT NULL THEN
   INSERT INTO order_events(order_id,actor_id,action,detail)
   VALUES(v_order,p_actor,IF(p_release IS NULL,'Output stored','Released for boxing'),CONCAT(p_kind,' / ',p_metres,' m / ',p_location));
 END IF;
 COMMIT;
END $$

DROP PROCEDURE IF EXISTS sp_run_carton $$
CREATE PROCEDURE sp_run_carton(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_revision INT,
 IN p_printed VARCHAR(60),IN p_metres DECIMAL(16,3),IN p_weight DECIMAL(12,3),
 IN p_void VARCHAR(60),IN p_reason VARCHAR(200))
BEGIN
  DECLARE v_order CHAR(36); DECLARE v_batch CHAR(36); DECLARE v_serial VARCHAR(60);
  DECLARE v_open DECIMAL(16,3); DECLARE v_revision INT; DECLARE v_no VARCHAR(60);
  DECLARE v_product CHAR(36); DECLARE v_item CHAR(36); DECLARE v_code VARCHAR(60);
  DECLARE v_qty DECIMAL(16,3); DECLARE v_message VARCHAR(128); DECLARE v_done BOOLEAN DEFAULT FALSE;
  DECLARE materials CURSOR FOR SELECT item_id,per_carton FROM carton_materials
    WHERE product_id=v_product ORDER BY item_id;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  IF p_void IS NULL THEN CALL sp_require_permission(p_actor,'Production','create');
  ELSE CALL sp_require_permission(p_actor,'Production','update'); END IF;
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
  SELECT w.sales_order_id,w.work_order_number,b.id INTO v_order,v_no,v_batch
    FROM job_cards j JOIN work_orders w ON w.id=j.work_order_id
    JOIN batches b ON b.batch_number=w.fg_batch_number AND b.item_id=w.fg_item_id AND b.source='EXTRUSION'
    WHERE j.id=p_job AND j.good_qty>0 AND j.status IN ('ACTIVE','COMPLETED') FOR UPDATE;
  IF v_batch IS NULL OR (v_order IS NOT NULL AND NOT EXISTS(SELECT 1 FROM sales_orders
    WHERE id=v_order AND status IN ('CONFIRMED','IN_PRODUCTION','READY_TO_DISPATCH') FOR UPDATE))
    OR EXISTS(SELECT 1 FROM carton_labels cl JOIN delivery_notes dn ON dn.id=cl.delivery_note_id
      WHERE cl.batch_id=v_batch AND (dn.status='DRAFT' OR NOT EXISTS(SELECT 1 FROM packing_slips p WHERE p.note_id=dn.id))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a produced batch that has not entered dispatch.';
  END IF;
  SELECT good_qty-boxed-retained,revision INTO v_open,v_revision FROM v_run_summary WHERE job_card_id=p_job;
  IF NOT (v_revision <=> p_revision) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Cartons changed. Reload before saving.'; END IF;
  IF p_void IS NULL THEN
    IF COALESCE(p_metres,0)<=0 OR COALESCE(p_weight,0)<=0 OR p_metres>v_open THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enter a positive weight and length within the remaining output.';
    END IF;
    SET p_printed=NULLIF(TRIM(p_printed),'');
    IF EXISTS(SELECT 1 FROM production_cartons WHERE batch_id=v_batch AND live_ref=p_printed) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='That printed serial is already recorded for this batch.';
    END IF;
    SELECT i.id INTO v_product FROM batches b JOIN items i ON i.id=b.item_id WHERE b.id=v_batch FOR UPDATE;
    IF p_metres>COALESCE((SELECT max_m FROM carton_standards WHERE product_id=v_product),900) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Length exceeds the carton size for this product.';
    END IF;
    CALL sp_next_doc_no('PC',v_serial);
    INSERT INTO production_cartons(serial,job_id,batch_id,printed_ref,metres,weight_kg,actor_id)
      VALUES(v_serial,p_job,v_batch,p_printed,p_metres,p_weight,p_actor);
    OPEN materials;
    consume: LOOP
      BEGIN
        DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done=TRUE;
        FETCH materials INTO v_item,v_qty;
      END;
      IF v_done THEN LEAVE consume; END IF;
      SET v_code=NULL;
      SELECT code INTO v_code FROM items WHERE id=v_item AND category='PACKAGING' FOR UPDATE;
      IF v_code IS NULL OR EXISTS(SELECT 1 FROM boms b JOIN bom_items i ON i.bom_id=b.id
          WHERE b.fg_item_id=v_product AND i.rm_item_id=v_item)
        OR EXISTS(SELECT 1 FROM v_run_need WHERE job_id=p_job AND item_id=v_item) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check carton materials. Packaging must be separate from the production recipe.';
      END IF;
      IF EXISTS(SELECT 1 FROM v_inventory_status s WHERE s.item_id=v_item AND
          (s.available_stock<v_qty OR s.physical_stock-v_qty <
           (SELECT COALESCE(SUM(IF(kind='ISSUE',qty,-qty)),0) FROM machine_stock_moves WHERE item_id=v_item))) THEN
        SET v_message=CONCAT('Insufficient packaging in stores for ',v_code);
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT=v_message;
      END IF;
      -- Draw only available lots. A carton can span the end of one roll and the start of another.
      INSERT INTO stock_ledger_entries(item_id,batch_id,quantity,movement_type,reference_id,notes)
        SELECT v_item,batch_id,LEAST(remaining,v_qty-prior_qty),'CONSUMPTION',v_serial,'Carton packaging'
        FROM (SELECT batch_id,remaining,
          SUM(remaining) OVER(ORDER BY batch_id IS NULL,batch_number,batch_id)-remaining AS prior_qty
          FROM v_run_store WHERE item_id=v_item AND remaining>0) lots WHERE prior_qty<v_qty;
      IF (SELECT COALESCE(SUM(quantity),0) FROM stock_ledger_entries
          WHERE reference_id=v_serial AND item_id=v_item AND movement_type='CONSUMPTION')<>v_qty THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Insufficient packaging lot balance. Check stock in stores.';
      END IF;
    END LOOP;
    CLOSE materials;
  ELSE
    SET v_serial=p_void;
    UPDATE production_cartons SET void_by=p_actor,void_reason=TRIM(p_reason),void_at=NOW(3)
      WHERE job_id=p_job AND serial=p_void AND void_at IS NULL AND CHAR_LENGTH(TRIM(p_reason))>0;
    IF ROW_COUNT()=0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a current carton and give a correction reason.'; END IF;
    -- Restore the original lot quantities even if the packaging setup has changed.
    INSERT INTO stock_ledger_entries(item_id,batch_id,quantity,movement_type,reference_id,notes)
      SELECT item_id,batch_id,quantity,'RECOVERY',reference_id,'Voided carton packaging'
      FROM stock_ledger_entries WHERE reference_id=v_serial AND movement_type='CONSUMPTION' AND notes='Carton packaging';
  END IF;
  IF v_order IS NOT NULL THEN
    INSERT INTO order_events(order_id,actor_id,action,detail) VALUES(v_order,p_actor,
      IF(p_void IS NULL,'Carton recorded','Carton voided'),CONCAT(v_no,' / ',v_serial,' / ',
      IF(p_void IS NULL,CONCAT(p_metres,' m / ',p_weight,' kg'),p_reason)));
  END IF;
  COMMIT;
  SELECT v_serial AS serial,v_revision+1 AS revision,v_open-p_metres AS remaining;
END $$
DELIMITER ;
