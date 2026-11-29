-- bots answer chat mentions: pointer to the newest chat message seen and time of the bot's last chat line
ALTER TABLE `%PREFIX%bot_players` ADD COLUMN `last_chat_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `last_threat_check`;
ALTER TABLE `%PREFIX%bot_players` ADD COLUMN `last_chat_at` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `last_chat_id`;
