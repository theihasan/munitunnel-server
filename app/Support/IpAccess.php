<?php declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ServerRequestInterface;

class IpAccess
{
    public static function allows(?string $ip): bool
    {
        $allowlist = self::normalizeList(config('munitunnel.ip_allowlist', []));
        $denylist = self::normalizeList(config('munitunnel.ip_denylist', []));

        $ip = $ip !== null ? trim($ip) : '';
        if ($ip === '') {
            return $allowlist === [];
        }

        if (self::matchesAny($ip, $denylist)) {
            return false;
        }

        if ($allowlist !== [] && !self::matchesAny($ip, $allowlist)) {
            return false;
        }

        return true;
    }

    public static function shouldEnforceWs(): bool
    {
        $scope = strtolower(trim((string) config('munitunnel.ip_enforce_scope', 'ws')));
        return $scope === 'ws' || $scope === 'both';
    }

    public static function shouldEnforceHttp(): bool
    {
        $scope = strtolower(trim((string) config('munitunnel.ip_enforce_scope', 'ws')));
        return $scope === 'http' || $scope === 'both';
    }

    public static function extractFromRequest(ServerRequestInterface $request): string
    {
        if (self::trustProxyHeaders()) {
            $forwarded = $request->getHeaderLine('X-Forwarded-For');
            $ip = self::firstForwardedIp($forwarded);
            if ($ip !== '') {
                return $ip;
            }

            $realIp = $request->getHeaderLine('X-Real-IP');
            $ip = self::sanitizeIp($realIp);
            if ($ip !== '') {
                return $ip;
            }
        }

        $params = $request->getServerParams();
        $candidate = (string) ($params['REMOTE_ADDR'] ?? $params['REMOTE_ADDRESS'] ?? '');
        return self::sanitizeIp($candidate);
    }

    public static function extractFromConnection(object $conn): string
    {
        if (self::trustProxyHeaders()) {
            $ip = self::extractFromWsHeaders($conn);
            if ($ip !== '') {
                return $ip;
            }
        }

        $remote = '';
        if (property_exists($conn, 'remoteAddress')) {
            $remote = (string) $conn->remoteAddress;
        } elseif (method_exists($conn, 'getRemoteAddress')) {
            $remote = (string) $conn->getRemoteAddress();
        }

        return self::sanitizeIp($remote);
    }

    private static function trustProxyHeaders(): bool
    {
        return (bool) config('munitunnel.trust_proxy_headers', false);
    }

    private static function extractFromWsHeaders(object $conn): string
    {
        if (!property_exists($conn, 'httpRequest')) {
            return '';
        }

        $request = $conn->httpRequest;
        if (!is_object($request) || !method_exists($request, 'getHeaderLine')) {
            return '';
        }

        $forwarded = (string) $request->getHeaderLine('X-Forwarded-For');
        $ip = self::firstForwardedIp($forwarded);
        if ($ip !== '') {
            return $ip;
        }

        $realIp = (string) $request->getHeaderLine('X-Real-IP');
        return self::sanitizeIp($realIp);
    }

    private static function firstForwardedIp(string $header): string
    {
        if ($header === '') {
            return '';
        }

        $parts = explode(',', $header);
        foreach ($parts as $part) {
            $candidate = self::sanitizeIp(trim($part));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private static function sanitizeIp(string $candidate): string
    {
        $candidate = trim($candidate);
        if ($candidate === '') {
            return '';
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }

        if (preg_match('/^\\[([0-9a-fA-F:]+)\\](?::\\d+)?$/', $candidate, $matches) === 1) {
            $ip = $matches[1];
            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
        }

        if (substr_count($candidate, ':') === 1) {
            [$host] = explode(':', $candidate, 2);
            return filter_var($host, FILTER_VALIDATE_IP) ? $host : '';
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && filter_var($host, FILTER_VALIDATE_IP)) {
                return $host;
            }
        }

        return '';
    }

    private static function normalizeList(mixed $raw): array
    {
        $items = [];

        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return [];
            }

            if ($raw[0] === '[') {
                $decoded = json_decode($raw, true);
                $raw = is_array($decoded) ? $decoded : [$raw];
            } else {
                $raw = preg_split('/\\s*,\\s*/', $raw) ?: [];
            }
        }

        if (is_array($raw)) {
            foreach ($raw as $key => $value) {
                if (is_string($value)) {
                    $items[] = $value;
                    continue;
                }

                if (is_string($key) && is_bool($value) && $value) {
                    $items[] = $key;
                }
            }
        }

        $normalized = [];
        foreach ($items as $item) {
            $item = trim((string) $item);
            if ($item !== '') {
                $normalized[] = $item;
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function matchesAny(string $ip, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (self::ipMatches($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    private static function ipMatches(string $ip, string $rule): bool
    {
        $rule = trim($rule);
        if ($rule === '') {
            return false;
        }

        if (!str_contains($rule, '/')) {
            return $ip === $rule;
        }

        [$subnet, $maskBits] = explode('/', $rule, 2);
        $subnet = trim($subnet);
        $maskBits = trim($maskBits);
        if ($subnet === '' || $maskBits === '') {
            return false;
        }

        $ipBin = inet_pton($ip);
        $subBin = inet_pton($subnet);
        if ($ipBin === false || $subBin === false) {
            return false;
        }

        if (strlen($ipBin) !== strlen($subBin)) {
            return false;
        }

        $maskBits = (int) $maskBits;
        $maxBits = strlen($ipBin) * 8;
        if ($maskBits < 0 || $maskBits > $maxBits) {
            return false;
        }

        $bytes = intdiv($maskBits, 8);
        $bits = $maskBits % 8;

        for ($i = 0; $i < $bytes; $i++) {
            if ($ipBin[$i] !== $subBin[$i]) {
                return false;
            }
        }

        if ($bits > 0) {
            $mask = (0xFF << (8 - $bits)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
