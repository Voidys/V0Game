<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Security;

/**
 * Builds the Request::setTrustedHosts() patterns from the TRUSTED_HOSTS environment variable: comma separated host
 * names ("example.com,www.example.com"); "*.example.com" also admits sub-domains (uni2.example.com) and the bare
 * domain. Empty = no restriction (development).
 */
final class TrustedHosts
{
    /**
     * Turns a comma-separated host list into regular expressions, where `*.domain` also matches the bare domain.
     *
     * @return list<string> regular expressions without delimiters, as Request::setTrustedHosts() expects
     */
    public static function patterns(string $value): array
    {
        $patterns = [];
        foreach (explode(',', $value) as $host) {
            $host = strtolower(trim($host));
            if ($host === '') {
                continue;
            }
            if (str_starts_with($host, '*.')) {
                $patterns[] = '^(.+\.)?' . preg_quote(substr($host, 2), '#') . '$';
            } else {
                $patterns[] = '^' . preg_quote($host, '#') . '$';
            }
        }

        return $patterns;
    }
}
