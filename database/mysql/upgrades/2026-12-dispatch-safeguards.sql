-- Run on an existing HPOS database before reloading 02, 04, 05 and 07.
-- A NULL applies the legacy check against the last production timestamp.
USE hpos;

ALTER TABLE quality_inspections ADD COLUMN batch_output_qty DECIMAL(16,3) NULL;
