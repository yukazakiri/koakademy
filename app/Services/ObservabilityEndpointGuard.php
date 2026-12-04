<?php

declare(strict_types=1);

namespace App\Services;

use function mb_strlen;

/**
 * Validates administrator-supplied observability URLs, webhooks, and agent
 * host:port URIs to prevent SSRF against cloud metadata or internal services.
 */
final class ObservabilityEndpointGuard
{
    /**
     * Ranges that may never be reached, even if allowlisted.
     *
     * @var list<string>
     */
    private const array ALWAYS_BLOCKED_RANGES = [
        '100.100.100.200/32',      // Alibaba Cloud metadata
        '169.254.0.0/16',          // IPv4 link-local / AWS, GCP, Azure metadata
        '::ffff:169.254.0.0/112',  // IPv4-mapped link-local
        'fd00:ec2::254/128',       // AWS IPv6 metadata
        'fe80::/10',               // IPv6 link-local
    ];

    /**
     * Non-public ranges blocked for external HTTP telemetry & webhook URLs.
     *
     * @var list<string>
     */
    private const array NON_PUBLIC_RANGES = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '255.255.255.255/32',
        '::/128',
        '::1/128',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '100::/64',
        '2001::/32',
        '2001:10::/28',
        '2001:db8::/32',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    /** @var list<string> */
    private const array METADATA_HOSTS = [
        'instance-data',
        'instance-data.ec2.internal',
        'metadata',
        'metadata.google.internal',
        'metadata.goog',
    ];

    /** @var list<string> */
    private const array LOOPBACK_HOSTS = [
        'localhost',
        'localhost.localdomain',
        'ip6-localhost',
        'ip6-loopback',
    ];

    /**
     * Validate an external HTTP/HTTPS telemetry endpoint or webhook URL.
     * Returns an error message string if invalid/unsafe, or null when allowed.
     */
    public function validateExternalUrl(string $url, bool $requireHttps = false, bool $resolveDns = false): ?string
    {
        $url = mb_trim($url);

        if ($url === '') {
            return 'A valid URL is required.';
        }

        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return 'The URL contains invalid characters.';
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return 'The URL is malformed.';
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return 'The URL must use the http or https scheme.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'The URL must not contain embedded credentials.';
        }

        $host = $this->normalizeHost((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return 'The URL must include a valid host.';
        }

        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            return 'The URL port must be between 1 and 65535.';
        }

        if ($this->isMetadataHost($host)) {
            return 'The URL points to a blocked cloud metadata host.';
        }

        $hostIsIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $allowlisted = $this->hostIsAllowlisted($host) || ($hostIsIp && $this->ipIsAllowlisted($host));

        if ($scheme === 'http' && ($requireHttps || app()->isProduction()) && ! $allowlisted) {
            return 'The URL must use HTTPS.';
        }

        if ($hostIsIp) {
            if ($this->isAlwaysBlockedIp($host)) {
                return 'The URL points to a blocked link-local or cloud metadata address.';
            }

            if ($this->isNonPublicIp($host) && ! $allowlisted) {
                return 'The URL must not point to a private, loopback, or reserved IP address.';
            }

            return null;
        }

        if ($this->isLoopbackHost($host) && ! $allowlisted) {
            return 'The URL must not point to localhost or a loopback host.';
        }

        if (preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/i', $host) !== 1) {
            return 'The URL host is invalid.';
        }

        if (! $resolveDns) {
            return null;
        }

        $addresses = $this->resolveHost($host);
        if ($addresses === []) {
            return $allowlisted ? null : "The host [{$host}] could not be resolved.";
        }

        foreach ($addresses as $address) {
            if ($this->isAlwaysBlockedIp($address)) {
                return 'The URL resolves to a blocked link-local or cloud metadata address.';
            }

            if ($this->isNonPublicIp($address) && ! $allowlisted && ! $this->ipIsAllowlisted($address)) {
                return 'The URL resolves to a private, loopback, or reserved network address.';
            }
        }

        return null;
    }

    /**
     * Validate a TCP host:port URI such as Nightwatch's ingest agent (e.g. 127.0.0.1:2407).
     * Localhost and sidecar container hostnames are allowed; cloud metadata targets are always blocked.
     */
    public function validateHostPort(string $uri): ?string
    {
        $parsed = $this->parseHostPort($uri);
        if ($parsed === null) {
            return 'Must be a valid host:port address (for example 127.0.0.1:2407).';
        }

        $host = $parsed['host'];
        if ($this->isMetadataHost($host)) {
            return 'The ingest URI must not point to a cloud metadata host.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false && $this->isAlwaysBlockedIp($host)) {
            return 'The ingest URI must not point to a link-local or cloud metadata address.';
        }

        return null;
    }

    /**
     * Parse host:port or [ipv6]:port into normalized components.
     *
     * @return array{host: string, port: int}|null
     */
    public function parseHostPort(string $uri): ?array
    {
        $uri = mb_trim($uri);
        if ($uri === '' || preg_match('/[\x00-\x20\x7f\\\\\/?#@]/', $uri) === 1 || str_contains($uri, '://')) {
            return null;
        }

        $host = '';
        $portRaw = '';

        if (str_starts_with($uri, '[')) {
            if (preg_match('/^\[([^\]]+)\]:(\d+)$/', $uri, $matches) !== 1) {
                return null;
            }
            $host = $this->normalizeHost($matches[1]);
            $portRaw = $matches[2];
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
        } else {
            if (mb_substr_count($uri, ':') !== 1) {
                return null;
            }
            [$rawHost, $portRaw] = explode(':', $uri, 2);
            $host = $this->normalizeHost($rawHost);
            if ($host === '') {
                return null;
            }

            $isIpv4 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            if (! $isIpv4 && preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/i', $host) !== 1) {
                return null;
            }
        }

        if (! ctype_digit($portRaw)) {
            return null;
        }

        $port = (int) $portRaw;
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return ['host' => $host, 'port' => $port];
    }

    /**
     * Validate a comma-separated list of email addresses (empty string allowed).
     */
    public function validateEmailList(string $list): ?string
    {
        $trimmed = mb_trim($list);
        if ($trimmed === '') {
            return null;
        }

        foreach (explode(',', $trimmed) as $part) {
            $email = mb_trim($part);
            if ($email === '') {
                continue;
            }

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return "Invalid alert email address [{$email}].";
            }
        }

        return null;
    }

    private function normalizeHost(string $host): string
    {
        $host = mb_strtolower(mb_trim($host));
        $host = mb_trim($host, '[]');

        return mb_rtrim($host, '.');
    }

    private function isMetadataHost(string $host): bool
    {
        return in_array($host, self::METADATA_HOSTS, true)
            || str_ends_with($host, '.metadata.google.internal');
    }

    private function isLoopbackHost(string $host): bool
    {
        return in_array($host, self::LOOPBACK_HOSTS, true)
            || str_ends_with($host, '.localhost');
    }

    private function isAlwaysBlockedIp(string $ip): bool
    {
        foreach ($this->ipCandidates($ip) as $candidate) {
            foreach (self::ALWAYS_BLOCKED_RANGES as $range) {
                if ($this->ipInCidr($candidate, $range)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isNonPublicIp(string $ip): bool
    {
        foreach ($this->ipCandidates($ip) as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }

            foreach (self::NON_PUBLIC_RANGES as $range) {
                if ($this->ipInCidr($candidate, $range)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Return the IP itself plus any embedded IPv4 address unwrapped from IPv6
     * transition representations (IPv4-mapped, IPv4-translated, NAT64,
     * IPv4-compatible, and 6to4) so IPv4 exclusions always apply consistently.
     *
     * @return list<string>
     */
    private function ipCandidates(string $ip): array
    {
        $candidates = [$ip];
        $embeddedIpv4 = $this->extractEmbeddedIpv4($ip);

        if ($embeddedIpv4 !== null && $embeddedIpv4 !== $ip) {
            $candidates[] = $embeddedIpv4;
        }

        return $candidates;
    }

    private function extractEmbeddedIpv4(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || mb_strlen($packed, '8bit') !== 16) {
            return null;
        }

        $zero8 = "\x00\x00\x00\x00\x00\x00\x00\x00";
        $zero10 = $zero8."\x00\x00";
        $zero12 = $zero10."\x00\x00";

        $ipv4Bytes = null;

        if (mb_substr($packed, 0, 12, '8bit') === $zero10."\xff\xff") {
            // IPv4-mapped IPv6 (::ffff:0:0/96, RFC 4291)
            $ipv4Bytes = mb_substr($packed, 12, 4, '8bit');
        } elseif (mb_substr($packed, 0, 12, '8bit') === $zero8."\xff\xff\x00\x00") {
            // IPv4-translated IPv6 (::ffff:0:0:0/96, RFC 2765)
            $ipv4Bytes = mb_substr($packed, 12, 4, '8bit');
        } elseif (mb_substr($packed, 0, 12, '8bit') === "\x00\x64\xff\x9b".$zero8) {
            // NAT64 well-known prefix (64:ff9b::/96, RFC 6052)
            $ipv4Bytes = mb_substr($packed, 12, 4, '8bit');
        } elseif (mb_substr($packed, 0, 12, '8bit') === $zero12) {
            // Deprecated IPv4-compatible IPv6 (::/96), excluding :: and ::1
            $tail = mb_substr($packed, 12, 4, '8bit');
            if ($tail !== "\x00\x00\x00\x00" && $tail !== "\x00\x00\x00\x01") {
                $ipv4Bytes = $tail;
            }
        } elseif (mb_substr($packed, 0, 2, '8bit') === "\x20\x02") {
            // 6to4 (2002::/16, RFC 3056) embeds IPv4 in bytes 2..5
            $ipv4Bytes = mb_substr($packed, 2, 4, '8bit');
        }

        if ($ipv4Bytes === null) {
            return null;
        }

        $unwrapped = @inet_ntop($ipv4Bytes);

        return is_string($unwrapped) ? $unwrapped : null;
    }

    /** @return list<string> */
    private function resolveHost(string $host): array
    {
        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                foreach (['ip', 'ipv6'] as $key) {
                    if (isset($record[$key]) && is_string($record[$key])) {
                        $addresses[] = $record[$key];
                    }
                }
            }
        }

        if ($addresses === []) {
            $ipv4 = @gethostbynamel($host);
            if (is_array($ipv4)) {
                $addresses = $ipv4;
            }
        }

        return array_values(array_unique(array_filter(
            $addresses,
            static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false,
        )));
    }

    private function hostIsAllowlisted(string $host): bool
    {
        $allowlist = $this->allowlist();

        if (in_array($host, $allowlist['hosts'], true)) {
            return true;
        }

        foreach ($allowlist['wildcards'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    private function ipIsAllowlisted(string $ip): bool
    {
        $allowlist = $this->allowlist();

        if (in_array($ip, $allowlist['ips'], true)) {
            return true;
        }

        foreach ($allowlist['cidrs'] as $cidr) {
            if ($this->ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{hosts: list<string>, wildcards: list<string>, ips: list<string>, cidrs: list<string>}
     */
    private function allowlist(): array
    {
        $raw = config('observability.allowed_private_hosts', '');
        $entries = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);

        $hosts = [];
        $wildcards = [];
        $ips = [];
        $cidrs = [];

        foreach ($entries as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $entry = mb_strtolower(mb_trim($entry));
            if ($entry === '') {
                continue;
            }

            if (str_contains($entry, '://')) {
                $entry = (string) (parse_url($entry, PHP_URL_HOST) ?? '');
            }

            $entry = mb_trim($entry, '[]');

            if (str_contains($entry, '/')) {
                [$network, $bits] = array_pad(explode('/', $entry, 2), 2, '');
                if (filter_var($network, FILTER_VALIDATE_IP) !== false && ctype_digit($bits)) {
                    $cidrs[] = $entry;
                }

                continue;
            }

            if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $entry;

                continue;
            }

            if (str_starts_with($entry, '*.')) {
                $wildcards[] = mb_rtrim(mb_substr($entry, 2), '.');

                continue;
            }

            if (preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/i', $entry) === 1) {
                $hosts[] = $entry;
            }
        }

        return [
            'hosts' => array_values(array_unique($hosts)),
            'wildcards' => array_values(array_unique($wildcards)),
            'ips' => array_values(array_unique($ips)),
            'cidrs' => array_values(array_unique($cidrs)),
        ];
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        [$network, $bits] = array_pad(explode('/', $cidr, 2), 2, '');

        $ipBinary = @inet_pton($ip);
        $networkBinary = @inet_pton($network);

        if ($ipBinary === false || $networkBinary === false || mb_strlen($ipBinary, '8bit') !== mb_strlen($networkBinary, '8bit')) {
            return false;
        }

        $bits = (int) $bits;
        $maxBits = mb_strlen($ipBinary, '8bit') * 8;

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $wholeBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($wholeBytes > 0 && mb_substr($ipBinary, 0, $wholeBytes, '8bit') !== mb_substr($networkBinary, 0, $wholeBytes, '8bit')) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBinary[$wholeBytes]) & $mask) === (ord($networkBinary[$wholeBytes]) & $mask);
    }
}
