<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// a listing with no SKU can be given one when the seller accepts a match on Matches
interface SkuWriter
{
    // a different SKU already on the listing is refused (permanent ChannelError), the same one counts as done
    public function set_sku(string $remote_id, string $sku): void;
}
