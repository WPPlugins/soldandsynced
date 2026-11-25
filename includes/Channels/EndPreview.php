<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// what end() would do to a listing, without writing, so Preview's Activity says exactly what Active will do
interface EndPreview
{
    // an Outcome code, or null when it can't tell. called just after read() of the same listing
    public function would_end(string $remote_id, string $sku): ?string;
}
