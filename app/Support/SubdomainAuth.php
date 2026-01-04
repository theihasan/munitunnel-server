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

        if ($mode !== 'shared') {
            return false;
        }

        $required = (string) config('munitunnel.auth_token', '');
        if ($required === '') {
            return true;
        }
        return hash_equals($required, $token);
    }
}
