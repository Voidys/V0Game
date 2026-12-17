-- data retention: the page-log flag remembers when it was switched on, so it can expire automatically
ALTER TABLE `%PREFIX%users` ADD COLUMN `analytics_since` int(11) unsigned NOT NULL DEFAULT 0 AFTER `enable_analytics`;
UPDATE `%PREFIX%users` SET `analytics_since` = UNIX_TIMESTAMP() WHERE `enable_analytics` = 1;
