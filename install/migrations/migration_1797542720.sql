CREATE TABLE IF NOT EXISTS `%PREFIX%expedition_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `universe` tinyint(3) unsigned NOT NULL,
  `time` int(10) unsigned NOT NULL,
  `outcome` varchar(16) NOT NULL,
  `metal` double(50,0) unsigned NOT NULL DEFAULT '0',
  `crystal` double(50,0) unsigned NOT NULL DEFAULT '0',
  `deuterium` double(50,0) unsigned NOT NULL DEFAULT '0',
  `ships` int(11) NOT NULL DEFAULT '0',
  `size_class` tinyint(3) unsigned NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `user_time` (`user_id`, `time`),
  KEY `time` (`time`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
