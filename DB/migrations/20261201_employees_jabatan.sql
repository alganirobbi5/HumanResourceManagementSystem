-- Migrasi idempotent: tambah kolom jabatan pada tabel employees.
DROP PROCEDURE IF EXISTS hris_add_employees_jabatan;
DELIMITER $$
CREATE PROCEDURE hris_add_employees_jabatan()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'employees' AND column_name = 'jabatan') THEN
    ALTER TABLE `employees` ADD COLUMN `jabatan` VARCHAR(150) NULL DEFAULT NULL AFTER `last_name`;
  END IF;
END$$
DELIMITER ;
CALL hris_add_employees_jabatan();
DROP PROCEDURE IF EXISTS hris_add_employees_jabatan;
