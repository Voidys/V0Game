-- L0RA, the twin of LYRA: renames the adjutant's per-player columns and universe setting from the old name
ALTER TABLE `%PREFIX%users_settings`
  CHANGE COLUMN `lyra_categories` `l0ra_categories` int unsigned NOT NULL DEFAULT 2559,
  CHANGE COLUMN `lyra_gap` `l0ra_gap` tinyint unsigned NOT NULL DEFAULT 10,
  CHANGE COLUMN `lyra_state` `l0ra_state` text NULL;

-- the new key may already exist with its default (seeded by the config loader before the migration ran): keep the old value
DELETE FROM `%PREFIX%config_universe`
 WHERE `key` = 'l0ra_enabled'
   AND `uni` IN (SELECT `uni` FROM (SELECT `uni` FROM `%PREFIX%config_universe` WHERE `key` = 'lyra_enabled') AS old_rows);

UPDATE `%PREFIX%config_universe` SET `key` = 'l0ra_enabled' WHERE `key` = 'lyra_enabled';
