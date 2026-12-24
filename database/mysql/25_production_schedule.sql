-- Proposed line allocations are separate from executable shop-floor jobs.
USE hpos;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS production_slots (
  line_id CHAR(36) PRIMARY KEY,
  machine_id CHAR(36) NOT NULL,
  die_id CHAR(36),
  start_day DATE NOT NULL,
  end_day DATE NOT NULL,
  recipe JSON,
  work_order_id CHAR(36) UNIQUE,
  FOREIGN KEY (line_id) REFERENCES sales_order_items(id),
  FOREIGN KEY (machine_id) REFERENCES workstations(id),
  FOREIGN KEY (die_id) REFERENCES dies(id),
  FOREIGN KEY (work_order_id) REFERENCES work_orders(id),
  CHECK(end_day>=start_day)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS replacement_runs (
  report_id CHAR(36) PRIMARY KEY,
  previous_wo CHAR(36) NOT NULL UNIQUE,
  replacement_wo CHAR(36) NOT NULL UNIQUE,
  line_id CHAR(36) NOT NULL,
  FOREIGN KEY(report_id) REFERENCES quality_inspections(id),
  FOREIGN KEY(previous_wo) REFERENCES work_orders(id),
  FOREIGN KEY(replacement_wo) REFERENCES work_orders(id),
  FOREIGN KEY(line_id) REFERENCES production_slots(line_id)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_released_work AS
SELECT work_order_id,line_id FROM production_slots WHERE work_order_id IS NOT NULL
UNION ALL SELECT replacement_wo,line_id FROM replacement_runs;

CREATE TABLE IF NOT EXISTS shortage_orders (
  po_id CHAR(36) PRIMARY KEY,
  order_id CHAR(36) NOT NULL,
  FOREIGN KEY (po_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
  FOREIGN KEY (order_id) REFERENCES sales_orders(id)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_line_recipe AS
SELECT b.fg_item_id, JSON_OBJECT('id',b.id,'output',b.output_qty,'scrap',b.scrap_factor,
  'ingredients',JSON_OBJECTAGG(bi.id,JSON_OBJECT('material',bi.rm_item_id,'qty',bi.qty_per_unit))) AS recipe
FROM v_default_bom b JOIN bom_items bi ON bi.bom_id=b.id
GROUP BY b.id,b.fg_item_id,b.output_qty,b.scrap_factor;

CREATE OR REPLACE VIEW v_schedule_busy AS
SELECT NULL AS job_id,l.sales_order_id AS proposed_order,s.machine_id,s.die_id,s.start_day,s.end_day,o.order_number AS ref
FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id JOIN sales_orders o ON o.id=l.sales_order_id
WHERE o.status='PLANNED' AND s.work_order_id IS NULL
UNION ALL
SELECT j.id,NULL,j.workstation_id,j.die_id,
       IF(j.status='ACTIVE',LEAST(CURDATE(),IFNULL(j.planned_start,CURDATE())),j.planned_start),
       IF(j.status='ACTIVE' AND (j.planned_end IS NULL OR j.planned_end<CURDATE()),'9999-12-31',j.planned_end),
       w.work_order_number
FROM job_cards j JOIN work_orders w ON w.id=j.work_order_id
WHERE w.status NOT IN ('CANCELLED','COMPLETED') AND (j.status='ACTIVE' OR (j.status='QUEUED' AND j.planned_start IS NOT NULL));

-- Keep linked replenishment against its originating order even when another
-- customer is promoted in the queue. Only unallocated inbound supply is pooled.
CREATE OR REPLACE VIEW v_linked_supply AS
SELECT order_id,item_id,SUM(IF(status='DRAFT',qty,0)) AS draft_qty,
  SUM(IF(status='DRAFT',0,GREATEST(0,qty-received))) AS linked_qty
FROM (
  SELECT s.order_id,p.id,p.status,l.item_id,SUM(l.qty) AS qty,
    COALESCE((SELECT SUM(ri.qty) FROM purchase_receipts r JOIN purchase_receipt_items ri ON ri.purchase_receipt_id=r.id
       WHERE r.purchase_order_id=p.id AND r.status='SUBMITTED' AND ri.item_id=l.item_id),0) AS received
  FROM shortage_orders s JOIN purchase_orders p ON p.id=s.po_id JOIN purchase_order_items l ON l.purchase_order_id=p.id
  JOIN sales_orders o ON o.id=s.order_id AND o.status='PLANNED'
  WHERE p.status IN ('DRAFT','SUBMITTED','PARTIAL') GROUP BY s.order_id,p.id,p.status,l.item_id
) remaining GROUP BY order_id,item_id;

CREATE OR REPLACE VIEW v_schedule_demand AS
SELECT m.*, COALESCE(i.incoming_qty,0) AS incoming_qty, COALESCE(d.draft_qty,0) AS draft_qty,
  COALESCE(d.linked_qty,0) AS linked_qty,
  GREATEST(0,COALESCE(i.incoming_qty,0)-SUM(COALESCE(d.linked_qty,0)) OVER(PARTITION BY m.rm_item_id)) AS pooled_qty,
  COALESCE(SUM(m.required_qty) OVER(PARTITION BY m.rm_item_id ORDER BY o.status='PLANNED' DESC,
    p.priority='Urgent' DESC,o.delivery_date,o.order_number ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0) AS ahead
FROM v_order_material_check m JOIN sales_orders o ON o.id=m.sales_order_id JOIN customer_pos p ON p.order_id=o.id
LEFT JOIN v_rm_incoming i ON i.item_id=m.rm_item_id
LEFT JOIN v_linked_supply d ON d.item_id=m.rm_item_id AND d.order_id=m.sales_order_id
WHERE o.status IN ('PLANNED','PO_APPROVED');

CREATE OR REPLACE VIEW v_schedule_short AS
SELECT d.*,
  GREATEST(0,available_stock-ahead) AS free_for_plan,
  CEIL(GREATEST(0,required_qty-GREATEST(0,available_stock-ahead))*1000)/1000 AS short_qty,
  GREATEST(0,required_qty-GREATEST(0,available_stock-ahead)-draft_qty-linked_qty) AS unfilled
FROM v_schedule_demand d;

CREATE OR REPLACE VIEW v_schedule_material AS
SELECT s.*,CEIL(GREATEST(0,unfilled-GREATEST(0,pooled_qty-COALESCE(
  SUM(unfilled) OVER(PARTITION BY rm_item_id ORDER BY ahead,sales_order_id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0)))*1000)/1000 AS buy_qty
FROM v_schedule_short s;

CREATE OR REPLACE VIEW v_schedule_queue AS
SELECT o.id,o.order_number,o.customer_name,o.status,DATE(o.delivery_date) AS due,p.priority,
       p.revision,p.plan_note,(SELECT COUNT(*) FROM order_events e WHERE e.order_id=o.id AND e.action='PLAN') AS plan_version,
       x.line_count,x.qty,x.missing,x.start_day,x.finish,x.changed,
       COALESCE(m.short_count,0) AS short_count,COALESCE(m.buy_count,0) AS buy_count,
       (SELECT metres_per_day FROM v_output_rate) AS speed
FROM sales_orders o JOIN customer_pos p ON p.order_id=o.id
JOIN (SELECT l.sales_order_id,COUNT(*) AS line_count,SUM(l.qty) AS qty,SUM(r.recipe IS NULL) AS missing,
      MIN(s.start_day) AS start_day,MAX(s.end_day) AS finish,
      SUM(s.line_id IS NOT NULL AND NOT (s.recipe <=> r.recipe)) AS changed
      FROM sales_order_items l LEFT JOIN production_slots s ON s.line_id=l.id
      LEFT JOIN v_line_recipe r ON r.fg_item_id=l.item_id GROUP BY l.sales_order_id) x ON x.sales_order_id=o.id
LEFT JOIN (SELECT sales_order_id,SUM(short_qty>0) AS short_count,SUM(buy_qty>0) AS buy_count
           FROM v_schedule_material GROUP BY sales_order_id) m ON m.sales_order_id=o.id
WHERE o.status IN ('PO_APPROVED','PLANNED');

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_schedule_queue $$
CREATE PROCEDURE sp_schedule_queue(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'WorkOrders','read');
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT * FROM v_schedule_queue ORDER BY priority='Urgent' DESC,due,order_number;
  SELECT o.id AS proposal_id,o.order_number AS work_order_number,s.machine_id AS workstation_id,
    s.start_day AS planned_start,s.end_day AS planned_end,l.qty AS planned_qty,i.code AS fg_code,i.name AS fg_name,
    'PROPOSED' AS status FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id
    JOIN sales_orders o ON o.id=l.sales_order_id JOIN items i ON i.id=l.item_id
    WHERE o.status='PLANNED' AND s.work_order_id IS NULL ORDER BY s.start_day;
END $$

DROP PROCEDURE IF EXISTS sp_order_schedule $$
CREATE PROCEDURE sp_order_schedule(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  SELECT * FROM v_schedule_queue WHERE id=p_id;
  SELECT s.*,w.code AS machine,d.code AS die,i.code FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id
    JOIN items i ON i.id=l.item_id JOIN workstations w ON w.id=s.machine_id LEFT JOIN dies d ON d.id=s.die_id
    WHERE l.sales_order_id=p_id ORDER BY s.start_day;
  SELECT po.id,po.po_number,po.status FROM shortage_orders s JOIN purchase_orders po ON po.id=s.po_id
    WHERE s.order_id=p_id AND fn_can(p_actor,'PurchaseOrders','read');
  SELECT closed_day,reason FROM factory_holidays WHERE closed_day>=CURDATE() ORDER BY closed_day;
  SELECT i.code,s.name AS supplier FROM v_schedule_material m JOIN items i ON i.id=m.rm_item_id
    LEFT JOIN suppliers s ON i.preferred_supplier_id=s.id AND s.status='ACTIVE'
    WHERE m.sales_order_id=p_id AND m.buy_qty>0 AND fn_can(p_actor,'PurchaseOrders','create');
  SELECT id,name FROM suppliers WHERE status='ACTIVE' AND fn_can(p_actor,'PurchaseOrders','create')
    AND EXISTS(SELECT 1 FROM v_schedule_material m WHERE m.sales_order_id=p_id AND m.buy_qty>0) ORDER BY name;
END $$

DROP PROCEDURE IF EXISTS sp_schedule_detail $$
CREATE PROCEDURE sp_schedule_detail(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  CALL sp_require_permission(p_actor,'WorkOrders','read');
  SELECT * FROM v_schedule_queue WHERE id=p_id;
  SELECT l.id,i.code,i.name,i.uom,l.qty,s.machine_id,s.die_id,s.start_day,s.end_day,r.recipe IS NULL AS missing
    FROM sales_order_items l JOIN items i ON i.id=l.item_id LEFT JOIN production_slots s ON s.line_id=l.id
    LEFT JOIN v_line_recipe r ON r.fg_item_id=l.item_id WHERE l.sales_order_id=p_id ORDER BY i.code,l.id;
  SELECT w.id,w.code,w.name,w.status,EXISTS(SELECT 1 FROM downtime_logs d WHERE d.workstation_id=w.id AND d.end_time IS NULL) AS stopped,
    (SELECT COUNT(*) FROM job_cards j WHERE j.workstation_id=w.id AND j.status='QUEUED' AND j.planned_start IS NULL) AS unplanned
    FROM workstations w ORDER BY w.code;
  SELECT id,code,name,total_running_hours>=maintenance_threshold_hours AS service_due FROM dies WHERE status='ACTIVE' ORDER BY code;
  SELECT * FROM v_schedule_busy WHERE NOT (proposed_order <=> p_id) AND end_day>=CURDATE() ORDER BY start_day;
  SELECT * FROM v_schedule_material WHERE sales_order_id=p_id ORDER BY rm_code;
  SELECT po.id,po.po_number,po.status FROM shortage_orders s JOIN purchase_orders po ON po.id=s.po_id
    WHERE s.order_id=p_id AND fn_can(p_actor,'PurchaseOrders','read');
END $$

-- Called inside the save / release transaction. Lock resources in a consistent order.
DROP PROCEDURE IF EXISTS sp_validate_slots $$
CREATE PROCEDURE sp_validate_slots(IN p_order CHAR(36))
BEGIN
  DECLARE v_count INT;
  SELECT COUNT(*) INTO v_count FROM workstations WHERE id IN
    (SELECT s.machine_id FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id WHERE l.sales_order_id=p_order) FOR UPDATE;
  SELECT COUNT(*) INTO v_count FROM dies WHERE id IN
    (SELECT s.die_id FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id WHERE l.sales_order_id=p_order) FOR UPDATE;
  IF EXISTS(SELECT 1 FROM sales_order_items l LEFT JOIN production_slots s ON s.line_id=l.id
    LEFT JOIN workstations w ON w.id=s.machine_id LEFT JOIN dies d ON d.id=s.die_id
    WHERE l.sales_order_id=p_order AND (s.line_id IS NULL OR s.end_day<CURDATE() OR w.status='MAINTENANCE'
      OR (s.die_id IS NOT NULL AND d.status<>'ACTIVE')
      OR EXISTS(SELECT 1 FROM downtime_logs t WHERE t.workstation_id=w.id AND t.end_time IS NULL))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check every line for an available machine, active die and current dates.';
  END IF;
  IF EXISTS(SELECT 1 FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id
    WHERE l.sales_order_id=p_order AND (DAYOFWEEK(s.start_day)=1 OR DAYOFWEEK(s.end_day)=1
      OR EXISTS(SELECT 1 FROM factory_holidays h WHERE h.closed_day IN (s.start_day,s.end_day)))) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose working days for the start and finish. Sundays and factory holidays are closed.';
  END IF;
  IF EXISTS(SELECT 1 FROM production_slots a JOIN sales_order_items l ON l.id=a.line_id
    JOIN sales_order_items k ON k.sales_order_id=l.sales_order_id AND l.id<>k.id JOIN production_slots b ON b.line_id=k.id
    WHERE l.sales_order_id=p_order AND (a.machine_id=b.machine_id OR a.die_id=b.die_id)
      AND a.start_day<=b.end_day AND b.start_day<=a.end_day)
    OR EXISTS(SELECT 1 FROM production_slots a JOIN sales_order_items l ON l.id=a.line_id
      JOIN v_schedule_busy b ON (b.machine_id=a.machine_id OR b.die_id=a.die_id)
      WHERE l.sales_order_id=p_order AND NOT (b.proposed_order <=> p_order)
        AND a.start_day<=b.end_day AND b.start_day<=a.end_day) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Machine or die already booked. Choose another resource or date range.';
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_schedule_save $$
CREATE PROCEDURE sp_schedule_save(IN p_actor CHAR(36),IN p_id CHAR(36),IN p_revision INT,IN p_version INT,
  IN p_priority VARCHAR(15),IN p_slots JSON)
BEGIN
  DECLARE v_status VARCHAR(30);
  DECLARE v_note VARCHAR(500);
  DECLARE v_count INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'SalesOrders','read');
  CALL sp_require_permission(p_actor,'WorkOrders','create');
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    SELECT status INTO v_status FROM sales_orders WHERE id=p_id FOR UPDATE;
    IF v_status IS NULL OR v_status NOT IN ('PO_APPROVED','PLANNED')
       OR NOT EXISTS(SELECT 1 FROM customer_pos WHERE order_id=p_id AND revision=p_revision)
       OR NOT (p_version <=> (SELECT COUNT(*) FROM order_events WHERE order_id=p_id AND action='PLAN')) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Approval or schedule changed. Reopen the planning board before saving.';
    END IF;
    IF v_status='PLANNED' THEN CALL sp_require_permission(p_actor,'WorkOrders','update'); END IF;
    SELECT COUNT(*) INTO v_count FROM sales_order_items WHERE sales_order_id=p_id;
    IF p_priority IS NULL OR p_priority NOT IN ('Normal','Urgent') OR p_slots IS NULL OR JSON_TYPE(p_slots)<>'ARRAY'
       OR JSON_LENGTH(p_slots)<>v_count OR v_count=0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Provide a priority and one slot per order line.';
    END IF;
    DELETE s FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id WHERE l.sales_order_id=p_id;
    INSERT INTO production_slots(line_id,machine_id,die_id,start_day,end_day,recipe)
    SELECT l.id,w.id,NULLIF(j.die,''),j.starts,j.ends,r.recipe
      FROM JSON_TABLE(p_slots,'$[*]' COLUMNS(line_id CHAR(36) PATH '$.line',machine CHAR(36) PATH '$.machine',
        die CHAR(36) PATH '$.die',starts DATE PATH '$.start',ends DATE PATH '$.end')) j
      JOIN sales_order_items l ON l.id=(j.line_id COLLATE utf8mb4_unicode_ci) AND l.sales_order_id=p_id
      JOIN items i ON i.id=l.item_id AND i.category='FINISHED_GOODS'
      JOIN workstations w ON w.id=(j.machine COLLATE utf8mb4_unicode_ci)
      LEFT JOIN v_line_recipe r ON r.fg_item_id=l.item_id
      WHERE j.starts>=CURDATE() AND j.ends>=j.starts;
    IF ROW_COUNT()<>v_count THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a machine, start and finish for every finished product. Check the dates.';
    END IF;
    CALL sp_validate_slots(p_id);
    SELECT CONCAT(COUNT(*),' line(s), ',MIN(s.start_day),' to ',MAX(s.end_day)) INTO v_note
      FROM production_slots s JOIN sales_order_items l ON l.id=s.line_id WHERE l.sales_order_id=p_id;
    UPDATE customer_pos SET priority=p_priority,plan_note=v_note WHERE order_id=p_id;
    UPDATE sales_orders SET status='PLANNED' WHERE id=p_id;
    INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
      VALUES(p_id,p_actor,'PLAN',CONCAT(p_priority,' / ',v_note),p_slots);
  COMMIT;
END $$
DELIMITER ;
