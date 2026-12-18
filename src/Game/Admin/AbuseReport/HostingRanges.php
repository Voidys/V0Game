<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin\AbuseReport;

/**
 * Offline list of VPN / hosting / CGNAT address ranges (one CIDR per line, IPv4 or IPv6, `#` starts a comment) that the
 * admin pastes into the universe setting sig_hosting_ranges. A shared address inside such a range is weak evidence for
 * a link between two accounts (many unrelated players share it), so SuspicionScore counts it with a much lower weight.
 * Pure: no network calls, no lookups.
 */
final class HostingRanges
{
    /** @var list<array{0: string, 1: int}> packed network address and prefix length */
    private array $ranges = [];

    /** @param string $list CIDR ranges separated by new lines, commas or spaces; invalid entries are ignored */
    public function __construct(string $list = '')
    {
        foreach (preg_split('/[\s,;]+/', (string) preg_replace('/#[^\n]*/', '', $list), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            $range = self::parse($entry);
            if ($range !== null) {
                $this->ranges[] = $range;
            }
        }
    }

    /** Whether the list has at least one valid range. */
    public function isEmpty(): bool
    {
        return $this->ranges === [];
    }

    /** Whether an IPv4/IPv6 address is inside one of the ranges (false for an empty or invalid address). */
    public function contains(string $ip): bool
    {
        $packed = $ip === '' ? false : @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($this->ranges as [$network, $bits]) {
            if (strlen($network) === strlen($packed) && self::sameBits($network, $packed, $bits)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private static function parse(string $entry): ?array
    {
        [$address, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        $packed = @inet_pton((string) $address);
        if ($packed === false) {
            return null;
        }
        $max = strlen($packed) * 8;
        if ($prefix === null) {
            return [$packed, $max];
        }
        if (!ctype_digit($prefix) || (int) $prefix > $max) {
            return null;
        }

        return [$packed, (int) $prefix];
    }

    /** Compares the first $bits bits of two packed addresses of the same length. */
    private static function sameBits(string $a, string $b, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
