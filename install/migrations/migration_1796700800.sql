-- fair-play signals: one row per fight (lead attacker vs target owner) with the loss value of each side and the debris, so the abuse review can find crash-fleet / debris pushing and moon-shot patterns; pruned after 60 days by the abuse review cronjob
CREATE TABLE IF NOT EXISTS `%PREFIX%battle_pair_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `universe` tinyint(3) unsigned NOT NULL,
  `report_id` varchar(32) NOT NULL DEFAULT '',
  `time` int(11) NOT NULL,
  `attacker` int(10) unsigned NOT NULL,
  `defender` int(10) unsigned NOT NULL,
  `attacker_lost` double(50,0) unsigned NOT NULL DEFAULT 0,
  `defender_lost` double(50,0) unsigned NOT NULL DEFAULT 0,
  `attacker_ships` bigint(20) unsigned NOT NULL DEFAULT 0,
  `debris_metal` double(50,0) unsigned NOT NULL DEFAULT 0,
  `debris_crystal` double(50,0) unsigned NOT NULL DEFAULT 0,
  `galaxy` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `system` smallint(5) unsigned NOT NULL DEFAULT 0,
  `planet` tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `universe_time` (`universe`, `time`),
  KEY `pair` (`attacker`, `defender`, `time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
