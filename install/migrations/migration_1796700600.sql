-- graduated sanctions: one row per warning, ban or restriction (history is never overwritten), appeal tickets link to a sanction
CREATE TABLE IF NOT EXISTS `%PREFIX%sanctions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `account_id` int(10) unsigned NULL DEFAULT NULL,
  `type` varchar(24) NOT NULL,
  `category` varchar(16) NOT NULL DEFAULT 'other',
  `public_reason` varchar(500) NOT NULL DEFAULT '',
  `internal_note` varchar(1000) NOT NULL DEFAULT '',
  `author` varchar(64) NOT NULL DEFAULT '',
  `created` int(10) unsigned NOT NULL,
  `ends` int(10) unsigned NULL DEFAULT NULL,
  `lifted_at` int(10) unsigned NULL DEFAULT NULL,
  `lifted_by` varchar(64) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_type` (`user_id`, `type`, `ends`),
  KEY `account_id` (`account_id`),
  KEY `universe` (`universe`, `created`)
) ENGINE = InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

ALTER TABLE `%PREFIX%ticket` ADD COLUMN `sanction_id` int(10) unsigned NULL DEFAULT NULL AFTER `assigned_to`, ADD UNIQUE KEY `sanction_id` (`sanction_id`);

INSERT INTO `%PREFIX%sanctions` (`universe`, `user_id`, `type`, `category`, `public_reason`, `author`, `created`, `ends`)
SELECT `universe`, `user_id`, 'ban', 'other', `theme`, `author`, `time`, `longer` FROM `%PREFIX%users_banned`;
