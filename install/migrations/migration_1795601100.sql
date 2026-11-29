-- Per-player display of rapid fire on the information page (0 number, 1 percent, 2 number (percent), 3 percent (number)).
ALTER TABLE `%PREFIX%users_settings`
  ADD COLUMN `rapidfireDisplay` tinyint(1) unsigned NOT NULL DEFAULT 1 AFTER `spyReportsCollapsed`;
