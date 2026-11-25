<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the log and alerts, escaped wherever it is shown

use SoldAndSynced\Outcome;
use SoldAndSynced\Settings;

// in-process through the WooCommerce CRUD API, so no REST keys are needed
final class Woo implements Channel, Catalogued, SkuWriter, EndPreview
{
    // times WooCommerce put the order's stock back, so a revived order's lines count as a new sale
    public const RESTOCKS = '_soldandsynced_restocks';
    public const DRAFTED = '_soldandsynced_drafted'; // the status before the plugin drafted it, so a restock can put it back

    public function name(): string
    {
        return 'wc';
    }

    public function ready(): bool
    {
        return function_exists('wc_get_product');
    }

    // paid statuses (status plugins add theirs) plus on-hold, where WooCommerce already took the stock
    public static function sale_statuses(): array
    {
        return array_values(array_unique(array_merge((array) wc_get_is_paid_statuses(), ['on-hold'])));
    }

    // a line without a SKU has sku '' and Capture flags it for the seller
    public static function order_lines(\WC_Order $order): array
    {
        $lines = [];
        $restocks = (int) $order->get_meta(self::RESTOCKS, true);
        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $sku = $product ? trim((string) $product->get_sku()) : '';
            $lines[] = [
                'line_ref' => $restocks > 0 ? "{$item_id}#{$restocks}" : (string) $item_id,
                'sku' => $sku,
                'qty' => max(1, (int) $item->get_quantity()),
                'title' => (string) $item->get_name(),
                'product_id' => (int) ($item->get_variation_id() ?: $item->get_product_id()), // a size with no SKU still finds the sizes sharing its stock
            ];
        }
        return $lines;
    }

    public static function order_total(\WC_Order $order): array
    {
        return ['value' => (string) $order->get_total(), 'currency' => (string) $order->get_currency()];
    }

    public function fetch_sales(int $since): iterable
    {
        for ($page = 1; $page <= 100; $page++) {
            $orders = wc_get_orders([
                'type' => 'shop_order',
                'status' => array_map(static fn($s) => 'wc-' . $s, self::sale_statuses()),
                // modified since the last check so an order that reaches a sale status late is still seen. created in
                // the last 7 days only, so editing an old order never counts as a new sale
                'date_modified' => '>=' . $since,
                'date_created' => '>=' . max($since - 7 * 86400, \SoldAndSynced\Capture::store_floor()),
                'orderby' => 'date',
                'order' => 'ASC',
                'limit' => 50,
                'paged' => $page,
                'return' => 'objects',
            ]);
            if (!$orders) {
                return;
            }
            foreach ($orders as $order) {
                if (!$order instanceof \WC_Order || \SoldAndSynced\Capture::is_imported($order)) {
                    continue; // an Etsy/eBay order another tool copied into WooCommerce is that channel's sale
                }
                $created = $order->get_date_created();
                yield ['order_ref' => (string) $order->get_id(), 'created' => $created ? $created->getTimestamp() : time(), 'lines' => self::order_lines($order), 'total' => self::order_total($order)];
            }
            if (count($orders) < 50) {
                return;
            }
        }
    }

    public function list_active(): iterable
    {
        foreach ($this->catalog() as $entry) {
            yield from $entry['links'];
        }
    }

    public function catalog(): iterable
    {
        for ($page = 1; $page <= 200; $page++) {
            $ids = wc_get_products([
                'type' => ['simple', 'variation'],
                'status' => ['publish', 'private'],
                'limit' => 200,
                'page' => $page,
                'return' => 'ids',
            ]);
            if (!$ids) {
                return;
            }
            foreach ($ids as $id) {
                $p = wc_get_product($id);
                if (!$p) {
                    continue;
                }
                $sku = trim((string) $p->get_sku());
                $links = [];
                if ($sku !== '') {
                    $stock = self::stock_of($p);
                    $links[] = ['remote_id' => (string) $p->get_id(), 'sku' => $sku, 'qty' => $stock['qty'], 'state' => $stock['state'], 'title' => (string) $p->get_name()];
                }
                yield self::entry($p, $links);
            }
            // otherwise every product read stays in memory and a big store runs out
            wp_cache_flush_runtime();
            if (count($ids) < 200) {
                return;
            }
        }
        throw ChannelError::capped_read('Your store', 200 * 200); // the last allowed page was full, so there may be more
    }

    // never throws because the link rows matter more than these extras
    private static function entry(\WC_Product $p, array $links): array
    {
        $e = ['remote_id' => (string) $p->get_id(), 'title' => '', 'price' => null, 'currency' => '', 'qty' => null, 'variations' => false, 'image' => '', 'links' => $links];
        try {
            $e['title'] = (string) $p->get_name();
            $e['qty'] = $links ? $links[0]['qty'] : self::stock_of($p)['qty'];
            $e['variations'] = $p->is_type('variation');
            $price = $p->get_price();
            if ($price !== '' && is_numeric($price)) {
                $e['price'] = round((float) $price, 2);
                $e['currency'] = (string) get_woocommerce_currency();
            }
            $image = (int) $p->get_image_id();
            if ($image > 0) {
                $e['image'] = (string) (wp_get_attachment_image_url($image, 'medium') ?: '');
            }
        } catch (\Throwable $t) {
            // what was read so far is kept
        }
        return $e;
    }

    // simple products, variations, and a variable parent whose sizes share its stock: what the sync can change
    private static function has_stock(\WC_Product $p): bool
    {
        return $p->is_type('simple') || $p->is_type('variation') || ($p->is_type('variable') && $p->managing_stock());
    }

    public static function find_id(string $sku): ?string
    {
        $id = (int) wc_get_product_id_by_sku($sku);
        if ($id <= 0) {
            return null;
        }
        $p = wc_get_product($id);
        if (!$p || !self::has_stock($p)) {
            // a variable parent without its own stock (or bundle, grouped...), where ending it would hide every variation
            \SoldAndSynced\Attention::add('sku_type', 'sku_type:' . $sku, sprintf("SKU %s is on a %s product in your store, which has no stock of its own. Give the SKU to the variation that sells instead.", $sku, $p ? $p->get_type() : 'missing'), $sku, 'wc');
            return null;
        }
        return (string) $id;
    }

    // no side effects, unlike find_id()
    public static function live(string $sku): ?array
    {
        $id = (int) wc_get_product_id_by_sku($sku);
        $p = $id > 0 ? wc_get_product($id) : null;
        if (!$p || !self::has_stock($p)) {
            return null;
        }
        return self::stock_of($p);
    }

    private static function stock_of(\WC_Product $p): array
    {
        $status = $p->get_status();
        $active = in_array($status, ['publish', 'private'], true) && $p->get_stock_status() !== 'outofstock';
        // false while the store-wide switch is off, whatever the product's own flag says
        if ($p->managing_stock()) {
            $qty = (int) $p->get_stock_quantity();
        } else {
            $qty = $p->get_stock_status() === 'outofstock' ? 0 : null; // null is unknown, and the engine ends on unknown
        }
        return ['qty' => $qty, 'state' => $active ? 'active' : ($status === 'publish' ? 'outofstock' : $status), 'stock_status' => (string) $p->get_stock_status()];
    }

    private function product(string $remote_id): \WC_Product
    {
        $p = wc_get_product((int) $remote_id);
        if (!$p) {
            throw new ChannelError("WooCommerce product {$remote_id} not found", ChannelError::PERMANENT);
        }
        return $p;
    }

    public function read(string $remote_id, string $sku): array
    {
        return self::stock_of($this->product($remote_id));
    }

    // 'draft' hides the product, 'outofstock' leaves it visible as sold. a variation is only set out of stock, never drafted
    private static function end_outcome(\WC_Product $p): string
    {
        if ($p->is_type('variation')) {
            return Outcome::VARIATION_OUT;
        }
        // a product with sizes stays visible as out of stock, whatever the end mode
        if ($p->is_type('variable')) {
            return $p->get_status() === 'draft' ? Outcome::DRAFT : Outcome::OUT_OF_STOCK;
        }
        return Settings::get('woo_end_mode', 'outofstock') === 'draft' || $p->get_status() === 'draft' ? Outcome::DRAFT : Outcome::OUT_OF_STOCK;
    }

    public function end(string $remote_id, string $sku): ?string
    {
        $p = $this->product($remote_id);
        $how = self::end_outcome($p);
        return self::zero($p, $how === Outcome::DRAFT) ? $how . Outcome::BACKORDERS_OFF : $how;
    }

    // backorders off, or WooCommerce saves it as on backorder and still buyable. true when they were allowed, so the
    // seller can be told why the setting changed
    public static function zero(\WC_Product $p, bool $draft): bool
    {
        $owner = self::stock_owner($p);
        $had = self::backorders_on($owner);
        $owner->set_manage_stock(true);
        $owner->set_stock_quantity(0);
        $owner->set_backorders('no');
        $owner->set_stock_status('outofstock');
        if ($draft && $owner === $p && !$p->is_type('variation')) {
            if ($p->get_status() !== 'draft') {
                $p->update_meta_data(self::DRAFTED, $p->get_status());
            }
            $p->set_status('draft');
        }
        $owner->save();
        return $had;
    }

    // a product the plugin hid comes back once a store restock gives it stock. one the seller drafted stays as it is
    public static function republish(\WC_Product $p): bool
    {
        $was = (string) $p->get_meta(self::DRAFTED, true);
        if ($was === '' || $p->get_status() !== 'draft' || $p->is_type('variation') || (int) self::stock_owner($p)->get_stock_quantity() <= 0) {
            return false;
        }
        $p->set_status(in_array($was, ['publish', 'private', 'pending'], true) ? $was : 'publish');
        $p->delete_meta_data(self::DRAFTED);
        $p->save();
        return true;
    }

    private static function backorders_on(\WC_Product $owner): bool
    {
        return $owner->managing_stock() && $owner->backorders_allowed();
    }

    // a variation sharing its parent's stock is written through that pool, never detached from it
    private static function stock_owner(\WC_Product $p): \WC_Product
    {
        return $p->get_manage_stock() === 'parent' ? (wc_get_product($p->get_stock_managed_by_id()) ?: $p) : $p;
    }

    public function would_end(string $remote_id, string $sku): ?string
    {
        $p = $this->product($remote_id);
        $how = self::end_outcome($p);
        return self::backorders_on(self::stock_owner($p)) ? $how . Outcome::BACKORDERS_OFF : $how;
    }

    // one SQL update so a checkout at that moment isn't overwritten. null, or what end() did when none is left
    public function decrease(string $remote_id, string $sku, int $by): ?string
    {
        $p = $this->product($remote_id);
        if (!$p->managing_stock()) {
            return $this->end($remote_id, $sku); // no count here to take one off, so it was the last one
        }
        $left = wc_update_product_stock($p, max(1, $by), 'decrease');
        if (is_numeric($left) && (int) $left <= 0) {
            return $this->end($remote_id, $sku);
        }
        return null;
    }

    public function set_qty(string $remote_id, string $sku, int $qty): void
    {
        if ($qty <= 0) {
            $this->end($remote_id, $sku);
            return;
        }
        $p = self::stock_owner($this->product($remote_id));
        $p->set_manage_stock(true);
        $p->set_stock_quantity($qty);
        $p->set_stock_status('instock');
        $p->save();
    }

    public function set_sku(string $remote_id, string $sku): void
    {
        $p = $this->product($remote_id);
        $has = trim((string) $p->get_sku());
        if ($has !== '') {
            if (strcasecmp($has, $sku) === 0) {
                return;
            }
            throw new ChannelError("Store product {$remote_id} already has the SKU {$has}. It was left as it is.", ChannelError::PERMANENT);
        }
        if (!$p->is_type('simple')) {
            throw new ChannelError("Store product {$remote_id} is a {$p->get_type()} product: give it its SKU in WooCommerce.", ChannelError::PERMANENT);
        }
        $other = (int) wc_get_product_id_by_sku($sku);
        if ($other > 0 && $other !== (int) $p->get_id()) {
            throw new ChannelError("SKU {$sku} is already on another product in your store (#{$other}).", ChannelError::PERMANENT);
        }
        try {
            $p->set_sku($sku);
            $p->save();
        } catch (\WC_Data_Exception $e) {
            throw new ChannelError("WooCommerce didn't take the SKU {$sku}: " . $e->getMessage(), ChannelError::PERMANENT);
        }
    }
}
