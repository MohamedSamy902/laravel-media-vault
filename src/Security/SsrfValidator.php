<?php

declare(strict_types=1);

namespace MohamedSamy902\LaravelMediaVault\Security;

use MohamedSamy902\LaravelMediaVault\Contracts\SsrfValidatorContract;
use MohamedSamy902\LaravelMediaVault\Exceptions\SsrfException;

/**
 * Validates remote URLs against SSRF (Server-Side Request Forgery) attack vectors.
 *
 * Checks:
 *  1. Only HTTP/HTTPS schemes are allowed
 *  2. Hostname resolves via DNS
 *  3. Resolved IP is not in any private/reserved range (IPv4 + IPv6)
 *  4. IPv4-mapped IPv6 addresses (::ffff:x.x.x.x) are unwrapped and checked as IPv4
 *  5. Optional domain allowlist enforcement
 */
final class SsrfValidator implements SsrfValidatorContract
{
    /**
     * CIDR blocks that are always blocked.
     * Each entry: [network_address, prefix_length]
     *
     * @var array<int,array{0:string,1:int}>
     */
    private const BLOCKED_CIDRS_V4 = [
        ['0.0.0.0',     8],   // "this" network (RFC 1122)
        ['10.0.0.0',    8],   // Private (RFC 1918)
        ['100.64.0.0',  10],  // Shared address space (RFC 6598)
        ['127.0.0.0',   8],   // Loopback (RFC 1122)
        ['169.254.0.0', 16],  // Link-local (RFC 3927)
        ['172.16.0.0',  12],  // Private (RFC 1918)
        ['192.0.0.0',   24],  // IETF Protocol Assignments (RFC 6890)
        ['192.168.0.0', 16],  // Private (RFC 1918)
        ['198.18.0.0',  15],  // Benchmarking (RFC 2544)
        ['198.51.100.0',24],  // Documentation (RFC 5737)
        ['203.0.113.0', 24],  // Documentation (RFC 5737)
        ['224.0.0.0',   4],   // Multicast (RFC 3171)
        ['240.0.0.0',   4],   // Reserved (RFC 1112)
        ['255.255.255.255', 32], // Broadcast
    ];

    /**
     * @var array<int,array{0:string,1:int}>
     */
    private const BLOCKED_CIDRS_V6 = [
        ['::1',          128], // Loopback
        ['::',           128], // Unspecified
        ['::ffff:0:0',   96],  // IPv4-mapped IPv6 (must not bypass IPv4 checks)
        ['64:ff9b::',    96],  // NAT64 well-known prefix
        ['fc00::',       7],   // Unique local (ULA)
        ['fe80::',       10],  // Link-local
        ['ff00::',       8],   // Multicast
        ['2001:db8::',   32],  // Documentation (RFC 3849)
        ['100::',        64],  // Discard (RFC 6666)
    ];

    #[\Override]
    public function validate(string $url): string
    {
        $parsed = parse_url($url);

        if ($parsed === false || empty($parsed['host'])) {
            throw new SsrfException("Invalid or unparsable URL: {$url}");
        }

        $scheme = strtolower($parsed['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new SsrfException(
                "Blocked non-HTTP scheme [{$scheme}] in URL: {$url}"
            );
        }

        $host = $parsed['host'];

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $allowedDomains = config('media-vault.url_upload.allowed_domains', []);
        if (!empty($allowedDomains)) {
            $hostToCheck = $parsed['host'];
            if (!in_array($hostToCheck, $allowedDomains, true)) {
                throw new SsrfException(
                    "Domain [{$hostToCheck}] is not in the allowed domains allowlist."
                );
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $this->assertNotPrivateIpV4($host, $url);
            return $host;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $this->assertNotPrivateIpV6($host, $url);
            return $host;
        }

        $ipv4Addresses = $this->resolveIpv4Addresses($host);
        $ipv6Addresses = $this->resolveIpv6Addresses($host);

        if ($ipv4Addresses === [] && $ipv6Addresses === []) {
            throw new SsrfException(
                "Could not resolve hostname [{$host}] to an IP address."
            );
        }

        foreach ($ipv4Addresses as $ipv4) {
            $this->assertNotPrivateIpV4($ipv4, $url);
        }

        foreach ($ipv6Addresses as $ipv6) {
            $this->assertNotPrivateIpV6($ipv6, $url);
        }

        return $ipv4Addresses[0] ?? $ipv6Addresses[0];
    }

    /**
     * @return list<string>
     */
    private function resolveIpv4Addresses(string $host): array
    {
        $addresses = [];

        try {
            $records = dns_get_record($host, DNS_A) ?: [];
            foreach ($records as $record) {
                if (!empty($record['ip']) && is_string($record['ip'])) {
                    $addresses[] = $record['ip'];
                }
            }
        } catch (\ErrorException $e) {
            \Illuminate\Support\Facades\Log::debug("DNS A lookup failed for host [{$host}]: " . $e->getMessage());
        }

        if ($addresses === []) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host) {
                $addresses[] = $resolved;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * @return list<string>
     */
    private function resolveIpv6Addresses(string $host): array
    {
        $addresses = [];

        try {
            $records = dns_get_record($host, DNS_AAAA) ?: [];
            foreach ($records as $record) {
                if (!empty($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        } catch (\ErrorException $e) {
            \Illuminate\Support\Facades\Log::debug("DNS AAAA lookup failed for host [{$host}]: " . $e->getMessage());
        }

        return array_values(array_unique($addresses));
    }

    private function assertNotPrivateIpV4(string $ip, string $url): void
    {
        foreach (self::BLOCKED_CIDRS_V4 as [$cidr, $prefix]) {
            if ($this->ipV4InCidr($ip, $cidr, $prefix)) {
                throw new SsrfException(
                    "URL [{$url}] resolves to a blocked private/reserved IP [{$ip}]."
                );
            }
        }
    }

    private function assertNotPrivateIpV6(string $ip, string $url): void
    {
        $mappedV4 = $this->unwrapEmbeddedIpv4($ip);
        if ($mappedV4 !== null) {
            $this->assertNotPrivateIpV4($mappedV4, $url);
            return;
        }

        foreach (self::BLOCKED_CIDRS_V6 as [$cidr, $prefix]) {
            if ($this->ipV6InCidr($ip, $cidr, $prefix)) {
                throw new SsrfException(
                    "URL [{$url}] resolves to a blocked private/reserved IPv6 [{$ip}]."
                );
            }
        }
    }

    private function unwrapEmbeddedIpv4(string $ip): ?string
    {
        $bin = inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return null;
        }

        $mapped = substr($bin, 0, 10) === str_repeat("\0", 10) && substr($bin, 10, 2) === "\xff\xff";
        $compatible = substr($bin, 0, 12) === str_repeat("\0", 12)
            && substr($bin, 12, 4) !== "\0\0\0\0"
            && substr($bin, 12, 4) !== "\0\0\0\1";
        $nat64 = substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8);

        if (!$mapped && !$compatible && !$nat64) {
            return null;
        }

        $v4 = inet_ntop(substr($bin, 12, 4));

        return is_string($v4) ? $v4 : null;
    }

    private function ipV4InCidr(string $ip, string $cidr, int $prefix): bool
    {
        $ipLong   = ip2long($ip);
        $netLong  = ip2long($cidr);

        if ($ipLong === false || $netLong === false) {
            return false;
        }

        $mask = $prefix === 0 ? 0 : (~0 << (32 - $prefix));

        return ($ipLong & $mask) === ($netLong & $mask);
    }

    private function ipV6InCidr(string $ip, string $cidr, int $prefix): bool
    {
        $ipBin   = inet_pton($ip);
        $cidrBin = inet_pton($cidr);

        if ($ipBin === false || $cidrBin === false) {
            return false;
        }

        $bytes  = (int) ceil($prefix / 8);
        $remain = $prefix % 8;

        if (substr($ipBin, 0, $bytes - ($remain > 0 ? 1 : 0))
            !== substr($cidrBin, 0, $bytes - ($remain > 0 ? 1 : 0))) {
            return false;
        }

        if ($remain > 0) {
            $byteIndex = $bytes - 1;
            $mask      = 0xFF << (8 - $remain) & 0xFF;
            return (ord($ipBin[$byteIndex]) & $mask) === (ord($cidrBin[$byteIndex]) & $mask);
        }

        return true;
    }
}
