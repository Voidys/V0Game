ALTER TABLE `%PREFIX%users_settings`
  ADD COLUMN `notify_pm` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `notify_circular` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `notify_acs_invite` tinyint(1) NOT NULL DEFAULT 0;
