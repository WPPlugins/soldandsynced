<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

interface Channel
{
    public function name(): string;

    // connected and allowed to run
    public function ready(): bool;

    // sales since $since (unix) as ['order_ref', 'created', 'lines' => [['line_ref', 'sku', 'qty', 'title']]].
    // lines without a SKU are dropped
    public function fetch_sales(int $since): iterable;

    // only listings that have a SKU, as ['remote_id', 'sku', 'qty' => ?int, 'state', 'title']
    public function list_active(): iterable;

    // ['qty' => ?int, 'state' => 'active' or an ended state], read live. null qty is unknown
    public function read(string $remote_id, string $sku): array;

    // end the listing, or only that SKU's variation. gives an Outcome code, or null when the channel doesn't say
    public function end(string $remote_id, string $sku): ?string;

    // qty is always >= 1, zero goes through end()
    public function set_qty(string $remote_id, string $sku, int $qty): void;
}
