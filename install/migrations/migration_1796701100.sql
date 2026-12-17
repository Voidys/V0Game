-- login-time buckets (one row per player and 5-minute slot the player was active in) and daily timing aggregates of state-changing actions; coarse aggregates only, kept 30 days (RetentionPolicy classes activity / timing)
CREATE TABLE IF NOT EXISTS `%PREFIX%activity_buckets` (
  `user_id` int(10) unsigned NOT NULL,
  `universe` tinyint(3) unsigned NOT NULL,
  `bucket` int(10) unsigned NOT NULL,
  PRIMARY KEY (`user_id`, `bucket`),
  KEY `bucket` (`bucket`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `%PREFIX%timing_daily` (
  `user_id` int(10) unsigned NOT NULL,
  `universe` tinyint(3) unsigned NOT NULL,
  `day` int(10) unsigned NOT NULL,
  `n` int(10) unsigned NOT NULL DEFAULT 0,
  `mean_ms` double NOT NULL DEFAULT 0,
  `cv` float NOT NULL DEFAULT 0,
  `fast_share` float NOT NULL DEFAULT 0,
  `streak_min` smallint(5) unsigned NOT NULL DEFAULT 0,
  `m2` double NOT NULL DEFAULT 0,
  `fast` int(10) unsigned NOT NULL DEFAULT 0,
  `last_ms` bigint(20) unsigned NOT NULL DEFAULT 0,
  `streak_from` bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`user_id`, `day`),
  KEY `day` (`day`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
