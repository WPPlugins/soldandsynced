<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// the service calls both routes best-effort, so a host firewall blocking them breaks nothing. verify proves this
// site holds its secret, tick is a signed poke to poll right away
final class Rest
{
    public const NS = 'soldandsynced/v1';

    public static function register(): void
    {
        add_action('rest_api_init', [self::class, 'routes']);
    }

    public static function routes(): void
    {
        register_rest_route(self::NS, '/verify', [
            'methods' => 'POST',
            'callback' => [self::class, 'verify'],
            'permission_callback' => '__return_true', // public on purpose: writes nothing, and only this site's secret can make the answer
            'args' => [
                'site_id' => ['type' => 'string', 'required' => true, 'validate_callback' => [self::class, 'is_hex32']],
                'challenge' => ['type' => 'string', 'required' => true, 'validate_callback' => [self::class, 'is_hex32']],
            ],
        ]);
        register_rest_route(self::NS, '/approve', [
            'methods' => 'POST',
            'callback' => [self::class, 'approve'],
            'permission_callback' => '__return_true', // public on purpose: the one-time code is the check, and it only approves one waiting sale
            'args' => [
                'event' => ['type' => 'integer', 'required' => true],
                't' => ['type' => 'string', 'required' => true, 'validate_callback' => [self::class, 'is_hex32']],
            ],
        ]);
        register_rest_route(self::NS, '/tick', [
            'methods' => 'POST',
            'callback' => [self::class, 'tick'],
            'permission_callback' => [self::class, 'tick_allowed'],
        ]);
    }

    public static function approve(\WP_REST_Request $req): \WP_REST_Response
    {
        $n = Runner::approve_by_link((int) $req->get_param('event'), (string) $req->get_param('t'));
        return $n < 0 ? new \WP_REST_Response(['error' => 'link_used_or_expired'], 403) : new \WP_REST_Response(['approved' => $n], 200);
    }

    public static function is_hex32($value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{32}$/', $value) === 1;
    }

    public static function verify(\WP_REST_Request $req): \WP_REST_Response
    {
        $site_id = (string) $req->get_param('site_id');
        $challenge = (string) $req->get_param('challenge');
        if (!preg_match('/^[a-f0-9]{32}$/', $site_id) || !preg_match('/^[a-f0-9]{32}$/', $challenge)) {
            return new \WP_REST_Response(['error' => 'bad_request'], 400);
        }
        $known = Settings::site_id();
        $pending = Bridge::pending_secret() !== null;
        if ($known !== '' && $known !== $site_id && !$pending) {
            return new \WP_REST_Response(['error' => 'unknown_site'], 404);
        }
        $answer = self::verify_response($site_id, $challenge);
        return $answer === null ? new \WP_REST_Response(['error' => 'not_registered'], 404) : new \WP_REST_Response(['response' => $answer], 200);
    }

    // bound to this site's own address, so a challenge another host relays here can't pass as that host
    public static function verify_response(string $site_id, string $challenge): ?string
    {
        $secret = Bridge::pending_secret() ?? Settings::site_secret();
        if ($secret === null) {
            return null;
        }
        return hash_hmac('sha256', $site_id . "\n" . $challenge . "\n" . self::verify_address(home_url('/')), Crypto::purpose_key($secret, 'verify'));
    }

    // the service writes the address the same way, its host already in ascii
    public static function verify_address(string $url): string
    {
        $n = strtolower(untrailingslashit((string) preg_replace('#^https?://(www\.)?#i', '', trim($url))));
        $host = strtok($n, '/');
        $ace = is_string($host) && $host !== '' && function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : false;
        return is_string($ace) && is_string($host) ? strtolower($ace) . substr($n, strlen($host)) : $n;
    }

    // signed over this exact request, with the path as the service addressed it
    public static function signature_valid(string $method, string $path, string $body, string $ts, string $sig): bool
    {
        $secret = Settings::site_secret();
        if ($secret === null || !preg_match('/^\d{9,11}$/', $ts) || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            return false;
        }
        if (abs(time() - (int) $ts) > 300) {
            return false;
        }
        return hash_equals(Crypto::sign_request($secret, $method, $path, $body, (int) $ts), $sig);
    }

    // the path and query the service signed, for the tick route however this store exposes it (/wp-json/, a
    // renamed prefix, ?rest_route=). null otherwise, so a signature over something else can't be reused here
    public static function tick_path(string $uri): ?string
    {
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $query = (string) (wp_parse_url($uri, PHP_URL_QUERY) ?? '');
        wp_parse_str($query, $q);
        $route = is_string($q['rest_route'] ?? null) ? trim((string) $q['rest_route'], '/') : '';
        if ($route === self::NS . '/tick' || ($route === '' && str_ends_with($path, '/' . self::NS . '/tick'))) {
            return $path . ($query === '' ? '' : '?' . $query);
        }
        return null;
    }

    // only the service can make this site poll, by signing the request with this site's secret
    public static function tick_allowed(\WP_REST_Request $req): bool|\WP_Error
    {
        // the exact path the service signed, only compared, never stored or shown
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '';
        $path = self::tick_path($uri);
        if ($path !== null && self::signature_valid('POST', $path, (string) $req->get_body(), (string) $req->get_header('x_ss_timestamp'), (string) $req->get_header('x_ss_signature'))) {
            return true;
        }
        return new \WP_Error('bad_signature', 'Bad signature.', ['status' => 401]);
    }

    public static function tick(\WP_REST_Request $req): \WP_REST_Response
    {
        if (Plugin::is_copy()) {
            return new \WP_REST_Response(['ok' => false, 'paused' => 'copy'], 409);
        }
        // a dead queue would never run what's queued, so the check runs in this request instead
        $ran = Scheduler::tick();
        return new \WP_REST_Response(['ok' => true, 'ran' => $ran], $ran === 'inline' ? 200 : 202);
    }
}
