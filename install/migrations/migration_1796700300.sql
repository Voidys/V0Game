ALTER TABLE `%PREFIX%ticket`
  ADD COLUMN `assigned_to` int(10) unsigned NULL DEFAULT NULL AFTER `status`,
  ADD KEY `assigned_to` (`assigned_to`);

ALTER TABLE `%PREFIX%ticket_answer`
  ADD COLUMN `internal` tinyint(1) unsigned NOT NULL DEFAULT 0 AFTER `message`,
  ADD KEY `ticketID` (`ticketID`);

CREATE TABLE IF NOT EXISTS `%PREFIX%ticket_canned` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `lang` varchar(8) NOT NULL DEFAULT '',
  `title` varchar(100) NOT NULL,
  `body` mediumtext NOT NULL,
  PRIMARY KEY (`id`),
  KEY `universe` (`universe`, `lang`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
