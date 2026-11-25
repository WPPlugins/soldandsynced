<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// the current quantity is always read live when the action runs, never from the link map
final class Engine
{
    public static function decide(?int $current, int $qty_sold): array
    {
        $qty_sold = max(1, $qty_sold);
        if ($current === null || $current - $qty_sold <= 0) {
            return ['decision' => 'end', 'after' => 0];
        }
        return ['decision' => 'decrement', 'after' => $current - $qty_sold];
    }

    // attempt is 1-based
    public static function retry_delay(int $attempt): int
    {
        return match (true) {
            $attempt <= 1 => 60,
            $attempt === 2 => 300,
            $attempt === 3 => 900,
            default => 3600,
        };
    }

    // seconds since the action was created
    public const GIVE_UP_AFTER = 86400;

    public static function should_page(string $kind, int $attempts): bool
    {
        return $kind === 'permanent' || $attempts >= 3;
    }
}
