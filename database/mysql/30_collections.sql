-- BookKeeper observations only. No posting to invoices, payments or the GL.
USE hpos;
SET NAMES utf8mb4;
CREATE TABLE IF NOT EXISTS collection_files (
 id CHAR(36) PRIMARY KEY DEFAULT (UUID()), actor CHAR(36) NOT NULL,
 filename VARCHAR(200) NOT NULL, mime VARCHAR(50) NOT NULL, content MEDIUMBLOB NOT NULL,
 digest CHAR(64) NOT NULL UNIQUE, parsed JSON NOT NULL,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(actor) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS collection_history (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id CHAR(36) NOT NULL, invoice_no VARCHAR(100) NOT NULL,
 invoice_date DATE NOT NULL, due_date DATE NOT NULL, total DECIMAL(16,2) NOT NULL,
 received DECIMAL(16,2), received_on DATE, reference_no VARCHAR(120),
 reason VARCHAR(500) NOT NULL, actor CHAR(36) NOT NULL, file_id CHAR(36) UNIQUE,
 voided TINYINT NOT NULL DEFAULT 0, created_at DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3),
 FOREIGN KEY(order_id) REFERENCES sales_orders(id), FOREIGN KEY(actor) REFERENCES users(id),
 FOREIGN KEY(file_id) REFERENCES collection_files(id), KEY(order_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS collection_current (
 entry_id BIGINT UNSIGNED PRIMARY KEY, invoice_no VARCHAR(100) NOT NULL, fiscal_year SMALLINT NOT NULL,
 FOREIGN KEY(entry_id) REFERENCES collection_history(id), UNIQUE(fiscal_year,invoice_no)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW v_collection_orders AS
SELECT o.id,o.order_number,o.customer_name,c.gstin,p.po_number,o.total_amount,
 (SELECT GROUP_CONCAT(n.dn_number) FROM delivery_notes n WHERE n.sales_order_id=o.id AND n.status IN ('DISPATCHED','DELIVERED')) AS notes
FROM sales_orders o JOIN customers c ON c.id=o.customer_id
LEFT JOIN customer_pos p ON p.order_id=o.id
WHERE o.status IN ('DISPATCHED','COMPLETED') OR EXISTS
 (SELECT 1 FROM delivery_notes dn WHERE dn.sales_order_id=o.id AND dn.status IN ('DISPATCHED','DELIVERED'));

CREATE OR REPLACE VIEW v_collection_queue AS
SELECT o.*, h.id AS entry_id,h.invoice_no,h.invoice_date,h.due_date,h.total,h.received,h.received_on,
 h.reference_no,h.total-h.received AS balance,
 CASE WHEN h.id IS NULL THEN 'Missing invoice' WHEN h.received IS NULL THEN 'Unverified'
 WHEN h.received=h.total THEN 'Paid' WHEN h.received=0 THEN 'Unpaid' ELSE 'Part paid' END AS state,
 IF(h.received IS NULL OR h.received<h.total,DATEDIFF(CURDATE(),h.due_date),NULL) AS days_late
FROM v_collection_orders o LEFT JOIN (collection_current x JOIN collection_history h ON h.id=x.entry_id) ON h.order_id=o.id;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_collection_reminders $$
CREATE PROCEDURE sp_collection_reminders(IN a CHAR(36))
BEGIN
 CALL sp_require_permission(a,'Accounts','read');
 SELECT COUNT(CASE WHEN days_late>0 THEN 1 END) AS overdue,
        COUNT(CASE WHEN days_late=0 THEN 1 END) AS today_count,
        COUNT(CASE WHEN entry_id IS NULL THEN 1 END) AS missing_count
 FROM v_collection_queue;
END $$

DROP PROCEDURE IF EXISTS sp_collection_list $$
CREATE PROCEDURE sp_collection_list(IN a CHAR(36),IN ord CHAR(36))
BEGIN
 CALL sp_require_permission(a,'Accounts','read');
 SELECT q.*,EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=a) AS is_owner
 FROM v_collection_queue q WHERE ord IS NULL OR q.id=ord
 ORDER BY (state='Paid'),days_late DESC,order_number,invoice_no;
 IF ord IS NOT NULL THEN
   SELECT h.*,u.name AS author,f.filename FROM collection_history h JOIN users u ON u.id=h.actor
   LEFT JOIN collection_files f ON f.id=h.file_id WHERE h.order_id=ord ORDER BY h.id DESC;
 ELSE
   SELECT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=a) AS is_owner;
   SELECT f.id,f.filename FROM collection_files f LEFT JOIN collection_history h ON h.file_id=f.id
   WHERE f.actor=a AND h.id IS NULL ORDER BY f.created_at DESC;
 END IF;
END $$

DROP PROCEDURE IF EXISTS sp_collection_file $$
CREATE PROCEDURE sp_collection_file(IN a CHAR(36), IN fid CHAR(36))
BEGIN
 CALL sp_require_permission(a,'Accounts','read');
 SELECT f.*,h.order_id FROM collection_files f LEFT JOIN collection_history h ON h.file_id=f.id
 WHERE f.id=fid AND (h.id IS NOT NULL OR f.actor=a);
END $$

DROP PROCEDURE IF EXISTS sp_collection_upload $$
CREATE PROCEDURE sp_collection_upload(IN a CHAR(36), IN fname VARCHAR(200), IN typ VARCHAR(50), IN bytes MEDIUMBLOB, IN doc JSON)
BEGIN
 CALL sp_require_permission(a,'Accounts','update');
 IF NOT EXISTS(SELECT 1 FROM workflow_owner WHERE user_id=a) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Forbidden: only the owner may upload evidence'; END IF;
 IF OCTET_LENGTH(bytes) NOT BETWEEN 1 AND 2097152 OR typ NOT IN ('application/pdf','image/jpeg','image/png','image/webp') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Choose a supported document up to 2 MiB'; END IF;
 INSERT INTO collection_files(actor,filename,mime,content,digest,parsed) VALUES(a,fname,typ,bytes,SHA2(bytes,256),doc)
 ON DUPLICATE KEY UPDATE id=id;
 SELECT f.id,h.order_id FROM collection_files f LEFT JOIN collection_history h ON h.file_id=f.id WHERE f.digest=SHA2(bytes,256);
END $$

DROP PROCEDURE IF EXISTS sp_collection_save $$
CREATE PROCEDURE sp_collection_save(IN a CHAR(36),IN ord CHAR(36),IN prev BIGINT UNSIGNED,IN fid CHAR(36),
 IN inv VARCHAR(100),IN issued DATE,IN due DATE,IN billed DECIMAL(16,2),IN paid DECIMAL(16,2),
 IN paid_on DATE,IN ref VARCHAR(120),IN why VARCHAR(500),IN cancel TINYINT)
BEGIN
 DECLARE locked_id CHAR(36); DECLARE new_id BIGINT UNSIGNED; DECLARE prior BIGINT UNSIGNED;
 DECLARE EXIT HANDLER FOR 1062 BEGIN ROLLBACK; SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Invoice already tracked this financial year or evidence already used. Refresh and review the existing entry.'; END;
 DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;
 CALL sp_require_permission(a,'Accounts','update');
 SET inv=TRIM(inv);
 IF COALESCE(inv,'')='' OR issued IS NULL OR issued>CURDATE() OR due IS NULL OR due<issued OR billed IS NULL OR billed<=0
 OR paid<0 OR paid>billed OR paid_on>CURDATE() OR (paid_on IS NOT NULL AND COALESCE(paid,0)=0)
 OR (paid>0 AND paid_on IS NULL AND COALESCE(TRIM(ref),'')='' AND fid IS NULL)
 OR COALESCE(TRIM(why),'')='' OR cancel NOT IN (0,1) OR (cancel=1 AND prev IS NULL) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check invoice dates, totals and reason. Manual receipts require a date or reference.'; END IF;
 START TRANSACTION;
 SELECT user_id INTO locked_id FROM workflow_owner WHERE user_id=a FOR UPDATE;
 IF locked_id IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Forbidden: only the owner may confirm collections'; END IF;
 IF NOT EXISTS(SELECT 1 FROM v_collection_orders WHERE id=ord) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Select a dispatched order'; END IF;
 IF fid IS NOT NULL AND NOT EXISTS(SELECT 1 FROM collection_files WHERE id=fid AND actor=a) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Evidence unavailable'; END IF;
 IF prev IS NOT NULL THEN
   SELECT x.entry_id INTO prior FROM collection_current x JOIN collection_history h ON h.id=x.entry_id
   WHERE h.order_id=ord AND x.entry_id=prev FOR UPDATE;
   IF prior IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='This entry changed. Refresh before saving.'; END IF;
   DELETE FROM collection_current WHERE entry_id=prev;
 END IF;
 INSERT INTO collection_history(order_id,invoice_no,invoice_date,due_date,total,received,received_on,reference_no,reason,actor,file_id,voided)
 VALUES(ord,inv,issued,due,billed,paid,paid_on,ref,why,a,fid,cancel);
 SET new_id=LAST_INSERT_ID();
 IF cancel=0 THEN
   INSERT INTO collection_current VALUES(new_id,inv,YEAR(issued)-IF(MONTH(issued)<4,1,0));
 END IF;
 INSERT INTO order_events(order_id,actor_id,action,detail,snapshot) VALUES(ord,a,
 IF(cancel,'COLLECTION_VOID','COLLECTION_REVIEW'),'BookKeeper follow-up reviewed',JSON_OBJECT('entry',new_id,'previous',prev));
 COMMIT;
END $$
DELIMITER ;
