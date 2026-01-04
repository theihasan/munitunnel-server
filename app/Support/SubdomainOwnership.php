<?php declare(strict_types=1);

namespace App\Support;

class SubdomainOwnership
{
    private const TYPE_CONTROL = 'control';
    private const TYPE_PROXY = 'proxy';

    private static array $owners = [];

    public static function claim(string $subdomain, string $token, string $type, int $connId): array
    {
        $mode = strtolower(trim((string) config('munitunnel.subdomain_takeover', 'token')));
        $ownerKey = self::ownerKey($token);

        $entry = self::$owners[$subdomain] ?? null;
        if (!is_array($entry)) {
            self::$owners[$subdomain] = [
                'key' => $ownerKey,
                self::TYPE_CONTROL => null,
                self::TYPE_PROXY => null,
            ];
            self::$owners[$subdomain][$type] = $connId;

            return ['allowed' => true, 'replace' => null];
        }

        $existingKey = (string) ($entry['key'] ?? '');
        $existingConn = $entry[$type] ?? null;

        if ($existingKey === '' && $ownerKey !== '') {
            $existingKey = $ownerKey;
            self::$owners[$subdomain]['key'] = $ownerKey;
        }

        if ($mode === 'deny') {
            if ($existingConn !== null && $existingConn !== $connId) {
                return ['allowed' => false, 'reason' => 'Subdomain already has an active connection.'];
            }
            if ($existingKey !== '' && $ownerKey !== '' && !hash_equals($existingKey, $ownerKey)) {
                return ['allowed' => false, 'reason' => 'Subdomain owned by another token.'];
            }

            self::$owners[$subdomain][$type] = $connId;
            return ['allowed' => true, 'replace' => null];
        }

        if ($mode === 'token') {
            if ($existingKey !== '' && $ownerKey !== '' && !hash_equals($existingKey, $ownerKey)) {
                return ['allowed' => false, 'reason' => 'Subdomain owned by another token.'];
            }

            self::$owners[$subdomain]['key'] = $ownerKey !== '' ? $ownerKey : $existingKey;
            self::$owners[$subdomain][$type] = $connId;
            return ['allowed' => true, 'replace' => $existingConn];
        }

        if ($mode === 'any') {
            self::$owners[$subdomain]['key'] = $ownerKey;
            self::$owners[$subdomain][$type] = $connId;
            return ['allowed' => true, 'replace' => $existingConn];
        }

        return ['allowed' => false, 'reason' => 'Invalid takeover mode.'];
    }

    public static function release(string $subdomain, string $type, int $connId): void
    {
        $entry = self::$owners[$subdomain] ?? null;
        if (!is_array($entry)) {
            return;
        }

        if (($entry[$type] ?? null) !== $connId) {
            return;
        }

        self::$owners[$subdomain][$type] = null;

        $control = self::$owners[$subdomain][self::TYPE_CONTROL] ?? null;
        $proxy = self::$owners[$subdomain][self::TYPE_PROXY] ?? null;
        if ($control === null && $proxy === null) {
            unset(self::$owners[$subdomain]);
        }
    }

    private static function ownerKey(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            return '';
        }

        return hash('sha256', $token);
    }
}
