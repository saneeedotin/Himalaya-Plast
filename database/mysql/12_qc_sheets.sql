-- =============================================================================
-- HPOS Factory OS  |  12_qc_sheets.sql  -  the production QC sheet: one sheet per batch run on a job card,
-- a reading every half hour or so (pin, width, leg, weight, fitting), flagged when outside the product's
-- tolerance, signed by whoever entered it. Readings are never edited or deleted; a wrong one is voided.
-- Needs 01-11 (and items.colour: see upgrades/2026-11-qc-sheets.sql for databases loaded before it).
-- Reading needs QC:read, opening and adding readings QC:create, voiding and closing QC:update.
-- =============================================================================
USE hpos;

-- per-product tolerance for each measured size; either limit may be left empty
CREATE TABLE IF NOT EXISTS qc_specs (
  item_id    CHAR(36)      NOT NULL,
  parameter  VARCHAR(10)   NOT NULL,    -- PIN, WIDTH, LEG, WEIGHT
  target     DECIMAL(10,3) NULL,
  min_value  DECIMAL(10,3) NULL,
  max_value  DECIMAL(10,3) NULL,
  PRIMARY KEY (item_id, parameter),
  CONSTRAINT fk_qs_item FOREIGN KEY (item_id) REFERENCES items(id) ON DELETE CASCADE,
  CONSTRAINT ck_qs_param CHECK (parameter IN ('PIN','WIDTH','LEG','WEIGHT')),
  CONSTRAINT ck_qs_range CHECK (min_value IS NULL OR max_value IS NULL OR min_value <= max_value)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qc_sheets (
  id             CHAR(36)      NOT NULL DEFAULT (UUID()),
  sheet_number   VARCHAR(40)   NOT NULL,
  job_card_id    CHAR(36)      NULL,
  item_id        CHAR(36)      NOT NULL,
  die_id         CHAR(36)      NULL,
  batch_number   VARCHAR(80)   NOT NULL,
  colour         VARCHAR(40)   NULL,
  dtd            DATE          NULL,
  m_no           VARCHAR(20)   NULL,
  mfg_date       DATE          NOT NULL,
  metres         DECIMAL(16,3) NOT NULL DEFAULT 0,
  status         VARCHAR(10)   NOT NULL DEFAULT 'OPEN',
  created_by_id  CHAR(36)      NULL,
  created_at     DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  closed_by_id   CHAR(36)      NULL,
  closed_at      DATETIME(3)   NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_qsh_number (sheet_number),
  KEY ix_qsh_batch (batch_number),
  KEY ix_qsh_status (status),
  CONSTRAINT fk_qsh_jc   FOREIGN KEY (job_card_id)   REFERENCES job_cards(id) ON DELETE SET NULL,
  CONSTRAINT fk_qsh_item FOREIGN KEY (item_id)       REFERENCES items(id),
  CONSTRAINT fk_qsh_die  FOREIGN KEY (die_id)        REFERENCES dies(id)      ON DELETE SET NULL,
  CONSTRAINT fk_qsh_cby  FOREIGN KEY (created_by_id) REFERENCES users(id)     ON DELETE SET NULL,
  CONSTRAINT fk_qsh_clby FOREIGN KEY (closed_by_id)  REFERENCES users(id)     ON DELETE SET NULL,
  CONSTRAINT ck_qsh_status CHECK (status IN ('OPEN','CLOSED')),
  CONSTRAINT ck_qsh_metres CHECK (metres >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qc_sheet_rows (
  id              CHAR(36)      NOT NULL DEFAULT (UUID()),
  sheet_id        CHAR(36)      NOT NULL,
  sr_no           INT           NOT NULL,
  pin             DECIMAL(10,3) NULL,
  width           DECIMAL(10,3) NULL,
  leg             DECIMAL(10,3) NULL,
  weight          DECIMAL(10,3) NULL,
  measured_at     DATETIME      NOT NULL,
  fitting         VARCHAR(10)   NULL,
  out_of_range    TINYINT(1)    NOT NULL DEFAULT 0,
  out_params      VARCHAR(60)   NULL,      -- e.g. PIN,WEIGHT
  authorised_by_id CHAR(36)     NULL,
  authorised_name VARCHAR(190)  NOT NULL,
  is_void         TINYINT(1)    NOT NULL DEFAULT 0,
  void_reason     VARCHAR(200)  NULL,
  voided_by_id    CHAR(36)      NULL,
  voided_at       DATETIME(3)   NULL,
  created_at      DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (id),
  UNIQUE KEY uq_qsr_sheet_sr (sheet_id, sr_no),
  CONSTRAINT fk_qsr_sheet FOREIGN KEY (sheet_id)         REFERENCES qc_sheets(id),
  CONSTRAINT fk_qsr_by    FOREIGN KEY (authorised_by_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_qsr_fitting CHECK (fitting IS NULL OR fitting IN ('OK','NOT_OK')),
  CONSTRAINT ck_qsr_nonneg CHECK ((pin IS NULL OR pin >= 0) AND (width IS NULL OR width >= 0) AND (leg IS NULL OR leg >= 0) AND (weight IS NULL OR weight >= 0)),
  CONSTRAINT ck_qsr_any CHECK (pin IS NOT NULL OR width IS NOT NULL OR leg IS NOT NULL OR weight IS NOT NULL OR fitting IS NOT NULL)
) ENGINE=InnoDB;

DELIMITER $$

-- readings are a record: never deleted, and the only change allowed is voiding one (with a reason)
DROP TRIGGER IF EXISTS trg_qcsr_no_delete $$
CREATE TRIGGER trg_qcsr_no_delete BEFORE DELETE ON qc_sheet_rows FOR EACH ROW
BEGIN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QC readings cannot be deleted. Void the reading instead';
END $$

DROP TRIGGER IF EXISTS trg_qcsr_guard $$
CREATE TRIGGER trg_qcsr_guard BEFORE UPDATE ON qc_sheet_rows FOR EACH ROW
BEGIN
  IF NOT (OLD.is_void = 0 AND NEW.is_void = 1
          AND NEW.sheet_id <=> OLD.sheet_id AND NEW.sr_no <=> OLD.sr_no AND NEW.pin <=> OLD.pin AND NEW.width <=> OLD.width
          AND NEW.leg <=> OLD.leg AND NEW.weight <=> OLD.weight AND NEW.measured_at <=> OLD.measured_at AND NEW.fitting <=> OLD.fitting
          AND NEW.out_of_range <=> OLD.out_of_range AND NEW.authorised_name <=> OLD.authorised_name) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QC readings cannot be changed. Void the reading and enter it again';
  END IF;
END $$

-- a reading outside the product's tolerance tells QC and Production straight away
DROP TRIGGER IF EXISTS trg_qcsr_notify $$
CREATE TRIGGER trg_qcsr_notify AFTER INSERT ON qc_sheet_rows FOR EACH ROW
BEGIN
  DECLARE v_no VARCHAR(40); DECLARE v_batch VARCHAR(80);
  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
  IF NEW.out_of_range = 1 THEN
    SELECT sheet_number, batch_number INTO v_no, v_batch FROM qc_sheets WHERE id = NEW.sheet_id;
    CALL sp_notify_event('QC', NEW.sheet_id, 'ACTION_REQUIRED', CONCAT('QC reading out of range: batch ', v_batch),
      CONCAT('Sheet ', v_no, ', L-', LPAD(NEW.sr_no, 2, '0'), ': ', REPLACE(NEW.out_params, '_', ' '), ' outside the limit.'),
      CONCAT('/quality/sheets/', NEW.sheet_id), 'QC,Production');
  END IF;
END $$

-- Sheet fields, reading procedures and specification rules are defined in 19_qc_custom_fields.sql.
DROP PROCEDURE IF EXISTS sp_qc_job_card_pick $$
CREATE PROCEDURE sp_qc_job_card_pick(IN p_actor CHAR(36))
BEGIN
  CALL sp_require_permission(p_actor, 'QC', 'read');
  SELECT jc.id AS job_card_id, jc.status, wo.work_order_number, wo.fg_batch_number AS batch_number, wo.planned_qty,
         i.id AS item_id, i.code AS item_code, i.name AS item_name, i.colour, d.code AS die_code, ws.code AS workstation_code
    FROM job_cards jc
    JOIN work_orders wo ON wo.id = jc.work_order_id
    JOIN items i ON i.id = wo.fg_item_id
    JOIN workstations ws ON ws.id = jc.workstation_id
    LEFT JOIN dies d ON d.id = jc.die_id
   WHERE jc.status IN ('QUEUED', 'ACTIVE') OR (jc.status = 'COMPLETED' AND jc.completed_at >= NOW() - INTERVAL 3 DAY)
   ORDER BY FIELD(jc.status, 'ACTIVE', 'QUEUED', 'COMPLETED'), ws.code;
END $$

DROP PROCEDURE IF EXISTS sp_qc_sheet_void_row $$
CREATE PROCEDURE sp_qc_sheet_void_row(IN p_actor CHAR(36), IN p_row_id CHAR(36), IN p_reason VARCHAR(200))
BEGIN
  DECLARE v_sheet CHAR(36); DECLARE v_void TINYINT; DECLARE v_status VARCHAR(10);
  CALL sp_require_permission(p_actor, 'QC', 'update');
  IF NULLIF(TRIM(p_reason), '') IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Say why this reading is being voided'; END IF;
  SELECT r.sheet_id, r.is_void, s.status INTO v_sheet, v_void, v_status FROM qc_sheet_rows r JOIN qc_sheets s ON s.id = r.sheet_id WHERE r.id = p_row_id;
  IF v_sheet IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reading not found'; END IF;
  IF v_void = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This reading is already void'; END IF;
  IF v_status <> 'OPEN' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This sheet is closed, so its readings cannot be voided'; END IF;
  UPDATE qc_sheet_rows SET is_void = 1, void_reason = LEFT(TRIM(p_reason), 200), voided_by_id = p_actor, voided_at = NOW(3) WHERE id = p_row_id;
  CALL sp_audit(p_actor, 'QC_READING_VOIDED', NULL, JSON_OBJECT('rowId', p_row_id, 'sheetId', v_sheet));
END $$

DROP PROCEDURE IF EXISTS sp_qc_sheet_close $$
CREATE PROCEDURE sp_qc_sheet_close(IN p_actor CHAR(36), IN p_sheet_id CHAR(36))
BEGIN
  DECLARE v_status VARCHAR(10); DECLARE v_rows INT;
  CALL sp_require_permission(p_actor, 'QC', 'update');
  SELECT status INTO v_status FROM qc_sheets WHERE id = p_sheet_id;
  IF v_status IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sheet not found'; END IF;
  IF v_status <> 'OPEN' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This sheet is already closed'; END IF;
  SELECT COUNT(*) INTO v_rows FROM qc_sheet_rows WHERE sheet_id = p_sheet_id AND is_void = 0;
  IF v_rows = 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A sheet with no readings cannot be closed'; END IF;
  UPDATE qc_sheets SET status = 'CLOSED', closed_by_id = p_actor, closed_at = NOW(3) WHERE id = p_sheet_id;
  CALL sp_audit(p_actor, 'QC_SHEET_CLOSED', NULL, JSON_OBJECT('sheetId', p_sheet_id));
END $$

DELIMITER ;
