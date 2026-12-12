<?php

namespace App\Support;

class SafeOutboundUrl
{
    /**
     * Validate that an outbound URL uses HTTPS and does not target
     * loopback, private, link-local, or reserved IP addresses.
     *
     * @return string|null Error message if unsafe, or null if valid.
     */
    public static function validateHttpsPublicUrl(?string $url): ?string
    {
        if (empty($url)) {
            return 'API Base URL is required.';
        }

        $parts = parse_url(trim($url));
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return 'API Base URL must be a valid URL.';
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return 'API Base URL must use the HTTPS scheme.';
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'API Base URL cannot target localhost or internal hostnames.';
        }

        // If host is an IP literal, validate directly against private/reserved/link-local ranges.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIp($host)) {
                return 'API Base URL cannot target private, loopback, link-local, or reserved IP addresses.';
            }

            return null;
        }

        // If host is a domain name, ensure any resolved IPs are public (blocks DNS rebinding / nip.io).
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                    if ($ip && !self::isPublicIp($ip)) {
                        return 'API Base URL resolves to a private, loopback, link-local, or reserved IP address.';
                    }
                }
            }
        }

        return null;
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
