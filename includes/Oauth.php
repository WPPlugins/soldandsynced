<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// a nonce (and Etsy's PKCE verifier) is kept here 15 minutes. the code is exchanged only when the service returns
// that nonce with a receipt signed by this site's callback key
final class Oauth
{
    private const PENDING_TTL = 900;

    public static function return_action(string $provider): string
    {
        return 'soldandsynced_connect_' . $provider;
    }

    public static function start(string $provider): string
    {
        if (!in_array($provider, Settings::MARKETS, true)) {
            throw new \InvalidArgumentException('unknown provider');
        }
        // a WordPress nonce first, checked on the way back before anything else is read
        $nonce = wp_create_nonce(self::return_action($provider)) . bin2hex(random_bytes(16));
        $pending = ['provider' => $provider, 'nonce' => $nonce, 'exp' => time() + self::PENDING_TTL, 'user' => get_current_user_id()];
        $challenge = null;
        if ($provider === 'etsy') {
            [$verifier, $challenge] = Crypto::pkce();
            $pending['verifier'] = $verifier;
        }
        update_option(Settings::PENDING, Crypto::encrypt_array($pending), false);
        $url = Bridge::connect_url($provider, $nonce, $challenge);
        if ($url === null) {
            throw new \RuntimeException('Register this store first (Setup, step 1).');
        }
        return $url;
    }

    // an Etsy connection saved with only the shop id gets its name looked up once
    public static function fill_etsy_shop_name(): void
    {
        $a = Settings::connected_account('etsy');
        if (!$a || ($a['shop_name'] ?? '') !== '' || ($a['shop_id'] ?? '') === '') {
            return;
        }
        $name = (new Channels\Etsy())->shop_name((string) $a['shop_id']);
        if ($name !== '') {
            $a['shop_name'] = $name;
            Settings::set_in('connected', 'etsy', $a);
        }
    }

    public static function handle_return(array $q): array
    {
        $provider = sanitize_key((string) ($q['ss_provider'] ?? ''));
        $nonce = (string) ($q['ss_nonce'] ?? '');
        $code = (string) ($q['ss_code'] ?? '');
        $error = (string) ($q['ss_error'] ?? '');
        $sig = (string) ($q['ss_sig'] ?? '');
        $label = $provider === 'ebay' ? 'eBay' : 'Etsy';

        $pending = Crypto::decrypt_array((string) get_option(Settings::PENDING, ''));
        // a return that doesn't match the connect in progress leaves it alone, so a forged link can't cancel it
        if (!is_array($pending) || ($pending['provider'] ?? '') !== $provider || !hash_equals((string) ($pending['nonce'] ?? ''), $nonce)
            || (int) ($pending['user'] ?? 0) !== get_current_user_id()) {
            return ['ok' => false, 'message' => "That {$label} sign-in didn't start from this screen (or was already used). Click Connect again."];
        }
        if ((int) ($pending['exp'] ?? 0) < time()) {
            delete_option(Settings::PENDING);
            return ['ok' => false, 'message' => "The {$label} sign-in took too long. Click Connect again."];
        }
        if (!Bridge::callback_receipt_valid($provider, $nonce, $code, $error, $sig)) {
            return ['ok' => false, 'message' => "The {$label} sign-in came back without a valid receipt from Sold and Synced. Click Connect again."];
        }
        delete_option(Settings::PENDING); // single use from here on, whatever happens next
        if ($error !== '') {
            $why = $error === 'access_denied' ? 'you declined access on ' . $label : $error;
            return ['ok' => false, 'message' => "{$label} wasn't connected: {$why}."];
        }

        $res = Bridge::exchange($provider, $code, $pending['verifier'] ?? null);
        if ($res['status'] !== 200) {
            return ['ok' => false, 'message' => "{$label} sign-in couldn't be completed: " . Bridge::error_message($res)];
        }
        $j = Http::json($res) ?? [];
        if (empty($j['access_token']) || empty($j['refresh_token_wrapped'])) {
            return ['ok' => false, 'message' => "{$label} sign-in returned no login."];
        }
        if ($provider === 'ebay' && trim((string) ($j['username'] ?? '')) === '') {
            // without the account name a reconnect can't be told from another account, so keep the login that works
            return ['ok' => false, 'message' => "eBay signed in but didn't say which account. Click Connect eBay again; your current connection is unchanged."];
        }
        $account = ['at' => time()];
        if ($provider === 'etsy') {
            $account['user_id'] = (string) ($j['user_id'] ?? '');
            $account['shop_id'] = (string) ($j['shop_id'] ?? '');
        } else {
            $account['username'] = (string) ($j['username'] ?? '');
            $account['eias'] = trim((string) ($j['eias_token'] ?? '')); // survives a rename. an older service may not send it
        }
        if ($provider === 'etsy' && $account['shop_id'] === '') {
            // no shop id from the exchange, so ask the relay before the new login replaces the working one
            $res = Bridge::etsy('GET', 'application/users/me', [], null, null, (string) $j['access_token']);
            if ($res['status'] < 200 || $res['status'] >= 300) {
                return ['ok' => false, 'message' => "Etsy signed in, but its shop couldn't be looked up just now (" . Bridge::error_message($res) . '). Click Connect Etsy again in a minute; your current connection is unchanged.'];
            }
            $me = Http::json($res) ?? [];
            $account['shop_id'] = isset($me['shop_id']) ? (string) $me['shop_id'] : '';
            $account['user_id'] = isset($me['user_id']) ? (string) $me['user_id'] : $account['user_id'];
            if ($account['shop_id'] === '') {
                return ['ok' => false, 'message' => 'Etsy signed in, but that account has no shop Sold and Synced can see. Sign in with the account that owns the shop; your current connection is unchanged.'];
            }
        }
        Tokens::store_exchange($provider, $j);
        if ($provider === 'etsy') {
            $account['shop_name'] = (new Channels\Etsy())->shop_name($account['shop_id']);
        }
        $prev = Settings::connected_account($provider);
        // a different account starts from the moment it connects. the same account keeps its watermark (no gap, no replay)
        $same = ($provider === 'etsy' && ($prev['shop_id'] ?? '') !== '' && ($prev['shop_id'] ?? '') === $account['shop_id'])
            || ($provider === 'ebay' && self::same_ebay_account($prev, $account));
        if ($same) {
            // the original start is the floor for catching up on sales made while disconnected
            $account['at'] = (int) ($prev['at'] ?? time());
            if ((int) (Settings::get('poll_floor', [])[$provider] ?? 0) <= 0) {
                Settings::set_in('poll_floor', $provider, (int) ($prev['at'] ?? time()));
            }
            $wm = (int) (Settings::get('watermarks', [])[$provider] ?? 0);
            if ($wm > 0 && $wm < time() - Settings::LONG_GAP) {
                // over a week disconnected. catching up that far would replay sales already handled by hand
                Capture::restart_from($provider, time());
                Attention::add('gap', 'gap:' . $provider . ':' . $wm, sprintf('%s was disconnected from %s until now, so sales there in that time were not synced. Check those items on your other channels.', $label, gmdate('Y-m-d H:i', $wm) . ' UTC'), null, $provider);
            }
        }
        Settings::set_in('connected', $provider, $account);
        if (!$same) {
            Capture::restart_from($provider, time());
        }
        Settings::set_in('poll_failures', $provider, 0);
        Alerts::clear('fetch:' . $provider);
        if ($provider === 'etsy' && !empty($j['routed'])) {
            Attention::resolve_key('etsy_shop_not_yours'); // the service linked the shop to this store again
        }
        Scheduler::refresh_links_soon($provider);

        $requeued = Runner::requeue_given_up($provider);
        $who = $provider === 'etsy' ? ((($account['shop_name'] ?? '') !== '') ? $account['shop_name'] : 'shop ' . ($account['shop_id'] ?: '?')) : ($account['username'] ?: 'your account');
        $routing = empty($j['routed']) ? ' (instant order notices will start after the next reconnect; the regular check covers you meanwhile)' : '';
        $routing .= $requeued ? " {$requeued} sale(s) that couldn't sync while it was disconnected are being retried now." : '';
        $next = Settings::is_active() ? ' Sales there sync from now on.' : ' Preview is now watching its sales (see Activity).';
        return ['ok' => true, 'message' => "{$label} connected as {$who}.{$next}{$routing}"];
    }

    // by the id eBay keeps through a rename when both sides have one, else by name (an earlier build's connection)
    private static function same_ebay_account(array $prev, array $now): bool
    {
        if (($prev['eias'] ?? '') !== '' && ($now['eias'] ?? '') !== '') {
            return $prev['eias'] === $now['eias'];
        }
        return ($prev['username'] ?? '') !== '' && strcasecmp((string) $prev['username'], (string) $now['username']) === 0;
    }

    public static function disconnect(string $provider, bool $tell_bridge = true): void
    {
        $acct = Settings::connected_account($provider);
        if ($tell_bridge) {
            $remote = $provider === 'etsy' ? (string) ($acct['shop_id'] ?? '') : (string) ($acct['username'] ?? '');
            if ($remote !== '') {
                Bridge::remove_route($provider, $remote);
            }
        }
        Tokens::save($provider, null);
        Settings::set_in('connected', $provider, null);
        Settings::set_in('auth_failing', $provider, null);
        Settings::set_in('paused', $provider, null); // a new connection never starts paused
        if ($provider === 'ebay') {
            delete_option('soldandsynced_ebay_oos'); // it names the account and holds its setting, wrong for the next one
        }
        self::forget_listings($provider);
        Alerts::clear('auth:' . $provider, false);
        Alerts::clear('fetch:' . $provider, false);
        Log::info(Alerts::name($provider) . ' disconnected; its login was deleted from this site.', $provider);
    }

    // a marketplace's listing details aren't kept once it can't be read. its next good read fills them in again
    public static function forget_listings(string $provider): void
    {
        global $wpdb;
        Catalog::forget($provider);
        $wpdb->update(Schema::table('links'), ['state' => 'gone', 'title' => null, 'last_qty' => null], ['channel' => $provider]);
    }
}
