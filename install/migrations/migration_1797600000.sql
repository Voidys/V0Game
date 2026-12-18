-- board: bookmarked threads, player reports for moderators, and the moderator action log
CREATE TABLE IF NOT EXISTS `%PREFIX%board_saves` (
  `account_id` int unsigned NOT NULL,
  `post_id` int unsigned NOT NULL,
  `created_at` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`account_id`, `post_id`),
  KEY `post` (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%board_reports` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `post_id` int unsigned NOT NULL,
  `target_type` tinyint NOT NULL DEFAULT 1,
  `target_id` int unsigned NOT NULL,
  `reporter_id` int unsigned NOT NULL,
  `reason` varchar(16) NOT NULL DEFAULT 'other',
  `comment` varchar(500) NOT NULL DEFAULT '',
  `status` tinyint NOT NULL DEFAULT 0,
  `created_at` int NOT NULL DEFAULT 0,
  `handled_by` int unsigned NOT NULL DEFAULT 0,
  `handled_at` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `target` (`target_type`, `target_id`),
  KEY `status_created` (`status`, `created_at`),
  KEY `post` (`post_id`),
  KEY `reporter` (`reporter_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%board_mod_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `moderator_id` int unsigned NOT NULL,
  `action` varchar(24) NOT NULL,
  `target_type` tinyint NOT NULL DEFAULT 0,
  `target_id` int unsigned NOT NULL DEFAULT 0,
  `post_id` int unsigned NOT NULL DEFAULT 0,
  `report_id` int unsigned NOT NULL DEFAULT 0,
  `created_at` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `time` (`created_at`),
  KEY `post` (`post_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
