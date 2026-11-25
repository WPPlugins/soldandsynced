<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\Catalogued;
use SoldAndSynced\Channels\Channel;
use SoldAndSynced\Channels\ChannelError;
use SoldAndSynced\Channels\RecentListings;

defined('ABSPATH') || exit;

// SKU to listing on each channel, refreshed hourly for the store and every 5 hours for Etsy and eBay.
// an exact SKU is the only automatic match. a title match is only suggested (Matcher) until accepted
final class Links
{
    // last_seen only moves forward. overlapping reads stamp rows with their start time, and a slower earlier read
    // must not put its older stamp on a row a later read saw, or that row would be marked gone
    public static function upsert(string $channel, array $listing, string $now): void
    {
        global $wpdb;
        $t = Schema::table('links');
        // strict MySQL rejects '' in an int column, NULLIF turns it into NULL
        $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (sku, channel, remote_id, title, last_qty, state, last_seen) VALUES (%s, %s, %s, %s, NULLIF(%s, ''), %s, %s)
             ON DUPLICATE KEY UPDATE title = VALUES(title), last_qty = VALUES(last_qty), state = VALUES(state), last_seen = GREATEST(last_seen, VALUES(last_seen))",
            $t,
            $listing['sku'],
            $channel,
            $listing['remote_id'],
            mb_substr((string) $listing['title'], 0, 500),
            $listing['qty'] === null ? '' : (string) (int) $listing['qty'],
            (string) $listing['state'],
            $now
        ));
    }

    // every listing of a channel the map links to some SKU
    public static function linked_ids(string $channel): array
    {
        global $wpdb;
        $t = Schema::table('links');
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT remote_id FROM %i WHERE channel = %s AND state <> 'gone'",
            $t,
            $channel
        )));
    }

    public static function remote_ids(string $channel, string $sku): array
    {
        global $wpdb;
        $t = Schema::table('links');
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT remote_id FROM %i WHERE channel = %s AND sku = %s AND state <> 'gone' ORDER BY last_seen DESC, remote_id DESC",
            $t,
            $channel,
            $sku
        )));
    }

    // rows not seen are marked gone only after a full pass, and a capped read removes nothing. the catalogue comes
    // from the same read, and a failed catalogue write never stops the map
    public static function refresh(Channel $ch): int
    {
        global $wpdb;
        $started = time(); // "refreshed at" is when the read began, so listings added during a long read count as newer
        $now = gmdate('Y-m-d H:i:s', $started);
        $name = $ch->name();
        $n = 0;
        $entries = $ch instanceof Catalogued ? $ch->catalog() : null;
        $lock = 'catalog:' . $name;
        $recording = $entries !== null && Catalog::ready() && Lock::acquire($lock, 0);
        $record = $recording;
        $complete = true;
        $vary = [];
        try {
            foreach ($entries ?? self::as_entries($ch->list_active()) as $entry) {
                if ($record) {
                    try {
                        $record = Catalog::record($name, $entry, $now);
                    } catch (\Throwable $e) {
                        $record = false;
                    }
                }
                foreach ($entry['links'] as $listing) {
                    if ($listing['sku'] === '' || $listing['remote_id'] === '') {
                        continue;
                    }
                    self::upsert($name, $listing, $now);
                    self::note_variation($name, $listing, $vary);
                    $n++;
                }
            }
            if ($record) {
                try {
                    Catalog::sweep($name, $now);
                } catch (\Throwable $e) {
                    // the map's own sweep below still runs
                }
            }
        } catch (ChannelError $e) {
            if (!$e->capped) {
                throw $e;
            }
            // more listings than one read covers, so "not seen" proves nothing and neither sweep runs. it still counts
            // as the latest read, so the next is due as usual and a sale's lookup asks only for changes since
            $complete = false;
            Log::warn($e->getMessage() . '. Those are up to date; nothing was marked gone or removed on this read.', $name);
            self::set_capped($name, $e->getMessage());
            Attention::add('capped', "capped:{$name}", $e->getMessage() . ". Listings past that point aren't linked, so a sale elsewhere of one of their SKUs can't be synced to " . Alerts::name($name) . '. Each such sale is listed here to check by hand.', null, $name);
        } finally {
            if ($recording) {
                Lock::release($lock);
            }
        }
        self::revived($ch, $vary);
        if ($complete) {
            $t = Schema::table('links');
            $wpdb->query($wpdb->prepare("UPDATE %i SET state = 'gone' WHERE channel = %s AND last_seen < %s", $t, $name, $now));
            self::set_capped($name, null);
            self::flag_duplicates($name);
        }
        Settings::set_in('links_refreshed', $name, $started);
        return $n;
    }

    private const CAPPED = 'soldandsynced_links_capped';

    // channel => why its last full read stopped short, while it did
    private static function set_capped(string $channel, ?string $why): void
    {
        $capped = get_option(self::CAPPED, []);
        $capped = is_array($capped) ? $capped : [];
        if ($why === null && !isset($capped[$channel])) {
            return;
        }
        if ($why === null) {
            unset($capped[$channel]);
        } else {
            $capped[$channel] = $why;
        }
        update_option(self::CAPPED, $capped, false);
    }

    // for a channel that only lists SKU rows. each is its own entry with nothing for the catalogue
    private static function as_entries(iterable $listings): iterable
    {
        foreach ($listings as $listing) {
            yield ['links' => [$listing]];
        }
    }

    private const MISSES = 'soldandsynced_link_misses';

    // a SKU a sale needs that the map lacks (or has only at $exclude, an ended listing), found without re-reading
    // every listing each time, since eBay's daily limit is shared and many SKUs just aren't listed everywhere
    public static function lookup(Channel $ch, string $sku, string $exclude = ''): array
    {
        $found = self::look($ch, $sku, $exclude);
        if (!$found && $exclude === '') {
            self::past_cap($ch->name(), $sku);
        }
        return $found;
    }

    private static function past_cap(string $channel, string $sku): void
    {
        $capped = get_option(self::CAPPED, []);
        if (!is_array($capped) || !isset($capped[$channel])) {
            return;
        }
        $n = Alerts::name($channel);
        Attention::add('capped', "capped:{$channel}:" . strtolower(trim($sku)), sprintf("SKU %s sold, but %s has more active listings than one read covers and this SKU wasn't in the part that was read, so nothing was changed there. If it's listed on %s, end or lower it there by hand.", $sku, $n, $n), $sku, $channel);
    }

    private static function look(Channel $ch, string $sku, string $exclude): array
    {
        $name = $ch->name();
        $key = strtolower(trim($sku));
        $misses = get_option(self::MISSES, []);
        $misses = is_array($misses) ? $misses : [];
        $live = static fn(): array => array_values(array_filter(self::remote_ids($name, $sku), static fn($id) => $id !== $exclude));
        $ids = static fn(): array => $live() ?: self::recently_gone($name, $sku, $exclude);
        if (time() - (int) ($misses[$name][$key] ?? 0) < 120) {
            return $ids();
        }
        $last = (int) (Settings::get('links_refreshed', [])[$name] ?? 0);
        // listings dropped for a missed read aren't in the map, and only a full read finds the older ones
        $dropped = in_array($name, Settings::MARKETS, true) && time() - $last > Scheduler::KEEP_LISTINGS;
        $recent = !$dropped && $ch instanceof RecentListings ? $ch->list_recent($last - 300) : null;
        if ($recent === null) {
            if (time() - $last <= 120) {
                return $ids(); // a full read just ran. never more than one every 2 minutes, and no miss recorded
            }
            // a dropped map's read is the overdue scheduled one, which paused fills never stop
            if ($name === 'ebay' && !$dropped && Settings::flag('ebay_fills_paused', false)) {
                throw new ChannelError("eBay's shared daily call limit is running low, so SKU {$sku} can't be looked for there yet; will retry", ChannelError::TRANSIENT); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the log and alerts, escaped wherever it is shown
            }
            self::refresh($ch);
        } else {
            $now = gmdate('Y-m-d H:i:s');
            $vary = [];
            foreach ($recent as $listing) {
                if ($listing['sku'] !== '' && $listing['remote_id'] !== '') {
                    self::upsert($name, $listing, $now);
                    self::note_variation($name, $listing, $vary);
                }
            }
            self::revived($ch, $vary);
        }
        $found = $ids();
        if (!$found) {
            $misses[$name][$key] = time();
            $misses[$name] = array_filter($misses[$name], static fn($t) => time() - (int) $t < 3600);
            update_option(self::MISSES, $misses, false);
        }
        return $found;
    }

    // a marketplace listing read active whose count isn't in the listing list (variations), by listing and SKU
    private static function note_variation(string $channel, array $listing, array &$vary): void
    {
        if ($listing['qty'] === null && in_array($channel, Settings::MARKETS, true)) {
            $vary[$listing['remote_id'] . '|' . strtolower(trim((string) $listing['sku']))] = $listing;
        }
    }

    // variations the plugin switched off that read active again while the store still has the SKU at 0: the seller
    // relisted the listing for another size, and Etsy brought these back with their old counts (#64)
    private static function revived(Channel $ch, array $vary): void
    {
        global $wpdb;
        if ($vary === []) {
            return;
        }
        $name = $ch->name();
        $t = Schema::table('actions');
        $ids = array_values(array_unique(array_map(static fn(array $l): string => (string) $l['remote_id'], $vary)));
        foreach (array_chunk($ids, 200) as $chunk) {
            // the latest end the plugin applied per SKU on each of these listings
            $args = [$t, $name, ...$chunk];
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT id, remote_id, sku FROM %i WHERE target = %s AND state = 'applied' AND decision = 'end' AND remote_id IN (" . implode(',', array_fill(0, count($chunk), '%s')) . ') ORDER BY id', ...$args), ARRAY_A);
            $ended = [];
            foreach ($rows as $r) {
                $ended[$r['remote_id'] . '|' . strtolower(trim((string) $r['sku']))] = (int) $r['id'];
            }
            foreach ($ended as $key => $id) {
                if (!isset($vary[$key])) {
                    continue;
                }
                try {
                    self::switch_off_again($ch, $vary[$key], $id);
                } catch (\Throwable $e) {
                    Log::warn(sprintf("%s listing %s came back with SKU %s, but it couldn't be checked: %s", Alerts::name($name), $vary[$key]['remote_id'], $vary[$key]['sku'], $e->getMessage()), $name);
                }
            }
        }
    }

    // its sale's end queued again, so it goes the normal way and shows in Activity under that sale
    private static function switch_off_again(Channel $ch, array $l, int $ended): void
    {
        global $wpdb;
        $name = $ch->name();
        $sku = (string) $l['sku'];
        $store = Channels\Woo::live($sku);
        if ($store === null || $store['qty'] !== 0) {
            return; // the store has some, or doesn't count it. a difference is the mismatch check's to report
        }
        $t = Schema::table('actions');
        $busy = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE target = %s AND sku = %s AND state IN ('pending','retry')", $t, $name, $sku));
        if ($busy > 0) {
            return;
        }
        $live = $ch->read((string) $l['remote_id'], $sku);
        if ($live['state'] !== 'active' || (int) ($live['qty'] ?? 0) <= 0) {
            return;
        }
        $a = Runner::load($ended);
        if ($a === null) {
            return;
        }
        Capture::queue_listing(['qty_sold' => (int) $live['qty'], 'created_at' => gmdate('Y-m-d H:i:s')] + $a, (string) $l['remote_id'], (string) $a['title'], 'back' . time());
        Log::info(sprintf("%s listing %s is back on sale with %d of SKU %s, which the store has had at 0 since it sold, so it's switched off again", Alerts::name($name), $l['remote_id'], (int) $live['qty'], $sku), $name);
    }

    // two scheduled marketplace reads, so a listing one read skipped is covered until the next read sees it again
    private const RECENTLY_GONE = 2 * 18000 + 600;

    private static function recently_gone(string $channel, string $sku, string $exclude): array
    {
        global $wpdb;
        $t = Schema::table('links');
        $ids = array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT remote_id FROM %i WHERE channel = %s AND sku = %s AND state = 'gone' AND last_seen >= %s ORDER BY last_seen DESC, remote_id DESC",
            $t,
            $channel,
            $sku,
            gmdate('Y-m-d H:i:s', time() - self::RECENTLY_GONE)
        )));
        return array_values(array_filter($ids, static fn(string $id): bool => $id !== $exclude));
    }

    // after a full marketplace read, a single-SKU listing whose count differs from the store's live count, with
    // nothing in flight on that SKU, gets one Attention item, keyed by the difference so a handled one stays handled
    public static function mismatches(string $channel, int $read_from): int
    {
        global $wpdb;
        if (!in_array($channel, Settings::MARKETS, true)) {
            return 0;
        }
        $t = Schema::table('links');
        $a = Schema::table('actions');
        $e = Schema::table('events');
        // the store's count from the map (at most an hour old) rules most SKUs out cheaply. only a difference there
        // is re-read live
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT m.sku, m.remote_id, m.last_qty, w.last_qty AS wc_qty FROM %i m LEFT JOIN %i w ON w.channel = 'wc' AND w.sku = m.sku AND w.state <> 'gone'
             WHERE m.channel = %s AND m.state <> 'gone' AND m.last_qty IS NOT NULL AND m.last_seen >= %s
             AND m.remote_id NOT IN (SELECT remote_id FROM %i WHERE channel = %s AND state <> 'gone' GROUP BY remote_id HAVING COUNT(*) > 1)",
            $t,
            $t,
            $channel,
            gmdate('Y-m-d H:i:s', $read_from),
            $t,
            $channel
        ), ARRAY_A);
        $quiet = gmdate('Y-m-d H:i:s', min($read_from, time()) - 900);
        $n = 0;
        foreach ($rows as $r) {
            $sku = (string) $r['sku'];
            if ($r['wc_qty'] !== null && (int) $r['wc_qty'] === (int) $r['last_qty']) {
                continue;
            }
            $store = Channels\Woo::live($sku);
            if ($store === null || $store['qty'] === null || (int) $store['qty'] === (int) $r['last_qty']) {
                continue;
            }
            $busy = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE sku = %s AND (state IN ('pending','retry') OR updated_at >= %s)",
                $a,
                $sku,
                $quiet
            )) + (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE sku = %s AND created_at >= %s', $e, $sku, $quiet));
            if ($busy > 0) {
                continue; // a sale or sync is moving these counts, look again next time
            }
            $have = (int) $store['qty'];
            $there = (int) $r['last_qty'];
            Attention::add(
                'mismatch',
                "mismatch:{$channel}:{$sku}:" . ($have - $there),
                sprintf('SKU %s: %d in your store, %d on %s (listing %s). Sales keep the counts in step but can\'t fix a difference that was already there: set the right count by hand.', $sku, $have, $there, Alerts::name($channel), $r['remote_id']),
                $sku,
                $channel,
                [],
                true
            );
            $n++;
        }
        return $n;
    }

    // read as not for sale, so out of the map until a refresh sees it active again
    public static function mark_gone(string $channel, string $remote_id): void
    {
        global $wpdb;
        $wpdb->update(Schema::table('links'), ['state' => 'gone'], ['channel' => $channel, 'remote_id' => $remote_id]);
    }

    // by the count last read, null when the map can't say
    public static function sold_out(string $channel, string $remote_id, string $sku, int $qty): ?bool
    {
        global $wpdb;
        $t = Schema::table('links');
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT last_qty, state FROM %i WHERE channel = %s AND remote_id = %s AND sku = %s LIMIT 1', $t, $channel, $remote_id, $sku), ARRAY_A);
        $r = $rows[0] ?? null;
        if ($r === null) {
            return null;
        }
        if ($r['state'] === 'gone') {
            return true;
        }
        return $r['last_qty'] === null ? null : (int) $r['last_qty'] <= max(1, $qty);
    }

    // just that SKU, since an Etsy listing with variations may still sell its others
    public static function mark_sku_gone(string $channel, string $remote_id, string $sku): void
    {
        global $wpdb;
        $wpdb->update(Schema::table('links'), ['state' => 'gone'], ['channel' => $channel, 'remote_id' => $remote_id, 'sku' => $sku]);
    }

    // told once per SKU, and its own key so a sale's own duplicate item still gets filed
    public static function flag_duplicates(string $channel): int
    {
        global $wpdb;
        if (!in_array($channel, Settings::MARKETS, true)) {
            return 0;
        }
        $t = Schema::table('links');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT sku, GROUP_CONCAT(DISTINCT remote_id) AS ids FROM %i WHERE channel = %s AND state <> 'gone' GROUP BY sku HAVING COUNT(DISTINCT remote_id) > 1",
            $t,
            $channel
        ), ARRAY_A);
        $n = Alerts::name($channel);
        foreach ($rows as $r) {
            $sku = (string) $r['sku'];
            $ids = array_values(array_filter(explode(',', (string) $r['ids']), 'strlen'));
            sort($ids, SORT_STRING);
            Attention::add(
                'duplicate',
                "listed_twice:{$channel}:{$sku}",
                sprintf('SKU %s is on %d %s listings (%s). A sale can leave one of them for sale after the item is gone, so end the extra listings or give each its own SKU.', $sku, count($ids), $n, implode(', ', $ids)),
                $sku,
                $channel,
                [],
                true
            );
        }
        return count($rows);
    }

    public static function summary(): array
    {
        global $wpdb;
        $t = Schema::table('links');
        $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT sku, GROUP_CONCAT(DISTINCT channel) AS chans FROM %i WHERE state <> 'gone' GROUP BY sku", $t), ARRAY_A);
        $all = 0;
        $market_only = 0;
        $both_markets = 0;
        $store_only = 0;
        $partial = 0;
        foreach ($rows as $r) {
            $c = explode(',', (string) $r['chans']);
            $has_wc = in_array('wc', $c, true);
            $markets = count(array_intersect($c, ['etsy', 'ebay']));
            if ($has_wc && $markets === 2) {
                $all++;
            } elseif (!$has_wc && $markets === 2) {
                $both_markets++; // synced between Etsy and eBay with no store product, so linked all the same
            } elseif (!$has_wc) {
                $market_only++;
            } elseif ($markets === 0) {
                $store_only++;
            } else {
                $partial++;
            }
        }
        return ['skus' => count($rows), 'all_three' => $all, 'store_and_one' => $partial, 'etsy_and_ebay' => $both_markets, 'store_only' => $store_only, 'marketplace_only' => $market_only];
    }

    public static function table_rows(int $limit = 300, int $offset = 0, string $filter = ''): array
    {
        global $wpdb;
        $t = Schema::table('links');
        $like = $filter === '' ? '' : '%' . $wpdb->esc_like($filter) . '%'; // '' shows every SKU
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT sku, MAX(title) AS title,
                    MAX(CASE WHEN channel='wc' THEN remote_id END) AS wc,
                    MAX(CASE WHEN channel='etsy' THEN remote_id END) AS etsy,
                    MAX(CASE WHEN channel='ebay' THEN remote_id END) AS ebay,
                    MAX(CASE WHEN channel='wc' THEN last_qty END) AS wc_qty,
                    MAX(CASE WHEN channel='etsy' THEN last_qty END) AS etsy_qty,
                    MAX(CASE WHEN channel='ebay' THEN last_qty END) AS ebay_qty,
                    COUNT(DISTINCT CASE WHEN channel='etsy' THEN remote_id END) AS etsy_n,
                    COUNT(DISTINCT CASE WHEN channel='ebay' THEN remote_id END) AS ebay_n
             FROM %i WHERE state <> 'gone' AND (%s = '' OR sku LIKE %s OR title LIKE %s) GROUP BY sku ORDER BY sku LIMIT %d OFFSET %d",
            $t,
            $like,
            $like,
            $like,
            $limit,
            $offset
        ), ARRAY_A);
        return $rows;
    }
}
