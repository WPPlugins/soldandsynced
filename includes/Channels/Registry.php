<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

final class Registry
{
    private static array $instances = [];

    // for tests to inject fakes
    public static function set(string $name, Channel $channel): void
    {
        self::$instances[$name] = $channel;
    }

    public static function get(string $name): Channel
    {
        if (!isset(self::$instances[$name])) {
            self::$instances[$name] = match ($name) {
                'wc' => new Woo(),
                'etsy' => new Etsy(),
                'ebay' => new Ebay(),
                default => throw new \InvalidArgumentException("unknown channel {$name}"), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a programming error for the log, never shown on a page
            };
        }
        return self::$instances[$name];
    }

    public static function names(): array
    {
        return ['wc', 'etsy', 'ebay'];
    }
}
