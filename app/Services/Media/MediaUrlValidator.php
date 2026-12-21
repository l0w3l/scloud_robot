<?php

declare(strict_types=1);

namespace App\Services\Media;

use Closure;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class MediaUrlValidator
{
    /**
     * @var array<int, array{0: string, 1: int}>
     */
    private const BLOCKED_IPV4 = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ];

    /**
     * @var array<int, array{0: string, 1: int}>
     */
    private const BLOCKED_IPV6 = [
        ['::', 128],
        ['::1', 128],
        ['fc00::', 7],
        ['fe80::', 10],
        ['ff00::', 8],
        ['100::', 64],
        ['2001:2::', 48],
        ['2001:db8::', 32],
        ['64:ff9b::', 96],
        ['::ffff:0:0', 96],
    ];

    /**
     * @param  (Closure(string): array<int, string>)|null  $dnsResolver
     */
    public function __construct(private readonly ?Closure $dnsResolver = null) {}

    public function containsUrl(string $text): bool
    {
        return preg_match('~https?://[^\s<>"\']+~i', $text) === 1;
    }

    public function extractFromText(string $text, bool $checkDns = true): ?string
    {
        if (! preg_match('~https?://[^\s<>"\']+~i', $text, $match)) {
            return null;
        }

        $url = rtrim($match[0], '.,;:!?)]}');
        $url = rtrim($url, '"\'');

        try {
            $this->assertSafe($url, $checkDns);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $url;
    }

    public function isSafe(string $url, bool $checkDns = true): bool
    {
        try {
            $this->assertSafe($url, $checkDns);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    public function assertSafe(string $url, bool $checkDns = true): void
    {
        if (strlen($url) > 2048) {
            throw new InvalidArgumentException('Media URL is too long');
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('Invalid media URL');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP(S) media URLs are supported');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Credentials in media URLs are not supported');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new InvalidArgumentException('Media URL host is missing');
        }

        $port = $parts['port'] ?? null;
        if ($port !== null && ! in_array((int) $port, [80, 443], true)) {
            throw new InvalidArgumentException('Media URL port is not allowed');
        }

        if (in_array($host, ['localhost', 'metadata.google.internal'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.lan')
            || str_ends_with($host, '.arpa')) {
            throw new InvalidArgumentException('Local media URLs are not allowed');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if ($this->isBlockedIp($host)) {
                throw new InvalidArgumentException('Private or reserved IP addresses are not allowed');
            }

            return;
        }

        if (! preg_match('/^[a-z0-9.-]+$/i', $host) || ! str_contains($host, '.')) {
            throw new InvalidArgumentException('Media URL host is invalid');
        }

        if (! $checkDns) {
            return;
        }

        $ips = $this->resolveHost($host);
        if ($ips === []) {
            throw new InvalidArgumentException('Media URL host could not be resolved');
        }
        foreach ($ips as $ip) {
            if ($this->isBlockedIp($ip)) {
                throw new InvalidArgumentException('Media URL resolves to a private address');
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function resolveHost(string $host): array
    {
        $resolver = $this->dnsResolver;
        if ($resolver !== null) {
            return array_values(array_filter($resolver($host), 'is_string'));
        }

        $ips = Cache::remember('media:url-dns:'.sha1($host), 30, function () use ($host): array {
            $ips = [];
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ip']) && is_string($record['ip'])) {
                        $ips[] = $record['ip'];
                    }
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
            if ($ips === []) {
                $v4 = @gethostbynamel($host);
                if (is_array($v4)) {
                    $ips = $v4;
                }
            }

            return array_values(array_unique($ips));
        });

        return $ips;
    }

    private function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->matchesAnyCidr($ip, self::BLOCKED_IPV4);
        }

        $binary = inet_pton($ip);
        if ($binary === false) {
            return true;
        }

        // IPv4-mapped IPv6 addresses must be checked against IPv4 ranges too.
        if (strlen($binary) === 16 && substr($binary, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") {
            $mapped = inet_ntop(substr($binary, 12, 4));
            if (is_string($mapped) && $this->matchesAnyCidr($mapped, self::BLOCKED_IPV4)) {
                return true;
            }
        }

        return $this->matchesAnyCidr($ip, self::BLOCKED_IPV6);
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $cidrs
     */
    private function matchesAnyCidr(string $ip, array $cidrs): bool
    {
        $binary = inet_pton($ip);
        if ($binary === false) {
            return true;
        }

        foreach ($cidrs as [$network, $bits]) {
            $networkBinary = inet_pton($network);
            if ($networkBinary === false || strlen($networkBinary) !== strlen($binary)) {
                continue;
            }
            if ($this->matchesPrefix($binary, $networkBinary, $bits)) {
                return true;
            }
        }

        return false;
    }

    private function matchesPrefix(string $binary, string $networkBinary, int $bits): bool
    {
        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;
        if ($fullBytes > 0 && substr($binary, 0, $fullBytes) !== substr($networkBinary, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($binary[$fullBytes]) & $mask) === (ord($networkBinary[$fullBytes]) & $mask);
    }
}
