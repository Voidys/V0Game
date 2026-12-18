<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Bots;

use App\Game\Bots\Llm\LlmClient;
use App\Game\Bots\Llm\LlmException;
use App\Game\Bots\Llm\LlmUrlGuard;
use App\Game\Core\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Pins the request shape and error mapping of LlmClient (no network: MockHttpClient). The provider quirks are
 * the point: openai needs max_completion_tokens, claude uses /messages with x-api-key, every request carries a
 * User-Agent, and errors must carry the HTTP status and provider message but never the API key.
 */
final class LlmClientTest extends TestCase
{
    private const KEY = 'sk-secret-key-123';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    /** @param list<MockResponse>|MockResponse $responses */
    private function client(string $provider, array|MockResponse $responses, string $base = '', string $key = self::KEY, ?\Closure $resolver = null, int $timeout = 10): LlmClient
    {
        $queue = new \ArrayIterator(\is_array($responses) ? $responses : [$responses]);
        $recording = new MockHttpClient(function (string $method, string $url, array $options) use ($queue): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $response = $queue->current();
            $queue->next();

            return $response;
        });

        return new LlmClient($this->createStub(Database::class), $recording, $provider, $key, 'model-x', $base, 'https://game.test/', new LlmUrlGuard($resolver ?? static fn(string $host): array => ['93.184.216.34']), $timeout);
    }

    /** @return array<string, string> lower-cased header name => value of the last request */
    private function headers(): array
    {
        $out = [];
        foreach ($this->requests[array_key_last($this->requests)]['options']['headers'] as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $out[strtolower($name)] = $value;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return json_decode($this->requests[array_key_last($this->requests)]['options']['body'], true);
    }

    public function testOpenAiUsesMaxCompletionTokens(): void
    {
        $client = $this->client('openai', new MockResponse(json_encode(['choices' => [['message' => ['content' => ' hi ']]]])));

        self::assertSame('hi', $client->complete('sys', 'prompt', 77));
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.openai.com/v1/chat/completions', $this->requests[0]['url']);
        self::assertSame(77, $this->body()['max_completion_tokens']);
        self::assertArrayNotHasKey('max_tokens', $this->body());
        self::assertSame('Bearer ' . self::KEY, $this->headers()['authorization']);
        self::assertSame(
            [['role' => 'system', 'content' => 'sys'], ['role' => 'user', 'content' => 'prompt']],
            $this->body()['messages'],
        );
    }

    public function testClaudeRequestShapeAndResponse(): void
    {
        $client = $this->client('claude', new MockResponse(json_encode(['content' => [[
            'type' => 'text',
            'text' => 'a',
        ], [
            'type' => 'text',
            'text' => 'b',
        ]]])));

        self::assertSame('ab', $client->complete('sys', 'prompt', 50));
        self::assertSame('https://api.anthropic.com/v1/messages', $this->requests[0]['url']);
        self::assertSame(self::KEY, $this->headers()['x-api-key']);
        self::assertSame('2023-06-01', $this->headers()['anthropic-version']);
        self::assertArrayNotHasKey('authorization', $this->headers());
        self::assertSame(50, $this->body()['max_tokens']);
        self::assertSame('sys', $this->body()['system']);
        self::assertSame([['role' => 'user', 'content' => 'prompt']], $this->body()['messages']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function compatibleProviders(): iterable
    {
        yield 'groq' => ['groq', 'https://api.groq.com/openai/v1/chat/completions'];
        yield 'gemini' => ['gemini', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'];
        yield 'mistral' => ['mistral', 'https://api.mistral.ai/v1/chat/completions'];
        yield 'deepseek' => ['deepseek', 'https://api.deepseek.com/chat/completions'];
    }

    #[DataProvider('compatibleProviders')]
    public function testCompatibleProvidersUseMaxTokensAndUserAgent(string $provider, string $url): void
    {
        $client = $this->client($provider, new MockResponse(json_encode(['choices' => [['message' => ['content' => 'ok']]]])));

        self::assertSame('ok', $client->complete('s', 'p', 10));
        self::assertSame($url, $this->requests[0]['url']);
        self::assertSame('Bearer ' . self::KEY, $this->headers()['authorization']);
        self::assertSame('V0Game-bots/1.0', $this->headers()['user-agent']);
        self::assertSame(10, $this->body()['max_tokens']);
        self::assertArrayNotHasKey('max_completion_tokens', $this->body());
    }

    public function testCloudflareUsesTheAccountIdFromTheBaseUrl(): void
    {
        $client = $this->client('cloudflare', new MockResponse(json_encode(['choices' => [['message' => ['content' => 'ok']]]])), 'https://api.cloudflare.com/client/v4/accounts/abc123/ai/v1');

        self::assertSame('ok', $client->complete('s', 'p', 10));
        self::assertSame('https://api.cloudflare.com/client/v4/accounts/abc123/ai/v1/chat/completions', $this->requests[0]['url']);
        self::assertSame(10, $this->body()['max_tokens']);
    }

    public function testCloudflarePlaceholderIsNotConfigured(): void
    {
        $client = $this->client('cloudflare', new MockResponse('{}'));

        try {
            $client->complete('s', 'p');
            self::fail('LlmException expected');
        } catch (LlmException $e) {
            self::assertSame('Enter your Cloudflare account ID in the base URL.', $e->getMessage());
            self::assertSame([], $this->requests);
        }
    }

    private static function ok(): MockResponse
    {
        return new MockResponse('{"choices":[{"message":{"content":"hi"}}]}');
    }

    public function testOllamaNeedsNoKeyAndSendsNoAuthorization(): void
    {
        $client = $this->client('ollama', self::ok(), '', '', static fn(string $host): array => ['127.0.0.1']);

        self::assertSame('hi', $client->complete('s', 'p'));
        self::assertSame('http://localhost:11434/v1/chat/completions', $this->requests[0]['url']);
        self::assertArrayNotHasKey('authorization', $this->headers());
        self::assertSame(400, $this->body()['max_tokens']);
    }

    public function testOllamaSendsTheKeyWhenOneIsSet(): void
    {
        $this->client('ollama', self::ok(), 'http://192.168.1.20:11434/v1', 'tok', static fn(string $host): array => ['192.168.1.20'])->complete('s', 'p');

        self::assertSame('Bearer tok', $this->headers()['authorization']);
    }

    public function testOtherProvidersStillNeedAKeyAndPublicHosts(): void
    {
        foreach ([['openai', '', 'No API key set.'], ['openai', 'k', 'The base URL points to a private or reserved address.']] as [$provider, $key, $message]) {
            $client = $this->client($provider, self::ok(), 'http://localhost:11434/v1', $key, static fn(string $host): array => ['127.0.0.1']);
            try {
                $client->complete('s', 'p');
                self::fail('LlmException expected');
            } catch (LlmException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
        self::assertSame([], $this->requests);
    }

    public function testOllamaRefusesMetadataAddress(): void
    {
        $client = $this->client('ollama', self::ok(), 'http://169.254.169.254/v1', '', static fn(string $host): array => ['169.254.169.254']);

        $this->expectException(LlmException::class);
        $client->complete('s', 'p');
    }

    public function testTimeoutComesFromTheProvider(): void
    {
        $this->client('ollama', self::ok(), '', '', static fn(string $host): array => ['127.0.0.1'], 60)->complete('s', 'p');
        self::assertSame(60.0, (float) $this->requests[0]['options']['max_duration']);
        self::assertSame(8.0, (float) $this->requests[0]['options']['timeout']);

        $this->client('openai', self::ok(), '', self::KEY, null, 5)->complete('s', 'p');
        self::assertSame(5.0, (float) $this->requests[1]['options']['max_duration']);
        self::assertSame(5.0, (float) $this->requests[1]['options']['timeout']);

        $this->client('openai', self::ok())->complete('s', 'p');
        self::assertSame(10.0, (float) $this->requests[2]['options']['max_duration']);
    }

    public function testProviderListAndDefaultUrls(): void
    {
        self::assertSame(['openai', 'claude', 'deepseek', 'openrouter', 'groq', 'gemini', 'mistral', 'cloudflare', 'ollama'], array_keys(LlmClient::DEFAULT_BASE_URLS));
        self::assertSame(array_keys(LlmClient::DEFAULT_BASE_URLS), array_keys(\App\Game\Bots\Llm\LlmClientFactory::MODEL_HINTS));
        self::assertSame('', LlmClient::defaultBaseUrl('opencode_go'));
        self::assertSame('http://localhost:11434/v1', LlmClient::defaultBaseUrl('ollama'));
        self::assertSame('https://api.mistral.ai/v1', LlmClient::defaultBaseUrl('mistral'));
        self::assertStringContainsString('{account_id}', LlmClient::defaultBaseUrl('cloudflare'));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function errorBodies(): iterable
    {
        yield 'openai style' => ['{"error":{"message":"bad key ' . self::KEY . '"}}', 401, 'HTTP 401: bad key ***'];
        yield 'gemini array' => ['[{"error":{"code":400,"message":"API key not valid"}}]', 400, 'HTTP 400: API key not valid'];
        yield 'mistral detail' => ['{"detail":"Payment required ' . self::KEY . '"}', 402, 'HTTP 402: Payment required ***'];
        yield 'cloudflare errors' => ['{"success":false,"errors":[{"code":10000,"message":"Authentication error"}]}', 403, 'HTTP 403: Authentication error'];
    }

    #[DataProvider('errorBodies')]
    public function testErrorMessageFormats(string $body, int $status, string $expected): void
    {
        $client = $this->client('openai', new MockResponse($body, ['http_code' => $status]));

        try {
            $client->complete('s', 'p');
            self::fail('LlmException expected');
        } catch (LlmException $e) {
            self::assertSame($expected, $e->getMessage());
        }
    }

    public function testOpenRouterSendsRefererAndCustomBaseUrlIsTrimmed(): void
    {
        $client = $this->client('openrouter', new MockResponse(json_encode(['choices' => [['message' => ['content' => 'ok']]]])), 'https://proxy.test/v9/');

        $client->complete('s', 'p');
        self::assertSame('https://proxy.test/v9/chat/completions', $this->requests[0]['url']);
        self::assertSame('https://game.test/', $this->headers()['http-referer']);
        self::assertSame('V0Game-bots/1.0', $this->headers()['user-agent']);
    }

    public function testHttpErrorShowsStatusAndProviderMessage(): void
    {
        $client = $this->client('openai', new MockResponse(
            json_encode(['error' => ['message' => 'Incorrect API key provided: ' . self::KEY]]),
            ['http_code' => 401],
        ));

        try {
            $client->complete('s', 'p');
            self::fail('LlmException expected');
        } catch (LlmException $e) {
            self::assertSame('HTTP 401: Incorrect API key provided: ***', $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testHttpErrorWithHtmlBodyFallsBackToStrippedText(): void
    {
        $client = $this->client('deepseek', new MockResponse('<html><b>Bad gateway</b></html>', ['http_code' => 502]));

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('HTTP 502: Bad gateway');
        $client->complete('s', 'p');
    }

    public function testTransportErrorMasksKey(): void
    {
        $client = $this->client('openai', new MockResponse('', ['error' => 'could not resolve ' . self::KEY]));

        try {
            $client->complete('s', 'p');
            self::fail('LlmException expected');
        } catch (LlmException $e) {
            self::assertStringStartsWith('Request failed: ', $e->getMessage());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testInvalidJsonAndEmptyResponse(): void
    {
        $client = $this->client('openai', [new MockResponse('not json'), new MockResponse(json_encode(['choices' => []]))]);

        try {
            $client->complete('s', 'p');
            self::fail('LlmException expected');
        } catch (LlmException $e) {
            self::assertSame('Invalid JSON response.', $e->getMessage());
        }
        $this->expectExceptionMessage('Empty response.');
        $client->complete('s', 'p');
    }

    public function testConfigurationErrorsDoNotSendRequests(): void
    {
        $noKey = new LlmClient($this->createStub(Database::class), new MockHttpClient(), 'openai', '', 'm', '');
        $badUrl = new LlmClient($this->createStub(Database::class), new MockHttpClient(), 'openai', 'k', 'm', 'ftp://x');

        foreach ([[$noKey, 'No API key set.'], [$badUrl, 'Invalid base URL.']] as [$client, $message]) {
            try {
                $client->complete('s', 'p');
                self::fail('LlmException expected');
            } catch (LlmException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }
}
