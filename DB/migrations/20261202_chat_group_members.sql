-- Migrasi idempotent: dukungan grup chat dan anggota grup.
DROP PROCEDURE IF EXISTS hris_ensure_chat_groups;
DELIMITER $$
CREATE PROCEDURE hris_ensure_chat_groups()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name = 'chat_room_members') THEN
    CREATE TABLE `chat_room_members` (
      `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
      `room_id` INT NOT NULL,
      `user_id` INT NOT NULL,
      `role` VARCHAR(30) NULL DEFAULT 'member',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY `uq_chat_room_member` (`room_id`, `user_id`),
      KEY `idx_chat_room_member_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  END IF;
END$$
DELIMITER ;
CALL hris_ensure_chat_groups();
DROP PROCEDURE IF EXISTS hris_ensure_chat_groups;
