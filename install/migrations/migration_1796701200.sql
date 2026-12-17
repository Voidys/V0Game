-- technical account sitting: one account lets another account play one of its players for a limited time (restricted, every action logged); settings sitting_max_hours / sitting_cooldown_hours are universe config keys (no column needed)
CREATE TABLE IF NOT EXISTS `%PREFIX%sittings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `player_id` int(10) unsigned NOT NULL,
  `owner_account` int(10) unsigned NOT NULL,
  `sitter_account` int(10) unsigned NOT NULL,
  `starts` int(10) unsigned NOT NULL,
  `ends` int(10) unsigned NOT NULL,
  `created` int(10) unsigned NOT NULL,
  `revoked_at` int(10) unsigned NULL DEFAULT NULL,
  `cooldown_until` int(10) unsigned NOT NULL DEFAULT 0,
  `note` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `player` (`player_id`, `starts`),
  KEY `sitter` (`sitter_account`, `ends`),
  KEY `owner` (`owner_account`, `ends`),
  KEY `universe_ends` (`universe`, `ends`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `%PREFIX%sitting_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sitting_id` int(10) unsigned NOT NULL,
  `time` int(10) unsigned NOT NULL,
  `action` varchar(64) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sitting` (`sitting_id`, `time`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
