<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Bots;

use App\Game\Bots\Llm\LlmException;
use App\Game\Bots\Llm\LlmUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The LLM base URL must never reach internal hosts (SSRF): loopback, private, link-local/metadata, reserved, odd schemes. */
final class LlmUrlGuardTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function blockedUrls(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1:8080/v1'];
        yield 'localhost name' => ['http://localhost/v1'];
        yield 'private 10' => ['https://10.1.2.3/v1'];
        yield 'private 192.168' => ['https://192.168.0.5/v1'];
        yield 'private 172.16' => ['https://172.16.9.9/v1'];
        yield 'metadata' => ['http://169.254.169.254/latest/meta-data'];
        yield 'cgnat' => ['http://100.64.0.1/'];
        yield 'ipv6 loopback' => ['http://[::1]/'];
        yield 'ipv6 unique local' => ['http://[fd00::1]/'];
        yield 'ipv6 link local' => ['http://[fe80::1]/'];
        yield 'ipv4-mapped metadata' => ['http://[::ffff:169.254.169.254]/'];
        yield 'hex-mapped metadata' => ['http://[::ffff:a9fe:a9fe]/'];
        yield 'hex-mapped loopback' => ['http://[::ffff:7f00:1]/'];
        yield 'hex-mapped private' => ['http://[::ffff:a00:1]/'];
        yield 'ipv4-compatible loopback' => ['http://[::7f00:1]/'];
        yield 'nat64' => ['http://[64:ff9b::a9fe:a9fe]/'];
        yield 'nat64 local-use' => ['http://[64:ff9b:1::1]/'];
        yield '6to4' => ['http://[2002:a9fe:a9fe::1]/'];
        yield 'teredo' => ['http://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/'];
        yield 'ipv6 documentation' => ['http://[2001:db8::1]/'];
        yield 'ipv6 multicast' => ['http://[ff02::1]/'];
        yield 'ipv6 unspecified' => ['http://[::]/'];
        yield 'benchmark 198.18' => ['http://198.18.0.1/'];
        yield 'benchmark 198.19' => ['http://198.19.255.254/'];
        yield '6to4 relay' => ['http://192.88.99.1/'];
        yield 'ipv4 multicast' => ['http://224.0.0.1/'];
        yield 'ipv4 reserved' => ['http://240.0.0.1/'];
        yield 'broadcast' => ['http://255.255.255.255/'];
        yield 'this network' => ['http://0.0.0.0/'];
        yield 'doc 192.0.2' => ['http://192.0.2.1/'];
        yield 'doc 198.51.100' => ['http://198.51.100.1/'];
        yield 'doc 203.0.113' => ['http://203.0.113.1/'];
        yield 'ietf 192.0.0' => ['http://192.0.0.1/'];
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'ftp scheme' => ['ftp://example.com/'];
        yield 'credentials' => ['https://user:pw@example.com/'];
        yield 'hostname resolving to private' => ['https://internal.example/v1'];
    }

    #[DataProvider('blockedUrls')]
    public function testBlocksInternalTargets(string $url): void
    {
        $guard = new LlmUrlGuard(static fn(string $host): array => $host === 'localhost' ? ['127.0.0.1'] : ['10.0.0.8']);

        $this->expectException(LlmException::class);
        $guard->check($url);
    }

    public function testAllowsPublicHostAndReturnsPinnedAddresses(): void
    {
        $guard = new LlmUrlGuard(static fn(string $host): array => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

        self::assertSame(
            [
                'host' => 'api.example.com',
                'ips'  => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
            ],
            $guard->check('https://API.example.com/v1'),
        );
    }

    public function testOneInternalAnswerBlocksTheHost(): void
    {
        $guard = new LlmUrlGuard(static fn(string $host): array => ['93.184.216.34', '10.0.0.1']);

        $this->expectException(LlmException::class);
        $guard->check('https://rebind.example/');
    }

    public function testUnresolvableHostIsRefused(): void
    {
        $this->expectException(LlmException::class);
        (new LlmUrlGuard(static fn(string $host): array => []))->check('https://nowhere.example/');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function selfHostedTargets(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1:11434/v1', true];
        yield 'localhost ipv6' => ['http://[::1]:11434/v1', true];
        yield 'lan 192.168' => ['http://192.168.1.20:11434/v1', true];
        yield 'lan 10.x' => ['http://10.0.0.8/v1', true];
        yield 'docker 172.x' => ['http://172.17.0.1:11434/v1', true];
        yield 'public' => ['https://93.184.216.34/v1', true];
        yield 'cloud metadata' => ['http://169.254.169.254/v1', false];
        yield 'link-local ipv6' => ['http://[fe80::1]/v1', false];
        yield 'multicast' => ['http://224.0.0.1/v1', false];
        yield 'multicast ipv6' => ['http://[ff02::1]/v1', false];
        yield 'unspecified' => ['http://0.0.0.0:11434/v1', false];
        yield 'unspecified ipv6' => ['http://[::]/v1', false];
        yield 'reserved' => ['http://240.0.0.1/v1', false];
        yield 'mapped metadata' => ['http://[::ffff:169.254.169.254]/v1', false];
        yield 'hex-mapped metadata' => ['http://[::ffff:a9fe:a9fe]:8080/v1', false];
        yield 'compat metadata' => ['http://[::a9fe:a9fe]/v1', false];
        yield 'nat64' => ['http://[64:ff9b::a9fe:a9fe]/v1', false];
        yield 'nat64 local-use' => ['http://[64:ff9b:1::1]/v1', false];
        yield '6to4' => ['http://[2002:7f00:1::1]/v1', false];
        yield 'teredo' => ['http://[2001:0:4136:e378:8000:63bf:3fff:fdd2]/v1', false];
        yield 'hex-mapped multicast' => ['http://[::ffff:e000:1]/v1', false];
        yield 'hex-mapped loopback' => ['http://[::ffff:7f00:1]:11434/v1', true];
        yield 'dotted-mapped loopback' => ['http://[::ffff:127.0.0.1]:11434/v1', true];
        yield 'hex-mapped private' => ['http://[::ffff:a00:1]:11434/v1', true];
    }

    #[DataProvider('selfHostedTargets')]
    public function testSelfHostedAllowsPrivateButNotDangerousTargets(string $url, bool $allowed): void
    {
        $guard = new LlmUrlGuard(static fn(string $host): array => ['127.0.0.1']);

        if (!$allowed) {
            $this->expectException(LlmException::class);
        }
        self::assertNotEmpty($guard->check($url, true)['ips']);
    }

    public function testPrivateTargetsStayRefusedWithoutTheSelfHostedFlag(): void
    {
        $this->expectException(LlmException::class);
        (new LlmUrlGuard())->check('http://192.168.1.20:11434/v1');
    }
}
