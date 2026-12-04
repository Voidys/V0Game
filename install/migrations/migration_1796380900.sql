-- LYRA, the adjutant: the player's message categories (bit flags, default 2559 = balanced), minutes between chatter remarks and her memory (JSON).
ALTER TABLE `%PREFIX%users_settings`
  ADD COLUMN `lyra_categories` int unsigned NOT NULL DEFAULT 2559,
  ADD COLUMN `lyra_gap` tinyint unsigned NOT NULL DEFAULT 10,
  ADD COLUMN `lyra_state` text NULL;
