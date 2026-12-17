-- scheduled announcements / maintenance windows (cron task every 5 minutes) and the daily universe health snapshot
CREATE TABLE IF NOT EXISTS `%PREFIX%scheduled_announcements` (
  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
  `universes` varchar(255) NOT NULL DEFAULT '0',
  `type` enum('message','news','maintenance') NOT NULL,
  `start_time` int(11) unsigned NOT NULL,
  `end_time` int(11) unsigned NOT NULL DEFAULT 0,
  `payload` text NOT NULL,
  `created_by` int(11) unsigned NOT NULL DEFAULT 0,
  `created_at` int(11) unsigned NOT NULL DEFAULT 0,
  `status` enum('pending','active','done','cancelled') NOT NULL DEFAULT 'pending',
  `executed_at` int(11) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `status_start` (`status`,`start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `%PREFIX%uni_health_daily` (
  `universe` tinyint(3) unsigned NOT NULL,
  `day` int(11) unsigned NOT NULL,
  `metrics` text NOT NULL,
  PRIMARY KEY (`universe`,`day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `%PREFIX%cronjobs` (`cronjobID`, `name`, `isActive`, `min`, `hours`, `dom`, `month`, `dow`, `class`, `nextTime`, `lock`)
SELECT NULL, 'scheduledannouncements', 1, '*/5', '*', '*', '*', '*', 'ScheduledAnnouncementCronjob', 0, NULL
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `%PREFIX%cronjobs` WHERE `class` = 'ScheduledAnnouncementCronjob');

-- the dashboard health grid counts fleets in flight per universe
ALTER TABLE `%PREFIX%fleets` ADD KEY `universe` (`universe`);
