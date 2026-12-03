<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// Etsy listing inventory. a write changes only the SKU's products and echoes everything else as read (price as a
// float). a sold-out variation is disabled, and a write leaving nothing enabled ends the listing instead
final class EtsyInventory
{
    public static function products(array $inv): array
    {
        return is_array($inv['products'] ?? null) ? $inv['products'] : [];
    }

    private static function matches(array $product, string $sku): bool
    {
        // case-insensitive like the link lookup (WordPress tables use a _ci collation) and WooCommerce's SKU lookup
        return strcasecmp(trim((string) ($product['sku'] ?? '')), trim($sku)) === 0;
    }

    // null when the SKU isn't in this listing. a quantity Etsy repeats across its products counts once, separate
    // stock per product adds up
    public static function sku_quantity(array $inv, string $sku): ?int
    {
        $per = [];
        foreach (self::products($inv) as $p) {
            if (!self::matches($p, $sku) || !empty($p['is_deleted'])) {
                continue;
            }
            $q = 0;
            foreach ((array) ($p['offerings'] ?? []) as $o) {
                if (!empty($o['is_deleted'])) {
                    continue;
                }
                if (array_key_exists('is_enabled', $o) && !$o['is_enabled']) {
                    continue;
                }
                $q += (int) ($o['quantity'] ?? 0);
            }
            $per[] = $q;
        }
        if (!$per) {
            return null;
        }
        $shared = count($per) > 1 && (empty($inv['quantity_on_property']) || self::count_per_sku($inv));
        return $shared ? max($per) : array_sum($per);
    }

    // quantity varies only on properties the SKU varies on too, so every product with one SKU repeats one count
    private static function count_per_sku(array $inv): bool
    {
        $qty_on = array_map('intval', (array) ($inv['quantity_on_property'] ?? []));
        $sku_on = array_map('intval', (array) ($inv['sku_on_property'] ?? []));
        return $qty_on !== [] && $sku_on !== [] && array_diff($qty_on, $sku_on) === [];
    }

    // several products carry the SKU and quantity varies by property, so there's no single count to sync
    public static function shared_separate(array $inv, string $sku): bool
    {
        if (empty($inv['quantity_on_property']) || self::count_per_sku($inv)) {
            return false;
        }
        $n = 0;
        foreach (self::products($inv) as $p) {
            if (self::matches($p, $sku) && empty($p['is_deleted'])) {
                $n++;
            }
        }
        return $n > 1;
    }

    // one shared quantity, but the SKU is on only some variations
    public static function pooled_split(array $inv, string $sku): bool
    {
        if (!empty($inv['quantity_on_property']) || self::product_count($inv) < 2) {
            return false;
        }
        $n = 0;
        foreach (self::products($inv) as $p) {
            if (self::matches($p, $sku) && empty($p['is_deleted'])) {
                $n++;
            }
        }
        return $n > 0 && $n < self::product_count($inv);
    }

    public static function product_count(array $inv): int
    {
        $n = 0;
        foreach (self::products($inv) as $p) {
            if (empty($p['is_deleted'])) {
                $n++;
            }
        }
        return $n;
    }

    public static function price(mixed $price): float
    {
        if (is_array($price)) {
            $div = (int) ($price['divisor'] ?? 100) ?: 100;
            return round(((float) ($price['amount'] ?? 0)) / $div, 2);
        }
        return round((float) $price, 2);
    }

    // $qty 0 disables the product. null when the SKU isn't in the listing
    public static function with_quantity(array $inv, string $sku, int $qty): ?array
    {
        $found = false;
        $body = self::body($inv, static function (array $p) use ($sku, $qty, &$found): array {
            $hit = self::matches($p, $sku);
            $found = $found || $hit;
            return $hit ? ['qty' => $qty] : [];
        });
        return $found ? $body : null;
    }

    // '' for a one-product listing with no SKU, null when the listing has variations
    public static function single_sku(array $inv): ?string
    {
        if (self::product_count($inv) !== 1) {
            return null;
        }
        foreach (self::products($inv) as $p) {
            if (empty($p['is_deleted'])) {
                return trim((string) ($p['sku'] ?? ''));
            }
        }
        return null;
    }

    // null when the listing has variations or already has a SKU. nothing here replaces one
    public static function with_sku(array $inv, string $sku): ?array
    {
        if (self::single_sku($inv) !== '') {
            return null;
        }
        return self::body($inv, static fn(array $p): array => ['sku' => $sku]);
    }

    // everything echoed as read except what $change asks for: ['qty' => int] (0 disables), ['sku' => string] or []
    private static function body(array $inv, callable $change): array
    {
        $products = [];
        foreach (self::products($inv) as $p) {
            if (!empty($p['is_deleted'])) {
                continue;
            }
            $edit = $change($p);
            $hit = array_key_exists('qty', $edit);
            $qty = $hit ? (int) $edit['qty'] : 0;
            $offerings = [];
            foreach ((array) ($p['offerings'] ?? []) as $o) {
                if (!empty($o['is_deleted'])) {
                    continue;
                }
                $enabled = array_key_exists('is_enabled', $o) ? (bool) $o['is_enabled'] : true;
                $q = (int) ($o['quantity'] ?? 0);
                if ($hit) {
                    // a variation the seller switched off stays off
                    $q = max(0, $qty);
                    $enabled = $enabled && $qty > 0;
                }
                // a size Etsy sold out reads enabled at 0, and a PUT refuses that
                $enabled = $enabled && $q > 0;
                $out = ['price' => self::price($o['price'] ?? 0), 'quantity' => $q, 'is_enabled' => $enabled];
                if (!empty($o['readiness_state_id'])) {
                    $out['readiness_state_id'] = (int) $o['readiness_state_id'];
                }
                $offerings[] = $out;
            }
            $pv = [];
            foreach ((array) ($p['property_values'] ?? []) as $v) {
                $row = [
                    'property_id' => (int) ($v['property_id'] ?? 0),
                    'value_ids' => array_values(array_map('intval', (array) ($v['value_ids'] ?? []))),
                    'property_name' => (string) ($v['property_name'] ?? ''),
                    'values' => array_values(array_map('strval', (array) ($v['values'] ?? []))),
                ];
                if (isset($v['scale_id']) && $v['scale_id'] !== null) {
                    $row['scale_id'] = (int) $v['scale_id'];
                }
                $pv[] = $row;
            }
            $products[] = ['sku' => (string) ($edit['sku'] ?? $p['sku'] ?? ''), 'property_values' => $pv, 'offerings' => $offerings];
        }
        $body = ['products' => $products];
        foreach (['price_on_property', 'quantity_on_property', 'sku_on_property', 'readiness_state_on_property'] as $k) {
            if (array_key_exists($k, $inv) && is_array($inv[$k])) {
                $body[$k] = array_values(array_map('intval', $inv[$k]));
            }
        }
        return $body;
    }

    public static function enabled_total(array $body): int
    {
        $t = 0;
        foreach ((array) ($body['products'] ?? []) as $p) {
            foreach ((array) ($p['offerings'] ?? []) as $o) {
                if (!empty($o['is_enabled'])) {
                    $t += (int) ($o['quantity'] ?? 0);
                }
            }
        }
        return $t;
    }

    // Etsy's legacy 'edit' state means inactive
    public static function is_ended_state(string $state): bool
    {
        return in_array(strtolower($state), ['inactive', 'sold_out', 'expired', 'removed', 'draft', 'edit'], true);
    }
}
