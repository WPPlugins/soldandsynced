<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// what a sync did on one channel, or would do in Preview. rows without one keep the generic label, since
// today's settings are never read back into old rows
final class Outcome
{
    // store: draft (hidden from the shop), stock 0 and out of stock
    public const DRAFT = 'draft';
    // store: stock 0 and out of stock, still visible
    public const OUT_OF_STOCK = 'outofstock';
    // store: a variation at stock 0 and out of stock (variations are never drafted)
    public const VARIATION_OUT = 'variation_out';
    // Etsy: listing deactivated
    public const DEACTIVATED = 'deactivated';
    // Etsy: one variation of several turned off, the listing stays active
    public const VARIATION_OFF = 'variation_off';
    // eBay: listing ended
    public const ENDED = 'ended';
    // eBay: kept at quantity 0 with eBay's out-of-stock option (hidden from search)
    public const KEPT_ZERO = 'kept_zero';
    // eBay: meant to keep at 0 but the out-of-stock option is off in the eBay account, so ended
    public const ENDED_OOS_OFF = 'ended_oos_off';
    // eBay: meant to keep at 0 but eBay wouldn't for this listing (an auction, or eBay refused), so ended
    public const ENDED_NOT_KEPT = 'ended_not_kept';
    // Etsy or eBay: already not for sale, so nothing changed
    public const ALREADY_ENDED = 'already_ended';
    // any channel: quantity lowered
    public const LOWERED = 'lowered';
    // store: added to a code when ending the item turned its backorders off
    public const BACKORDERS_OFF = '+bo_off';

    // a paused copy keeps the tables it was copied with, so the column can be missing
    public static function ready(): bool
    {
        return Schema::version() >= 6;
    }

    // [label, note or ''] for a recorded outcome, Preview wording when $would. null for an unknown code, so the
    // caller shows the generic label
    public static function words(string $target, string $code, bool $would): ?array
    {
        if (str_ends_with($code, self::BACKORDERS_OFF)) {
            // the seller finds the backorders setting changed, so the row says who did it and why
            $w = self::words($target, substr($code, 0, -strlen(self::BACKORDERS_OFF)), $would);
            $note = $would ? "Would turn backorders off (Do not allow) so it can't be ordered." : "Backorders turned off (Do not allow) so it can't be ordered.";
            return $w === null ? null : [$w[0], trim($w[1] . ' ' . $note)];
        }
        $w = match ($code) {
            self::DRAFT => ['Hidden (draft), stock 0', 'Would hide (draft), stock 0', ''],
            self::OUT_OF_STOCK => ['Out of stock, still visible', 'Would set out of stock, still visible', ''],
            self::VARIATION_OUT => ['Variation out of stock', 'Would set the variation out of stock', ''],
            self::DEACTIVATED => ['Deactivated the listing', 'Would deactivate the listing', ''],
            self::VARIATION_OFF => ['Turned off this variation', 'Would turn off this variation', ''],
            self::ENDED => ['Ended the listing', 'Would end the listing', ''],
            self::KEPT_ZERO => ['Kept at 0, hidden from search', 'Would keep at 0, hidden from search', ''],
            self::ENDED_OOS_OFF => ['Ended the listing', 'Would end the listing', "eBay's out-of-stock option is off in your eBay account, so it isn't kept at 0."],
            self::ENDED_NOT_KEPT => ['Ended the listing', 'Would end the listing', "eBay wouldn't keep this listing at 0."],
            self::ALREADY_ENDED => $target === 'etsy'
                ? ['Already inactive, no change', 'Already inactive, no change', '']
                : ['Already ended, no change', 'Already ended, no change', ''],
            self::LOWERED => ['Lowered quantity', 'Would lower quantity', ''],
            default => null,
        };
        return $w === null ? null : [$would ? $w[1] : $w[0], $w[2]];
    }

    // a listing meant to be kept at 0 that reads back as ended was ended by eBay, whatever was intended
    public static function settle(?string $code, array $after): ?string
    {
        if ($code === self::KEPT_ZERO && ($after['state'] ?? 'active') !== 'active') {
            return self::ENDED;
        }
        return $code;
    }
}
