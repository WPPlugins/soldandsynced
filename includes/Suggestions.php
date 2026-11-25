<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\Registry;
use SoldAndSynced\Channels\SkuWriter;

defined('ABSPATH') || exit;

// worked out from the last read when Matches opens. only the seller's "not the same item" answers are stored
final class Suggestions
{
    public const LABEL = ['wc' => 'your store', 'etsy' => 'Etsy', 'ebay' => 'eBay'];

    private const SKU_MAX = ['etsy' => 32, 'ebay' => 50];

    private const SKU_CHARS = '/^[A-Za-z0-9._-]{1,50}$/';

    // a paused copy never upgrades its tables
    public static function ready(): bool
    {
        return Schema::version() >= 4;
    }

    public static function prefix(): string
    {
        return (string) Settings::get('sku_prefix', 'SS-');
    }

    // shape as Matcher::buckets() gives it
    public static function compute(): array
    {
        global $wpdb;
        $none = ['suggested' => [], 'why' => [], 'rows' => []];
        if (!self::ready()) {
            return $none;
        }
        $t = Schema::table('catalog');
        // most stores most of the time have a SKU on every listing and nothing to work out
        $open = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE variations = 0 AND skus = 0 AND key_hash <> ''", $t));
        if ($open === 0) {
            return $none;
        }
        // a photo waits to be compared only where photos can be compared at all
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, channel, remote_id, sku, title, key_hash, price, currency, qty, image_url, image_hash,
             (%d = 1 AND ((image_key <> '' AND hashed_key <> image_key) OR (channel = 'etsy' AND image_key = '' AND hashed_key = ''))) AS photo_pending
             FROM %i WHERE variations = 0 AND key_hash <> ''",
            Photos::available() ? 1 : 0,
            $t
        ), ARRAY_A);
        return Matcher::buckets($rows, ['prefix' => self::prefix(), 'rejected' => self::rejected(), 'busy' => SkuJobs::busy()]);
    }

    // catalogue rows whose first photo has a say in a suggestion. $pending: only the ones not compared yet, and none
    // where photos can't be compared
    public static function photo_rows(bool $pending = false): array
    {
        global $wpdb;
        if ($pending && !Photos::available()) {
            return [];
        }
        $ids = self::compute()['rows'];
        if (!$ids || !$pending) {
            return $ids;
        }
        $t = Schema::table('catalog');
        // not compared yet: a photo address not fingerprinted, or an Etsy listing whose address wasn't asked for
        $args = [$t, ...array_map('intval', $ids)];
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ") AND ((image_key <> '' AND hashed_key <> image_key) OR (channel = 'etsy' AND image_key = '' AND hashed_key = ''))",
            ...$args
        )));
    }

    public static function rejected(): array
    {
        global $wpdb;
        $t = Schema::table('rejects');
        return array_fill_keys(array_map('strval', (array) $wpdb->get_col($wpdb->prepare('SELECT group_key FROM %i', $t))), true);
    }

    public static function reject(string $group_key): void
    {
        global $wpdb;
        if (!isset(self::rejected()[$group_key])) {
            $wpdb->insert(Schema::table('rejects'), ['group_key' => $group_key, 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
    }

    public static function unreject(string $group_key): void
    {
        global $wpdb;
        $wpdb->delete(Schema::table('rejects'), ['group_key' => $group_key]);
    }

    // group id => reason. checked when the page is shown and again when Accept is pressed
    public static function blockers(array $groups): array
    {
        global $wpdb;
        $out = [];
        $skus = array_values(array_unique(array_map(static fn(array $g): string => (string) $g['sku'], $groups)));
        // channel => lower-case SKU => listing ids, from the link map
        $at = [];
        $t = Schema::table('links');
        foreach (array_chunk($skus, 200) as $chunk) {
            $args = [$t, ...$chunk];
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT channel, sku, remote_id FROM %i WHERE state <> 'gone' AND sku IN (" . implode(',', array_fill(0, count($chunk), '%s')) . ')', ...$args), ARRAY_A);
            foreach ($rows as $r) {
                $at[$r['channel']][mb_strtolower(trim((string) $r['sku']), 'UTF-8')][] = (string) $r['remote_id'];
            }
        }
        $filling = self::filling($skus);
        $taken = []; // new SKUs an earlier group in this call keeps
        foreach ($groups as $g) {
            $sku = (string) $g['sku'];
            $key = mb_strtolower(trim($sku), 'UTF-8');
            $members = [];
            foreach ($g['members'] as $m) {
                $members[$m['channel']] = (string) $m['remote_id'];
            }
            foreach ($g['writes'] as $ref) {
                [$channel, $remote_id] = explode(':', $ref, 2);
                $label = self::LABEL[$channel] ?? $channel;
                $max = self::SKU_MAX[$channel] ?? 0;
                if ($max > 0 && mb_strlen($sku, 'UTF-8') > $max) {
                    $out[$g['id']] = $g['new']
                        ? sprintf('SKU %s is longer than %s takes (%d characters). Use a shorter one.', $sku, ucfirst($label), $max)
                        : sprintf('SKU %s is longer than %s takes (%d characters). Shorten it in %s, then refresh.', $sku, ucfirst($label), $max, self::LABEL[$g['from'][0] ?? 'wc'] ?? 'your store');
                    continue 2;
                }
                $ch = Registry::get($channel);
                if (!$ch instanceof SkuWriter || !$ch->ready()) {
                    $out[$g['id']] = ucfirst($label) . " isn't connected.";
                    continue 2;
                }
            }
            // the SKU on another listing of a channel this group is on would be a duplicate
            foreach ($members as $channel => $remote_id) {
                $others = array_values(array_diff($at[$channel][$key] ?? [], [$remote_id]));
                if ($others) {
                    $label = self::LABEL[$channel] ?? $channel;
                    $out[$g['id']] = $g['new']
                        ? sprintf(empty($g['custom']) ? 'The new SKU %s is already in use in %s. Change what new SKUs start with.' : 'SKU %s is already in use in %s. Pick another.', $sku, $label)
                        : sprintf('SKU %s is already on another listing in %s (%s), so these can\'t all be the same item.', $sku, $label, $others[0]);
                    continue 2;
                }
            }
            if (!empty($g['new'])) {
                $why = self::new_sku_taken($g, $key, $members, $at, $filling, $taken);
                if ($why !== null) {
                    $out[$g['id']] = $why;
                    continue;
                }
                $taken[$key] = true;
            }
        }
        return $out;
    }

    // a new SKU must be new everywhere, or the next sale of whatever already has it ends these listings too
    private static function new_sku_taken(array $g, string $key, array $members, array $at, array $filling, array $taken): ?string
    {
        $sku = (string) $g['sku'];
        $in_use = static fn(string $where): string => sprintf(empty($g['custom']) ? 'The new SKU %s is already in use in %s. Change what new SKUs start with.' : 'SKU %s is already in use in %s. Pick another.', $sku, $where);
        foreach ($at as $channel => $by_sku) {
            if (!isset($members[$channel]) && !empty($by_sku[$key])) {
                return $in_use(self::LABEL[$channel] ?? $channel);
            }
        }
        $product = (int) wc_get_product_id_by_sku($sku); // a product added since the hourly read isn't in the map yet
        if ($product > 0 && (string) $product !== ($members['wc'] ?? '')) {
            return $in_use(self::LABEL['wc']);
        }
        if (array_diff($filling[$key] ?? [], $g['writes'])) {
            return sprintf(empty($g['custom']) ? 'The new SKU %s is still being filled in on another listing. Change what new SKUs start with.' : 'SKU %s is still being filled in on another listing. Pick another.', $sku);
        }
        if (isset($taken[$key])) {
            return sprintf('SKU %s is picked for two different items here. Pick another for one of them.', $sku);
        }
        return null;
    }

    // lower-case SKU => 'channel:remote_id' of each listing still waiting to get it
    private static function filling(array $skus): array
    {
        global $wpdb;
        $out = [];
        if (!$skus || !SkuJobs::ready()) {
            return $out;
        }
        $t = Schema::table('sku_jobs');
        foreach (array_chunk($skus, 200) as $chunk) {
            $args = [$t, ...$chunk];
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT channel, remote_id, sku FROM %i WHERE state = 'queued' AND sku IN (" . implode(',', array_fill(0, count($chunk), '%s')) . ')', ...$args), ARRAY_A);
            foreach ($rows as $r) {
                $out[mb_strtolower(trim((string) $r['sku']), 'UTF-8')][] = $r['channel'] . ':' . $r['remote_id'];
            }
        }
        return $out;
    }

    private static function gate(): ?string
    {
        if (!self::ready() || !SkuJobs::ready() || Plugin::is_copy()) {
            return 'Nothing was changed: this site can\'t fill in SKUs.';
        }
        return null;
    }

    // the store's product gets its SKU at once and marketplace listings are queued. a suggestion changed since the
    // page was shown isn't acted on. $skus: group id => a typed SKU, used only where no listing has one
    public static function accept(array $ids, array $skus = []): array
    {
        $out = ['accepted' => 0, 'queued' => 0, 'changed' => 0, 'blocked' => [], 'error' => self::gate()];
        if ($out['error'] !== null) {
            return $out;
        }
        // one accept at a time, so a double click finds the first one's work already done
        $ran = Lock::with('match-accept', static function () use ($ids, $skus, &$out): bool {
            $now = array_column(self::compute()['suggested'], null, 'id');
            $wanted = [];
            foreach (array_unique(array_map('strval', $ids)) as $id) {
                if (isset($now[$id])) {
                    $wanted[$id] = $now[$id];
                    $typed = trim((string) ($skus[$id] ?? ''));
                    if ($wanted[$id]['new'] && $typed !== '' && $typed !== $wanted[$id]['sku']) {
                        if (!preg_match(self::SKU_CHARS, $typed)) {
                            $out['blocked'][] = $wanted[$id]['title'] . ': a SKU can use letters, numbers, - _ and . only.';
                            unset($wanted[$id]);
                            continue;
                        }
                        $wanted[$id]['sku'] = $typed;
                        $wanted[$id]['custom'] = true;
                    }
                } else {
                    $out['changed']++;
                }
            }
            $blockers = self::blockers(array_values($wanted));
            foreach ($wanted as $id => $g) {
                if (isset($blockers[$id])) {
                    $out['blocked'][] = $g['title'] . ': ' . $blockers[$id];
                    continue;
                }
                self::apply($g, $out);
            }
            return true;
        }, 5);
        if ($ran === null) {
            $out['error'] = 'Another accept is still running. Try again in a moment.';
        }
        return $out;
    }

    // built from the catalogue, taking only which listings from the request. the seller judges, so titles, price and photos
    // don't count, but variations, two on one channel or two SKUs can't link. gives the group or why not
    public static function manual_group(array $refs, string $typed_sku = ''): array
    {
        $refs = array_values(array_unique(array_map('strval', $refs)));
        if (count($refs) < 2) {
            return ['group' => null, 'error' => 'Pick at least one listing to pair it with.'];
        }
        $members = [];
        $channels = [];
        foreach ($refs as $ref) {
            $parts = explode(':', $ref, 2);
            $row = count($parts) === 2 && in_array($parts[0], Matcher::ORDER, true) ? Catalog::find($parts[0], $parts[1]) : null;
            if ($row === null) {
                return ['group' => null, 'error' => 'One of those listings is no longer in the list. Refresh the matches and start again.'];
            }
            $label = self::LABEL[$row['channel']];
            if (isset($channels[$row['channel']])) {
                return ['group' => null, 'error' => sprintf('You picked two listings on %s. Pick one per channel.', $label)];
            }
            $channels[$row['channel']] = true;
            if (!empty($row['variations']) || (int) $row['skus'] > 1) {
                return ['group' => null, 'error' => sprintf('Listing %s on %s has variations, so it can\'t be linked here. Give each variation its own SKU.', $row['remote_id'], $label)];
            }
            $members[] = $row;
        }
        $have = [];
        foreach ($members as $m) {
            if (trim((string) $m['sku']) !== '') {
                $have[mb_strtolower(trim((string) $m['sku']), 'UTF-8')] = trim((string) $m['sku']);
            }
        }
        if (count($have) > 1) {
            return ['group' => null, 'error' => sprintf('These listings already have different SKUs (%s). A SKU that is there is never changed, so they can\'t be linked as one item.', implode(', ', array_values($have)))];
        }
        $g = Matcher::group('manual', $members, self::prefix());
        if ($g === null) {
            return ['group' => null, 'error' => sprintf('These listings already have the same SKU (%s), so they are linked.', (string) reset($have))];
        }
        $busy = SkuJobs::busy();
        foreach ($g['writes'] as $ref) {
            if (isset($busy[$ref])) {
                return ['group' => null, 'error' => 'A SKU is still being filled in on one of these listings. Try again in a minute.'];
            }
        }
        if ($g['new']) {
            $g['custom'] = true; // the seller can change it, so the messages say "pick another" and not "change the prefix"
            $typed = trim($typed_sku);
            if ($typed !== '' && $typed !== $g['sku']) {
                if (!preg_match(self::SKU_CHARS, $typed)) {
                    return ['group' => null, 'error' => 'A SKU can use letters, numbers, - _ and . only.'];
                }
                $g['sku'] = $typed;
            }
        }
        $blocked = self::blockers([$g]);
        if (isset($blocked[$g['id']])) {
            return ['group' => null, 'error' => $blocked[$g['id']]];
        }
        return ['group' => $g, 'error' => null];
    }

    // one SKU the way accept() gives it, for two or three 'channel:remote_id' refs, one per channel
    public static function accept_manual(array $refs, string $typed_sku = ''): array
    {
        $out = ['accepted' => 0, 'queued' => 0, 'blocked' => [], 'error' => self::gate()];
        $sku = '';
        if ($out['error'] === null) {
            $ran = Lock::with('match-accept', static function () use ($refs, $typed_sku, &$out, &$sku): bool {
                $made = self::manual_group($refs, $typed_sku);
                if ($made['group'] === null) {
                    $out['error'] = $made['error'];
                } elseif (self::apply($made['group'], $out)) {
                    $sku = (string) $made['group']['sku'];
                } else {
                    $out['error'] = $out['blocked'][0];
                }
                return true;
            }, 5);
            if ($ran === null) {
                $out['error'] = 'Another accept is still running. Try again in a moment.';
            }
        }
        return ['accepted' => $out['accepted'], 'queued' => $out['queued'], 'sku' => $sku, 'error' => $out['error']];
    }

    // the store first, since a new SKU only goes on to the marketplaces once the store has it. false, with
    // the reason in $out['blocked'], when the store won't take it
    private static function apply(array $g, array &$out): bool
    {
        foreach ($g['writes'] as $ref) {
            [$channel, $remote_id] = explode(':', $ref, 2);
            if ($channel !== 'wc') {
                continue;
            }
            try {
                $wc = Registry::get('wc');
                if (!$wc instanceof SkuWriter) {
                    throw new \RuntimeException('the store can\'t be written to');
                }
                $wc->set_sku($remote_id, (string) $g['sku']);
                SkuJobs::wrote('wc', $remote_id, (string) $g['sku']);
            } catch (\Throwable $e) {
                $out['blocked'][] = $g['title'] . ': ' . $e->getMessage();
                return false;
            }
        }
        $titles = [];
        foreach ($g['members'] as $m) {
            $titles[Matcher::ref($m)] = (string) $m['title'];
        }
        foreach ($g['writes'] as $ref) {
            [$channel, $remote_id] = explode(':', $ref, 2);
            if ($channel !== 'wc') {
                SkuJobs::enqueue($channel, $remote_id, (string) $g['sku'], $titles[$ref] ?? '');
                $out['queued']++;
            }
        }
        $out['accepted']++;
        return true;
    }
}
