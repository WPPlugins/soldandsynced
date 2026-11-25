<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// refreshed through the service under a lock, 5 minutes early. the rotated refresh token is saved with the new
// access token so a stale copy can never overwrite it
final class Tokens
{
    public const SKEW = 300;

    // a refresh token the service turned down is asked about again once an hour, in case that was a hiccup
    private const REJECTED_WAIT = 3600;

    // why the last access() per provider came back empty: 'auth' (reconnect needed) or 'transient' (service hiccup)
    private static array $why = [];

    private static array $detail = [];

    public static function unavailable_kind(string $provider): string
    {
        return match (self::$why[$provider] ?? 'auth') {
            'transient' => Channels\ChannelError::TRANSIENT,
            'service' => Channels\ChannelError::AUTH, // retried every 15 min, re-queued after re-register
            default => Channels\ChannelError::AUTH,
        };
    }

    public static function unavailable_reason(string $provider): string
    {
        $n = $provider === 'ebay' ? 'eBay' : 'Etsy';
        return match (self::$why[$provider] ?? 'auth') {
            'transient' => "{$n} login couldn't be refreshed right now (" . (self::$detail[$provider] ?? 'Sold and Synced service unreachable') . '); will retry',
            'service' => "{$n} login can't be refreshed: " . (self::$detail[$provider] ?? 'Sold and Synced refused'),
            default => "{$n} login unavailable",
        };
    }

    // a marketplace call just worked, so any login alert is over. a refresh alone doesn't prove that
    public static function api_ok(string $provider): void
    {
        if (!empty(Settings::get('auth_failing', [])[$provider])) {
            self::clear_auth_failure($provider);
        }
    }

    // null while the provider isn't usable. if another process already replaced $rejected (the token just turned
    // down), that newer one is used instead of refreshing and rotating again
    public static function access(string $provider, bool $force_refresh = false, ?string $rejected = null): ?string
    {
        self::$why[$provider] = 'auth';
        if (Plugin::is_copy()) {
            self::$why[$provider] = 'service';
            self::$detail[$provider] = 'this site is a copy of the registered store, so it is paused';
            return null; // never refresh (and so rotate away) the live store's tokens from a copy
        }
        $t = Settings::token($provider);
        if ($t === null) {
            return null;
        }
        if (!$force_refresh && (int) ($t['access_expires'] ?? 0) > time() + self::SKEW && !empty($t['access'])) {
            return (string) $t['access'];
        }
        if (self::turned_down($t)) {
            return null; // a reconnect saves a new row, which clears it
        }
        self::$why[$provider] = 'transient'; // until the refresh says otherwise (a lock timeout is a hiccup too)
        $result = Lock::with('refresh:' . $provider, static function () use ($provider, $force_refresh, $rejected): ?string {
            // another process may have refreshed during the lock wait. read the stored row, not this request's
            // cached copy, or an object cache could hand back a refresh token that's already been rotated
            self::uncache($provider);
            $t = Settings::token($provider);
            if ($t === null) {
                return null;
            }
            $usable = (int) ($t['access_expires'] ?? 0) > time() + self::SKEW && !empty($t['access']);
            if ($usable && (!$force_refresh || ($rejected !== null && !hash_equals($rejected, (string) $t['access'])))) {
                return (string) $t['access'];
            }
            if (self::turned_down($t)) {
                self::$why[$provider] = 'auth';
                return null;
            }
            return self::refresh($provider, $t);
        }, 20);
        return is_string($result) ? $result : null;
    }

    private static function refresh(string $provider, array $t): ?string
    {
        $res = Bridge::refresh($provider, (string) ($t['refresh_wrapped'] ?? ''));
        if ($res['status'] === 200) {
            $j = Http::json($res) ?? [];
            if (empty($j['access_token']) || empty($j['refresh_token_wrapped'])) {
                Log::error(Alerts::name($provider) . ' refresh returned no token', $provider);
                return null;
            }
            self::uncache($provider);
            $now = Settings::token($provider);
            if ($now === null || ($now['refresh_wrapped'] ?? '') !== ($t['refresh_wrapped'] ?? '')) {
                // disconnected or connected again while the service answered, and that write wins
                $usable = $now !== null && !empty($now['access']) && (int) ($now['access_expires'] ?? 0) > time() + self::SKEW;
                return $usable ? (string) $now['access'] : null;
            }
            $t['access'] = (string) $j['access_token'];
            $t['access_expires'] = time() + max(60, (int) ($j['expires_in'] ?? 3600));
            $t['refresh_wrapped'] = (string) $j['refresh_token_wrapped'];
            $t['refreshed_at'] = time();
            unset($t['rejected_at']);
            Settings::set_token($provider, $t);
            Alerts::clear('service', false);
            Alerts::clear('registration', false);
            // any login alert clears on the next call that actually works, in api_ok()
            return $t['access'];
        }
        $j = Http::json($res) ?? [];
        if (!Bridge::is_bridge_error($res) && !empty($j['reconnect'])) {
            self::$why[$provider] = 'auth';
            self::uncache($provider);
            $now = Settings::token($provider);
            if ($now !== null && ($now['refresh_wrapped'] ?? '') === ($t['refresh_wrapped'] ?? '')) {
                Settings::set_token($provider, ['rejected_at' => time()] + $now); // not over a reconnect made meanwhile
            }
            self::mark_auth_failure($provider, 'refresh rejected: ' . ($j['provider_error'] ?? 'grant_rejected'));
            return null;
        }
        if (in_array(Bridge::error_code($res), ['refresh_token_unreadable'], true)) {
            self::$why[$provider] = 'auth';
            self::mark_auth_failure($provider, 'stored login unreadable');
            return null;
        }
        if (Bridge::is_bridge_error($res)) {
            $code = Bridge::error_code($res);
            if (in_array($code, ['unknown_site', 'bad_signature', 'site_secret_unreadable', 'not_registered'], true)) {
                self::$why[$provider] = 'service';
                self::$detail[$provider] = "this site's registration with Sold and Synced isn't valid any more ({$code}). Re-register it in Setup";
                // Setup shows Start only while the store isn't registered here, and a bad signature can't unregister
                $how = match ($code) {
                    'unknown_site' => 'In Setup, click Disconnect and unregister at the bottom, then Start to register it again, and reconnect eBay and Etsy.',
                    'bad_signature' => 'Email support@soldandsynced.com with the store ID shown under Troubleshooting in Setup.',
                    default => 'Click Start in Setup to register it again, then reconnect eBay and Etsy if asked.',
                };
                Alerts::raise('registration', 'Sold and Synced needs this site re-registered', 'The Sold and Synced service no longer recognises this site (' . $code . '), so marketplace logins can\'t be refreshed. ' . $how, 'urgent', 'registration', ['label' => 'Setup', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')]);
                return null;
            }
            if (in_array($code, Bridge::REFUSALS, true)) {
                self::$why[$provider] = 'service';
                self::$detail[$provider] = Bridge::error_message($res);
                if ($code === 'site_disabled') {
                    Heartbeat::paused();
                    return null;
                }
                Alerts::raise('service', 'Sold and Synced has stopped syncing', 'The Sold and Synced service stopped this site: ' . Bridge::error_message($res) . ' Nothing syncs until that is sorted. Sales made meanwhile are synced once it is, unless it takes over a week. Then Attention lists what to check by hand instead.', 'urgent', 'service', ['label' => 'soldandsynced.com', 'url' => 'https://soldandsynced.com'], Alerts::sent('service'));
                return null;
            }
            if ($code === 'stale_timestamp') {
                self::$detail[$provider] = "this server's clock is off; Sold and Synced refuses requests more than 5 minutes out";
            }
        }
        self::$why[$provider] = 'transient'; // service down, 5xx or timeout, not a dead login
        Log::warn(Alerts::name($provider) . ' token refresh failed: ' . Bridge::error_message($res), $provider);
        return null;
    }

    private static function turned_down(array $t): bool
    {
        return time() - (int) ($t['rejected_at'] ?? 0) < self::REJECTED_WAIT;
    }

    private static function uncache(string $provider): void
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete(Settings::TOKEN_PREFIX . $provider, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    // under the refresh lock, so a refresh can't land after a disconnect or a new connect
    public static function save(string $provider, ?array $t): void
    {
        $write = static function () use ($provider, $t): bool {
            Settings::set_token($provider, $t);
            return true;
        };
        if (Lock::with('refresh:' . $provider, $write, 20) === null) {
            $write(); // a stuck lock must never keep a login the seller removed
        }
    }

    public static function mark_auth_failure(string $provider, string $detail): void
    {
        $af = Settings::get('auth_failing', []);
        if (empty($af[$provider])) {
            Settings::set_in('auth_failing', $provider, time());
        }
        Log::error(Alerts::name($provider) . " login rejected: {$detail}", $provider);
        Alerts::auth($provider, $detail);
    }

    public static function clear_auth_failure(string $provider): void
    {
        $af = Settings::get('auth_failing', []);
        if (!empty($af[$provider])) {
            Settings::set_in('auth_failing', $provider, null);
            Alerts::clear('auth:' . $provider);
        }
    }

    public static function store_exchange(string $provider, array $j): void
    {
        $token = [
            'access' => (string) $j['access_token'],
            'access_expires' => time() + max(60, (int) ($j['expires_in'] ?? 3600)),
            'refresh_wrapped' => (string) $j['refresh_token_wrapped'],
            'refreshed_at' => time(),
        ];
        if (!empty($j['refresh_token_expires_in'])) {
            $token['refresh_expires'] = time() + (int) $j['refresh_token_expires_in'];
        } elseif ($provider === 'etsy') {
            $token['refresh_expires'] = time() + 90 * 86400; // sliding, renewed on every refresh
        }
        self::save($provider, $token);
        self::clear_auth_failure($provider);
    }

    // seconds until the seller has to log in again. Etsy slides with use, eBay is fixed
    public static function login_expires_in(string $provider): ?int
    {
        $t = Settings::token($provider);
        if ($t === null) {
            return null;
        }
        if ($provider === 'etsy') {
            return (int) ($t['refreshed_at'] ?? time()) + 90 * 86400 - time();
        }
        return isset($t['refresh_expires']) ? (int) $t['refresh_expires'] - time() : null;
    }
}
