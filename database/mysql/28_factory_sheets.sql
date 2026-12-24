-- A sheet represents one manufacturing date. Keep the first production date for the order.
USE hpos;
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS qc_day_settings (
  sheet_id CHAR(36) PRIMARY KEY,
  start_serial INT NOT NULL,
  supervisor VARCHAR(100) NOT NULL,
  FOREIGN KEY (sheet_id) REFERENCES qc_sheets(id),
  CHECK(start_serial BETWEEN 1 AND 999999)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qc_reading_refs (
  row_id CHAR(36) PRIMARY KEY,
  supervisor VARCHAR(100) NOT NULL,
  serial_no INT NOT NULL,
  carton_serial VARCHAR(60),
  FOREIGN KEY (row_id) REFERENCES qc_sheet_rows(id),
  FOREIGN KEY (carton_serial) REFERENCES production_cartons(serial)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_qc_daily_job AS
SELECT j.job_card_id,j.work_order_id,j.status,j.workstation_code,j.die_code,w.fg_batch_number AS batch_number,
 w.sales_order_id,o.order_number,i.code AS item_code,i.name AS item_name,i.colour,
 COALESCE(
  (SELECT d.dtd FROM qc_sheets d JOIN qc_day_settings h ON h.sheet_id=d.id JOIN job_cards a ON a.id=d.job_card_id
     JOIN work_orders x ON x.id=a.work_order_id WHERE x.sales_order_id=w.sales_order_id OR x.id=w.id ORDER BY d.created_at LIMIT 1),
  (SELECT DATE(MIN(x.start_date)) FROM work_orders x WHERE x.sales_order_id=w.sales_order_id OR x.id=w.id),
  DATE(j.started_at),CURDATE()) AS dtd,
 (SELECT s.id FROM qc_sheets s JOIN qc_day_settings h ON h.sheet_id=s.id
    WHERE s.job_card_id=j.job_card_id ORDER BY s.created_at DESC LIMIT 1) AS last_sheet,
 (SELECT s.id FROM qc_sheets s JOIN qc_day_settings h ON h.sheet_id=s.id
    WHERE s.job_card_id=j.job_card_id AND s.mfg_date=CURDATE() AND s.status='OPEN' ORDER BY s.created_at DESC LIMIT 1) AS today_sheet,
 (SELECT c.metres FROM production_cartons c WHERE c.job_id=j.job_card_id AND c.void_at IS NULL ORDER BY c.created_at DESC LIMIT 1) AS carton_m,
 (SELECT MAX(r.serial_no)+1 FROM qc_reading_refs r JOIN qc_sheet_rows sr ON sr.id=r.row_id
    JOIN qc_sheets s ON s.id=sr.sheet_id WHERE s.job_card_id=j.job_card_id) AS next_serial
FROM v_job_card_live j JOIN work_orders w ON w.id=j.work_order_id JOIN items i ON i.id=w.fg_item_id
LEFT JOIN sales_orders o ON o.id=w.sales_order_id;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_qc_daily_jobs $$
CREATE PROCEDURE sp_qc_daily_jobs(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor,'QC','read');
  SELECT j.*,s.metres AS last_metres,s.colour AS last_colour,s.m_no AS last_machine,h.supervisor,
    COALESCE(j.next_serial,h.start_serial,1) AS first_serial,CURDATE() AS manufacturing_day
  FROM v_qc_daily_job j LEFT JOIN qc_sheets s ON s.id=j.last_sheet LEFT JOIN qc_day_settings h ON h.sheet_id=s.id
  WHERE j.status<>'COMPLETED' OR EXISTS(SELECT 1 FROM v_qc_batches b WHERE b.wo_id=j.work_order_id AND b.available=1)
  ORDER BY j.status='ACTIVE' DESC,j.workstation_code;
END $$

DROP PROCEDURE IF EXISTS sp_qc_daily_open $$
CREATE PROCEDURE sp_qc_daily_open(IN p_actor CHAR(36),IN p_job CHAR(36),IN p_m VARCHAR(20),IN p_length DECIMAL(16,3),
 IN p_colour VARCHAR(40),IN p_first INT,IN p_supervisor VARCHAR(100),IN p_extras JSON,OUT p_id CHAR(36))
BEGIN
  DECLARE v_lock CHAR(36); DECLARE v_next INT; DECLARE v_no VARCHAR(60);
  DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
  CALL sp_require_permission(p_actor,'QC','create');
  SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
  START TRANSACTION;
    SELECT w.id INTO v_lock FROM work_orders w JOIN job_cards j ON j.work_order_id=w.id
      WHERE j.id=p_job AND NULLIF(w.fg_batch_number,'') IS NOT NULL FOR UPDATE;
    IF v_lock IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This job has no batch yet. Record output first.'; END IF;
    SELECT today_sheet,next_serial INTO p_id,v_next FROM v_qc_daily_job WHERE job_card_id=p_job;
    IF p_id IS NULL THEN
      IF COALESCE(p_length,0)<=0 OR COALESCE(TRIM(p_supervisor),'')='' OR COALESCE(p_first,0) NOT BETWEEN 1 AND 999999 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Enter the metres per serial, starting number and supervisor name.';
      END IF;
      IF p_first<COALESCE(v_next,1) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This serial has already been used on this job.'; END IF;
      CALL sp_next_doc_no('QS',v_no);
      SET p_id=UUID();
      INSERT INTO qc_sheets (id,sheet_number,job_card_id,item_id,die_id,workstation_id,batch_number,colour,
        dtd,m_no,mfg_date,metres,x1,x2,x3,created_by_id)
        SELECT p_id,v_no,j.id,w.fg_item_id,j.die_id,j.workstation_id,d.batch_number,COALESCE(NULLIF(TRIM(d.colour),''),NULLIF(TRIM(p_colour),'')),
          d.dtd,COALESCE(NULLIF(TRIM(p_m),''),LEFT(d.workstation_code,20)),CURDATE(),p_length,
          p_extras->>'$[0]',p_extras->>'$[1]',p_extras->>'$[2]',p_actor
        FROM job_cards j JOIN work_orders w ON w.id=j.work_order_id JOIN v_qc_daily_job d ON d.job_card_id=j.id WHERE j.id=p_job;
      INSERT INTO qc_day_settings VALUES(p_id,p_first,TRIM(p_supervisor));
      CALL sp_audit(p_actor,'QC_SHEET_OPENED',NULL,JSON_OBJECT('sheetId',p_id,'job',p_job));
    END IF;
  COMMIT;
END $$
DELIMITER ;
