-- Like dan komentar pengumuman.
CREATE TABLE IF NOT EXISTS notice_likes (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  notice_id INT NOT NULL,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_notice_likes (notice_id, user_id),
  KEY idx_notice_likes_notice (notice_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notice_comments (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  notice_id INT NOT NULL,
  user_id INT NOT NULL,
  comment TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_notice_comments_notice (notice_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
