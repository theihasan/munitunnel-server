<?php declare(strict_types=1);

namespace App\Support;

class SubdomainAuth
{
    public static function allows(string $subdomain, string $token): bool
    {
        $mode = strtolower(trim((string) config('munitunnel.auth_mode', 'shared')));

        if ($mode === '' || $mode === 'none' || $mode === 'off') {
            return true;
        }

        if ($mode === 'shared') {
            $required = (string) config('munitunnel.auth_token', '');
            if ($required === '') {
                return true;
            }
            return hash_equals($required, $token);
        }

        if ($mode === 'per-subdomain' || $mode === 'per_subdomain' || $mode === 'subdomain') {
            $required = self::subdomainTokens()[$subdomain] ?? '';
            if ($required === '') {
                return false;
            }
            return hash_equals($required, $token);
        }

        if ($mode === 'hybrid') {
            $tokens = self::subdomainTokens();
            if (isset($tokens[$subdomain])) {
                return hash_equals($tokens[$subdomain], $token);
            }

            $required = (string) config('munitunnel.auth_token', '');
            if ($required === '') {
                return false;
            }
            return hash_equals($required, $token);
        }

        return false;
    }

    private static function subdomainTokens(): array
    {
        $raw = config('munitunnel.subdomain_tokens', []);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($raw)) {
            return [];
        }

        $tokens = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key) || $key === '' || !is_scalar($value)) {
                continue;
            }

            $normalized = Subdomain::normalize($key);
            if (!Subdomain::isValid($normalized)) {
                continue;
            }

            $tokens[$normalized] = (string) $value;
        }

        return $tokens;
    }
}
