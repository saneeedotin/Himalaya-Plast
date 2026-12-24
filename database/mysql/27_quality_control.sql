-- Stage 7. Rework corrects existing metres. It does not produce additional stock.
USE hpos;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS qc_capa (
  release_id CHAR(36) PRIMARY KEY,
  prior_id CHAR(36) NOT NULL,
  corrective_action VARCHAR(500) NOT NULL,
  preventive_action VARCHAR(500) NOT NULL,
  FOREIGN KEY (release_id) REFERENCES quality_inspections(id),
  FOREIGN KEY (prior_id) REFERENCES quality_inspections(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qc_decisions (
  report_id CHAR(36) PRIMARY KEY,
  batch_id CHAR(36) NOT NULL,
  carton_serial VARCHAR(60),
  sheet_row_id CHAR(36),
  previous_id CHAR(36),
  measurements JSON NOT NULL,
  FOREIGN KEY (report_id) REFERENCES quality_inspections(id),
  FOREIGN KEY (batch_id) REFERENCES batches(id),
  FOREIGN KEY (carton_serial) REFERENCES production_cartons(serial),
  FOREIGN KEY (sheet_row_id) REFERENCES qc_sheet_rows(id),
  FOREIGN KEY (previous_id) REFERENCES quality_inspections(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qc_rework (
  report_id CHAR(36) PRIMARY KEY,
  run_number VARCHAR(60) NOT NULL UNIQUE,
  state VARCHAR(16) NOT NULL DEFAULT 'OPEN',
  started_by CHAR(36), started_at DATETIME(3),
  finished_by CHAR(36), finished_at DATETIME(3),
  corrected_m DECIMAL(16,3), correction VARCHAR(500),
  result_id CHAR(36) UNIQUE,
  FOREIGN KEY (report_id) REFERENCES qc_decisions(report_id),
  FOREIGN KEY (started_by) REFERENCES users(id),
  FOREIGN KEY (finished_by) REFERENCES users(id),
  FOREIGN KEY (result_id) REFERENCES quality_inspections(id),
  CHECK (state IN ('OPEN','RUNNING','RECHECK','CLOSED'))
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_qc_batches AS
SELECT b.id AS batch_id,b.batch_number,b.item_id,b.quantity,b.uom,i.code,i.name,
 w.id AS wo_id,w.work_order_number,w.sales_order_id,o.order_number,o.delivery_date,
 d.physical_stock,d.packed_stock,q.id AS previous_id,q.report_number,q.inspected_at,q.rework_notes,
 q.status AS last_result,r.state AS rework_state,r.run_number,r.finished_at,
 CASE WHEN r.state IS NOT NULL THEN r.state WHEN d.qc_status='PENDING' THEN 'HOLD'
      WHEN d.qc_status IS NULL AND q.status='PASS' THEN 'RECHECK'
      ELSE COALESCE(d.qc_status,'WAITING') END AS verdict,
 CONCAT(b.quantity,'/',COALESCE(q.id,'-'),'/',COALESCE(r.state,'-')) AS revision,
 (SELECT COUNT(*) FROM production_cartons WHERE batch_id=b.id AND void_at IS NULL) AS cartons,
 (d.physical_stock>0 AND COALESCE(o.status,'') NOT IN ('CANCELLED','COMPLETED','DISPATCHED')) AS available
FROM v_dispatch_batch_balance d JOIN batches b ON b.id=d.batch_id JOIN items i ON i.id=b.item_id
JOIN work_orders w ON w.fg_batch_number=b.batch_number AND w.fg_item_id=b.item_id
LEFT JOIN sales_orders o ON o.id=w.sales_order_id
LEFT JOIN quality_inspections q ON q.id=(SELECT id FROM quality_inspections WHERE batch_number=b.batch_number
  AND status<>'DRAFT' ORDER BY inspected_at DESC,report_number DESC LIMIT 1)
LEFT JOIN qc_rework r ON r.report_id=q.id AND r.state<>'CLOSED';

CREATE OR REPLACE VIEW v_rework_runs AS
SELECT r.*,q.job_card_id,q.batch_number,q.report_number,q.rework_notes,q.batch_output_qty,q.inspected_at,
 d.batch_id,d.carton_serial,j.work_order_number,j.workstation_code,j.fg_code,j.fg_name,j.sales_order_id,o.order_number,
 u.name AS starter,f.name AS finisher,z.report_number AS result_number,z.status AS result_status
FROM qc_rework r JOIN qc_decisions d ON d.report_id=r.report_id
JOIN quality_inspections q ON q.id=r.report_id JOIN v_job_card_live j ON j.job_card_id=q.job_card_id
LEFT JOIN sales_orders o ON o.id=j.sales_order_id LEFT JOIN users u ON u.id=r.started_by
LEFT JOIN users f ON f.id=r.finished_by LEFT JOIN quality_inspections z ON z.id=r.result_id;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_qc_queue $$
CREATE PROCEDURE sp_qc_queue(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'QC','read');
  SELECT * FROM v_qc_batches WHERE available=1
    ORDER BY FIELD(verdict,'RECHECK','REJECT','HOLD','WAITING','OPEN','RUNNING','PASS'),delivery_date,batch_number;
END $$

DROP PROCEDURE IF EXISTS sp_qc_batch $$
CREATE PROCEDURE sp_qc_batch(IN p_actor CHAR(36),IN p_number VARCHAR(80))
BEGIN
  CALL sp_require_permission(p_actor,'QC','read');
  SELECT q.*,i.colour,EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id
    WHERE ur.user_id=p_actor AND r.name IN ('Manager','Admin')) AS supervisor_access FROM v_qc_batches q JOIN items i ON i.id=q.item_id WHERE q.batch_number=p_number;
  SELECT j.job_card_id,j.workstation_code,j.die_code,j.good_qty,j.status FROM v_job_card_live j
    JOIN work_orders w ON w.id=j.work_order_id WHERE w.fg_batch_number=p_number AND j.good_qty>0 ORDER BY j.started_at DESC;
  SELECT c.serial,c.printed_ref,c.job_id,c.metres,c.weight_kg FROM production_cartons c JOIN batches b ON b.id=c.batch_id
    WHERE b.batch_number=p_number AND c.void_at IS NULL ORDER BY c.serial;
  SELECT f.code,f.label,f.kind,f.unit,fn_qc_choices(f.code,f.label,f.choices,i.colour,f.bad_values) AS choices,
    fn_qc_colour_key(f.code,f.label,i.colour) AS colour_key,
    IF(fn_qc_colour_key(f.code,f.label,i.colour) IS NULL,f.bad_values,COALESCE(NULLIF(f.bad_values,''),'NOT_OK')) AS bad_values,s.min_value,s.max_value,s.target
    FROM qc_fields f JOIN batches b ON b.batch_number=p_number JOIN items i ON i.id=b.item_id
    LEFT JOIN qc_specs s ON s.item_id=b.item_id AND s.parameter=f.code AND f.has_limits=1
    WHERE f.is_active=1 ORDER BY f.sort_no,f.code;
  SELECT q.id,q.report_number,q.status,q.inspector_name,q.inspected_at,q.rework_notes,q.batch_output_qty,
    d.carton_serial,r.run_number,r.state FROM quality_inspections q LEFT JOIN qc_decisions d ON d.report_id=q.id
    LEFT JOIN qc_rework r ON r.report_id=q.id WHERE q.batch_number=p_number ORDER BY q.inspected_at DESC,q.report_number DESC;
  SELECT s.id AS sheet_id,s.sheet_number,s.job_card_id,r.id,r.sr_no,r.measured_at,r.out_of_range,r.out_params,
    r.authorised_name,x.serial_no,x.carton_serial,x.supervisor,JSON_OBJECTAGG(f.code,COALESCE(v.text_value,CAST(v.num_value AS CHAR))) AS readings
    FROM qc_sheets s JOIN qc_sheet_rows r ON r.sheet_id=s.id JOIN qc_sheet_values v ON v.row_id=r.id JOIN qc_fields f ON f.id=v.field_id
    LEFT JOIN qc_reading_refs x ON x.row_id=r.id
    WHERE s.batch_number=p_number AND r.is_void=0
    GROUP BY s.id,r.id,x.row_id ORDER BY r.created_at DESC,r.sr_no DESC;
  SELECT * FROM v_rework_runs WHERE batch_number=p_number ORDER BY inspected_at DESC;
END $$

DROP PROCEDURE IF EXISTS sp_qc_report $$
CREATE PROCEDURE sp_qc_report(IN p_actor CHAR(36),IN p_id CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'QC','read');
  SELECT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=p_actor) AS is_owner,
    (SELECT rw.work_order_number FROM replacement_runs x JOIN work_orders rw ON rw.id=x.replacement_wo
      WHERE x.report_id=q.id) AS replacement_number,
    EXISTS(SELECT 1 FROM v_released_work z WHERE z.work_order_id=w.work_order_id) AS scheduled,
    q.*,d.batch_id,COALESCE(d.carton_serial,x.carton_serial) AS carton_serial,d.measurements,d.previous_id,pc.printed_ref,s.sheet_number,
    s.id AS sheet_id,sr.sr_no,x.serial_no,x.supervisor,sr.is_void,w.work_order_number,w.workstation_code,o.order_number,o.id AS order_id,
    old.report_number AS previous_number,capa.corrective_action,capa.preventive_action FROM quality_inspections q
    LEFT JOIN qc_capa capa ON capa.release_id=q.id
    LEFT JOIN qc_decisions d ON d.report_id=q.id LEFT JOIN quality_inspections old ON old.id=d.previous_id
    LEFT JOIN qc_sheet_rows sr ON sr.id=d.sheet_row_id
    LEFT JOIN qc_reading_refs x ON x.row_id=sr.id
    LEFT JOIN production_cartons pc ON pc.serial=COALESCE(d.carton_serial,x.carton_serial)
    LEFT JOIN qc_sheets s ON s.id=sr.sheet_id LEFT JOIN v_job_card_live w ON w.job_card_id=q.job_card_id
    LEFT JOIN sales_orders o ON o.id=w.sales_order_id WHERE q.id=p_id;
  SELECT * FROM v_rework_runs WHERE report_id=p_id OR result_id=p_id ORDER BY inspected_at DESC;
  -- Automatic holds are created before the reading values are inserted. Read them from the immutable sheet.
  SELECT f.label,COALESCE(v.text_value,CAST(v.num_value AS CHAR)) AS reading
    FROM qc_decisions d JOIN qc_sheet_values v ON v.row_id=d.sheet_row_id JOIN qc_fields f ON f.id=v.field_id
    WHERE d.report_id=p_id AND JSON_LENGTH(d.measurements)=0 ORDER BY f.sort_no;
END $$

DROP PROCEDURE IF EXISTS sp_rework_queue $$
CREATE PROCEDURE sp_rework_queue(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'Production','read');
  SELECT * FROM v_rework_runs WHERE state<>'CLOSED' ORDER BY inspected_at;
END $$

DROP PROCEDURE IF EXISTS sp_rework_step $$
CREATE PROCEDURE sp_rework_step(IN p_actor CHAR(36),IN p_id CHAR(36),IN p_action VARCHAR(10),
  IN p_m DECIMAL(16,3),IN p_notes VARCHAR(500))
BEGIN
  DECLARE v_batch CHAR(36); DECLARE v_state VARCHAR(16); DECLARE v_number VARCHAR(60);
  DECLARE v_qty DECIMAL(16,3); DECLARE v_order CHAR(36);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'Production','create');
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    SELECT b.id INTO v_batch FROM batches b JOIN qc_decisions d ON d.batch_id=b.id WHERE d.report_id=p_id FOR UPDATE;
    SELECT rework_state,run_number,quantity,sales_order_id INTO v_state,v_number,v_qty,v_order
      FROM v_qc_batches WHERE batch_id=v_batch AND previous_id=p_id AND available=1;
    IF p_action='START' AND v_state='OPEN' THEN
      UPDATE qc_rework SET state='RUNNING',started_at=NOW(3),started_by=p_actor WHERE report_id=p_id;
    ELSEIF p_action='FINISH' AND v_state='RUNNING' THEN
      IF COALESCE(p_m,0)<=0 OR p_m>v_qty OR COALESCE(TRIM(p_notes),'')='' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enter corrected metres within the batch and describe the correction.';
      END IF;
      UPDATE qc_rework SET state='RECHECK',finished_at=NOW(3),finished_by=p_actor,corrected_m=p_m,
        correction=TRIM(p_notes) WHERE report_id=p_id;
    ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Rework status changed. Reload the run.'; END IF;
    IF v_order IS NOT NULL THEN
      INSERT INTO order_events(order_id,actor_id,action,detail)
        VALUES(v_order,p_actor,IF(p_action='START','Rework started','Rework ready for QC'),
          IF(p_action='START',v_number,CONCAT(v_number,' / ',p_m,' m / ',LEFT(p_notes,390))));
    END IF;
    CALL sp_audit(p_actor,'REWORK_STEP',NULL,JSON_OBJECT('run',v_number,'action',p_action));
  COMMIT;
END $$
-- A single transaction binds the batch snapshot, measured limits and verdict.
DROP PROCEDURE IF EXISTS sp_qc_release_check $$
CREATE PROCEDURE sp_qc_release_check(IN actor_id CHAR(36),IN reason TEXT,IN actions JSON)
BEGIN
  IF NOT EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id
    WHERE ur.user_id=actor_id AND r.name IN ('Manager','Admin')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only a QC supervisor (Manager with QC access or Admin) can release held material.';
  END IF;
  IF COALESCE(TRIM(reason),'')='' OR COALESCE(JSON_TYPE(actions->'$.corrective'),'')<>'STRING'
    OR COALESCE(JSON_TYPE(actions->'$.preventive'),'')<>'STRING'
    OR CHAR_LENGTH(TRIM(actions->>'$.corrective')) NOT BETWEEN 1 AND 500
    OR CHAR_LENGTH(TRIM(actions->>'$.preventive')) NOT BETWEEN 1 AND 500 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Give the supervisor release reason, corrective action and preventive action (CAPA).';
  END IF;
END $$

DROP PROCEDURE IF EXISTS sp_qc_decide $$
CREATE PROCEDURE sp_qc_decide(IN p_actor CHAR(36),IN p_batch CHAR(36),IN p_revision VARCHAR(100),
 IN p_job CHAR(36),IN p_carton VARCHAR(60),IN p_row CHAR(36),IN p_sample INT,IN p_readings JSON,
 IN p_result VARCHAR(20),IN p_note VARCHAR(500),OUT p_id CHAR(36))
BEGIN
  DECLARE v_item CHAR(36); DECLARE v_wo CHAR(36); DECLARE v_prev CHAR(36); DECLARE v_number VARCHAR(80);
  DECLARE v_rev VARCHAR(100); DECLARE v_qty DECIMAL(16,3); DECLARE v_stock DECIMAL(23,3); DECLARE v_packed DECIMAL(23,3);
  DECLARE v_before VARCHAR(20); DECLARE v_state VARCHAR(16); DECLARE v_no VARCHAR(60);
  DECLARE v_time DATETIME(3); DECLARE v_last DATETIME(3); DECLARE v_finished DATETIME(3);
  DECLARE v_capa JSON;
  DECLARE v_measure JSON; DECLARE v_data JSON; DECLARE v_bad INT; DECLARE v_count INT; DECLARE v_invalid INT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'QC','create');
  IF p_result IS NULL OR p_result NOT IN ('PASS','PENDING','REJECT','REWORK','SCRAP')
    OR COALESCE(p_sample,0)<1 OR p_sample>1000000 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a decision and a positive sample size.';
  END IF;
  IF p_result<>'PASS' AND COALESCE(TRIM(p_note),'')='' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Explain the defect or reason and the next action.';
  END IF;
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    SELECT work_order_id INTO v_wo FROM job_cards WHERE id=p_job AND good_qty>0 FOR UPDATE;
    SELECT i.id INTO v_item FROM items i JOIN batches b ON b.item_id=i.id WHERE b.id=p_batch FOR UPDATE;
    SELECT batch_number,quantity INTO v_number,v_qty FROM batches WHERE id=p_batch FOR UPDATE;
    SELECT revision,previous_id,last_result,rework_state,inspected_at,finished_at,physical_stock,packed_stock
      INTO v_rev,v_prev,v_before,v_state,v_last,v_finished,v_stock,v_packed
      FROM v_qc_batches WHERE batch_id=p_batch AND wo_id=v_wo AND available=1;
    IF v_rev IS NULL OR NOT (v_rev <=> p_revision) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check the run. Batch quantity or decision changed. Reload before inspecting.';
    END IF;
    IF v_state IN ('OPEN','RUNNING') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Production must finish rework before a fresh inspection.';
    END IF;
    IF v_before='REJECT' AND p_result NOT IN ('REWORK','SCRAP') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A rejected batch needs rework or a scrap decision.';
    END IF;
    IF p_carton IS NOT NULL AND NOT EXISTS(SELECT 1 FROM production_cartons WHERE serial=p_carton AND
      job_id=p_job AND batch_id=p_batch AND void_at IS NULL FOR UPDATE) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a current carton from this batch and run.';
    END IF;
    IF p_result='PASS' AND v_before IN ('PENDING','REWORK') THEN
      SET v_capa=JSON_EXTRACT(p_readings,'$._capa');
    END IF;
    IF p_row IS NOT NULL THEN
      IF EXISTS(SELECT 1 FROM qc_reading_refs WHERE row_id=p_row AND carton_serial IS NOT NULL AND NOT (carton_serial <=> p_carton)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Use the carton linked to the sheet reading.';
      END IF;
      IF NOT EXISTS(SELECT 1 FROM qc_sheet_rows r JOIN qc_sheets s ON s.id=r.sheet_id
          WHERE r.id=p_row AND s.batch_number=v_number AND s.job_card_id=p_job AND r.is_void=0
          AND (p_result<>'PASS' OR (r.out_of_range=0 AND (v_last IS NULL OR r.created_at>v_last)
            AND (v_finished IS NULL OR (r.created_at>v_finished AND r.measured_at>=v_finished - INTERVAL MICROSECOND(v_finished) MICROSECOND)))) FOR UPDATE) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a valid, fresh reading for this run or enter new measurements.';
      END IF;
      SELECT JSON_OBJECTAGG(f.code,COALESCE(x.text_value,CAST(x.num_value AS CHAR))) INTO p_readings
        FROM qc_sheet_values x JOIN qc_fields f ON f.id=x.field_id WHERE x.row_id=p_row;
    END IF;

    SELECT JSON_OBJECTAGG(code,raw_value),JSON_OBJECTAGG(code,JSON_OBJECT('label',label,'unit',unit,
         'reading',raw_value,'min',lo,'max',hi,'bad',bad,'kind',kind,'choices',choices)),
         SUM(bad),COUNT(raw_value),SUM(invalid)
      INTO v_data,v_measure,v_bad,v_count,v_invalid
      FROM (
        SELECT v.*,
          CASE WHEN raw_value IS NULL THEN 0
            WHEN kind='NUMBER' AND raw_value NOT REGEXP '^[0-9]{1,10}([.][0-9]{1,4})?$' THEN 1
            WHEN kind='CHOICE' AND (raw_value REGEXP '[;=]' OR
              LOCATE(BINARY CONCAT(';',raw_value,'='), BINARY CONCAT(';',COALESCE(choices,'')))=0) THEN 1
            WHEN CHAR_LENGTH(raw_value)>100 THEN 1 ELSE 0 END AS invalid,
          CASE WHEN raw_value IS NULL THEN 0
            WHEN kind='NUMBER' AND raw_value REGEXP '^[0-9]{1,10}([.][0-9]{1,4})?$' THEN
              IF(CAST(raw_value AS DECIMAL(14,4))<lo OR CAST(raw_value AS DECIMAL(14,4))>hi,1,0)
            WHEN kind='CHOICE' THEN IF(FIND_IN_SET(raw_value,REPLACE(bad_values,';',','))>0,1,0)
            ELSE 0 END AS bad
        FROM (
          SELECT f.code,f.label,f.unit,f.kind,fn_qc_choices(f.code,f.label,f.choices,i.colour,f.bad_values) AS choices,
            IF(fn_qc_colour_key(f.code,f.label,i.colour) IS NULL,f.bad_values,COALESCE(NULLIF(f.bad_values,''),'NOT_OK')) AS bad_values,s.min_value AS lo,s.max_value AS hi,
            NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(p_readings,CONCAT('$."',f.code,'"')))),'') AS raw_value
          FROM qc_fields f JOIN items i ON i.id=v_item LEFT JOIN qc_specs s ON s.parameter=f.code AND s.item_id=v_item AND f.has_limits=1
          WHERE f.is_active=1
        ) v
      ) checked;
    IF v_invalid>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check numeric readings and listed choices.'; END IF;
    IF p_result='PENDING' AND COALESCE(v_count,0)=0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Record at least one measurement before a hold.';
    END IF;
    IF p_result='PASS' THEN
      IF v_bad>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An out-of-spec reading cannot be approved.'; END IF;
      IF v_count=0 OR v_count<>(SELECT COUNT(*) FROM qc_fields WHERE is_active=1) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Complete every active measurement before approval.';
      END IF;
    END IF;
    IF p_result='PASS' AND v_before IN ('PENDING','REWORK') THEN
      CALL sp_qc_release_check(p_actor,p_note,v_capa);
    END IF;
    SET v_time=GREATEST(NOW(3),COALESCE(v_last+INTERVAL 1000 MICROSECOND,NOW(3)));
    CALL sp_next_doc_no('QC',v_no);
    SET p_id=UUID();
    INSERT INTO quality_inspections(id,report_number,job_card_id,batch_number,status,sample_size,inspector_name,
      inspector_id,inspected_at,rework_notes,qc_data,batch_output_qty)
      SELECT p_id,v_no,p_job,v_number,p_result,p_sample,name,p_actor,v_time,NULLIF(TRIM(p_note),''),v_data,v_qty FROM users WHERE id=p_actor;
    IF v_capa IS NOT NULL THEN
      INSERT INTO qc_capa VALUES(p_id,v_prev,TRIM(v_capa->>'$.corrective'),TRIM(v_capa->>'$.preventive'));
    END IF;
    INSERT INTO qc_decisions VALUES(p_id,p_batch,p_carton,p_row,v_prev,COALESCE(v_measure,JSON_OBJECT()));
    IF v_state='RECHECK' THEN
      UPDATE qc_rework SET state='CLOSED',result_id=p_id WHERE report_id=v_prev;
    END IF;
    IF p_result='REWORK' THEN
      CALL sp_next_doc_no('RW',v_no);
      INSERT INTO qc_rework(report_id,run_number) VALUES(p_id,v_no);
    ELSEIF p_result='SCRAP' THEN
      IF v_packed>0 OR v_stock<>v_qty OR v_stock>COALESCE((SELECT physical_stock FROM v_stock_balance WHERE item_id=v_item),0) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only a complete, unpacked batch can be scrapped.';
      END IF;
      INSERT INTO stock_ledger_entries(item_id,batch_id,warehouse,quantity,movement_type,reference_id,notes)
        VALUES(v_item,p_batch,'QC_HOLD',v_qty,'SCRAP',p_id,CONCAT('QC scrap via ',v_no));
    END IF;
    CALL sp_audit(p_actor,'QC_SUBMITTED',NULL,JSON_OBJECT('report',p_id,'batch',p_batch,'result',p_result,'job',p_job));
  COMMIT;
END $$

-- A new failed shop-floor reading places the batch on hold. Keep stronger decisions intact.
DROP TRIGGER IF EXISTS trg_qc_reading_hold $$
CREATE TRIGGER trg_qc_reading_hold AFTER INSERT ON qc_sheet_rows FOR EACH ROW
BEGIN
  DECLARE v_batch VARCHAR(80); DECLARE v_job CHAR(36); DECLARE v_qty DECIMAL(16,3);
  DECLARE v_last VARCHAR(20); DECLARE v_no VARCHAR(60); DECLARE v_time DATETIME(3);
  DECLARE v_id CHAR(36); DECLARE v_prior CHAR(36); DECLARE v_batch_id CHAR(36); DECLARE v_first INT;
  IF NEW.out_of_range=1 THEN
    SELECT b.id,b.batch_number,s.job_card_id,b.quantity,h.start_serial INTO v_batch_id,v_batch,v_job,v_qty,v_first
      FROM qc_sheets s JOIN batches b ON b.batch_number=s.batch_number AND b.item_id=s.item_id
      LEFT JOIN qc_day_settings h ON h.sheet_id=s.id
      WHERE s.id=NEW.sheet_id AND b.source='EXTRUSION' FOR UPDATE;
    IF v_batch IS NOT NULL THEN
      SELECT id,status,inspected_at INTO v_prior,v_last,v_time FROM quality_inspections WHERE batch_number=v_batch
        AND status<>'DRAFT' ORDER BY inspected_at DESC,report_number DESC LIMIT 1 FOR UPDATE;
      IF v_last IS NULL OR v_last='PASS' THEN
        CALL sp_next_doc_no('QC',v_no);
        SET v_id=UUID();
        INSERT INTO quality_inspections(id,report_number,job_card_id,batch_number,status,sample_size,inspector_name,
          inspector_id,inspected_at,rework_notes,qc_data,batch_output_qty)
        VALUES(v_id,v_no,v_job,v_batch,'PENDING',1,NEW.authorised_name,NEW.authorised_by_id,
          GREATEST(NOW(3),COALESCE(v_time+INTERVAL 1000 MICROSECOND,NOW(3))),
          CONCAT('Automatic hold from sheet reading ',IF(v_first IS NULL,'L-','R-'),
            IF(COALESCE(v_first,1)+NEW.sr_no-1<10,'0',''),COALESCE(v_first,1)+NEW.sr_no-1,' / ',COALESCE(NEW.out_params,'Check measurements')),
          JSON_OBJECT('Sheet row',NEW.id),v_qty);
        INSERT INTO qc_decisions VALUES(v_id,v_batch_id,NULL,NEW.id,v_prior,JSON_OBJECT());
      END IF;
    END IF;
  END IF;
END $$

-- Evidence for a current approval must not disappear while the batch is packable.
DROP TRIGGER IF EXISTS trg_qc_protect_carton $$
CREATE TRIGGER trg_qc_protect_carton BEFORE UPDATE ON production_cartons FOR EACH ROW
BEGIN
  IF NEW.void_at IS NOT NULL AND OLD.void_at IS NULL AND EXISTS(
    SELECT 1 FROM qc_decisions d JOIN v_qc_batches b ON b.previous_id=d.report_id
    WHERE d.carton_serial=OLD.serial AND b.verdict='PASS') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Place the batch on QC hold before voiding the approved sample carton.';
  END IF;
END $$

DROP TRIGGER IF EXISTS trg_qc_protect_reading $$
CREATE TRIGGER trg_qc_protect_reading BEFORE UPDATE ON qc_sheet_rows FOR EACH ROW
BEGIN
  IF NEW.is_void=1 AND OLD.is_void=0 AND EXISTS(
    SELECT 1 FROM qc_decisions d JOIN v_qc_batches b ON b.previous_id=d.report_id
    WHERE d.sheet_row_id=OLD.id AND b.verdict='PASS') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Place the batch on QC hold before voiding the approved reading.';
  END IF;
END $$
DELIMITER ;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_replace_scrap $$
CREATE PROCEDURE sp_replace_scrap(IN actor CHAR(36),IN report CHAR(36),IN starts_on DATE,IN ends_on DATE)
BEGIN
 DECLARE old_wo, new_wo, job, station, tool, ord, line_key CHAR(36);
 DECLARE doc_no VARCHAR(60);
 DECLARE locked INT;
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(actor,'WorkOrders','create');
 CALL sp_require_permission(actor,'QC','read');
 SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
 START TRANSACTION;
 IF NOT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=actor FOR UPDATE) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only the workflow owner can replace a batch';
 END IF;
 SELECT w.id,j.id,j.workstation_id,j.die_id,w.sales_order_id,z.line_id
 INTO old_wo,job,station,tool,ord,line_key
 FROM quality_inspections q JOIN qc_decisions d ON d.report_id=q.id
 JOIN job_cards j ON j.id=q.job_card_id JOIN work_orders w ON w.id=j.work_order_id
 JOIN sales_orders o ON o.id=w.sales_order_id JOIN v_released_work z ON z.work_order_id=w.id
 WHERE q.id=report AND q.status='SCRAP' AND q.batch_number=w.fg_batch_number
 AND o.status IN ('IN_PRODUCTION','READY_TO_DISPATCH','CONFIRMED') FOR UPDATE;
 IF old_wo IS NULL OR EXISTS(SELECT 1 FROM replacement_runs WHERE previous_wo=old_wo) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only an unreplaced scrapped scheduled batch on an open order can be replaced';
 END IF;
 IF EXISTS(SELECT 1 FROM v_run_lots WHERE job_id=job AND held>0) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Return unused lots before replacing this run';
 END IF;
 UPDATE job_cards SET status='COMPLETED',completed_at=COALESCE(completed_at,NOW(3)) WHERE id=job;
 UPDATE work_orders SET status='CANCELLED',end_date=COALESCE(end_date,NOW(3)) WHERE id=old_wo;
 CALL sp_check_booking(job,station,tool,starts_on,ends_on);
 UPDATE workstations SET status='IDLE' WHERE id=station AND status='RUNNING'
   AND NOT EXISTS(SELECT 1 FROM job_cards WHERE workstation_id=station AND status='ACTIVE');
 SELECT COUNT(*) INTO locked FROM items WHERE id IN (SELECT item_id FROM v_run_need WHERE job_id=job) FOR UPDATE;
 IF locked=0 OR EXISTS(SELECT 1 FROM v_run_need n JOIN v_inventory_status v ON v.item_id=n.item_id
    WHERE n.job_id=job AND n.prior_requirement>v.available_stock) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Receive the additional raw materials before replacing this run';
 END IF;
 -- The unused part of the original reservation stays in place.
 UPDATE stock_reservations r JOIN v_run_need n ON n.item_id=r.item_id AND n.job_id=job
 SET r.quantity=r.quantity+n.prior_requirement WHERE r.sales_order_id=ord AND r.status='RESERVED';
 INSERT INTO stock_reservations(item_id,sales_order_id,quantity,status)
 SELECT n.item_id,ord,n.prior_requirement,'RESERVED' FROM v_run_need n
 WHERE n.job_id=job AND n.prior_requirement>0 AND NOT EXISTS(
   SELECT 1 FROM stock_reservations r WHERE r.sales_order_id=ord AND r.item_id=n.item_id AND r.status='RESERVED');
 SET new_wo=UUID();
 CALL sp_next_doc_no('PROD-WO',doc_no);
 INSERT INTO work_orders(id,work_order_number,sales_order_id,fg_item_id,planned_qty,status)
 SELECT new_wo,doc_no,ord,fg_item_id,planned_qty,'PENDING' FROM work_orders WHERE id=old_wo;
 INSERT INTO replacement_runs VALUES(report,old_wo,new_wo,line_key);
 INSERT INTO job_cards(work_order_id,workstation_id,die_id,planned_start,planned_end)
 VALUES(new_wo,station,tool,starts_on,ends_on);
 UPDATE sales_orders SET status='IN_PRODUCTION' WHERE id=ord;
 INSERT INTO order_events(order_id,actor_id,action,detail,snapshot)
 VALUES(ord,actor,'Replacement approved',doc_no,JSON_OBJECT('scrapReport',report,'original',old_wo,'replacement',new_wo));
 COMMIT;
END $$
DELIMITER ;
