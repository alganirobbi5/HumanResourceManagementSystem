-- Migrasi idempotent: tabel slip gaji karyawan.
DROP PROCEDURE IF EXISTS hris_create_pay_slips;
DELIMITER $$
CREATE PROCEDURE hris_create_pay_slips()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'pay_slips') THEN
    CREATE TABLE `pay_slips` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `company_id` INT NOT NULL,
      `employee_id` INT NOT NULL,
      `judul` VARCHAR(255) NOT NULL,
      `bulan` TINYINT NOT NULL,
      `tahun` SMALLINT NOT NULL,
      `catatan` TEXT NULL,
      `file_path` VARCHAR(500) NULL,
      `file_name` VARCHAR(255) NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_pay_slips_company_employee` (`company_id`, `employee_id`),
      KEY `idx_pay_slips_tahun_bulan` (`tahun`, `bulan`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;
END$$
DELIMITER ;
CALL hris_create_pay_slips();
DROP PROCEDURE IF EXISTS hris_create_pay_slips;
