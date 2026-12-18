<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Bots\Llm;

/**
 * SSRF guard for the LLM base URL: only http(s) without credentials, and the host must resolve to public addresses
 * only (no loopback, private, link-local/metadata or reserved ranges, IPv4 and IPv6). The result carries the checked
 * addresses so the HTTP client can be pinned to them (no second DNS lookup that could answer differently).
 */
final class LlmUrlGuard
{
    /** @var \Closure(string): list<string> host name => its IP addresses */
    private readonly \Closure $resolver;

    /** @param (\Closure(string): list<string>)|null $resolver replaces the DNS lookup (tests) */
    public function __construct(?\Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::dnsLookup(...);
    }

    /**
     * Checks the URL and returns the host with its (public) addresses. $allowPrivate (self-hosted provider only)
     * also accepts loopback, private and LAN addresses, but still refuses link-local (cloud metadata), multicast,
     * unspecified and reserved targets.
     *
     * @return array{host: string, ips: list<string>}
     * @throws LlmException for a bad scheme, credentials, an unresolvable host or any non-public address
     */
    public function check(string $url, bool $allowPrivate = false): array
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new LlmException('Invalid base URL.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            throw new LlmException('The base URL host cannot be resolved.');
        }
        foreach ($ips as $ip) {
            if (!($allowPrivate ? self::isAllowedLocal($ip) : self::isPublic($ip))) {
                throw new LlmException('The base URL points to a private or reserved address.');
            }
        }

        return ['host' => $host, 'ips' => array_values($ips)];
    }

    /** True for a target a self-hosted server may live on: public or loopback/private/LAN, but never link-local, multicast, unspecified, tunnel (NAT64/6to4/Teredo) or reserved. */
    public static function isAllowedLocal(string $ip): bool
    {
        $packed = self::canonical($ip);
        if ($packed === null) {
            return false;
        }
        if (strlen($packed) === 4) {
            return !self::inCidrs($packed, [
                ['0.0.0.0', 8], ['169.254.0.0', 16], ['224.0.0.0', 4], ['240.0.0.0', 4],
            ]);
        }

        return !self::inCidrs($packed, [
            ['::', 128], ['fe80::', 10], ['ff00::', 8], ['64:ff9b::', 96], ['64:ff9b:1::', 48],
            ['2002::', 16], ['2001::', 32],
        ]);
    }

    /** True for a globally routable address (IPv4-mapped/compatible IPv6 is judged by its IPv4 part). */
    public static function isPublic(string $ip): bool
    {
        $packed = self::canonical($ip);
        if ($packed === null) {
            return false;
        }
        if (strlen($packed) === 4) {
            return !self::inCidrs($packed, [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
                ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
                ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
                ['255.255.255.255', 32],
            ]);
        }

        return !self::inCidrs($packed, [
            ['::', 128], ['::1', 128], ['fe80::', 10], ['fc00::', 7], ['ff00::', 8], ['64:ff9b::', 96],
            ['64:ff9b:1::', 48], ['2002::', 16], ['2001::', 32], ['2001:db8::', 32],
        ]);
    }

    /** Binary form of the address (4 bytes IPv4, 16 bytes IPv6) with IPv4-mapped/-compatible IPv6 unwrapped to IPv4; null when invalid. */
    private static function canonical(string $ip): ?string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16) {
            $tail = substr($packed, 12, 4);
            $mapped = str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff");
            $compat = str_starts_with($packed, str_repeat("\0", 12)) && $tail !== "\0\0\0\0" && $tail !== "\0\0\0\1";
            if ($mapped || $compat) {
                return $tail;
            }
        }

        return $packed;
    }

    /** @param list<array{string, int}> $cidrs */
    private static function inCidrs(string $packed, array $cidrs): bool
    {
        foreach ($cidrs as [$net, $bits]) {
            $netBin = inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($packed)) {
                continue;
            }
            $full = intdiv($bits, 8);
            if (substr($packed, 0, $full) !== substr($netBin, 0, $full)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($packed[$full]) ^ ord($netBin[$full])) & ((0xff << (8 - $rest)) & 0xff)) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function dnsLookup(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        }

        return array_values(array_filter($ips));
    }
}
