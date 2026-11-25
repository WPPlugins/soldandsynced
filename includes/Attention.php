<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// things a person should look at: a reversal that put stock back, a SKU listed twice, an unverified write
final class Attention
{
    // $once: never file the same key again, even after it was handled, so a known difference stays handled
    // true when it filed the item, false when one was already there
    public static function add(string $kind, string $dedupe_key, string $message, ?string $sku = null, ?string $channel = null, array $details = [], bool $once = false): bool
    {
        global $wpdb;
        $t = Schema::table('attention');
        $dedupe_key = mb_substr($dedupe_key, 0, 191); // as stored, so a long SKU still matches its open item
        $open = $once
            ? $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key = %s LIMIT 1', $t, $dedupe_key))
            : $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key = %s AND resolved_at IS NULL LIMIT 1', $t, $dedupe_key));
        if ($open) {
            return false;
        }
        $wpdb->insert($t, [
            'kind' => $kind,
            'dedupe_key' => $dedupe_key,
            'sku' => $sku,
            'channel' => $channel,
            'message' => Redact::text($message),
            'details' => $details ? (string) wp_json_encode($details) : null,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        return true;
    }

    // the open item under $dedupe_key reads $message from now on. a handled one is left as it was
    public static function reword(string $dedupe_key, string $message): void
    {
        global $wpdb;
        $t = Schema::table('attention');
        $wpdb->update($t, ['message' => Redact::text($message)], ['dedupe_key' => mb_substr($dedupe_key, 0, 191), 'resolved_at' => null]);
    }

    public static function open(int $limit = 200): array
    {
        global $wpdb;
        $t = Schema::table('attention');
        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE resolved_at IS NULL ORDER BY id DESC LIMIT %d', $t, $limit), ARRAY_A);
    }

    public static function count_open(): int
    {
        global $wpdb;
        $t = Schema::table('attention');
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE resolved_at IS NULL', $t));
    }

    // filed and marked handled, with nothing open under that key since
    public static function handled(string $dedupe_key): bool
    {
        global $wpdb;
        $t = Schema::table('attention');
        $resolved = (array) $wpdb->get_col($wpdb->prepare('SELECT resolved_at FROM %i WHERE dedupe_key = %s', $t, mb_substr($dedupe_key, 0, 191)));
        return $resolved !== [] && !in_array(null, $resolved, true);
    }

    public static function resolve_key(string $dedupe_key): void
    {
        global $wpdb;
        $t = Schema::table('attention');
        $wpdb->query($wpdb->prepare('UPDATE %i SET resolved_at = %s WHERE dedupe_key = %s AND resolved_at IS NULL', $t, gmdate('Y-m-d H:i:s'), mb_substr($dedupe_key, 0, 191)));
    }

    public static function resolve_kind(string $kind): void
    {
        global $wpdb;
        $t = Schema::table('attention');
        $wpdb->query($wpdb->prepare('UPDATE %i SET resolved_at = %s WHERE kind = %s AND resolved_at IS NULL', $t, gmdate('Y-m-d H:i:s'), $kind));
    }

    // the dedupe key comes back because a banner for the same problem shares it
    public static function resolve(int $id): ?string
    {
        global $wpdb;
        $t = Schema::table('attention');
        $key = $wpdb->get_var($wpdb->prepare('SELECT dedupe_key FROM %i WHERE id = %d', $t, $id));
        $wpdb->update($t, ['resolved_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
        return is_string($key) ? $key : null;
    }
}
