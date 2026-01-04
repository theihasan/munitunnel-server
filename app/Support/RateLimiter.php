<?php declare(strict_types=1);

namespace App\Support;

class RateLimiter
{
    private static array $counters = [];

    public static function allow(string $key, int $limit, int $windowSeconds, ?int $now = null): bool
    {
        if ($limit <= 0 || $windowSeconds <= 0) {
            return true;
        }

        $now = $now ?? time();
        $entry = self::$counters[$key] ?? null;

        if (!is_array($entry) || ($now - ($entry['start'] ?? 0)) >= $windowSeconds) {
            self::$counters[$key] = [
                'count' => 1,
                'start' => $now,
                'last' => $now,
                'window' => $windowSeconds,
            ];
            self::prune($now);
            return true;
        }

        if (($entry['count'] ?? 0) >= $limit) {
            self::$counters[$key]['last'] = $now;
            return false;
        }

        self::$counters[$key]['count'] = ($entry['count'] ?? 0) + 1;
        self::$counters[$key]['last'] = $now;
        return true;
    }

    public static function reset(): void
    {
        self::$counters = [];
    }

    private static function prune(int $now): void
    {
        $maxEntries = (int) config('munitunnel.rate_limit_max_entries', 10000);
        if ($maxEntries <= 0 || count(self::$counters) <= $maxEntries) {
            return;
        }

        foreach (self::$counters as $key => $entry) {
            $last = (int) ($entry['last'] ?? 0);
            $window = (int) ($entry['window'] ?? 0);
            $expiry = $window > 0 ? $window * 2 : 120;
            if ($now - $last > $expiry) {
                unset(self::$counters[$key]);
            }
        }
    }
}
