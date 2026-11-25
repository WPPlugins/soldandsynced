<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// the service lives at api.soldandsynced.com. every call after registration is signed with the site secret
final class Bridge
{
    public static function base_url(): string
    {
        return rtrim((string) apply_filters('soldandsynced_bridge_url', SOLDANDSYNCED_BRIDGE_URL), '/');
    }

    // the path the service signs for /tick. subdirectory installs keep their prefix
    public static function return_url(): string
    {
        return admin_url('admin.php?page=soldandsynced&tab=setup&ss_return=1');
    }

    // where the service reaches this store's own routes (verify, tick), plain permalinks and a renamed prefix included
    public static function rest_url(): string
    {
        return rest_url(Rest::NS . '/');
    }

    // $path is relative to the service, query string allowed. $extra_headers go unsigned, like the Etsy bearer for the relay
    public static function call(string $method, string $path, ?array $body = null, array $extra_headers = [], ?string $raw_body = null, int $timeout = 20): array
    {
        $site_id = Settings::site_id();
        $secret = Settings::site_secret();
        if ($site_id === '' || $secret === null) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'not_registered'];
        }
        $payload = $raw_body ?? ($body === null ? '' : (string) wp_json_encode($body, JSON_UNESCAPED_SLASHES));
        $ts = time();
        // defaults, then the caller's (a form content type or the Etsy bearer), then the signature headers
        $headers = array_merge(['Content-Type' => 'application/json', 'Accept' => 'application/json'], $extra_headers, [
            'X-SS-Site' => $site_id,
            'X-SS-Timestamp' => (string) $ts,
            'X-SS-Signature' => Crypto::sign_request($secret, $method, $path, $payload, $ts),
        ]);
        $res = Http::request($method, self::base_url() . $path, $headers, in_array($method, ['GET', 'HEAD'], true) ? null : $payload, $timeout);
        Counters::bump('hosted_requests');
        if (self::is_bridge_error($res) && in_array(self::error_code($res), self::REFUSALS, true)) {
            Settings::note_refusal();
        } elseif ($res['status'] >= 200 && $res['status'] < 300 && preg_match('#^/v1/(etsy|refresh|exchange)/#', $path)) {
            Settings::clear_refusal(); // these only answer while the service is serving this store
        }
        return $res;
    }

    // the service has turned this store's access off
    public const REFUSALS = ['access_closed', 'site_disabled'];

    // a failure from the service itself (clock skew, a refusal), not from a marketplace behind it
    public static function is_bridge_error(array $res): bool
    {
        return ($res['headers']['x-ss-source'] ?? '') === 'bridge';
    }

    public static function error_code(array $res): string
    {
        $j = Http::json($res);
        return is_array($j) && isset($j['error']) ? (string) $j['error'] : ($res['error'] ?? ('http_' . $res['status']));
    }

    public static function error_message(array $res): string
    {
        $j = Http::json($res);
        if (is_array($j) && !empty($j['message']) && $j['message'] !== ($j['error'] ?? null)) {
            return (string) $j['message'];
        }
        if ($res['status'] === 0) {
            return 'Could not reach the Sold and Synced service: ' . ($res['error'] ?? 'network error');
        }
        return 'Sold and Synced service error (' . self::error_code($res) . ').';
    }

    // the Terms page's "last updated" date, which versions both the Terms and the Privacy Policy
    public const TERMS_VERSION = '2026-11-15';

    // terms_version, terms_accepted_at and contact_email from a form just ticked or, when re-registering, the ones
    // saved before. empty when neither
    public static function agreement(?string $contact_email = null): array
    {
        if ($contact_email !== null) {
            return ['terms_version' => self::TERMS_VERSION, 'terms_accepted_at' => time(), 'contact_email' => $contact_email];
        }
        $t = Settings::get('terms', []);
        return is_array($t) && !empty($t['terms_version']) ? $t : [];
    }

    // signed with the current secret when re-registering. a lost secret falls back to proving control via /verify
    public static function register(string $site_key, array $agreement = []): array
    {
        $new_secret = bin2hex(random_bytes(32));
        $body = [
            'site_key' => $site_key,
            'site_url' => home_url('/'),
            'return_url' => self::return_url(),
            'rest_url' => self::rest_url(),
            'site_secret' => $new_secret,
            'plugin_version' => SOLDANDSYNCED_VERSION,
        ] + $agreement;
        // /verify answers with the fresh secret while the service checks, for lost-secret recovery
        update_option('soldandsynced_pending_secret', Crypto::encrypt($new_secret), false);
        set_transient('soldandsynced_registering', 1, 120); // the copy guard waits while the secret and fingerprint change
        try {
            return self::register_send($site_key, $new_secret, $body);
        } finally {
            delete_option('soldandsynced_pending_secret'); // even if the request died part-way
            delete_transient('soldandsynced_registering');
        }
    }

    private static function register_send(string $site_key, string $new_secret, array $body): array
    {
        $payload = (string) wp_json_encode($body, JSON_UNESCAPED_SLASHES);
        $res = Settings::site_id() !== '' && Settings::site_secret() !== null
            ? self::call('POST', '/v1/register', null, [], $payload)
            : Http::request('POST', self::base_url() . '/v1/register', ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $payload);
        delete_option('soldandsynced_pending_secret');
        if ($res['status'] !== 200) {
            return ['ok' => false, 'message' => self::error_message($res), 'code' => self::error_code($res)];
        }
        return self::adopt(Http::json($res) ?? [], $new_secret, $site_key);
    }

    // registers this store with the service. the service makes the site key and it's saved here, so the seller never
    // copies one
    public static function start(string $email, array $agreement = []): array
    {
        $new_secret = bin2hex(random_bytes(32));
        $body = [
            'site_url' => home_url('/'),
            'return_url' => self::return_url(),
            'rest_url' => self::rest_url(),
            'site_secret' => $new_secret,
            'plugin_version' => SOLDANDSYNCED_VERSION,
        ] + $agreement;
        if ($email !== '') {
            $body['email'] = $email;
        }
        update_option('soldandsynced_pending_secret', Crypto::encrypt($new_secret), false);
        set_transient('soldandsynced_registering', 1, 120);
        try {
            $res = Http::request('POST', self::base_url() . '/v1/start', ['Content-Type' => 'application/json', 'Accept' => 'application/json'], (string) wp_json_encode($body, JSON_UNESCAPED_SLASHES));
            delete_option('soldandsynced_pending_secret');
            if ($res['status'] !== 200) {
                return ['ok' => false, 'message' => self::error_message($res), 'code' => self::error_code($res)];
            }
            $j = Http::json($res) ?? [];
            $key = (string) ($j['site_key'] ?? '');
            if (!preg_match('/^[A-Za-z0-9-]{16,128}$/', $key)) {
                return ['ok' => false, 'message' => 'The service answered without a site key.', 'code' => 'bad_response'];
            }
            return self::adopt($j, $new_secret, $key);
        } finally {
            delete_option('soldandsynced_pending_secret');
            delete_transient('soldandsynced_registering');
        }
    }

    public static function registered(): bool
    {
        return Settings::site_id() !== '' && Settings::site_secret() !== null;
    }

    // a different site id (a clone registered on its own) or an unreadable secret restarts in Preview. a new
    // site id also starts eBay and Etsy from now, so a clone never replays the live store's sales
    private static function adopt(array $j, string $new_secret, string $site_key): array
    {
        if (empty($j['site_id']) || !preg_match('/^[a-f0-9]{32}$/', (string) $j['site_id'])) {
            return ['ok' => false, 'message' => 'The service answered without a site id.', 'code' => 'bad_response'];
        }
        $prev_id = Settings::site_id();
        $new_store = $prev_id !== '' && $prev_id !== (string) $j['site_id'];
        $unreadable = (string) get_option(Settings::SECRET, '') !== '' && Settings::site_secret() === null;
        if ($new_store || $unreadable) {
            Settings::set_mode('preview');
            if ($new_store) {
                foreach (Settings::MARKETS as $p) {
                    Settings::set_in('watermarks', $p, time());
                    Settings::set_in('poll_floor', $p, time());
                }
            }
            Alerts::raise(
                'mode:reregistered',
                'Sold and Synced restarted in Preview',
                'This site registered ' . ($new_store ? 'as a new store' : "again after its saved keys couldn't be read") . ', so Sold and Synced restarted in Preview. Check Activity and Attention, then switch to Active when you\'re ready.',
                'high',
                'mode',
                ['label' => 'Setup', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')],
                true
            );
        }
        Settings::set('site_id', (string) $j['site_id']);
        Settings::set_site_secret($new_secret);
        Settings::set_site_key($site_key);
        Plugin::adopt_here(); // registered_url + the install fingerprint for this site and its fresh secret
        Alerts::clear('registration', false);
        Alerts::clear('service', false);
        Settings::set('verified', !empty($j['verified']));
        $flags = Settings::get('flags', []);
        $flags['etsy_enabled'] = !empty($j['etsy_enabled']);
        Settings::set('flags', $flags);
        return ['ok' => true, 'verified' => !empty($j['verified'])];
    }

    // signed token with the connect purpose key, 10-minute life
    public static function connect_url(string $provider, string $nonce, ?string $code_challenge = null): ?string
    {
        $secret = Settings::site_secret();
        if ($secret === null || Settings::site_id() === '') {
            return null;
        }
        // after a www switch the seller comes back here, not to the old address
        $payload = ['site_id' => Settings::site_id(), 'provider' => $provider, 'exp' => time() + 600, 'nonce' => $nonce, 'site_url' => home_url('/')];
        if ($code_challenge !== null) {
            $payload['code_challenge'] = $code_challenge;
        }
        $t = Crypto::sign_payload($payload, Crypto::purpose_key($secret, 'connect'));
        return self::base_url() . '/v1/connect/' . rawurlencode($provider) . '?t=' . rawurlencode($t);
    }

    // the receipt the service puts on the return redirect
    public static function callback_receipt_valid(string $provider, string $nonce, string $code, string $error, string $sig): bool
    {
        $secret = Settings::site_secret();
        if ($secret === null || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$provider}\n{$nonce}\n{$code}\n{$error}", Crypto::purpose_key($secret, 'callback'));
        return hash_equals($expected, $sig);
    }

    // honoured only while register or start runs (the 2-minute registering mark), so a request that died
    // part-way can't leave /verify answering with it
    public static function pending_secret(): ?string
    {
        if (!get_transient('soldandsynced_registering')) {
            return null;
        }
        return Crypto::decrypt((string) get_option('soldandsynced_pending_secret', ''));
    }

    public static function verify_answer(string $site_id, string $challenge): ?string
    {
        $pending = self::pending_secret();
        $secret = $pending ?? Settings::site_secret();
        if ($secret === null) {
            return null;
        }
        return hash_hmac('sha256', $site_id . "\n" . $challenge, Crypto::purpose_key($secret, 'verify'));
    }

    public static function exchange(string $provider, string $code, ?string $verifier = null): array
    {
        $body = ['code' => $code, 'nonce' => bin2hex(random_bytes(12))];
        if ($verifier !== null) {
            $body['code_verifier'] = $verifier;
        }
        return self::call('POST', '/v1/exchange/' . $provider, $body);
    }

    public static function refresh(string $provider, string $wrapped): array
    {
        return self::call('POST', '/v1/refresh/' . $provider, ['refresh_token_wrapped' => $wrapped, 'nonce' => bin2hex(random_bytes(12))]);
    }

    // $rel is the path under Etsy's /v3/
    public static function etsy(string $method, string $rel, array $query = [], ?array $json = null, ?string $form = null, ?string $access_token = null): array
    {
        $path = '/v1/etsy/' . ltrim($rel, '/');
        if ($query) {
            $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [];
        if ($access_token !== null) {
            $headers['Authorization'] = 'Bearer ' . $access_token;
        }
        if ($form !== null) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        $res = self::call($method, $path, $json, $headers, $form);
        $inbox = (int) ($res['headers']['x-inbox-count'] ?? 0);
        if ($inbox > 0) {
            Scheduler::enqueue_inbox();
        }
        return $res;
    }

    public static function inbox(): array
    {
        return self::call('GET', '/v1/inbox');
    }

    public static function ack(array $ids): array
    {
        return self::call('POST', '/v1/inbox/ack', ['ids' => array_values(array_map('intval', $ids))]);
    }

    public static function heartbeat(array $payload): array
    {
        // the service follows a www switch of the store and of its admin from these, each on its own
        return self::call('POST', '/v1/heartbeat', ['site_url' => home_url('/'), 'return_url' => self::return_url(), 'rest_url' => self::rest_url()] + $payload);
    }

    public static function unregister(): array
    {
        return self::call('POST', '/v1/unregister', []);
    }

    public static function remove_route(string $provider, string $remote_id): array
    {
        return self::call('POST', '/v1/routes', ['provider' => $provider, 'remote_id' => $remote_id, 'remove' => true]);
    }
}
