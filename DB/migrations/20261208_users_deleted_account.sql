-- Migrasi idempotent: penanda akun login yang dihapus oleh Admin.
-- Akun tidak dihapus permanen agar pengguna yang masih login menerima pesan
-- "Akun tersebut telah dihapus oleh Admin" dan tidak bisa login kembali.
DROP PROCEDURE IF EXISTS hris_users_deleted_account;
DELIMITER $$
CREATE PROCEDURE hris_users_deleted_account()
BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_name = 'users') THEN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'deleted_at') THEN
      ALTER TABLE `users` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'deleted_reason') THEN
      ALTER TABLE `users` ADD COLUMN `deleted_reason` TEXT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                    WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'deleted_by') THEN
      ALTER TABLE `users` ADD COLUMN `deleted_by` INT(11) NULL DEFAULT NULL;
    END IF;
  END IF;
END$$
DELIMITER ;
CALL hris_users_deleted_account();
DROP PROCEDURE IF EXISTS hris_users_deleted_account;
