<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// secrets live in separate encrypted options that aren't autoloaded, so a settings dump never carries a token
final class Settings
{
    public const MAIN = 'soldandsynced_settings';
    public const SECRET = 'soldandsynced_site_secret';
    public const SITE_KEY = 'soldandsynced_site_key';
    public const PENDING = 'soldandsynced_pending_connect';
    public const TOKEN_PREFIX = 'soldandsynced_token_';
    private const REFUSED_UNTIL = 'soldandsynced_service_refused_until';
    private const STOP_BEGAN = 'soldandsynced_stop_began';
    private const LONG_STOP = 'soldandsynced_long_stop';
    // past this, catching up would replay sales the seller has already handled by hand
    public const LONG_GAP = 7 * 86400;

    public const CHANNELS = ['wc', 'etsy', 'ebay'];
    public const MARKETS = ['etsy', 'ebay'];

    private const DEFAULTS = [
        'site_id' => '',
        'mode' => 'preview',          // preview | review | active
        'alert_email' => '',
        'push_url' => '',
        'fail_threshold' => 3,        // consecutive failed polls before email/push for a fetch problem
        'woo_end_mode' => 'outofstock', // outofstock | draft
        'ebay_end_mode' => 'end',     // end | zero (kept at 0 with eBay's out-of-stock option, when eBay allows it)
        'registered_url' => '',
        'verified' => false,
        'activated_at' => 0,
        'sku_prefix' => 'SS-',        // what a new SKU starts with, when a match is accepted and none of its listings has one
        'sale_notices' => '',         // channels whose sales are announced by email and push, comma-separated (wc, etsy, ebay)
    ];

    // one option row per (key, channel), so with cron, heartbeat, OAuth and admin all writing at once, none can put
    // back a stale copy of another's data, like an old token over a rotated one
    private const MAPS = ['watermarks', 'poll_floor', 'last_poll', 'last_poll_ok', 'last_poll_started_ok', 'poll_failures', 'auth_failing', 'links_refreshed', 'links_count', 'connected', 'paused'];
    private const MAP_SUBS = ['wc', 'etsy', 'ebay'];
    // keys with their own single option row
    private const OWN = ['flags'];
    // seller choices, logged on change so one made outside the Setup tab (WP-CLI, another session) still shows
    private const WATCHED = [
        'woo_end_mode' => 'When a store item sells out elsewhere',
        'ebay_end_mode' => 'When an eBay item sells out elsewhere',
        'fail_threshold' => 'Email about read failures after',
        'alert_email' => 'Email alerts to',
        'push_url' => 'Push URL',
        'sku_prefix' => 'New SKUs start with',
        'sale_notices' => 'Tell me when something sells',
    ];

    public static function ensure_defaults(): void
    {
        $cur = get_option(self::MAIN, null);
        if (!is_array($cur)) {
            $cur = [];
        }
        $merged = array_merge(self::DEFAULTS, $cur);
        if (!$merged['alert_email']) {
            $merged['alert_email'] = (string) get_option('admin_email', '');
        }
        if (!$merged['activated_at']) {
            $merged['activated_at'] = time();
        }
        update_option(self::MAIN, $merged, true);
    }

    public static function all(): array
    {
        $v = get_option(self::MAIN, []);
        return array_merge(self::DEFAULTS, is_array($v) ? $v : []);
    }

    private static function sub_option(string $key, string $sub): string
    {
        return 'soldandsynced_' . $key . '__' . $sub;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (in_array($key, self::MAPS, true)) {
            $out = [];
            foreach (self::MAP_SUBS as $sub) {
                $v = get_option(self::sub_option($key, $sub), null);
                if ($v !== null) {
                    $out[$sub] = $v;
                }
            }
            return $out;
        }
        if (in_array($key, self::OWN, true)) {
            $v = get_option('soldandsynced_' . $key, null);
            return $v ?? ($default ?? []);
        }
        $all = self::all();
        return $all[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        if (in_array($key, self::MAPS, true)) {
            $value = is_array($value) ? $value : [];
            foreach (self::MAP_SUBS as $sub) {
                if (array_key_exists($sub, $value) && $value[$sub] !== null) {
                    update_option(self::sub_option($key, $sub), $value[$sub], false);
                } else {
                    delete_option(self::sub_option($key, $sub));
                }
            }
            return;
        }
        if (in_array($key, self::OWN, true)) {
            update_option('soldandsynced_' . $key, $value, false);
            return;
        }
        $all = self::all();
        $old = $all[$key] ?? null;
        $all[$key] = $value;
        update_option(self::MAIN, $all, true);
        if (isset(self::WATCHED[$key]) && is_scalar($value) && (string) $old !== (string) $value) {
            Log::info(self::change_line($key, $old, $value));
        }
    }

    // addresses and the push URL are never written out: the log is downloadable and can go to support
    private static function change_line(string $key, mixed $old, mixed $new): string
    {
        $say = static fn(mixed $v): string => match ($key) {
            'woo_end_mode' => $v === 'draft' ? 'Hide it (set to draft)' : 'Keep it visible as out of stock',
            'ebay_end_mode' => $v === 'zero' ? 'Keep it at 0' : 'End the listing',
            'fail_threshold' => (int) $v . ' failed check(s)',
            'alert_email', 'push_url' => (string) $v === '' ? 'none' : 'set',
            'sale_notices' => (string) $v === '' ? 'off' : (string) $v,
            default => (string) $v,
        };
        $from = $say($old);
        $to = $say($new);
        $change = $from === $to ? 'changed' : "{$from} -> {$to}";
        return sprintf('Setting "%s": %s%s', self::WATCHED[$key], $change, self::by());
    }

    public static function by(): string
    {
        if (defined('WP_CLI') && WP_CLI) {
            return ' (WP-CLI)';
        }
        $u = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
        return $u && $u->ID ? ' (by ' . $u->user_login . ')' : '';
    }

    // null deletes the entry
    public static function set_in(string $key, string $sub, mixed $value): void
    {
        if (in_array($key, self::MAPS, true)) {
            if ($value === null) {
                delete_option(self::sub_option($key, $sub));
            } else {
                update_option(self::sub_option($key, $sub), $value, false);
            }
            return;
        }
        $arr = self::get($key, []);
        $arr = is_array($arr) ? $arr : [];
        if ($value === null) {
            unset($arr[$sub]);
        } else {
            $arr[$sub] = $value;
        }
        self::set($key, $arr);
    }

    // writes on its own
    public static function is_active(): bool
    {
        return self::get('mode') === 'active';
    }

    // Review or Active: the plugin owns this store's sync, the old sync is out
    public static function in_charge(): bool
    {
        return in_array(self::get('mode'), ['review', 'active'], true);
    }

    // the seller paused syncing to this marketplace: it stays connected, its sales still count, nothing is written there
    public static function paused(string $channel): bool
    {
        return !empty(self::get('paused')[$channel] ?? false);
    }

    // in charge, but every change waits for the seller's OK
    public static function in_review(): bool
    {
        return self::get('mode') === 'review';
    }

    // so a long-running worker sees a mode switch made meanwhile
    public static function refresh(): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete(self::MAIN, 'options');
        }
    }

    // a login is recorded but its token is missing or can't be decrypted
    public static function login_lost(string $provider): bool
    {
        return self::connected_account($provider) !== [] && self::token($provider) === null;
    }

    // the only way to change mode. leaving Active or Review records when, so their sales stay that era's, and mode,
    // active_since and preview_since land in one locked write so a worker never sees one without the other
    public static function set_mode(string $mode, ?int $active_since = null): void
    {
        $mode = in_array($mode, ['active', 'review'], true) ? $mode : 'preview';
        $write = static function () use ($mode, $active_since): bool {
            self::refresh();
            $all = self::all();
            if ($mode === 'preview' && ($all['mode'] ?? 'preview') !== 'preview') {
                $all['preview_since'] = time();
            }
            if ($active_since !== null) {
                $all['active_since'] = $active_since;
            }
            $all['mode'] = $mode;
            update_option(self::MAIN, $all, true);
            return true;
        };
        if (Lock::with('mode', $write, 10) === null) {
            $write(); // the lock wasn't free within 10 s. switch anyway, still in one write
        }
    }

    // the service refused this store in the last 15 minutes, so calls that need it wait. the next call after
    // that either works and clears this or is refused and extends it
    public static function service_stopped(): bool
    {
        return (int) get_option(self::REFUSED_UNTIL, 0) > time();
    }

    public static function note_refusal(): void
    {
        update_option(self::REFUSED_UNTIL, time() + 900, false);
        if ((int) get_option(self::STOP_BEGAN, 0) <= 0) {
            update_option(self::STOP_BEGAN, time(), false);
        }
    }

    public static function clear_refusal(): void
    {
        if (get_option(self::REFUSED_UNTIL) !== false) {
            delete_option(self::REFUSED_UNTIL);
        }
        if ((int) get_option(self::STOP_BEGAN, 0) <= 0) {
            return;
        }
        // one request ends the stop. another that finds the lock taken leaves it to that one and never waits
        Lock::with('stop', static function (): bool {
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete(self::STOP_BEGAN, 'options'); // another request may have ended it since this one read it
            }
            $began = (int) get_option(self::STOP_BEGAN, 0);
            if ($began <= 0) {
                return false;
            }
            $now = time();
            if ($now - $began > self::LONG_GAP) {
                // saved before anything moves, so the runner never applies a held sale even if this is cut short
                update_option(self::LONG_STOP, ['from' => $began, 'to' => $now], false);
                Capture::after_long_stop($began, $now);
            }
            delete_option(self::STOP_BEGAN); // last, so Etsy and eBay changes wait until the hand-over is done
            return true;
        }, 0);
    }

    // refused over a week ago and no call has worked since
    public static function long_stop(): bool
    {
        $began = (int) get_option(self::STOP_BEGAN, 0);
        return $began > 0 && time() - $began > self::LONG_GAP;
    }

    // when the last stop of over a week ended, 0 if there wasn't one
    public static function long_stop_ended(): int
    {
        $s = get_option(self::LONG_STOP, []);
        return is_array($s) ? (int) ($s['to'] ?? 0) : 0;
    }

    // when that stop began, which names it in Attention
    public static function long_stop_began(): int
    {
        $s = get_option(self::LONG_STOP, []);
        return is_array($s) ? (int) ($s['from'] ?? 0) : 0;
    }

    public static function site_id(): string
    {
        return (string) self::get('site_id', '');
    }

    public static function site_secret(): ?string
    {
        return Crypto::decrypt((string) get_option(self::SECRET, ''));
    }

    public static function set_site_secret(string $secret): void
    {
        update_option(self::SECRET, Crypto::encrypt($secret), false);
    }

    // the key the service made for this store at registration. it identifies the store, it unlocks nothing
    public static function site_key(): ?string
    {
        return Crypto::decrypt((string) get_option(self::SITE_KEY, ''));
    }

    public static function set_site_key(string $key): void
    {
        update_option(self::SITE_KEY, Crypto::encrypt($key), false);
    }

    public static function forget_site_key(): void
    {
        delete_option(self::SITE_KEY);
    }

    public static function token(string $provider): ?array
    {
        return Crypto::decrypt_array((string) get_option(self::TOKEN_PREFIX . $provider, ''));
    }

    // access token, expiry and the possibly rotated wrapped refresh token land in one write
    public static function set_token(string $provider, ?array $token): void
    {
        if ($token === null) {
            delete_option(self::TOKEN_PREFIX . $provider);
            return;
        }
        update_option(self::TOKEN_PREFIX . $provider, Crypto::encrypt_array($token), false);
    }

    public static function is_connected(string $provider): bool
    {
        $c = self::get('connected', []);
        return is_array($c) && !empty($c[$provider]) && self::token($provider) !== null;
    }

    public static function connected_account(string $provider): array
    {
        $c = self::get('connected', []);
        return is_array($c) && is_array($c[$provider] ?? null) ? $c[$provider] : [];
    }

    public static function flag(string $name, mixed $default = null): mixed
    {
        $f = self::get('flags', []);
        return is_array($f) && array_key_exists($name, $f) ? $f[$name] : $default;
    }

    public static function delete_all(): void
    {
        foreach ([self::MAIN, self::SECRET, self::SITE_KEY, self::PENDING, self::REFUSED_UNTIL, self::STOP_BEGAN, self::LONG_STOP, 'soldandsynced_alert_state', 'soldandsynced_notices', 'soldandsynced_counts', 'soldandsynced_count_hosted_requests', 'soldandsynced_count_ebay_trading_calls', 'soldandsynced_count_ebay_call_limit','soldandsynced_install_fp', 'soldandsynced_copy_paused', 'soldandsynced_starting', 'soldandsynced_delivery', 'soldandsynced_heartbeat_fails', 'soldandsynced_link_misses', 'soldandsynced_stale_seen', 'soldandsynced_stopped_at', 'soldandsynced_cron_mailed','soldandsynced_ebay_oos', 'soldandsynced_ebay_fill_tries', 'soldandsynced_sale_notices'] as $o) {
            delete_option($o);
        }
        foreach (self::MAPS as $key) {
            foreach (self::MAP_SUBS as $sub) {
                delete_option(self::sub_option($key, $sub));
            }
        }
        foreach (self::OWN as $key) {
            delete_option('soldandsynced_' . $key);
        }
        foreach (self::MARKETS as $p) {
            delete_option(self::TOKEN_PREFIX . $p);
        }
    }
}
