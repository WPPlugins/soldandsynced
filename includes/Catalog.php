<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// every listing as last read, SKU or not, since the link map only knows listings with a SKU. filled by
// the same read as the links (Links::refresh), so it costs no extra calls
final class Catalog
{

    // a paused copy never upgrades its tables, so the table may be missing
    public static function ready(): bool
    {
        return Schema::version() >= 3;
    }

    // false when the row couldn't be written, and the caller stops recording for this pass
    public static function record(string $channel, array $entry, string $now): bool
    {
        global $wpdb;
        $remote_id = (string) ($entry['remote_id'] ?? '');
        if ($remote_id === '') {
            return true;
        }
        $links = array_values((array) ($entry['links'] ?? []));
        $title = mb_substr((string) ($entry['title'] ?? ''), 0, 500);
        $image = (string) ($entry['image'] ?? '');
        $t = Schema::table('catalog');
        // strict MySQL rejects '' in a number column, NULLIF turns it into NULL
        $price = isset($entry['price']) ? number_format((float) $entry['price'], 2, '.', '') : '';
        $qty = isset($entry['qty']) ? (string) (int) $entry['qty'] : '';
        // a read with no photo address (Etsy's) keeps the one Photos found for it separately
        $ok = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (channel, remote_id, sku, skus, title, key_hash, price, currency, qty, variations, image_url, image_key, last_seen)
             VALUES (%s, %s, %s, %d, %s, %s, NULLIF(%s, ''), %s, NULLIF(%s, ''), %d, %s, %s, %s)
             ON DUPLICATE KEY UPDATE sku = VALUES(sku), skus = VALUES(skus), title = VALUES(title), key_hash = VALUES(key_hash), price = VALUES(price),
             currency = VALUES(currency), qty = VALUES(qty), variations = VALUES(variations),
             image_url = CASE WHEN VALUES(image_url) = '' THEN image_url ELSE VALUES(image_url) END,
             image_key = CASE WHEN VALUES(image_url) = '' THEN image_key ELSE VALUES(image_key) END, last_seen = VALUES(last_seen)",
            $t,
            $channel,
            $remote_id,
            count($links) === 1 ? (string) $links[0]['sku'] : '', // several SKUs (an Etsy listing's variations) means no one SKU to show
            count($links),
            $title,
            Matcher::key_hash($title),
            $price,
            mb_substr((string) ($entry['currency'] ?? ''), 0, 3),
            $qty,
            empty($entry['variations']) ? 0 : 1,
            $image,
            $image === '' ? '' : sha1($image),
            $now
        ));
        return $ok !== false;
    }

    // so a SKU just given to a listing is known here at once, without waiting for the next read
    public static function set_sku(string $channel, string $remote_id, string $sku): ?array
    {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        $t = Schema::table('catalog');
        $wpdb->update($t, ['sku' => $sku, 'skus' => 1], ['channel' => $channel, 'remote_id' => $remote_id]);
        $row = $wpdb->get_row($wpdb->prepare('SELECT title, qty FROM %i WHERE channel = %s AND remote_id = %s', $t, $channel, $remote_id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    // only after a complete pass, since listings it didn't see have gone
    public static function sweep(string $channel, string $now): int
    {
        global $wpdb;
        $t = Schema::table('catalog');
        return (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE channel = %s AND last_seen < %s', $t, $channel, $now));
    }

    // when a channel is disconnected or its data got too old to keep
    public static function forget(string $channel): void
    {
        global $wpdb;
        if (!self::ready()) {
            return;
        }
        $wpdb->delete(Schema::table('catalog'), ['channel' => $channel]);
    }

    public static function counts(): array
    {
        global $wpdb;
        $t = Schema::table('catalog');
        $out = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT channel, COUNT(*) AS n, SUM(CASE WHEN skus = 0 THEN 1 ELSE 0 END) AS bare FROM %i GROUP BY channel', $t), ARRAY_A) as $r) {
            $out[(string) $r['channel']] = ['listings' => (int) $r['n'], 'no_sku' => (int) $r['bare']];
        }
        return $out;
    }

    // a catalogue row as the Matcher gets them, or null when the listing is gone
    public static function find(string $channel, string $remote_id): ?array
    {
        global $wpdb;
        $t = Schema::table('catalog');
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, channel, remote_id, sku, skus, title, key_hash, price, currency, qty, variations, image_url, image_hash FROM %i WHERE channel = %s AND remote_id = %s', $t, $channel, $remote_id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    // listings on other channels, no variations and at most one SKU (a store product with its SKU can partner).
    // same title first, then by title. $q is words that must all be in the title
    public static function partners(array $listing, string $q = '', int $limit = 50, int $offset = 0): array
    {
        global $wpdb;
        $t = Schema::table('catalog');
        // up to six words, a LIKE pattern each, '' for a slot with no word
        $w = array_pad(array_map(
            static fn($word): string => '%' . $wpdb->esc_like(mb_substr((string) $word, 0, 60, 'UTF-8')) . '%',
            array_values(array_slice(array_filter((array) preg_split('/\s+/u', trim($q))), 0, 6))
        ), 6, '');
        $hash = (string) $listing['key_hash'] !== '' ? (string) $listing['key_hash'] : '-'; // '' means no words, not a title to share
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, channel, remote_id, sku, skus, title, key_hash, price, currency, qty, variations, image_url, image_hash FROM %i
             WHERE channel <> %s AND variations = 0 AND skus <= 1
             AND (%s = '' OR title LIKE %s) AND (%s = '' OR title LIKE %s) AND (%s = '' OR title LIKE %s)
             AND (%s = '' OR title LIKE %s) AND (%s = '' OR title LIKE %s) AND (%s = '' OR title LIKE %s)
             ORDER BY CASE WHEN key_hash = %s THEN 0 ELSE 1 END, title, channel, remote_id LIMIT %d OFFSET %d",
            $t,
            (string) $listing['channel'],
            $w[0], $w[0], $w[1], $w[1], $w[2], $w[2], $w[3], $w[3], $w[4], $w[4], $w[5], $w[5],
            $hash,
            $limit,
            $offset
        ), ARRAY_A);
    }

    // listings with no SKU at all, by title so the same item on two channels sits together. $except is
    // catalogue row ids a suggestion already covers
    public static function unmatched(int $limit = 200, int $offset = 0, array $except = []): array
    {
        global $wpdb;
        $t = Schema::table('catalog');
        $ids = array_map('intval', $except) ?: [0]; // ids start at 1, so [0] leaves nothing out
        $args = [$t, ...$ids, $limit, $offset];
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT channel, remote_id, title, price, currency, qty, variations, image_url FROM %i WHERE skus = 0 AND id NOT IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') ORDER BY title, channel, remote_id LIMIT %d OFFSET %d',
            ...$args
        ), ARRAY_A);
    }
}
