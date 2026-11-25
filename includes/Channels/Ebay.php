<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the log and alerts, escaped wherever it is shown

use SoldAndSynced\Counters;
use SoldAndSynced\Http;
use SoldAndSynced\Log;
use SoldAndSynced\Outcome;
use SoldAndSynced\Redact;
use SoldAndSynced\Settings;
use SoldAndSynced\Tokens;

// called directly with the seller's access token, the service only mints and refreshes tokens. orders come from the
// Fulfillment API and listings through Trading
final class Ebay implements Channel, RecentListings, Catalogued, SkuWriter, EndPreview
{
    private const MAX_PAGES = 50;

    // production unless a test rig points it at eBay's sandbox
    private static function api_base(): string
    {
        return rtrim((string) apply_filters('soldandsynced_ebay_api_base', 'https://api.ebay.com'), '/');
    }

    // a failed one of these may still have landed, so it's marked maybe_sent
    private const WRITES = ['ReviseInventoryStatus', 'EndItem', 'EndFixedPriceItem', 'ReviseItem'];

    public function name(): string
    {
        return 'ebay';
    }

    public function ready(): bool
    {
        return Settings::is_connected('ebay');
    }

    // $probe only asks about the account (GetUserPreferences), so a reply that looks like a login problem doesn't
    // refresh or mark the login failing
    private function trading(string $call, string $inner, bool $probe = false): \SimpleXMLElement
    {
        $token = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = Tokens::access('ebay', $attempt > 0, $token); // the retry names the token eBay rejected
            if ($token === null) {
                throw new ChannelError(Tokens::unavailable_reason('ebay'), Tokens::unavailable_kind('ebay'));
            }
            $res = Http::request('POST', self::api_base() . '/ws/api.dll', [
                'Content-Type' => 'text/xml; charset=utf-8',
                'X-EBAY-API-COMPATIBILITY-LEVEL' => EbayXml::COMPAT,
                'X-EBAY-API-CALL-NAME' => $call,
                'X-EBAY-API-SITEID' => '0',
                'X-EBAY-API-IAF-TOKEN' => $token,
            ], EbayXml::envelope($call, $inner), 30);
            Counters::bump('ebay_trading_calls');
            $write = in_array($call, self::WRITES, true);
            if ($res['status'] === 0 || $res['status'] >= 500 || $res['status'] === 429) {
                $e = ChannelError::from_status("eBay {$call}", $res['status'], (string) ($res['error'] ?? ''));
                $e->maybe_sent = $write && $res['status'] !== 429;
                throw $e;
            }
            $doc = EbayXml::parse($res['body']);
            $st = EbayXml::status($doc);
            if ($res['status'] === 401 || $st['auth']) {
                if ($probe) {
                    throw new ChannelError("eBay {$call}: not allowed (" . ($st['message'] ?? 'HTTP ' . $res['status']) . ')', ChannelError::PERMANENT, $res['status']);
                }
                if ($attempt === 0) {
                    continue;
                }
                Tokens::mark_auth_failure('ebay', (string) ($st['message'] ?? 'HTTP 401'));
                throw new ChannelError("eBay {$call}: login rejected", ChannelError::AUTH, 401);
            }
            if ($doc === null) {
                $e = new ChannelError("eBay {$call}: unreadable response (HTTP {$res['status']})", ChannelError::TRANSIENT, $res['status']);
                $e->maybe_sent = $write;
                throw $e;
            }
            if (in_array($st['ack'], ['Failure', 'PartialFailure'], true)) {
                $code = (string) ($st['code'] ?? '');
                if ($code === '518') {
                    // the limit is shared by every store, so retrying before eBay resets it only adds alerts
                    $e = new ChannelError("eBay {$call}: the daily eBay call limit shared by every Sold and Synced store is used up (518), so this waits for eBay to reset it at midnight Pacific time", ChannelError::TRANSIENT, $res['status']);
                    $e->provider_code = $code;
                    $e->retry_at = self::limit_resets_at();
                    Counters::bump('ebay_call_limit'); // the next heartbeat tells the service, which pages the owner
                    throw $e;
                }
                // 10007 internal error is eBay's side and worth retrying
                $kind = $code === '10007' ? ChannelError::TRANSIENT : ChannelError::PERMANENT;
                $e = new ChannelError("eBay {$call}: " . ($st['message'] ?? 'error') . ' (' . ($st['code'] ?? '?') . ')', $kind, $res['status']);
                $e->provider_code = $code;
                $e->maybe_sent = $write && $code === '10007'; // eBay says a write may have landed despite it
                throw $e;
            }
            Tokens::api_ok('ebay');
            return $doc;
        }
        throw new ChannelError("eBay {$call} failed", ChannelError::TRANSIENT);
    }

    // eBay resets an app's daily call limits at midnight Pacific, plus 5 minutes for clock drift
    public static function limit_resets_at(): int
    {
        $pacific = (new \DateTimeImmutable('@' . time()))->setTimezone(new \DateTimeZone('America/Los_Angeles'));
        return $pacific->modify('tomorrow')->getTimestamp() + 300;
    }

    private function rest(string $path, array $query): array
    {
        $token = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $token = Tokens::access('ebay', $attempt > 0, $token);
            if ($token === null) {
                throw new ChannelError(Tokens::unavailable_reason('ebay'), Tokens::unavailable_kind('ebay'));
            }
            $url = self::api_base() . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
            $res = Http::request('GET', $url, ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'], null, 30);
            if ($res['status'] === 200) {
                Tokens::api_ok('ebay');
                return Http::json($res) ?? [];
            }
            if ($res['status'] === 401 && $attempt === 0) {
                continue;
            }
            $j = Http::json($res);
            $detail = is_array($j) ? (string) ($j['errors'][0]['message'] ?? '') : '';
            if ($res['status'] === 401) {
                Tokens::mark_auth_failure('ebay', $detail ?: 'HTTP 401');
            }
            throw ChannelError::from_status('eBay orders', $res['status'], $detail);
        }
        throw new ChannelError('eBay call failed', ChannelError::TRANSIENT);
    }

    public function fetch_sales(int $since): iterable
    {
        $offset = 0;
        $from = gmdate('Y-m-d\TH:i:s.000\Z', $since);
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->rest('/sell/fulfillment/v1/order', ['filter' => "creationdate:[{$from}..]", 'limit' => 200, 'offset' => $offset]);
            $orders = (array) ($data['orders'] ?? []);
            foreach ($orders as $o) {
                $cancelled = strtoupper((string) ($o['cancelStatus']['cancelState'] ?? '')) === 'CANCELED';
                $refunded = strtoupper((string) ($o['orderPaymentStatus'] ?? '')) === 'FULLY_REFUNDED';
                if ($cancelled || $refunded) {
                    // the look-back reads the last two days again, so this may be a sale recorded on an earlier check
                    Reversals::check('ebay', (string) ($o['orderId'] ?? ''), $cancelled ? 'cancelled' : 'fully refunded');
                }
                if ($cancelled) {
                    // not a sale, whether cancelled before the first read (eBay leaves those NOT_STARTED) or since. a
                    // cancel that is only requested (IN_PROGRESS) still counts until eBay says it's done
                    continue;
                }
                $lines = [];
                foreach ((array) ($o['lineItems'] ?? []) as $li) {
                    $sku = trim((string) ($li['sku'] ?? ''));
                    $lines[] = [
                        'line_ref' => (string) ($li['lineItemId'] ?? ''),
                        'sku' => $sku,
                        'qty' => max(1, (int) ($li['quantity'] ?? 1)),
                        'title' => html_entity_decode((string) ($li['title'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'remote_id' => (string) ($li['legacyItemId'] ?? ''), // so a twin listing with the same SKU can be told apart
                    ];
                }
                $created = strtotime((string) ($o['creationDate'] ?? '')) ?: 0;
                $total = is_array($o['pricingSummary']['total'] ?? null) ? ['value' => (string) ($o['pricingSummary']['total']['value'] ?? ''), 'currency' => (string) ($o['pricingSummary']['total']['currency'] ?? '')] : null;
                yield ['order_ref' => (string) $o['orderId'], 'created' => $created, 'lines' => $lines, 'total' => $total];
            }
            if (count($orders) < 200 || empty($data['next'])) {
                return;
            }
            $offset += count($orders);
        }
    }

    public function list_active(): iterable
    {
        foreach ($this->catalog() as $entry) {
            yield from $entry['links'];
        }
    }

    // past MAX_PAGES pages of 200 it throws a capped ChannelError instead of ending normally
    public function catalog(): iterable
    {
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $doc = $this->active_page($page, 200, '');
            $items = EbayXml::all($doc, 'ActiveList/ItemArray/Item');
            foreach ($items as $item) {
                $l = self::listing($item);
                yield self::entry($item, $l !== null ? [$l] : []);
            }
            $pages = (int) (EbayXml::text($doc, 'ActiveList/PaginationResult/TotalNumberOfPages') ?? 1);
            if ($page >= $pages || count($items) < 200) {
                return;
            }
        }
        throw ChannelError::capped_read('eBay', self::MAX_PAGES * 200); // eBay says there are pages past the last allowed one
    }

    // never throws because the link rows matter more than these extras
    private static function entry(\SimpleXMLElement $item, array $links): array
    {
        $e = ['remote_id' => (string) EbayXml::text($item, 'ItemID'), 'title' => (string) EbayXml::text($item, 'Title'), 'price' => null, 'currency' => '', 'qty' => null, 'variations' => false, 'image' => '', 'links' => $links];
        try {
            $avail = EbayXml::text($item, 'QuantityAvailable');
            $e['qty'] = $avail !== null ? (int) $avail : null;
            $e['variations'] = count(EbayXml::all($item, 'Variations/Variation')) > 0;
            $price = EbayXml::text($item, 'SellingStatus/CurrentPrice');
            // an auction's ('Chinese') current price is the bid so far, not what the seller asks, so it stays unknown
            if ($price !== null && is_numeric($price) && EbayXml::text($item, 'ListingType') !== 'Chinese') {
                $e['price'] = round((float) $price, 2);
                $e['currency'] = (string) EbayXml::attr($item, 'SellingStatus/CurrentPrice', 'currencyID');
            }
            $e['image'] = (string) EbayXml::text($item, 'PictureDetails/GalleryURL');
        } catch (\Throwable $t) {
            // what was read so far is kept
        }
        return $e;
    }

    // GetItems one cheap check may spend on changed listings the map doesn't link. past that a full read is cheaper
    private const RECENT_READS = 5;

    // listings changed since $since (GetSellerEvents, one call), then GetItem for each one the map doesn't link,
    // since events carry no custom label. null when that's more reads than it's worth
    public function list_recent(int $since): ?array
    {
        $doc = $this->trading('GetSellerEvents', '<ModTimeFrom>' . gmdate('Y-m-d\TH:i:s.000\Z', $since) . '</ModTimeFrom><HideVariations>true</HideVariations>');
        $items = EbayXml::all($doc, 'ItemArray/Item');
        if (count($items) >= 3000) {
            return null; // eBay's cap, so the reply may be missing some
        }
        $changed = [];
        foreach ($items as $item) {
            $id = (string) EbayXml::text($item, 'ItemID');
            if ($id !== '' && strtolower((string) EbayXml::text($item, 'SellingStatus/ListingStatus')) === 'active') {
                $changed[] = $id;
            }
        }
        $ids = array_values(array_diff(array_unique($changed), \SoldAndSynced\Links::linked_ids('ebay')));
        if (count($ids) > self::RECENT_READS) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            try {
                $doc = $this->trading('GetItem', '<ItemID>' . EbayXml::esc($id) . '</ItemID><DetailLevel>ReturnAll</DetailLevel>');
            } catch (ChannelError $e) {
                if ($e->kind === ChannelError::PERMANENT) {
                    continue; // deleted since the events call, so not for sale
                }
                throw $e;
            }
            $item = EbayXml::all($doc, 'Item')[0] ?? null;
            if ($item === null || EbayXml::listing_status($doc) !== 'active') {
                continue;
            }
            $l = self::listing($item);
            if ($l !== null) {
                $l['qty'] = EbayXml::available($doc); // GetItem has no QuantityAvailable
                $out[] = $l;
            }
        }
        return $out;
    }

    private function active_page(int $page, int $per, string $sort): \SimpleXMLElement
    {
        return $this->trading('GetMyeBaySelling', '<ActiveList><Include>true</Include>' . $sort . '<Pagination><EntriesPerPage>' . $per . '</EntriesPerPage><PageNumber>' . $page . '</PageNumber></Pagination></ActiveList><DetailLevel>ReturnAll</DetailLevel>');
    }

    private static function listing(\SimpleXMLElement $item): ?array
    {
        $sku = trim((string) EbayXml::text($item, 'SKU'));
        if ($sku === '' || EbayXml::all($item, 'Variations/Variation')) {
            return null; // variation listings carry SKUs per variation, which aren't synced, even with a SKU on the parent
        }
        $avail = EbayXml::text($item, 'QuantityAvailable');
        return [
            'remote_id' => (string) EbayXml::text($item, 'ItemID'),
            'sku' => $sku,
            'qty' => $avail !== null ? (int) $avail : null,
            'state' => 'active',
            'title' => (string) EbayXml::text($item, 'Title'),
        ];
    }

    // [item id, listing type, duration, quantity sold] from the last read(), so end() knows whether eBay can keep it
    // at 0 and set_qty() knows what eBay had sold when the count it writes was planned
    private array $seen = [];

    // the last set_qty() here as [item id, quantity sold at the read it was planned from, quantity written]
    private array $wrote = [];

    // why eBay refused to keep the last listing at 0, '' when it didn't. end() falls back to ending it
    public string $refused = '';

    public function read(string $remote_id, string $sku): array
    {
        $this->seen = [];
        [$wrote_id, $wrote_sold, $wrote_qty] = $this->wrote + [null, 0, 0];
        $this->wrote = [];
        $doc = $this->trading('GetItem', '<ItemID>' . EbayXml::esc($remote_id) . '</ItemID><DetailLevel>ReturnAll</DetailLevel>');
        $sold = (int) (EbayXml::text($doc, 'Item/SellingStatus/QuantitySold') ?? 0);
        $this->seen = [$remote_id, EbayXml::text($doc, 'Item/ListingType'), EbayXml::text($doc, 'Item/ListingDuration'), $sold];
        $status = EbayXml::listing_status($doc);
        if ($status !== 'active') {
            return ['qty' => 0, 'state' => $status];
        }
        if (EbayXml::has_variations($doc)) {
            throw new ChannelError("eBay listing {$remote_id} has variations: those aren't synced yet. Nothing was changed; adjust it there by hand.", ChannelError::PERMANENT);
        }
        $has = trim((string) EbayXml::text($doc, 'Item/SKU'));
        if (strcasecmp($has, trim($sku)) !== 0) {
            // the link map can be hours old, and a listing relabelled since isn't the one that sold
            throw new ChannelError("SKU {$sku} isn't on eBay listing {$remote_id} any more (" . ($has === '' ? 'it has no custom label now' : "its custom label is now {$has}") . '). Nothing was changed; check that listing.', ChannelError::PERMANENT);
        }
        $qty = EbayXml::available($doc);
        if ($wrote_id === $remote_id && $qty !== null && $sold > (int) $wrote_sold) {
            // an eBay sale landed between the read the written count was planned from and the write, which put that
            // unit back on sale. this is the check read right after the write, so take it off again here
            $fix = max(0, (int) $wrote_qty - ($sold - (int) $wrote_sold));
            Log::info(sprintf('eBay listing %s sold %d while SKU %s was being lowered to %d, so it is set to %d instead', $remote_id, $sold - (int) $wrote_sold, $sku, (int) $wrote_qty, $fix), 'ebay');
            if ($fix > 0) {
                $this->trading('ReviseInventoryStatus', '<InventoryStatus><ItemID>' . EbayXml::esc($remote_id) . '</ItemID><Quantity>' . $fix . '</Quantity></InventoryStatus>');
                return ['qty' => $fix, 'state' => 'active'];
            }
            return ['qty' => 0, 'state' => $this->end($remote_id, $sku) === Outcome::KEPT_ZERO ? 'active' : 'ended'];
        }
        return ['qty' => $qty, 'state' => 'active'];
    }

    public static function keep_at_zero(): bool
    {
        return Settings::get('ebay_end_mode', 'end') === 'zero';
    }

    // kept at 0 with eBay's out-of-stock option when chosen and allowed, otherwise ended, and the outcome says why
    public function end(string $remote_id, string $sku): ?string
    {
        $this->refused = '';
        if (!self::keep_at_zero()) {
            return $this->end_item($remote_id);
        }
        $plan = $this->zero_plan($remote_id);
        if ($plan !== Outcome::KEPT_ZERO) {
            return $this->end_item($remote_id) === Outcome::ALREADY_ENDED ? Outcome::ALREADY_ENDED : $plan;
        }
        try {
            $this->trading('ReviseInventoryStatus', '<InventoryStatus><ItemID>' . EbayXml::esc($remote_id) . '</ItemID><Quantity>0</Quantity></InventoryStatus>');
            return Outcome::KEPT_ZERO;
        } catch (ChannelError $e) {
            if ($e->kind !== ChannelError::PERMANENT) {
                throw $e; // no answer, a busy eBay or a login problem is retried as usual, and the retry reads it first
            }
            // eBay said no (the option was turned off since the check, or this listing can't be kept at 0), so
            // end it and ask about the option again so the outcome says which
            $this->refused = $e->getMessage();
            $on = $this->oos(true);
            if ($this->end_item($remote_id) === Outcome::ALREADY_ENDED) {
                return Outcome::ALREADY_ENDED;
            }
            return $on === false ? Outcome::ENDED_OOS_OFF : Outcome::ENDED_NOT_KEPT;
        }
    }

    public function would_end(string $remote_id, string $sku): ?string
    {
        if (!self::keep_at_zero()) {
            return Outcome::ENDED;
        }
        $plan = $this->zero_plan($remote_id);
        return $plan === Outcome::KEPT_ZERO && $this->oos() === null ? null : $plan; // can't tell while the option is unknown
    }

    // KEPT_ZERO to try it, ENDED_NOT_KEPT since eBay keeps only Good 'Til Cancelled fixed-price listings at 0, or
    // ENDED_OOS_OFF when the account's out-of-stock option is off
    private function zero_plan(string $remote_id): string
    {
        [$id, $type, $duration] = $this->seen + [null, null, null];
        if ($id === $remote_id && $type !== null) {
            $fixed = in_array($type, ['FixedPriceItem', 'StoresFixedPrice'], true);
            if (!$fixed || ($duration !== null && $duration !== 'GTC')) {
                return Outcome::ENDED_NOT_KEPT;
            }
        }
        return $this->oos() === false ? Outcome::ENDED_OOS_OFF : Outcome::KEPT_ZERO;
    }

    private function end_item(string $remote_id): string
    {
        try {
            $this->trading('EndItem', '<ItemID>' . EbayXml::esc($remote_id) . '</ItemID><EndingReason>NotAvailable</EndingReason>');
        } catch (ChannelError $e) {
            // 1047 "Auction has been closed" means already ended, which counts as done
            if ($e->provider_code === '1047') {
                return Outcome::ALREADY_ENDED;
            }
            throw $e;
        }
        return Outcome::ENDED;
    }

    private const OOS_OPTION = 'soldandsynced_ebay_oos';

    // null when eBay couldn't be asked or didn't say. asked at most hourly, ten minutes after a failed ask,
    // or at once when $fresh. the answer is kept for Setup
    public function oos(bool $fresh = false): ?bool
    {
        $user = (string) (Settings::connected_account('ebay')['username'] ?? '');
        $c = self::oos_status();
        if (!$fresh && $c['at'] > 0 && $c['user'] === $user && time() - $c['at'] < ($c['on'] === null ? 600 : 3600)) {
            return $c['on'];
        }
        $on = null;
        $error = '';
        try {
            $doc = $this->trading('GetUserPreferences', '<ShowOutOfStockControlPreference>true</ShowOutOfStockControlPreference>', true);
            $v = EbayXml::text($doc, 'OutOfStockControlPreference');
            if ($v === null) {
                $error = "eBay didn't say";
            } else {
                $on = strtolower($v) === 'true';
            }
        } catch (ChannelError $e) {
            $error = mb_substr(Redact::text($e->getMessage()), 0, 200);
        }
        update_option(self::OOS_OPTION, ['on' => $on, 'at' => time(), 'user' => $user, 'error' => $error], false);
        return $on;
    }

    // the last answer, without asking eBay
    public static function oos_status(): array
    {
        $c = get_option(self::OOS_OPTION, []);
        $c = is_array($c) ? $c : [];
        return [
            'on' => isset($c['on']) && is_bool($c['on']) ? $c['on'] : null,
            'at' => (int) ($c['at'] ?? 0),
            'user' => (string) ($c['user'] ?? ''),
            'error' => (string) ($c['error'] ?? ''),
        ];
    }

    public function set_qty(string $remote_id, string $sku, int $qty): void
    {
        if ($qty <= 0) {
            $this->end($remote_id, $sku);
            return;
        }
        $this->trading('ReviseInventoryStatus', '<InventoryStatus><ItemID>' . EbayXml::esc($remote_id) . '</ItemID><Quantity>' . (int) $qty . '</Quantity></InventoryStatus>');
        [$id, , , $sold] = $this->seen + [null, null, null, 0];
        $this->wrote = $id === $remote_id ? [$remote_id, (int) $sold, $qty] : [];
    }

    // the SKU is eBay's "custom label". two calls, a read of the listing and then the revise
    public function set_sku(string $remote_id, string $sku): void
    {
        $doc = $this->trading('GetItem', '<ItemID>' . EbayXml::esc($remote_id) . '</ItemID><DetailLevel>ReturnAll</DetailLevel>');
        if (EbayXml::listing_status($doc) !== 'active') {
            throw new ChannelError("eBay listing {$remote_id} is no longer active.", ChannelError::PERMANENT);
        }
        if (EbayXml::has_variations($doc)) {
            throw new ChannelError("eBay listing {$remote_id} has variations: those aren't synced yet.", ChannelError::PERMANENT);
        }
        $has = trim((string) EbayXml::text($doc, 'Item/SKU'));
        if ($has !== '') {
            if (strcasecmp($has, $sku) === 0) {
                return;
            }
            throw new ChannelError("eBay listing {$remote_id} already has the SKU (custom label) {$has}. It was left as it is.", ChannelError::PERMANENT);
        }
        $this->trading('ReviseItem', '<Item><ItemID>' . EbayXml::esc($remote_id) . '</ItemID><SKU>' . EbayXml::esc($sku) . '</SKU></Item>');
    }
}
