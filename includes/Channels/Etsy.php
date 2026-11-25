<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ChannelError messages are plain text, every page that shows one escapes it

use SoldAndSynced\Attention;
use SoldAndSynced\Bridge;
use SoldAndSynced\Http;
use SoldAndSynced\Log;
use SoldAndSynced\Outcome;
use SoldAndSynced\Settings;
use SoldAndSynced\Tokens;

// Etsy wants the app secret on every call, so calls go through the service instead of direct
final class Etsy implements Channel, RecentListings, Catalogued, SkuWriter, EndPreview
{
    private const MAX_PAGES = 50;

    public function name(): string
    {
        return 'etsy';
    }

    public function ready(): bool
    {
        return Settings::is_connected('etsy') && (bool) Settings::flag('etsy_enabled', false) && $this->shop_id() !== '';
    }

    // the shop name sellers know, '' if Etsy won't say
    public function shop_name(string $shop_id): string
    {
        try {
            $s = $this->api('GET', "application/shops/{$shop_id}");
            return (string) ($s['shop_name'] ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function shop_id(): string
    {
        return (string) (Settings::connected_account('etsy')['shop_id'] ?? '');
    }

    // one forced token refresh on an Etsy 401
    private function api(string $method, string $rel, array $query = [], ?array $json = null, ?string $form = null): array
    {
        $token = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = Tokens::access('etsy', $attempt > 0, $token); // the retry names the token Etsy rejected
            if ($token === null) {
                throw new ChannelError(Tokens::unavailable_reason('etsy'), Tokens::unavailable_kind('etsy'));
            }
            $res = Bridge::etsy($method, $rel, $query, $json, $form, $token);
            if ($res['status'] >= 200 && $res['status'] < 300) {
                Tokens::api_ok('etsy');
                return Http::json($res) ?? [];
            }
            $detail = $this->detail($res);
            if (Bridge::is_bridge_error($res)) {
                $code = Bridge::error_code($res);
                if ($code === 'etsy_token_required') {
                    // no Etsy login reached the service, which a reconnect sends again
                    Tokens::mark_auth_failure('etsy', 'the Sold and Synced service got no Etsy login with the call');
                    throw new ChannelError('Etsy login unavailable: ' . Bridge::error_message($res), ChannelError::AUTH, $res['status']);
                }
                if ($code === 'shop_not_yours') {
                    Attention::add('etsy_shop', 'etsy_shop_not_yours', "Sold and Synced turned down an Etsy call because that shop isn't linked to this store (another site may have connected it since). Reconnect Etsy in Setup, signed in as the shop's owner.", null, 'etsy');
                    throw new ChannelError('Sold and Synced service: ' . Bridge::error_message($res), ChannelError::PERMANENT, $res['status']);
                }
                // the service refused before reaching Etsy. a store whose access is off holds the sale, as in Tokens
                $kind = match (true) {
                    in_array($code, Bridge::REFUSALS, true) => ChannelError::AUTH,
                    $code === 'etsy_not_enabled' => ChannelError::PERMANENT,
                    default => ChannelError::TRANSIENT,
                };
                throw new ChannelError('Sold and Synced service: ' . Bridge::error_message($res), $kind, $res['status']);
            }
            if ($res['status'] === 401 && $attempt === 0) {
                continue;
            }
            if ($res['status'] === 401) {
                Tokens::mark_auth_failure('etsy', $detail);
            }
            $e = ChannelError::from_status("Etsy {$method} " . preg_replace('/\d+/', '{id}', $rel), $res['status'], $detail);
            $e->provider_code = (string) $res['status']; // etsy's own answer, never the service's
            // a write with no answer or a 5xx may still have landed at Etsy, a 4xx or 429 didn't
            $e->maybe_sent = $method !== 'GET' && ($res['status'] === 0 || $res['status'] >= 500);
            throw $e;
        }
        throw new ChannelError('Etsy call failed', ChannelError::TRANSIENT);
    }

    private function detail(array $res): string
    {
        $j = Http::json($res);
        if (is_array($j)) {
            return (string) ($j['error_description'] ?? $j['error'] ?? $j['message'] ?? '');
        }
        return substr((string) $res['body'], 0, 200);
    }

    public function fetch_sales(int $since): iterable
    {
        $shop = $this->shop_id();
        $offset = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->api('GET', "application/shops/{$shop}/receipts", [
                'min_created' => $since,
                'was_paid' => 'true',
                'limit' => 100,
                'offset' => $offset,
                'sort_on' => 'created',
                'sort_order' => 'asc',
            ]);
            $receipts = (array) ($data['results'] ?? []);
            foreach ($receipts as $r) {
                $status = strtolower(trim((string) ($r['status'] ?? '')));
                $cancelled = in_array($status, ['canceled', 'cancelled'], true);
                if ($cancelled || $status === 'fully refunded') {
                    // the look-back reads the last two days again, so this may be a sale recorded on an earlier check
                    Reversals::check('etsy', (string) ($r['receipt_id'] ?? ''), $cancelled ? 'cancelled' : 'fully refunded');
                }
                if ($cancelled) {
                    continue; // paid once, but not a sale, whether cancelled before the first read or since
                }
                $lines = [];
                foreach ((array) ($r['transactions'] ?? []) as $t) {
                    $sku = trim((string) ($t['sku'] ?? '')); // '' is passed on so Capture can flag it for the seller
                    $lines[] = [
                        'line_ref' => (string) ($t['transaction_id'] ?? ''),
                        'sku' => $sku,
                        'qty' => max(1, (int) ($t['quantity'] ?? 1)),
                        'title' => html_entity_decode((string) ($t['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'remote_id' => (string) ($t['listing_id'] ?? ''), // so a twin listing with the same SKU can be told apart
                    ];
                }
                $total = is_array($r['grandtotal'] ?? null) ? ['value' => (string) EtsyInventory::price($r['grandtotal']), 'currency' => (string) ($r['grandtotal']['currency_code'] ?? '')] : null;
                yield ['order_ref' => (string) $r['receipt_id'], 'created' => (int) ($r['created_timestamp'] ?? 0), 'lines' => $lines, 'total' => $total];
            }
            if (count($receipts) < 100) {
                return;
            }
            $offset += count($receipts);
        }
    }

    public function list_active(): iterable
    {
        foreach ($this->catalog() as $entry) {
            yield from $entry['links'];
        }
    }

    // every active listing, SKU or not, from the pages the link map reads. past MAX_PAGES it throws a capped ChannelError
    public function catalog(): iterable
    {
        $shop = $this->shop_id();
        $offset = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->api('GET', "application/shops/{$shop}/listings/active", ['limit' => 100, 'offset' => $offset]);
            $listings = (array) ($data['results'] ?? []);
            foreach ($listings as $l) {
                yield self::entry($l, self::listings($l));
            }
            if (count($listings) < 100) {
                return;
            }
            $offset += count($listings);
        }
        throw ChannelError::capped_read('Etsy', $offset); // the last allowed page was full, so there may be more
    }

    // never throws, the link rows matter more than these extras
    private static function entry(array $l, array $links): array
    {
        $e = ['remote_id' => (string) ($l['listing_id'] ?? ''), 'title' => '', 'price' => null, 'currency' => '', 'qty' => null, 'variations' => false, 'image' => '', 'links' => $links];
        try {
            $e['title'] = html_entity_decode((string) ($l['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $e['qty'] = isset($l['quantity']) ? (int) $l['quantity'] : null;
            $e['variations'] = !empty($l['has_variations']) || count($links) > 1;
            if (is_array($l['price'] ?? null) && isset($l['price']['amount'])) {
                $e['price'] = EtsyInventory::price($l['price']);
                $e['currency'] = (string) ($l['price']['currency_code'] ?? '');
            }
        } catch (\Throwable $t) {
            // what was read so far is kept
        }
        return $e;
    }

    // newest changes first (a new SKU or a renewal counts), back to $since. usually one call
    public function list_recent(int $since): ?array
    {
        $shop = $this->shop_id();
        $out = [];
        for ($page = 0; $page < 3; $page++) {
            $data = $this->api('GET', "application/shops/{$shop}/listings/active", ['limit' => 100, 'offset' => $page * 100, 'sort_on' => 'updated', 'sort_order' => 'desc']);
            $listings = (array) ($data['results'] ?? []);
            foreach ($listings as $l) {
                if (!isset($l['updated_timestamp'])) {
                    return null; // no change time to go by, so can't tell what's new
                }
                if ((int) $l['updated_timestamp'] < $since) {
                    return $out;
                }
                array_push($out, ...self::listings($l));
            }
            if (count($listings) < 100) {
                return $out;
            }
        }
        return null; // more changed listings than this, the caller reads them all
    }

    // a listing with variations has no per-SKU count here, only its total
    private static function listings(array $l): array
    {
        $out = [];
        foreach (array_filter((array) ($l['skus'] ?? [])) as $sku) {
            $out[] = [
                'remote_id' => (string) $l['listing_id'],
                'sku' => trim((string) $sku),
                'qty' => isset($l['quantity']) && empty($l['has_variations']) ? (int) $l['quantity'] : null,
                'state' => 'active',
                'title' => html_entity_decode((string) ($l['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ];
        }
        return $out;
    }

    // listing id => first photo address ('' for none), the 570-wide uncropped copy, 100 listings per call
    public function images(array $listing_ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $listing_ids))), 100) as $chunk) {
            $data = $this->api('GET', 'application/listings/batch', ['listing_ids' => implode(',', $chunk), 'includes' => 'Images']);
            $out += array_fill_keys($chunk, '');
            foreach ((array) ($data['results'] ?? []) as $l) {
                $images = array_values(array_filter((array) ($l['images'] ?? []), 'is_array'));
                usort($images, static fn(array $a, array $b): int => (int) ($a['rank'] ?? 0) <=> (int) ($b['rank'] ?? 0));
                $out[(string) ($l['listing_id'] ?? '')] = (string) ($images[0]['url_570xN'] ?? '');
            }
        }
        return $out;
    }

    private function inventory(string $listing_id): array
    {
        return $this->api('GET', "application/listings/{$listing_id}/inventory");
    }

    private function state(string $listing_id): string
    {
        // getListing. the shop-scoped path only takes PATCH and a GET there is a 404 (as of 2026-10-01)
        try {
            $l = $this->api('GET', "application/listings/{$listing_id}");
        } catch (ChannelError $e) {
            if ($e->provider_code === '404') {
                return 'removed'; // deleted on Etsy, so the sale looks for a relisted copy
            }
            throw $e;
        }
        return strtolower((string) ($l['state'] ?? 'unknown'));
    }

    // what read() saw last as [listing id, state, inventory or null], so would_end() needs no second read
    private array $seen = [];

    public function read(string $remote_id, string $sku): array
    {
        $this->seen = [];
        $state = $this->state($remote_id);
        if (EtsyInventory::is_ended_state($state)) {
            $this->seen = [$remote_id, $state, null];
            return ['qty' => 0, 'state' => $state];
        }
        $inv = $this->inventory($remote_id);
        $this->seen = [$remote_id, $state, $inv];
        if (EtsyInventory::shared_separate($inv, $sku)) {
            // writing one count to each variation would multiply the stock, and ending them all would end the wrong ones
            throw new ChannelError("SKU {$sku} is used by several variations of Etsy listing {$remote_id}, each with its own stock. Give each variation its own SKU (matching your other channels); nothing was changed.", ChannelError::PERMANENT);
        }
        if (EtsyInventory::pooled_split($inv, $sku)) {
            // Etsy repeats the shared count on every variation and won't take a different one for just this SKU
            throw new ChannelError("Etsy listing {$remote_id} has one quantity for all its variations, but SKU {$sku} is on only some of them. Turn on 'Quantities vary' for that listing on Etsy so each variation keeps its own count; nothing was changed.", ChannelError::PERMANENT);
        }
        $qty = EtsyInventory::sku_quantity($inv, $sku);
        if ($qty === null) {
            // an unknown quantity would mean "end it", and a whole listing must never end over a SKU it doesn't carry
            throw new ChannelError("SKU {$sku} isn't in Etsy listing {$remote_id} any more (removed or changed there). Nothing was changed; check that listing.", ChannelError::PERMANENT);
        }
        return ['qty' => $qty, 'state' => $state];
    }

    public function end(string $remote_id, string $sku): ?string
    {
        $state = $this->state($remote_id);
        if (EtsyInventory::is_ended_state($state)) {
            return Outcome::ALREADY_ENDED;
        }
        $how = Outcome::DEACTIVATED;
        $this->listing_locked($remote_id, function () use ($remote_id, $sku, &$how): void {
            $how = $this->end_in_lock($remote_id, $sku, $this->inventory($remote_id));
        });
        return $how;
    }

    // with the listing lock held and $inv just read under it
    private function end_in_lock(string $remote_id, string $sku, array $inv): string
    {
        if (EtsyInventory::sku_quantity($inv, $sku) === null) {
            throw new ChannelError("SKU {$sku} isn't in Etsy listing {$remote_id} any more (removed or changed there). Nothing was changed; check that listing.", ChannelError::PERMANENT);
        }
        if (EtsyInventory::product_count($inv) > 1) {
            // one variation of several, so switch off just this SKU unless that leaves nothing to sell
            $body = EtsyInventory::with_quantity($inv, $sku, 0);
            if ($body !== null) {
                $body = self::keep_recent($inv, $body, $remote_id, $sku);
            }
            if ($body !== null && EtsyInventory::enabled_total($body) > 0) {
                $this->put_inventory($remote_id, $body);
                return Outcome::VARIATION_OFF;
            }
        }
        $shop = $this->shop_id();
        $this->api('PATCH', "application/shops/{$shop}/listings/{$remote_id}", [], null, http_build_query(['state' => 'inactive']));
        return Outcome::DEACTIVATED;
    }

    // what end() would do, from what read() just saw (read again only if that was another listing)
    public function would_end(string $remote_id, string $sku): ?string
    {
        [$id, $state, $inv] = $this->seen + [null, null, null];
        if ($id !== $remote_id) {
            $state = $this->state($remote_id);
            $inv = EtsyInventory::is_ended_state($state) ? null : $this->inventory($remote_id);
        }
        if (EtsyInventory::is_ended_state((string) $state)) {
            return Outcome::ALREADY_ENDED;
        }
        if (is_array($inv) && EtsyInventory::product_count($inv) > 1) {
            $body = EtsyInventory::with_quantity($inv, $sku, 0);
            if ($body !== null && EtsyInventory::enabled_total($body) > 0) {
                return Outcome::VARIATION_OFF;
            }
        }
        return Outcome::DEACTIVATED;
    }

    public function set_qty(string $remote_id, string $sku, int $qty): void
    {
        if ($qty <= 0) {
            $this->end($remote_id, $sku);
            return;
        }
        self::settling($sku);
        $planned_from = $this->planned_from($remote_id, $sku);
        $this->listing_locked($remote_id, function () use ($remote_id, $sku, $qty, $planned_from): void {
            $inv = $this->inventory($remote_id);
            $now = EtsyInventory::sku_quantity($inv, $sku);
            if ($now === null) {
                throw new ChannelError("SKU {$sku} is no longer in Etsy listing {$remote_id}", ChannelError::PERMANENT);
            }
            if ($planned_from !== null && $now < $planned_from) {
                // Etsy sold some since the read this count was planned from, so those come off as well
                $qty -= $planned_from - $now;
                Log::info(sprintf('Etsy listing %s sold %d of SKU %s meanwhile, so it is set to %d instead', $remote_id, $planned_from - $now, $sku, max(0, $qty)), 'etsy');
                if ($qty <= 0) {
                    $this->end_in_lock($remote_id, $sku, $inv);
                    return;
                }
            }
            $body = EtsyInventory::with_quantity($inv, $sku, $qty) ?? [];
            $this->put_inventory($remote_id, self::keep_recent($inv, $body, $remote_id, $sku));
        });
    }

    // the count of $sku read() saw, which the write was planned from, or null for another listing. Etsy still showing
    // that is the write settling, not a sale (as in Runner)
    private function planned_from(string $remote_id, string $sku): ?int
    {
        [$id, , $inv] = $this->seen + [null, null, null];
        if ($id !== $remote_id || !is_array($inv)) {
            return null;
        }
        $seen = EtsyInventory::sku_quantity($inv, $sku);
        $w = \SoldAndSynced\Runner::recent_writes('etsy', $remote_id)[strtolower(trim($sku))] ?? null;
        if ($seen !== null && $w !== null && $w['before'] === $seen && $w['after'] < $seen) {
            return $w['after'];
        }
        return $seen;
    }

    // an Etsy sale recorded in the last 3 minutes may not show in Etsy's count yet
    private static function settling(string $sku): void
    {
        global $wpdb;
        $e = \SoldAndSynced\Schema::table('events');
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE origin = 'etsy' AND sku = %s AND created_at >= %s", $e, $sku, gmdate('Y-m-d H:i:s', time() - 180)));
        if ($n > 0) {
            $err = new ChannelError("Etsy just sold SKU {$sku}, so its count there is left to settle for 2 minutes before it's lowered; will retry", ChannelError::TRANSIENT);
            $err->retry_at = time() + 120;
            throw $err;
        }
    }

    public function set_sku(string $remote_id, string $sku): void
    {
        $this->listing_locked($remote_id, function () use ($remote_id, $sku): void {
            $inv = $this->inventory($remote_id);
            $has = EtsyInventory::single_sku($inv);
            if ($has === null) {
                throw new ChannelError("Etsy listing {$remote_id} has variations: give each one its own SKU on Etsy.", ChannelError::PERMANENT);
            }
            if ($has !== '') {
                if (strcasecmp($has, $sku) === 0) {
                    return;
                }
                throw new ChannelError("Etsy listing {$remote_id} already has the SKU {$has}. It was left as it is.", ChannelError::PERMANENT);
            }
            $body = EtsyInventory::with_sku($inv, $sku);
            if ($body === null) {
                throw new ChannelError("Etsy listing {$remote_id} can't be given a SKU from here.", ChannelError::PERMANENT);
            }
            if (EtsyInventory::enabled_total($body) <= 0) {
                // etsy inventory is never written at a total of 0
                throw new ChannelError("Etsy listing {$remote_id} has nothing left for sale (sold out or switched off), so no SKU was added. Nothing was changed.", ChannelError::PERMANENT);
            }
            $this->put_inventory($remote_id, $body);
        });
    }

    // a write sends the whole listing's inventory, so variations of one listing are written one at a time, and a
    // sibling's write from the last 2 minutes Etsy doesn't show yet is carried in, not undone by a stale read
    private function listing_locked(string $remote_id, callable $fn): void
    {
        $ran = \SoldAndSynced\Lock::with('etsy-listing:' . $remote_id, static function () use ($fn): bool {
            $fn();
            return true;
        }, 20);
        if ($ran !== true) {
            throw new ChannelError("Etsy listing {$remote_id} is being changed by another sale right now; will retry", ChannelError::TRANSIENT);
        }
    }

    private static function keep_recent(array $inv, array $body, string $remote_id, string $sku): array
    {
        foreach (\SoldAndSynced\Runner::recent_writes('etsy', $remote_id) as $other => $w) {
            if (strcasecmp($other, trim($sku)) === 0) {
                continue;
            }
            // only when Etsy still shows exactly what that write started from (stale). anything else is newer
            if (EtsyInventory::sku_quantity($inv, $other) === $w['before']) {
                $body = EtsyInventory::with_quantity($body, $other, $w['after']) ?? $body;
            }
        }
        return $body;
    }

    private function put_inventory(string $listing_id, array $body): void
    {
        $this->api('PUT', "application/listings/{$listing_id}/inventory", ['max_variations_supported' => 3], $body);
    }
}
