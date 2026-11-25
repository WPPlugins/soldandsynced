<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// deltas sent with each heartbeat so the service can watch the fleet's shared limits. one options row per
// counter, moved by a single UPDATE so two workers can't lose each other's calls
final class Counters
{
    private const PREFIX = 'soldandsynced_count_';
    private const LEGACY = 'soldandsynced_counts'; // an earlier build kept all three in one array

    public static function bump(string $name, int $by = 1): void
    {
        global $wpdb;
        if (!function_exists('get_option') || !isset($wpdb) || $by === 0) {
            return;
        }
        $row = self::PREFIX . $name;
        if (self::add($row, $by)) {
            return;
        }
        // no row yet. a worker that inserts first wins, and the second try adds to its row
        if ((int) $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, $row, (string) $by)) > 0) {
            return;
        }
        self::add($row, $by);
    }

    private static function add(string $row, int $by): bool
    {
        global $wpdb;
        return (int) $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = option_value + %d WHERE option_name = %s', $wpdb->options, $by, $row)) > 0;
    }

    // every counter as it stands. read straight from the table, since the rows are moved behind the options cache
    public static function peek(): array
    {
        global $wpdb;
        $legacy = get_option(self::LEGACY, []);
        if (is_array($legacy) && $legacy !== []) {
            delete_option(self::LEGACY);
            foreach ($legacy as $name => $n) {
                self::bump((string) $name, (int) $n);
            }
        }
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like(self::PREFIX) . '%'), ARRAY_A);
        $out = [];
        foreach ($rows as $r) {
            $out[substr((string) $r['option_name'], strlen(self::PREFIX))] = max(0, (int) $r['option_value']);
        }
        return $out;
    }

    // the service has $sent, so take it off. calls counted since the read stay for the next heartbeat
    public static function settle(array $sent): void
    {
        global $wpdb;
        foreach ($sent as $name => $n) {
            if ((int) $n > 0) {
                $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = CASE WHEN option_value - %d > 0 THEN option_value - %d ELSE 0 END WHERE option_name = %s', $wpdb->options, (int) $n, (int) $n, self::PREFIX . $name));
            }
        }
    }
}
