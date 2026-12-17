ALTER TABLE `%PREFIX%vote_sites`
  MODIFY COLUMN `verification` enum('none','postback','hmac') NOT NULL DEFAULT 'none',
  ADD COLUMN `verify_config` text DEFAULT NULL AFTER `verification`;
