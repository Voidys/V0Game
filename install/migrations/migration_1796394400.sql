-- bot LLM providers: OpenCode Go is not allowed for third-party use (removed); Groq, Gemini, Mistral and Cloudflare Workers AI added
DELETE FROM `%PREFIX%bot_llm_providers` WHERE `provider` = 'opencode_go';
INSERT IGNORE INTO `%PREFIX%bot_llm_providers` (`provider`, `api_key`, `model`, `base_url`) VALUES
('groq', '', '', 'https://api.groq.com/openai/v1'),
('gemini', '', '', 'https://generativelanguage.googleapis.com/v1beta/openai'),
('mistral', '', '', 'https://api.mistral.ai/v1'),
('cloudflare', '', '', 'https://api.cloudflare.com/client/v4/accounts/{account_id}/ai/v1');
