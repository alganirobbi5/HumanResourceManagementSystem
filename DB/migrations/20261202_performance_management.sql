-- Migrasi idempotent: tabel pengajuan performance dan komentarnya.
DROP PROCEDURE IF EXISTS hris_create_performance_management;
DELIMITER $$
CREATE PROCEDURE hris_create_performance_management()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'performance_submissions') THEN
    CREATE TABLE `performance_submissions` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `company_id` INT NOT NULL,
      `employee_id` INT NOT NULL,
      `atasan_tujuan_id` INT NOT NULL,
      `periode` VARCHAR(50) NOT NULL,
      `judul` VARCHAR(255) NOT NULL,
      `deskripsi` TEXT NULL DEFAULT NULL,
      `status` VARCHAR(30) NOT NULL DEFAULT 'submitted',
      `reviewer_notes` TEXT NULL DEFAULT NULL,
      `file_path` VARCHAR(500) NULL DEFAULT NULL,
      `file_name` VARCHAR(255) NULL DEFAULT NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_performance_submissions_company_employee` (`company_id`, `employee_id`),
      KEY `idx_performance_submissions_status` (`status`),
      KEY `idx_performance_submissions_atasan` (`atasan_tujuan_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'performance_comments') THEN
    CREATE TABLE `performance_comments` (
      `id` INT NOT NULL AUTO_INCREMENT,
      `submission_id` INT NOT NULL,
      `user_id` INT NOT NULL,
      `komentar` TEXT NOT NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_performance_comments_submission` (`submission_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;
END$$
DELIMITER ;
CALL hris_create_performance_management();
DROP PROCEDURE IF EXISTS hris_create_performance_management;
