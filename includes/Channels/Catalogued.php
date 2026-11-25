<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// everything for sale, SKU or not, from the link map's own read. a page limit throws a capped ChannelError
// once what was read is given out
interface Catalogued
{
    // ['remote_id', 'title', 'price' => ?float, 'currency', 'qty' => ?int, 'variations' => bool, 'image', 'links'],
    // links being that listing's list_active() rows
    public function catalog(): iterable;
}
