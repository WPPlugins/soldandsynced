<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the log and alerts, escaped wherever it is shown

use SoldAndSynced\Channels\ChannelError;
use SoldAndSynced\Channels\Registry;
use SoldAndSynced\Channels\Woo;

// the store from its order hook plus a 10-minute scan, Etsy and eBay from 10-minute polls with a look-back. hooks
// only record and queue, and each order, line and target is recorded once
final class Capture
{
    private const LOOKBACK = 1800;
    // both list by creation (Etsy then filters to paid), so a late payment needs a long look-back
    private const LOOKBACK_BY = ['etsy' => 172800, 'ebay' => 172800];
    private const REVERSAL_STATUSES = ['cancelled', 'refunded', 'failed', 'pending'];
    // record_sale() when the sale couldn't be saved: nothing of it is kept and the next check tries again
    public const FAILED = -1;
    // failures in a row before the seller is told a sale isn't getting through
    private const FAILURES_TOLD = 3;

    public static function register(): void
    {
        add_action('woocommerce_order_status_changed', [self::class, 'on_status_changed'], 20, 4);
        add_action('woocommerce_reduce_order_stock', [self::class, 'on_stock_reduced'], 20, 1);
        add_action('woocommerce_restock_refunded_item', [self::class, 'on_restocked'], 20, 4);
        add_action('woocommerce_before_delete_order_item', [self::class, 'on_item_deleted'], 20, 1);
        add_action('woocommerce_saved_order_items', [self::class, 'on_items_saved'], 20, 1);
        add_action('woocommerce_rest_insert_shop_order_object', [self::class, 'on_rest_order'], 20, 1);
        add_action('transition_post_status', [self::class, 'on_product_status'], 20, 3);
    }

    // the seller publishing a product the plugin drafted makes it theirs again
    public static function on_product_status($new, $old, $post): void
    {
        if ($old === 'draft' && $new !== 'draft' && $post instanceof \WP_Post && $post->post_type === 'product') {
            delete_post_meta($post->ID, Woo::DRAFTED);
        }
    }

    // an item added to a paid order in admin or over REST takes stock without a stock hook
    public static function on_items_saved($order_id): void
    {
        self::quietly("order items hook failed for #{$order_id}", static function () use ($order_id): void {
            $order = wc_get_order((int) $order_id);
            if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order' || !in_array($order->get_status(), Channels\Woo::sale_statuses(), true)) {
                return;
            }
            $created = $order->get_date_created();
            if ($created && $created->getTimestamp() < time() - 7 * 86400) {
                return; // editing an old order isn't a new sale, as in the scan
            }
            self::record_store_order($order);
        });
    }

    public static function on_rest_order($order): void
    {
        if ($order instanceof \WC_Order) {
            self::on_items_saved($order->get_id());
        }
    }

    // an order another integration imported into WooCommerce is that channel's sale, not the store's
    public static function is_imported(\WC_Order $order): bool
    {
        $via = strtolower((string) $order->get_created_via());
        foreach (['etsy', 'ebay', 'litcommerce', 'codisto', 'cedcommerce', 'wplister', 'wp-lister', 'amazon', 'walmart'] as $needle) {
            if ($via !== '' && str_contains($via, $needle)) {
                return true;
            }
        }
        foreach (['_ebay_order_id', '_etsy_receipt_id', '_litc_order_id', '_ced_etsy_order_id', '_ced_ebay_order_id', 'codisto_orderid'] as $meta) {
            if ($order->get_meta($meta, true) !== '') {
                return true;
            }
        }
        return (bool) apply_filters('soldandsynced_is_imported_order', false, $order);
    }

    // inside WooCommerce's order save, so it must never break a checkout or a status change. failures are
    // logged and the 10-minute scan picks the order up anyway
    public static function on_status_changed($order_id, $from, $to, $order = null): void
    {
        self::quietly("order hook failed for #{$order_id} ({$from} -> {$to})", static fn() => self::handle_status_change((int) $order_id, (string) $from, (string) $to, $order));
    }

    // WooCommerce took the stock, so it's a sale whatever status the order lands in
    public static function on_stock_reduced($order): void
    {
        self::quietly('stock hook failed', static function () use ($order): void {
            if ($order instanceof \WC_Order && $order->get_type() === 'shop_order') {
                self::record_store_order($order);
            }
        });
    }

    // a refund with restock puts the item back here without a status change, so the order hook never sees it
    public static function on_restocked($product_id, $old_stock, $new_stock, $order = null): void
    {
        self::quietly('restock hook failed', static function () use ($order): void {
            if ($order instanceof \WC_Order && $order->get_type() === 'shop_order') {
                // the same key as the status change, so a full refund files once whichever hook comes first
                $to = (float) $order->get_total_refunded() >= (float) $order->get_total() ? 'refunded' : 'partly refunded';
                self::reversal($order, $to, true);
            }
        });
    }

    // WooCommerce puts a line removed in admin back in stock with no restock hook
    public static function on_item_deleted($item_id): void
    {
        self::quietly("line removal hook failed for item {$item_id}", static function () use ($item_id): void {
            $item = \WC_Order_Factory::get_order_item((int) $item_id);
            if (!$item instanceof \WC_Order_Item_Product || !$item->meta_exists('_reduced_stock')) {
                return; // no stock was taken for it, or a cancel already put it back
            }
            if ((int) $item->get_meta('_reduced_stock', true) - (int) $item->get_meta('_restock_refunded_items', true) > 0) {
                return; // deleted some other way, so its stock is still out
            }
            $order = $item->get_order();
            if ($order instanceof \WC_Order && $order->get_type() === 'shop_order') {
                self::reversal($order, 'edited', true, [(int) $item_id]);
            }
        });
    }

    private static function quietly(string $what, callable $fn, ?string $channel = 'wc'): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            try {
                Log::error("{$what}: " . $e->getMessage(), $channel);
            } catch (\Throwable $ignored) {
                // never let this reach WooCommerce
            }
        }
    }

    private static function handle_status_change(int $order_id, string $from, string $to, $order): void
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order($order_id);
        if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order') {
            return;
        }
        $sale = Woo::sale_statuses();
        if (in_array($to, $sale, true)) {
            if (!in_array($from, $sale, true)) {
                self::record_store_order($order);
            }
            return; // processing -> completed or on-hold -> processing became a sale earlier and was recorded then
        }
        // from any live status, a status plugin's own included
        if (in_array($to, self::REVERSAL_STATUSES, true) && !in_array($from, [...self::REVERSAL_STATUSES, 'checkout-draft'], true)) {
            self::reversal($order, $to);
        }
    }

    private static function record_store_order(\WC_Order $order): void
    {
        if (self::is_imported($order)) {
            return;
        }
        $created = $order->get_date_created();
        if ($created && $created->getTimestamp() < self::store_floor()) {
            return; // placed before Sold and Synced started on this store, so it's the old sync's sale
        }
        $new = self::record_sale('wc', ['order_ref' => (string) $order->get_id(), 'created' => $created ? $created->getTimestamp() : time(), 'lines' => Woo::order_lines($order), 'total' => Woo::order_total($order)], 'hook');
        if ($new > 0) {
            Scheduler::run_now();
        }
    }

    // new actions created, 0 when nothing in the order was new, FAILED when it couldn't be saved
    public static function record_sale(string $origin, array $sale, string $source): int
    {
        global $wpdb;
        $pt = Schema::table('processed');
        $now = gmdate('Y-m-d H:i:s');
        $order_ref = mb_substr((string) $sale['order_ref'], 0, 64);
        if ($order_ref === '') {
            return 0;
        }

        $wpdb->query('START TRANSACTION');
        try {
            $claimed = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (channel, order_ref, seen_at) VALUES (%s, %s, %s)', $pt, $origin, $order_ref, $now));
            if ($claimed === false) {
                throw new \RuntimeException('the order could not be claimed: ' . $wpdb->last_error);
            }
            if (!$claimed) {
                // a store order can change after it synced: a line added, a quantity raised, revived after a cancel
                $changed = $claimed === 0 && $origin === 'wc' && $source !== 'manual' ? self::store_changes($order_ref, (array) $sale['lines']) : [];
                if ($changed === []) {
                    $wpdb->query('COMMIT');
                    return 0;
                }
                $sale['lines'] = $changed;
            }
            $created_actions = 0;
            // only channels this store uses, so a store without Etsy gets no Etsy rows. a channel that was connected but
            // can't act (lost login, switched off) still gets one so the sale is retried or flagged
            $targets = array_values(array_filter(
                array_diff(Registry::names(), [$origin]),
                static fn(string $t): bool => $t === 'wc' || Registry::get($t)->ready() || Settings::connected_account($t) !== []
            ));
            // siblings on the parent's stock change on every marketplace but never in the store, whose pool went down once
            $markets = array_values(array_intersect(Settings::MARKETS, [...$targets, $origin]));
            $sold_at = gmdate('Y-m-d H:i:s', (int) ($sale['created'] ?? 0) ?: time());
            foreach ((array) $sale['lines'] as $i => $line) {
                $sku = trim((string) $line['sku']);
                $line_ref = mb_substr((string) ($line['line_ref'] !== '' ? $line['line_ref'] : 'line' . $i), 0, 64);
                $qty = max(1, (int) $line['qty']);
                if ($sku === '') {
                    // can't be matched anywhere. fine if it's listed on this channel only, a problem if there's a copy elsewhere
                    Attention::add('no_sku', self::no_sku_key($origin, $order_ref, $i), sprintf("%s order %s: '%s' has no SKU, so Sold and Synced can't match it. If it's also listed on another channel, end or adjust it there by hand. Matches shows which listings still need a SKU.", Alerts::name($origin), $order_ref, mb_substr((string) $line['title'], 0, 120)), null, $origin);
                    // still recorded, so a later check can tell this line from one added since
                    self::queue_line($origin, $order_ref, $line_ref, '', $qty, (string) $line['title'], $source, $sold_at, $now, []);
                } else {
                    $to = $targets;
                    $sold = trim((string) ($line['remote_id'] ?? ''));
                    $plan = in_array($origin, Settings::MARKETS, true) ? self::twin($origin, $order_ref, $sku, $qty, $sold) : 'none';
                    // Mark sold already took it off sale here
                    if ($plan === 'queue' || ($origin === 'wc' && $source !== 'manual' && self::uncounted((int) ($line['product_id'] ?? 0), $sku))) {
                        $to[] = $origin;
                    }
                    $created_actions += self::queue_line($origin, $order_ref, $line_ref, $sku, $qty, (string) $line['title'], $source, $sold_at, $now, $to);
                    if ($plan === 'lower') {
                        $created_actions += self::lower_twins($origin, $order_ref, $line_ref, $sku, $qty, $sold, $now);
                    }
                }
                // a size with no SKU still takes from the stock its sized siblings share
                foreach (self::pool_siblings((int) ($line['product_id'] ?? 0), $sku) as $id => $sibling) {
                    // only where the map has it, so sizes that aren't listed cost no lookups against the shared call limits
                    $where = array_values(array_filter($markets, static fn(string $m): bool => Links::remote_ids($m, $sibling['sku']) !== []));
                    if ($where !== []) {
                        $title = sprintf('%s (shares stock with %s)', $sibling['title'], $sku !== '' ? "SKU {$sku}" : "'" . mb_substr((string) $line['title'], 0, 120) . "'");
                        $created_actions += self::queue_line($origin, $order_ref, "pool:{$id}:{$line_ref}", $sibling['sku'], $qty, $title, $source, $sold_at, $now, $where);
                    }
                }
            }
            $wpdb->query('COMMIT');
            if ($claimed && $source !== 'manual') {
                SaleNotice::queue($origin, $sale); // marked sold by the seller, who already knows
            }
            if ($created_actions > 0) {
                Log::info(sprintf('%s order %s %s: %s to make', Alerts::name($origin), $order_ref, $claimed ? 'recorded' : 'changed after it synced', Runner::changes($created_actions)), $origin);
            }
            return $created_actions;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            Log::error('recording ' . Alerts::name($origin) . " order {$order_ref} failed: " . $e->getMessage(), $origin);
            return self::FAILED;
        }
    }

    // new actions for one sale line. throws on a database error so record_sale() rolls the whole order back
    private static function queue_line(string $origin, string $order_ref, string $line_ref, string $sku, int $qty, string $title, string $source, string $sold_at, string $now, array $targets): int
    {
        global $wpdb;
        $et = Schema::table('events');
        $at = Schema::table('actions');
        $line_ref = mb_substr($line_ref, 0, 64);
        $sku = mb_substr($sku, 0, 191);
        $title = mb_substr($title, 0, 500);
        // a database error mid-way (deadlock, lost connection) returns false rather than throwing. roll back the
        // whole order, "processed" included, so the next check records it again instead of losing it
        $ok = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (origin, order_ref, line_ref, sku, qty, title, source, sold_at, created_at) VALUES (%s, %s, %s, %s, %d, %s, %s, %s, %s)',
            $et,
            $origin, $order_ref, $line_ref, $sku, $qty, $title, $source, $sold_at, $now
        ));
        $event_id = $ok === false ? 0 : (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE origin = %s AND order_ref = %s AND line_ref = %s', $et, $origin, $order_ref, $line_ref));
        if ($event_id <= 0) {
            throw new \RuntimeException('the sale line could not be saved: ' . $wpdb->last_error);
        }
        $created = 0;
        foreach (array_unique($targets) as $target) {
            $n = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO %i (event_id, target, sku, qty_sold, title, state, attempts, created_at, updated_at) VALUES (%d, %s, %s, %d, %s, 'pending', 0, %s, %s)",
                $at,
                $event_id, $target, $sku, $qty, $title, $now, $now
            ));
            if ($n === false) {
                throw new \RuntimeException('the sale could not be queued: ' . $wpdb->last_error);
            }
            $created += (int) $n;
        }
        return $created;
    }

    // a copy of a sale line for one more listing of its SKU is listing:<listing>:<event id of the line>
    private const LISTING = 'listing:';

    // another listing of the SKU gets its own action, on the sale's clock so Preview follows the sale
    // $tag makes a second copy for the same listing possible (a sale's end queued again after a relist)
    public static function queue_listing(array $a, string $remote, string $title, string $tag = ''): void
    {
        global $wpdb;
        $et = Schema::table('events');
        $at = Schema::table('actions');
        $e = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $et, (int) $a['event_id']), ARRAY_A);
        if (!is_array($e)) {
            throw new \RuntimeException('the sale line is missing');
        }
        $line_ref = self::LISTING . $remote . ':' . (int) $a['event_id'] . ($tag !== '' ? ':' . $tag : '');
        $ok = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (origin, order_ref, line_ref, sku, qty, title, source, sold_at, created_at) VALUES (%s, %s, %s, %s, %d, %s, %s, %s, %s)',
            $et,
            $e['origin'], $e['order_ref'], $line_ref, $e['sku'], (int) $e['qty'], (string) $e['title'], $e['source'], $e['sold_at'] ?? $e['created_at'], $e['created_at']
        ));
        $id = $ok === false ? 0 : (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE origin = %s AND order_ref = %s AND line_ref = %s', $et, $e['origin'], $e['order_ref'], $line_ref));
        if ($id <= 0) {
            throw new \RuntimeException('the listing could not be queued: ' . $wpdb->last_error);
        }
        $n = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (event_id, target, sku, qty_sold, title, remote_id, state, attempts, created_at, updated_at) VALUES (%d, %s, %s, %d, %s, %s, 'pending', 0, %s, %s)",
            $at,
            $id, $a['target'], $a['sku'], (int) $a['qty_sold'], mb_substr($title, 0, 500), $remote, $a['created_at'], gmdate('Y-m-d H:i:s')
        ));
        if ($n === false) {
            throw new \RuntimeException('the listing could not be queued: ' . $wpdb->last_error);
        }
    }

    // the listing a copy was queued for, null for a sale line
    public static function listing_of(string $line_ref): ?string
    {
        $id = str_starts_with($line_ref, self::LISTING) ? (explode(':', $line_ref, 3)[1] ?? '') : '';
        return $id !== '' ? $id : null;
    }

    // the event a copy was queued from, 0 for a sale line
    public static function copied_from(string $line_ref): int
    {
        return str_starts_with($line_ref, self::LISTING) ? (int) (explode(':', $line_ref, 3)[2] ?? 0) : 0;
    }

    // 'lower' names each twin, so a listing that still has more is never picked again
    private static function twin(string $origin, string $order_ref, string $sku, int $qty, string $sold): string
    {
        $all = Links::remote_ids($origin, $sku);
        $others = array_values(array_diff($all, [$sold]));
        $plan = self::twin_plan($all, $sold, $sold !== '' && $others !== [] ? Links::sold_out($origin, $sold, $sku, $qty) : null);
        if ($plan === 'queue') {
            Links::mark_sku_gone($origin, $sold, $sku);
        } elseif ($plan === 'tell') {
            $n = Alerts::name($origin);
            Attention::add('duplicate', "twin:{$origin}:{$order_ref}:" . strtolower($sku), sprintf('SKU %s sold on %s and is on %d %s listings (%s). Only one of them sold, so lower or end the others by hand, or give each its own SKU.', $sku, $n, count($all), $n, implode(', ', $all)), $sku, $origin);
        }
        return $plan;
    }

    // $sold is '' when the channel doesn't say which listing sold
    public static function twin_plan(array $all, string $sold, ?bool $sold_out): string
    {
        $others = array_values(array_diff($all, [$sold]));
        if ($others === [] || ($sold === '' && count($all) < 2)) {
            return 'none';
        }
        if ($sold === '') {
            return 'tell';
        }
        return $sold_out === true ? 'queue' : 'lower';
    }

    private static function lower_twins(string $origin, string $order_ref, string $line_ref, string $sku, int $qty, string $sold, string $now): int
    {
        global $wpdb;
        $et = Schema::table('events');
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE origin = %s AND order_ref = %s AND line_ref = %s', $et, $origin, $order_ref, mb_substr($line_ref, 0, 64)));
        $title = (string) $wpdb->get_var($wpdb->prepare('SELECT title FROM %i WHERE id = %d', $et, $id));
        $n = 0;
        foreach (array_diff(Links::remote_ids($origin, $sku), [$sold]) as $other) {
            self::queue_listing(['event_id' => $id, 'target' => $origin, 'sku' => $sku, 'qty_sold' => $qty, 'created_at' => $now], (string) $other, mb_substr("{$title} (listing {$other})", 0, 500));
            $n++;
        }
        return $n;
    }

    // ends here as Woo::decrease ends it elsewhere. store-only items aren't the sync's to change
    private static function uncounted(int $product_id, string $sku): bool
    {
        $p = $product_id > 0 ? wc_get_product($product_id) : null;
        if (!$p || !($p->is_type('simple') || $p->is_type('variation')) || $p->managing_stock() || $p->get_manage_stock() === 'parent' || strcasecmp((string) $p->get_sku(), $sku) !== 0) {
            return false;
        }
        foreach (Settings::MARKETS as $m) {
            if (Links::remote_ids($m, $sku) !== []) {
                return true;
            }
        }
        return false;
    }

    // by product id, since a size with no SKU of its own sells under the parent's
    private static function pool_siblings(int $product_id, string $sku): array
    {
        if (!function_exists('wc_get_product')) {
            return [];
        }
        $members = [];
        try {
            $id = $product_id > 0 ? $product_id : ($sku !== '' ? (int) wc_get_product_id_by_sku($sku) : 0);
            $p = $id > 0 ? wc_get_product($id) : null;
            if ($p && $p->is_type('variable') && $p->get_manage_stock() === true) {
                // the parent's own SKU sold, so every size on its stock goes down with it
                $owner = (int) $p->get_id();
                $parent = $p;
            } elseif ($p && $p->is_type('variation') && $p->get_manage_stock() === 'parent') {
                $owner = (int) $p->get_stock_managed_by_id();
                $parent = wc_get_product($p->get_parent_id());
            } else {
                return [];
            }
            if (!$parent) {
                return [];
            }
            if ((int) $parent->get_id() === $owner) {
                $members[$owner] = ['sku' => (string) $parent->get_sku('edit'), 'title' => (string) $parent->get_name()];
            }
            foreach ($parent->get_children() as $child) {
                $c = (int) $child === $id ? null : wc_get_product((int) $child);
                if (!$c || $c->get_manage_stock() !== 'parent' || (int) $c->get_stock_managed_by_id() !== $owner) {
                    continue;
                }
                $members[(int) $child] = ['sku' => (string) $c->get_sku('edit'), 'title' => (string) $c->get_name()];
            }
        } catch (\Throwable $e) {
            // the sale itself still records, losing it over its siblings would be worse
            $what = $sku !== '' ? "SKU {$sku}" : "Product {$product_id}";
            Attention::add('pool', 'pool:' . strtolower($sku !== '' ? $sku : (string) $product_id), sprintf("%s sold, but the other variations that share its stock couldn't be read, so their Etsy and eBay listings weren't lowered. Check them by hand. %s", $what, Alerts::plain($e->getMessage())), $sku !== '' ? $sku : null, 'wc');
            return [];
        }
        return self::pool_skus($members, $sku);
    }

    // each SKU once, or the parent's listing goes down once per size without a SKU
    public static function pool_skus(array $members, string $sold): array
    {
        $out = [];
        $seen = [strtolower(trim($sold)) => true];
        foreach ($members as $id => $m) {
            $sku = trim((string) $m['sku']);
            $key = strtolower($sku);
            if ($sku === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[$id] = ['sku' => $sku, 'title' => (string) $m['title']];
        }
        return $out;
    }

    // only lines not recorded yet, and the extra on a line whose quantity went up
    private static function store_changes(string $order_ref, array $lines): array
    {
        global $wpdb;
        $et = Schema::table('events');
        $out = [];
        foreach ($lines as $i => $line) {
            $ref = (string) ($line['line_ref'] ?? '');
            if ($ref === '') {
                continue;
            }
            $had = $wpdb->get_var($wpdb->prepare(
                "SELECT COALESCE(SUM(qty), 0) FROM %i WHERE origin = 'wc' AND order_ref = %s AND (line_ref = %s OR line_ref LIKE %s)",
                $et,
                $order_ref, $ref, $wpdb->esc_like($ref . '+') . '%'
            ));
            if ($had === null) {
                throw new \RuntimeException("the order's lines could not be read: " . $wpdb->last_error); // a database error, never "all new"
            }
            $had = (int) $had;
            $qty = max(1, (int) $line['qty']);
            if ($had === 0 && trim((string) $line['sku']) === '' && self::recorded_without_line($order_ref, $ref, $i)) {
                continue; // seen by an earlier build, which kept no line for it
            }
            // keyed as the order's lines are, so a line with no SKU keeps its Attention item
            if ($had === 0) {
                $out[$i] = $line;
            } elseif ($qty > $had) {
                $out[$i] = ['line_ref' => "{$ref}+{$qty}", 'qty' => $qty - $had] + $line;
            }
        }
        return $out;
    }

    // an earlier build kept no line for a SKU-less sale, only its no_sku item and its siblings' pool lines
    private static function recorded_without_line(string $order_ref, string $ref, int|string $i): bool
    {
        global $wpdb;
        $flagged = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key = %s LIMIT 1', Schema::table('attention'), self::no_sku_key('wc', $order_ref, $i)));
        if ($flagged) {
            return true;
        }
        $pooled = $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE origin = 'wc' AND order_ref = %s AND line_ref LIKE %s LIMIT 1", Schema::table('events'), $order_ref, 'pool:%:' . $wpdb->esc_like($ref)));
        return (bool) $pooled;
    }

    private static function no_sku_key(string $origin, string $order_ref, int|string $i): string
    {
        return "no_sku:{$origin}:{$order_ref}:{$i}";
    }

    // sold in person (booth, show, phone), synced everywhere else through the same engine
    public static function mark_sold(int $product_id, int $qty = 1, ?int $stamp = null): array
    {
        $p = wc_get_product($product_id);
        if (!$p) {
            return ['ok' => false, 'message' => 'Product not found.'];
        }
        if (!$p->is_type('simple') && !$p->is_type('variation')) {
            // ending a variable parent would sell out every size, and the sale would go out under the parent's SKU
            return ['ok' => false, 'message' => sprintf('This %s product has no stock of its own, so nothing was marked sold. For a product with variations, lower the stock of the variation that sold and update Etsy and eBay by hand.', $p->get_type())];
        }
        $sku = trim((string) $p->get_sku());
        if ($sku === '') {
            return ['ok' => false, 'message' => "This product has no SKU, so it can't be matched on Etsy or eBay. Give it the same SKU as its listings first (Matches may already suggest one)."];
        }
        $qty = max(1, $qty);
        $ref = 'manual-' . $product_id . '-' . ($stamp ?? time());
        // one open of a link at a time (a prefetch and a click arrive together), and never twice
        $r = Lock::with('marksold:' . $ref, static function () use ($p, $product_id, $sku, $qty, $ref): array {
            global $wpdb;
            $seen = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM %i WHERE channel = 'wc' AND order_ref = %s", Schema::table('processed'), $ref));
            if ($seen) {
                return ['ok' => false, 'message' => sprintf("'%s' was already marked sold from that link. Nothing was changed again.", $p->get_name())];
            }
            return self::mark_sold_now($p, $product_id, $sku, $qty, $ref);
        }, 0);
        return $r ?? ['ok' => false, 'message' => sprintf("'%s' is being marked sold from that link already. Nothing was changed again.", $p->get_name())];
    }

    private static function mark_sold_now(\WC_Product $p, int $product_id, string $sku, int $qty, string $ref): array
    {
        if (!Settings::in_charge()) {
            $n = self::record_sale('wc', [
                'order_ref' => $ref,
                'created' => time(),
                'lines' => [['line_ref' => 'manual', 'sku' => $sku, 'qty' => $qty, 'title' => (string) $p->get_name(), 'product_id' => $product_id]],
            ], 'manual');
            Scheduler::run_now();
            Log::info(sprintf("Preview: marked sold in person: '%s' (SKU %s); store stock left as is", $p->get_name(), $sku), 'wc');
            return ['ok' => $n > 0, 'message' => sprintf("Preview: '%s' recorded as sold, and nothing was changed (not this store's stock, not Etsy or eBay). Activity shows what would change. Your current sync is still in charge, so mark it sold there too.", $p->get_name())];
        }
        if ($p->managing_stock()) {
            wc_update_product_stock($p, $qty, 'decrease');
            $p = wc_get_product($product_id);
            $left = (int) $p->get_stock_quantity();
        } else {
            $left = 0;
        }
        $bo_off = $left <= 0 && Woo::zero($p, Settings::get('woo_end_mode', 'outofstock') === 'draft' && !$p->is_type('variation'));
        $n = self::record_sale('wc', [
            'order_ref' => $ref,
            'created' => time(),
            'lines' => [['line_ref' => 'manual', 'sku' => $sku, 'qty' => $qty, 'title' => (string) $p->get_name(), 'product_id' => $product_id]],
        ], 'manual');
        Scheduler::run_now();
        Log::info(sprintf("Marked sold in person: '%s' (SKU %s), %d left here", $p->get_name(), $sku, max(0, $left)), 'wc');
        $mode = Settings::is_active() ? 'Etsy and eBay will be updated in a minute or two.' : 'Review: the Etsy and eBay changes wait for your OK in Activity.';
        $bo = $bo_off ? ' Backorders are now turned off for it (Do not allow), so it can\'t be ordered.' : '';
        return ['ok' => $n > 0, 'message' => sprintf("'%s' marked sold (%d left here).%s %s", $p->get_name(), max(0, $left), $bo, $mode)];
    }

    // WooCommerce puts the whole order's stock back on a cancel, a refund only what was ticked to restock
    private static function reversal(\WC_Order $order, string $to, bool $restocked_only = false, array $removed = []): void
    {
        global $wpdb;
        $order_ref = (string) $order->get_id();
        $et = Schema::table('events');
        $at = Schema::table('actions');
        $events = (array) $wpdb->get_results($wpdb->prepare("SELECT id, line_ref, sku, qty FROM %i WHERE origin = 'wc' AND order_ref = %s ORDER BY id", $et, $order_ref), ARRAY_A);
        if (!$events) {
            return;
        }
        $whole = $removed === [] && !$order->get_data_store()->get_stock_reduced($order->get_id());
        if ($whole) {
            $order->update_meta_data(Woo::RESTOCKS, (int) $order->get_meta(Woo::RESTOCKS, true) + 1);
            $order->save_meta_data();
        }
        $back = [];
        $left = []; // event id => units still sold, on a line only partly restocked
        $lines = [];
        foreach ($events as $e) {
            if (self::copied_from((string) $e['line_ref']) > 0) {
                continue;
            }
            $id = self::item_id((string) $e['line_ref']);
            if ($removed !== []) {
                $back[(int) $e['id']] = in_array($id, $removed, true);
                continue;
            }
            $item = $order->get_item($id);
            $back[(int) $e['id']] = $whole || ($item instanceof \WC_Order_Item_Product && (int) $item->get_meta('_restock_refunded_items', true) > 0);
            $lines[$id][] = $e;
        }
        foreach ($whole ? [] : $lines as $id => $line_events) {
            $item = $order->get_item($id);
            $restocked = $item instanceof \WC_Order_Item_Product ? (int) $item->get_meta('_restock_refunded_items', true) : 0;
            if ($restocked <= 0 || $restocked >= (int) $item->get_quantity()) {
                continue;
            }
            // the newest sale on the line gives its units back first, the rest stay sold
            foreach (array_reverse($line_events) as $e) {
                $take = min($restocked, (int) $e['qty']);
                $restocked -= $take;
                if ((int) $e['qty'] > $take) {
                    $left[(int) $e['id']] = (int) $e['qty'] - $take;
                }
            }
        }
        foreach ($events as $e) {
            $from = self::copied_from((string) $e['line_ref']);
            if ($from > 0) {
                $back[(int) $e['id']] = $back[$from] ?? $whole; // another listing's copy follows its line
                if (isset($left[$from])) {
                    $left[(int) $e['id']] = $left[$from];
                }
            }
        }
        $seen = [];
        foreach ($events as $e) {
            $id = self::item_id((string) $e['line_ref']);
            if (empty($back[(int) $e['id']]) || self::copied_from((string) $e['line_ref']) > 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $item = $order->get_item($id);
            $p = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
            if ($p instanceof \WC_Product && Woo::republish($p)) {
                Log::info(sprintf("Store order #%s was %s, so '%s' (SKU %s) is back in stock here and visible again", $order_ref, $to, $p->get_name(), $p->get_sku()), 'wc');
            }
        }
        // a change still waiting would end a listing for an item that's back in stock here
        foreach ($events as $e) {
            if (!$back[(int) $e['id']]) {
                continue;
            }
            if (isset($left[(int) $e['id']])) {
                // a change still waiting takes off only what stayed sold
                $lowered = Lock::with('sku:' . strtolower(trim((string) $e['sku'])), static fn() => $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET qty_sold = %d, updated_at = %s WHERE event_id = %d AND state IN ('pending', 'retry', 'waiting')",
                    $at,
                    $left[(int) $e['id']], gmdate('Y-m-d H:i:s'), (int) $e['id']
                )), 15);
                if ($lowered === null) {
                    Log::warn("store order {$order_ref} was {$to} in part, but SKU {$e['sku']} was busy, so a change still waiting for it may take off the restocked units too", 'wc');
                }
                continue;
            }
            $closed = Lock::with('sku:' . strtolower(trim((string) $e['sku'])), static fn() => $wpdb->query($wpdb->prepare(
                "UPDATE %i SET state = 'skipped', next_attempt_at = NULL, last_error = %s, updated_at = %s WHERE event_id = %d AND state IN ('pending', 'retry', 'waiting')",
                $at,
                "the order was {$to} before it synced", gmdate('Y-m-d H:i:s'), (int) $e['id']
            )), 15);
            if ($closed === null) {
                Log::warn("store order {$order_ref} was {$to}, but SKU {$e['sku']} was busy, so a change still waiting for it may run", 'wc');
            }
        }
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.event_id, a.target, a.sku, a.title, a.decision, a.remote_id FROM %i a JOIN %i e ON e.id = a.event_id WHERE e.origin = 'wc' AND e.order_ref = %s AND a.state = 'applied'",
            $at,
            $et,
            $order_ref
        ), ARRAY_A);
        $per = [];
        foreach ($rows as $r) {
            $per[$r['target'] . ':' . $r['sku']] = ($per[$r['target'] . ':' . $r['sku']] ?? 0) + 1;
        }
        foreach ($rows as $r) {
            if ($restocked_only && empty($back[(int) $r['event_id']])) {
                continue; // a refund of one line says nothing about the others
            }
            $where = Alerts::name((string) $r['target']);
            $what = $r['decision'] === 'end' ? "is still ended on {$where}" : "still has the reduced quantity on {$where}";
            $title = $r['title'] ?: $r['sku'];
            // a sale that changed two listings with the same SKU needs both named
            $listing = $per[$r['target'] . ':' . $r['sku']] > 1 ? ':' . $r['remote_id'] : '';
            Attention::add(
                'reversal',
                "reversal:{$order_ref}:{$r['target']}:{$r['sku']}{$listing}",
                !empty($back[(int) $r['event_id']])
                    ? sprintf("Store order #%s was %s, so WooCommerce put '%s' (SKU %s) back in stock here, but it %s. If the order is really off, relist or restore it there; if it might come back, leave it ended.", $order_ref, $to, $title, $r['sku'], $what)
                    : sprintf("Store order #%s was %s, but WooCommerce didn't put '%s' (SKU %s) back in stock here, and it %s. If the item comes back to you, restock it here and relist or restore it there.", $order_ref, $to, $title, $r['sku'], $what),
                (string) $r['sku'],
                (string) $r['target'],
                ['remote_id' => $r['remote_id']]
            );
        }
    }

    // a sibling's line is pool:<product>:<line>, so its restock follows the line that sold
    public static function item_id(string $line_ref): int
    {
        return (int) (str_starts_with($line_ref, 'pool:') ? (explode(':', $line_ref, 3)[2] ?? '') : $line_ref);
    }

    // when Sold and Synced started watching store orders. nothing older ever counts as a sale
    public static function store_floor(): int
    {
        return (int) (Settings::get('poll_floor', [])['wc'] ?? 0) ?: (int) Settings::get('activated_at', 0);
    }

    // while the service refuses this store, only the store is read
    public static function poll(string $channel): void
    {
        $ch = Registry::get($channel);
        if (!$ch->ready() || ($channel !== 'wc' && Settings::service_stopped())) {
            return;
        }
        Lock::with('poll:' . $channel, static function () use ($ch, $channel): bool {
            $wm = (int) (Settings::get('watermarks', [])[$channel] ?? 0);
            $lookback = self::LOOKBACK_BY[$channel] ?? self::LOOKBACK;
            if ($channel !== 'wc' && Settings::long_stop()) {
                // if this read finds the service back after a week, nothing from the stop is replayed
                $wm = time();
                $lookback = 0;
            }
            if ($wm <= 0) {
                // never replay history. a channel starts from when it was connected
                $wm = time();
                $lookback = 0;
                Settings::set_in('watermarks', $channel, $wm);
                Settings::set_in('poll_floor', $channel, $wm);
            }
            // the look-back never reaches before this channel started syncing
            $floor = $channel === 'wc' ? self::store_floor() : (int) (Settings::get('poll_floor', [])[$channel] ?? 0);
            if ($floor <= 0 && $channel !== 'wc') {
                $floor = (int) (Settings::connected_account($channel)['at'] ?? 0);
            }
            $started = time();
            Settings::set_in('last_poll', $channel, $started);
            try {
                $max = $wm;
                $new = 0;
                $failed = null;
                foreach ($ch->fetch_sales(max(0, $wm - $lookback, $floor)) as $sale) {
                    $n = self::record_sale($channel, $sale, 'poll');
                    self::record_failed($channel, (string) $sale['order_ref'], $n === self::FAILED);
                    if ($n === self::FAILED) {
                        $failed = min($failed ?? PHP_INT_MAX, (int) $sale['created']);
                        continue;
                    }
                    $max = max($max, (int) $sale['created']);
                    $new += $n;
                }
                // a good poll covered everything up to when it started, so move up to then even on a quiet channel.
                // otherwise the look-back could reach past the 90-day dedupe history and replay old orders
                $max = max($max, $started);
                if ($failed !== null) {
                    $max = min($max, $failed); // never past a sale that couldn't be saved, so the next check reads it again
                }
                if ($max > $wm) {
                    Settings::set_in('watermarks', $channel, $max);
                }
                Settings::set_in('last_poll_ok', $channel, time());
                Settings::set_in('last_poll_started_ok', $channel, $started);
                Settings::set_in('poll_failures', $channel, 0);
                Alerts::clear('fetch:' . $channel);
                if ($new > 0) {
                    Scheduler::run_now();
                }
            } catch (\Throwable $e) {
                // anything else (a third-party hook's TypeError, a database error) is a failed poll too
                $streak = (int) (Settings::get('poll_failures', [])[$channel] ?? 0) + 1;
                Settings::set_in('poll_failures', $channel, $streak);
                Log::warn(Alerts::name($channel) . " poll failed ({$streak}): " . $e->getMessage(), $channel);
                if (!$e instanceof ChannelError || $e->kind !== ChannelError::AUTH) {
                    Alerts::fetch($channel, $e->getMessage(), $streak);
                }
            }
            return true;
        }, 0);
    }

    // failures in a row per order, kept only while it fails. told after FAILURES_TOLD, closed once it records
    private static function record_failed(string $channel, string $order_ref, bool $failed): void
    {
        $all = (array) Settings::get('record_failures', []);
        $n = (int) ($all[$channel][$order_ref] ?? 0);
        $key = "record_failed:{$channel}:{$order_ref}";
        if (!$failed) {
            if ($n > 0) {
                unset($all[$channel][$order_ref]);
                Settings::set('record_failures', array_filter($all));
                Attention::resolve_key($key);
                Alerts::clear($key);
            }
            return;
        }
        $all[$channel][$order_ref] = ++$n;
        Settings::set('record_failures', $all);
        if ($n >= self::FAILURES_TOLD) {
            $msg = sprintf("%s order %s couldn't be saved %d times in a row (a database error, the log has it), so it hasn't reached your other channels. Check that order's items there by hand. Sold and Synced keeps trying.", Alerts::name($channel), $order_ref, $n);
            if (!Attention::add('record_failed', $key, $msg, null, $channel)) {
                Attention::reword($key, $msg); // the open item keeps the current count
            }
            if (Settings::in_charge()) {
                // the poll still counts as good, so nothing else mails about a sale that can sell twice
                Alerts::raise($key, Alerts::name($channel) . ' sale not syncing', $msg, 'urgent', 'record_failed', ['label' => 'See Attention', 'url' => admin_url('admin.php?page=soldandsynced&tab=attention')], false, $key);
            }
        }
    }

    // sales before $at are never read again
    public static function restart_from(string $channel, int $at): void
    {
        Settings::set_in('watermarks', $channel, $at);
        Settings::set_in('poll_floor', $channel, $at);
    }

    // after a week the seller has been fixing stock by hand, so nothing held or missed is replayed
    public static function after_long_stop(int $began, int $ended): void
    {
        $markets = array_values(array_filter(Settings::MARKETS, static fn(string $m): bool => Settings::connected_account($m) !== []));
        foreach ($markets as $m) {
            self::restart_from($m, $ended);
        }
        $held = Runner::hand_over_held($began, $ended);
        $dates = sprintf('from %s until %s', gmdate('Y-m-d H:i', $began) . ' UTC', gmdate('Y-m-d H:i', $ended) . ' UTC');
        $count = count(array_unique(array_merge(...array_values($held)))); // a store sale held for Etsy and eBay is one sale
        Log::warn(sprintf('Sold and Synced was stopped %s. Etsy and eBay are read from now and %d sale(s) held meanwhile were not applied there.', $dates, $count));
        if (!Settings::in_charge() || ($markets === [] && $count === 0)) {
            return; // Preview changes nothing anyway, and the old sync was in charge
        }
        $names = static fn(array $chs, string $and): string => implode(" {$and} ", array_map([Alerts::class, 'name'], $chs));
        $read = $markets !== [] ? sprintf(' %s sales in that time were not taken off your other channels, so check those items by hand.', $names($markets, 'and')) : '';
        $made = $count > 0 ? sprintf(" %d %s from before or during the stop %s applied on %s either. Each SKU has its own item here.", $count, $count === 1 ? 'sale' : 'sales', $count === 1 ? "wasn't" : "weren't", $names(array_keys($held), 'or')) : '';
        $msg = sprintf('Sold and Synced was stopped %s, so nothing synced in that time.', $dates) . $read . $made;
        if (!Attention::add('gap', 'gap:service:' . $began, $msg, null, null, [], true)) {
            Attention::reword('gap:service:' . $began, $msg); // a hand-over run again moves the count, as the SKU items do
        }
    }

    // one channel's trouble never keeps the others or the inbox from being checked
    public static function poll_all(): void
    {
        foreach (Registry::names() as $name) {
            self::quietly(Alerts::name($name) . ' check failed', static fn() => self::poll($name), $name);
        }
        self::quietly('inbox check failed', static fn() => self::process_inbox(), null);
        SaleNotice::flush();
    }

    // Etsy order hints and eBay deletion notices from the service, acknowledged only after handling
    public static function process_inbox(): void
    {
        if (Settings::site_id() === '') {
            return;
        }
        $res = Bridge::inbox();
        if ($res['status'] !== 200) {
            return;
        }
        $j = Http::json($res) ?? [];
        $items = (array) ($j['items'] ?? []);
        if (!$items) {
            return;
        }
        $ids = [];
        $poll = [];
        foreach ($items as $item) {
            $ids[] = (int) $item['id'];
            if ($item['kind'] === 'etsy_order' || $item['kind'] === 'ebay_order') {
                // a hint only. the order itself is read by that channel's normal check, which is the source of truth
                $poll[$item['kind'] === 'etsy_order' ? 'etsy' : 'ebay'] = true;
            } elseif ($item['kind'] === 'ebay_account_deletion') {
                self::ebay_deletion((array) ($item['payload'] ?? []));
            }
        }
        foreach (array_keys($poll) as $channel) {
            self::poll($channel);
        }
        Bridge::ack($ids);
    }

    // an eBay account closed. no buyer data is kept, so only the seller's login goes, if it's that account
    private static function ebay_deletion(array $p): void
    {
        $mine = (string) (Settings::connected_account('ebay')['username'] ?? '');
        $matched = $mine !== '' && strcasecmp($mine, (string) ($p['username'] ?? '')) === 0;
        if ($matched) {
            // the account is forgotten, so its name goes nowhere new and the cached copy goes too
            Oauth::disconnect('ebay', false);
            delete_option('soldandsynced_ebay_oos');
            Attention::add('ebay_closed', 'ebay_closed', 'eBay reports that the connected eBay account was closed. Sold and Synced has disconnected it and deleted its login.', null, 'ebay');
        }
        Log::info('eBay account-deletion notice handled' . ($matched ? '' : ', not the connected account') . ' (no buyer data is stored here).', 'ebay');
    }
}
