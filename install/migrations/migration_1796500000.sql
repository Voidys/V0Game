CREATE TABLE IF NOT EXISTS `%PREFIX%eng_season_daily_rank` (
  `season_id` int(11) unsigned NOT NULL,
  `user_id` int(11) unsigned NOT NULL,
  `category` varchar(16) NOT NULL,
  `day` int(11) unsigned NOT NULL,
  `standing_rank` int(11) unsigned NOT NULL DEFAULT 0,
  `standing_score` double NOT NULL DEFAULT 0,
  PRIMARY KEY (`season_id`, `user_id`, `category`, `day`),
  KEY `season_category_day` (`season_id`, `category`, `day`, `standing_rank`),
  KEY `user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
