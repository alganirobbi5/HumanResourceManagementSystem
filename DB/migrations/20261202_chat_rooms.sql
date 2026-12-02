-- Migrasi idempotent: pastikan tabel room chat tersedia.
DROP PROCEDURE IF EXISTS hris_ensure_chat_tables;
DELIMITER $$
CREATE PROCEDURE hris_ensure_chat_tables()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'chat_rooms') THEN
    CREATE TABLE `chat_rooms` (
      `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
      `company_id` INT NOT NULL,
      `room_type` VARCHAR(40) NOT NULL DEFAULT 'direct',
      `room_name` VARCHAR(120) NULL DEFAULT NULL,
      `user_one_id` INT NULL DEFAULT NULL,
      `user_two_id` INT NULL DEFAULT NULL,
      `created_at` DATETIME NULL DEFAULT NULL,
      `updated_at` DATETIME NULL DEFAULT NULL,
      KEY `idx_chat_rooms_company` (`company_id`),
      KEY `idx_chat_rooms_users` (`user_one_id`, `user_two_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;

  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'chat_messages') THEN
    CREATE TABLE `chat_messages` (
      `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
      `room_id` INT NOT NULL,
      `company_id` INT NOT NULL,
      `sender_user_id` INT NULL DEFAULT NULL,
      `sender_name` VARCHAR(120) NULL DEFAULT NULL,
      `sender_role` VARCHAR(40) NULL DEFAULT NULL,
      `message` TEXT NULL DEFAULT NULL,
      `attachment_name` VARCHAR(255) NULL DEFAULT NULL,
      `attachment_path` VARCHAR(500) NULL DEFAULT NULL,
      `attachment_mime` VARCHAR(120) NULL DEFAULT NULL,
      `created_at` DATETIME NULL DEFAULT NULL,
      KEY `idx_chat_messages_room` (`room_id`),
      KEY `idx_chat_messages_company` (`company_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;
END$$
DELIMITER ;
CALL hris_ensure_chat_tables();
DROP PROCEDURE IF EXISTS hris_ensure_chat_tables;
