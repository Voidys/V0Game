<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Bots\Llm;

use App\Game\Core\Database;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * One configured LLM provider. Built by LlmClientFactory (not a container service).
 */
class LlmClient
{
    public const USER_AGENT = 'V0Game-bots/1.0';

    public const PROVIDERS = ['openai', 'claude', 'deepseek', 'openrouter', 'groq', 'gemini', 'mistral', 'cloudflare', 'ollama'];

    /** Used when no base URL is stored or entered. */
    public const DEFAULT_BASE_URLS = [
        'openai'     => 'https://api.openai.com/v1',
        'claude'     => 'https://api.anthropic.com/v1',
        'deepseek'   => 'https://api.deepseek.com',
        'openrouter' => 'https://openrouter.ai/api/v1',
        'groq'       => 'https://api.groq.com/openai/v1',
        'gemini'     => 'https://generativelanguage.googleapis.com/v1beta/openai',
        'mistral'    => 'https://api.mistral.ai/v1',
        'cloudflare' => 'https://api.cloudflare.com/client/v4/accounts/{account_id}/ai/v1',
        'ollama'     => 'http://localhost:11434/v1',
    ];

    /** Self-hosted provider: no API key needed, private/LAN addresses allowed. */
    public const SELF_HOSTED = 'ollama';

    public const TIMEOUT_MIN = 5;
    public const TIMEOUT_MAX = 120;
    public const TIMEOUT_DEFAULT = 10;

    /**
     * @param string $referer game URL sent to OpenRouter
     * @param int $timeout total request time in seconds (connect/idle timeout is min(8, $timeout))
     */
    public function __construct(
        private readonly Database            $db,
        private readonly HttpClientInterface $httpClient,
        private readonly string              $provider,
        private readonly string              $apiKey,
        private readonly string              $model,
        private          string              $baseUrl,
        private readonly string              $referer = 'https://v0game.local/',
        private readonly ?LlmUrlGuard        $guard   = null,
        private readonly int                 $timeout = self::TIMEOUT_DEFAULT,
    ) {
        if (trim($this->baseUrl) === '') {
            $this->baseUrl = self::DEFAULT_BASE_URLS[$provider] ?? '';
        }
    }

    /** API base URL used for a provider when none is configured; '' for unknown providers. */
    public static function defaultBaseUrl(string $provider): string
    {
        return self::DEFAULT_BASE_URLS[$provider] ?? '';
    }

    /**
     * Sends one prompt and returns the model's text. POST (JSON) to /messages (claude) or /chat/completions
     * (others); the provider's timeout in total (default 10 s), min(8, timeout) connect/idle, no redirects. openai gets max_completion_tokens, openrouter
     * referer/title headers; every request sends a V0Game User-Agent.
     *
     * @throws LlmException on missing config, transport error, non-2xx status (HTTP code + provider message,
     *                      API key masked) or an empty/invalid response
     */
    public function complete(string $system, string $prompt, int $maxTokens = 400): string
    {
        $this->assertConfigured();

        // public hosts only (ollama: also private/LAN ones); the client is pinned to the checked addresses (no second lookup)
        $target = ($this->guard ?? new LlmUrlGuard())->check($this->baseUrl, $this->provider === self::SELF_HOSTED);

        [$url, $headers, $body] = $this->buildRequest($system, $prompt, $maxTokens);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers'       => $headers,
                'body'          => json_encode($body),
                'timeout'       => (float) min(8, $this->timeout), // connect / idle
                'max_duration'  => (float) $this->timeout,
                'max_redirects' => 0,
                'resolve'       => [$target['host'] => $target['ips'][0]],
            ]);
            $status = $response->getStatusCode();
            $raw = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new LlmException('Request failed: ' . $this->clean($e->getMessage() !== '' ? $e->getMessage() : 'transport error'));
        }

        $json = json_decode((string) $raw, true);

        if ($status < 200 || $status >= 300) {
            throw new LlmException($this->errorMessage($status, $json, (string) $raw));
        }

        if (!is_array($json)) {
            throw new LlmException('Invalid JSON response.');
        }

        $text = trim($this->responseText($json));
        if ($text === '') {
            throw new LlmException('Empty response.');
        }

        return $text;
    }

    /** @throws LlmException when the API key, the model or the base URL is missing or invalid */
    private function assertConfigured(): void
    {
        if ($this->apiKey === '' && $this->provider !== self::SELF_HOSTED) {
            throw new LlmException('No API key set.');
        }
        if ($this->model === '') {
            throw new LlmException('No model set.');
        }
        if (str_contains($this->baseUrl, '{account_id}')) {
            throw new LlmException('Enter your Cloudflare account ID in the base URL.');
        }
        if (!preg_match('~^https?://~i', $this->baseUrl)) {
            throw new LlmException('Invalid base URL.');
        }
    }

    /**
     * The model's text out of the decoded response (claude: content blocks, others: first choice).
     *
     * @param array<string, mixed> $json
     */
    private function responseText(array $json): string
    {
        $text = '';
        if ($this->provider === 'claude') {
            foreach ((array) ($json['content'] ?? []) as $block) {
                if (is_array($block) && isset($block['text'])) {
                    $text .= $block['text'];
                }
            }
        } else {
            $text = (string) ($json['choices'][0]['message']['content'] ?? '');
        }

        return $text;
    }

    /**
     * The provider specific request: URL (/messages for claude, /chat/completions otherwise), headers (API key, version,
     * referer headers) and body (claude: system field and max_tokens; others: system message; openai gets
     * max_completion_tokens as its newer models only accept that).
     *
     * @return array{0: string, 1: array<string, string>, 2: array<string, mixed>} url, headers, body
     */
    private function buildRequest(string $system, string $prompt, int $maxTokens): array
    {
        $base = rtrim($this->baseUrl, '/');
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
            'User-Agent'   => self::USER_AGENT,
        ];

        if ($this->provider === 'claude') {
            $url = $base . '/messages';
            $headers['x-api-key'] = $this->apiKey;
            $headers['anthropic-version'] = '2023-06-01';
            $body = [
                'model'      => $this->model,
                'max_tokens' => $maxTokens,
                'system'     => $system,
                'messages'   => [['role' => 'user', 'content' => $prompt]],
            ];
        } else {
            $url = $base . '/chat/completions';
            if ($this->apiKey !== '') {
                $headers['Authorization'] = 'Bearer ' . $this->apiKey;
            }
            if ($this->provider === 'openrouter') {
                $headers['HTTP-Referer'] = $this->referer;
                $headers['X-Title'] = 'V0Game';
            }
            $body = [
                'model'    => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $prompt],
                ],
            ];
            // OpenAI's newer models only accept max_completion_tokens.
            $body[$this->provider === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = $maxTokens;
        }

        return [$url, $headers, $body];
    }

    /**
     * Error text of a non-2xx answer: the provider's message (error.message, error, message) or the first 150
     * characters of the plain body, with the HTTP status; the API key is masked.
     *
     * @param mixed $json decoded body (null when not JSON)
     */
    private function errorMessage(int $status, mixed $json, string $raw): string
    {
        $msg = is_array($json) ? $this->providerMessage($json) : '';
        if ($msg === '') {
            $msg = mb_substr(trim(strip_tags((string) $raw)), 0, 150);
        }

        return 'HTTP ' . $status . ($msg !== '' ? ': ' . $this->clean($msg) : '');
    }

    /**
     * The message out of a decoded error body: {error: {message}}, {error: "..."}, {message}, {detail} (Mistral),
     * {errors: [{message}]} (Cloudflare) or a list of those (Gemini: [{error: {message}}]). '' when none is found.
     *
     * @param array<mixed> $json
     */
    private function providerMessage(array $json): string
    {
        if (array_is_list($json)) {
            $json = is_array($json[0] ?? null) ? $json[0] : [];
        }
        $err = $json['error'] ?? $json['message'] ?? $json['detail'] ?? null;
        if ($err === null && is_array($json['errors'] ?? null)) {
            $err = $json['errors'][0] ?? null;
        }
        if (is_array($err)) {
            return (string) ($err['message'] ?? json_encode($err));
        }

        return is_scalar($err) ? (string) $err : '';
    }

    /**
     * Connectivity check: asks the model for "pong" and stores the outcome (time, ok flag, message) in the provider's
     * bot_llm_providers row. Never throws; failures are reported in the result (`latency_ms` is the round trip).
     *
     * @return array{ok: bool, message: string, response: string, latency_ms: int}
     */
    public function test(): array
    {
        $start = microtime(true);
        $result = [
            'ok'         => false,
            'message'    => '',
            'response'   => '',
            'latency_ms' => 0,
        ];
        try {
            $result['response'] = $this->complete('You are a connectivity test.', 'Reply with exactly the word: pong', 512);
            $result['ok'] = $result['response'] !== '';
            $result['message'] = 'OK';
        } catch (LlmException $e) {
            $result['message'] = $e->getMessage();
        }
        $result['latency_ms'] = (int) round((microtime(true) - $start) * 1000);

        $this->db->update(
            'UPDATE %%BOT_LLM_PROVIDERS%% SET last_test_at = :t, last_test_ok = :ok, last_test_message = :m WHERE provider = :p;',
            [
                ':t'  => time(),
                ':ok' => $result['ok'] ? 1 : 0,
                ':m'  => mb_substr($result['message'], 0, 255),
                ':p'  => $this->provider,
            ],
        );

        return $result;
    }

    /** Strips the API key and control characters from a message. */
    private function clean(string $msg): string
    {
        if ($this->apiKey !== '') {
            $msg = str_replace($this->apiKey, '***', $msg);
        }
        $msg = preg_replace('/\s+/', ' ', $msg);

        return mb_substr(trim($msg), 0, 240);
    }
}
