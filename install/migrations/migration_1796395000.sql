-- bot LLM providers: per-provider timeout in seconds and the self-hosted ollama provider
ALTER TABLE `%PREFIX%bot_llm_providers` ADD COLUMN `timeout` SMALLINT UNSIGNED NOT NULL DEFAULT 10 AFTER `base_url`;
INSERT IGNORE INTO `%PREFIX%bot_llm_providers` (`provider`, `api_key`, `model`, `base_url`, `timeout`) VALUES
('ollama', '', '', 'http://localhost:11434/v1', 60);
