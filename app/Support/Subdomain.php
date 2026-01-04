<?php declare(strict_types=1);

namespace App\Support;

class Subdomain
{
    public static function normalize(string $subdomain): string
    {
        return strtolower(trim($subdomain));
    }

    public static function fromHost(string $host): string
    {
        $host = self::normalize($host);
        if ($host === '') {
            return '';
        }

        $parts = explode('.', $host, 2);
        return $parts[0] ?? '';
    }

    public static function isValid(string $subdomain): bool
    {
        if ($subdomain === '') {
            return false;
        }

        $maxLength = (int) config('munitunnel.subdomain_max_length', 63);
        if ($maxLength > 0 && strlen($subdomain) > $maxLength) {
            return false;
        }

        return preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $subdomain) === 1;
    }
}
