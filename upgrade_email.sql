-- Run this ONLY if you already imported the old schema.sql and want to keep your data.
-- (A fresh import of the new schema.sql already includes these columns.)
USE library_system;
ALTER TABLE borrowers ADD COLUMN email VARCHAR(120) NULL AFTER course;
ALTER TABLE loans     ADD COLUMN last_reminded DATE NULL AFTER returned;
