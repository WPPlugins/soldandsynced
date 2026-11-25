<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// kept 30 days and downloadable from the admin. everything written here is redacted
final class Log
{
    public static function info(string $message, ?string $channel = null): void
    {
        self::write('info', $message, $channel);
    }

    public static function warn(string $message, ?string $channel = null): void
    {
        self::write('warn', $message, $channel);
    }

    public static function error(string $message, ?string $channel = null): void
    {
        self::write('error', $message, $channel);
    }

    private static function write(string $level, string $message, ?string $channel): void
    {
        global $wpdb;
        if (!isset($wpdb)) {
            return;
        }
        $wpdb->insert(Schema::table('log'), [
            'level' => $level,
            'channel' => $channel,
            'message' => mb_substr(Redact::text($message), 0, 2000),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public static function recent(int $limit = 200): array
    {
        global $wpdb;
        $t = Schema::table('log');
        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $t, $limit), ARRAY_A);
    }

    public static function prune(int $days = 30): void
    {
        global $wpdb;
        $t = Schema::table('log');
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', $t, gmdate('Y-m-d H:i:s', time() - $days * 86400)));
    }
}
