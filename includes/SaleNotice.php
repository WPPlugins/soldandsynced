<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// a store sale is recorded inside the checkout, so recording only queues and the background run sends
final class SaleNotice
{
    private const QUEUE = 'soldandsynced_sale_notices';
    private const MAX_QUEUE = 50;

    public static function channels(): array
    {
        $picked = array_map('trim', explode(',', (string) Settings::get('sale_notices', '')));
        return array_values(array_intersect(Settings::CHANNELS, $picked));
    }

    public static function queue(string $origin, array $sale): void
    {
        try {
            if (!in_array($origin, self::channels(), true)) {
                return;
            }
            $notice = self::compose($origin, $sale);
            Lock::with('salenotice', static function () use ($notice): bool {
                $q = self::pending();
                $q[] = $notice;
                update_option(self::QUEUE, array_slice($q, -self::MAX_QUEUE), false);
                return true;
            });
        } catch (\Throwable $e) {
            // a notice never gets in the way of recording the sale
        }
    }

    public static function flush(): int
    {
        try {
            $batch = Lock::with('salenotice', static function (): array {
                $q = self::pending();
                if ($q !== []) {
                    delete_option(self::QUEUE);
                }
                return $q;
            });
            $sent = 0;
            foreach ((array) $batch as $n) {
                Alerts::sale((string) $n['title'], (string) $n['body'], $n['button'] ?? null, $n['email'] ?? null);
                $sent++;
            }
            return $sent;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** @return array{title: string, body: string, button: ?array{label: string, url: string}, email: array} */
    public static function compose(string $origin, array $sale): array
    {
        $lines = array_values((array) ($sale['lines'] ?? []));
        $where = $origin === 'wc' ? 'in your store' : 'on ' . Alerts::name($origin);
        $first = trim((string) ($lines[0]['title'] ?? '')) ?: 'an item';
        $more = count($lines) > 1 ? sprintf(' (+%d more)', count($lines) - 1) : '';
        $title = 'Sold ' . $where . ': ' . mb_substr($first, 0, 90) . $more;

        $body = [];
        $facts = [];
        foreach ($lines as $i => $line) {
            $name = trim((string) ($line['title'] ?? ''));
            $qty = max(1, (int) ($line['qty'] ?? 1));
            $sku = trim((string) ($line['sku'] ?? ''));
            $skuline = $sku !== '' ? "SKU {$sku}" : "No SKU, so it isn't synced anywhere else";
            $body[] = $name . ($qty > 1 ? " (x{$qty})" : '') . "\n" . $skuline;
            if (count($lines) > 1) {
                $facts[] = ['Item ' . ($i + 1), $name . "\n" . $skuline . ($qty > 1 ? " · qty {$qty}" : '')];
            } else {
                $facts[] = $sku !== '' ? ['SKU', $sku] : ['SKU', "None, so it isn't synced anywhere else"];
                if ($qty > 1) {
                    $facts[] = ['Quantity', (string) $qty];
                }
            }
        }
        $total = self::money($sale['total'] ?? null);
        if ($total !== '') {
            $body[] = 'Order total: ' . $total;
            $facts[] = ['Order total', $total];
        }
        $ref = (string) ($sale['order_ref'] ?? '');
        $order = ($origin === 'wc' ? 'Store' : Alerts::name($origin)) . ' order';
        $body[] = $order . ' ' . ($origin === 'wc' ? '#' : '') . $ref;
        $facts[] = [$order, ($origin === 'wc' ? '#' : '') . $ref];
        return [
            'title' => $title,
            'body' => implode("\n\n", $body),
            'button' => self::order_link($origin, $ref),
            'email' => [
                'tone' => 'ok',
                'eyebrow' => 'Sold ' . $where,
                'heading' => count($lines) > 1 ? count($lines) . ' items in one order' : $first,
                'preheader' => $total !== '' ? $total . ' · ' . $first : $first,
                'paragraphs' => [],
                'facts' => $facts,
                'notes' => [],
            ],
        ];
    }

    private static function money(mixed $total): string
    {
        if (!is_array($total) || !is_numeric($total['value'] ?? null)) {
            return '';
        }
        $cur = strtoupper((string) ($total['currency'] ?? ''));
        $amount = number_format((float) $total['value'], 2);
        return $cur === 'USD' || $cur === '' ? '$' . $amount : $amount . ' ' . $cur;
    }

    private static function order_link(string $origin, string $ref): ?array
    {
        if ($ref === '') {
            return null;
        }
        return match ($origin) {
            'ebay' => ['label' => 'Open the order on eBay', 'url' => 'https://www.ebay.com/sh/ord/details?orderid=' . rawurlencode($ref)],
            'etsy' => ['label' => 'Open your Etsy orders', 'url' => 'https://www.etsy.com/your/orders/sold'],
            // WooCommerce sends this old edit address on to the orders screen when HPOS is on
            'wc' => ctype_digit($ref) ? ['label' => 'Open the order', 'url' => admin_url('post.php?post=' . $ref . '&action=edit')] : null,
            default => null,
        };
    }

    private static function pending(): array
    {
        $q = get_option(self::QUEUE, []);
        return is_array($q) ? $q : [];
    }
}
