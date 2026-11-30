CREATE TABLE IF NOT EXISTS `#__orboni_joomshopping` (
  `order_id` int unsigned NOT NULL,
  `data` mediumtext NOT NULL,
  `open` tinyint NOT NULL DEFAULT 0,
  `expires_at` int unsigned NOT NULL DEFAULT 0,
  `checked_at` int unsigned NOT NULL DEFAULT 0,
  `cancel_at` int unsigned NOT NULL DEFAULT 0,
  `created_at` int unsigned NOT NULL DEFAULT 0,
  `settled_at` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`order_id`),
  KEY `idx_open` (`open`, `checked_at`),
  KEY `idx_cancel` (`cancel_at`),
  KEY `idx_settled` (`settled_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
