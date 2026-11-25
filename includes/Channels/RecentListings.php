<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// find a SKU missing from the link map with one call instead of re-reading every listing
interface RecentListings
{
    // active listings with a SKU added or changed since $since, newest first. null when it can't tell (too many
    // new listings, no timestamps) and the caller refreshes in full
    public function list_recent(int $since): ?array;
}
