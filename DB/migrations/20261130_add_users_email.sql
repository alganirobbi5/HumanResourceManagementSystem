-- Migrasi idempotent: tambah kolom email pada users bila belum ada, lalu samakan dengan employees.
DROP PROCEDURE IF EXISTS hris_add_users_email;
DELIMITER $$
CREATE PROCEDURE hris_add_users_email()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = 'users') THEN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'email') THEN
      ALTER TABLE `users` ADD COLUMN `email` VARCHAR(255) NULL DEFAULT NULL AFTER `username`;
    END IF;
  END IF;
END$$
DELIMITER ;
CALL hris_add_users_email();
DROP PROCEDURE IF EXISTS hris_add_users_email;

UPDATE `users` u
INNER JOIN `employees` e ON e.id = u.employee_id
SET u.email = e.email
WHERE (u.email IS NULL OR u.email = '') AND e.email IS NOT NULL AND e.email <> '';
