<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// nothing marketplace-facing runs until the floors pass
final class Plugin
{
    private static bool $booted = false;

    // a plain-English reason the plugin can't run here, or null when it can
    public static function floor_problem(): ?string
    {
        if (self::network_active()) {
            return "Sold and Synced runs on one store at a time, so it can't be switched on for a whole network. In Network Admin > Plugins, click Network Deactivate, then activate it on the store's own site.";
        }
        if (version_compare(PHP_VERSION, SOLDANDSYNCED_MIN_PHP, '<')) {
            return sprintf('Sold and Synced needs PHP %s or later, the software WordPress runs on, and this site has %s. Ask your host to upgrade it (8.3 or 8.4 is best).', SOLDANDSYNCED_MIN_PHP, PHP_VERSION);
        }
        if (!class_exists('WooCommerce') || !defined('WC_VERSION')) {
            return 'Sold and Synced needs WooCommerce. Install and activate WooCommerce first.';
        }
        if (version_compare((string) WC_VERSION, SOLDANDSYNCED_MIN_WC, '<')) {
            return sprintf('Sold and Synced needs WooCommerce %s or newer (older versions can miss some sales). This site runs %s.', SOLDANDSYNCED_MIN_WC, WC_VERSION);
        }
        if (!function_exists('as_schedule_recurring_action')) {
            return 'Sold and Synced needs the background task runner that comes with WooCommerce, and something on this site has turned it off. A recently added plugin is the usual cause. Your host can help: it\'s called Action Scheduler.';
        }
        if (!function_exists('openssl_encrypt') || !in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()), true)) {
            return 'Sold and Synced can\'t store your eBay and Etsy logins safely on this server, because it\'s missing the encryption it needs. Send your host this: "Please enable the PHP OpenSSL extension with AES-256-GCM."';
        }
        $missing = self::missing_extensions();
        if ($missing) {
            $list = implode(', ', $missing);
            return sprintf('Sold and Synced needs PHP extensions this server has turned off: %1$s. Send your host this: "Please enable the PHP %1$s extension%2$s."', $list, count($missing) > 1 ? 's' : '');
        }
        return null;
    }

    // on by default, but a host can turn one off. a notice here beats a fatal error later
    private const EXTENSIONS = ['mb_strtolower' => 'mbstring', 'ctype_digit' => 'ctype', 'simplexml_load_string' => 'SimpleXML'];

    public static function missing_extensions(array $needs = self::EXTENSIONS): array
    {
        return array_values(array_filter($needs, static fn(string $ext, string $fn): bool => !function_exists($fn), ARRAY_FILTER_USE_BOTH));
    }

    public static function network_active(): bool
    {
        if (!is_multisite()) {
            return false;
        }
        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return is_plugin_active_for_network(plugin_basename(SOLDANDSYNCED_FILE));
    }

    // the server, like "MySQL 5.6.51", when it can hold only one named lock per connection, or null
    public static function old_database(): ?string
    {
        global $wpdb;
        $info = '';
        $sqlite = (defined('DB_ENGINE') && strtolower((string) DB_ENGINE) === 'sqlite') || (is_object($wpdb) && stripos(get_class($wpdb), 'sqlite') !== false);
        if (!$sqlite && is_object($wpdb) && method_exists($wpdb, 'db_server_info')) {
            try {
                $info = (string) $wpdb->db_server_info();
            } catch (\Throwable $e) {
                $info = ''; // no connection to ask
            }
        }
        // so the integration test can stand in an old server on Playground's SQLite
        return self::old_database_in((string) apply_filters('soldandsynced_db_server', $info));
    }

    // from the server info, since db_version() reads MariaDB's "5.5.5-" prefix as the version
    public static function old_database_in(string $info): ?string
    {
        $info = trim($info);
        $maria = stripos($info, 'mariadb') !== false || preg_match('/^5\.5\.5-\d/', $info) === 1;
        if ($maria) {
            $info = (string) preg_replace('/^5\.5\.5-(?=\d)/', '', $info);
        }
        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)/', $info, $m)) {
            return null;
        }
        $version = "{$m[1]}.{$m[2]}.{$m[3]}";
        if (version_compare($version, $maria ? '10.0.2' : '5.7.5', '>=')) {
            return null;
        }
        return ($maria ? 'MariaDB ' : 'MySQL ') . $version;
    }

    public static function old_database_text(string $db): string
    {
        return sprintf("This store's database (%s) is older than WooCommerce recommends. Sold and Synced still syncs safely on it, using a slower lock that works on older databases. Asking your host to upgrade it to MySQL 8 or MariaDB 10.5 or newer is still a good idea.", $db);
    }

    private const REST_PROBE = 'soldandsynced_rest_probe';

    // why this store's own REST route (the address sent to the service) doesn't answer, or null when it does.
    // probed at most every 6 hours
    public static function rest_unreachable(): ?string
    {
        $cached = get_transient(self::REST_PROBE);
        if (is_array($cached) && array_key_exists('why', $cached)) {
            return $cached['why'];
        }
        // verify with no fields is the one request that answers without doing anything
        $res = Http::request('POST', rest_url(Rest::NS . '/verify'), ['Content-Type' => 'application/json', 'Accept' => 'application/json'], '{}', 5);
        $j = Http::json($res) ?? [];
        // WordPress refuses the missing fields itself, before the route's own bad_request
        $code = (string) ($j['error'] ?? $j['code'] ?? '');
        $why = null;
        if ($res['status'] !== 400 || !in_array($code, ['bad_request', 'rest_missing_callback_param'], true)) {
            $why = $res['status'] === 0 ? (string) ($res['error'] ?? 'no answer') : 'HTTP ' . $res['status'];
        }
        set_transient(self::REST_PROBE, ['why' => $why, 'at' => time()], 21600);
        return $why;
    }

    public static function rest_unreachable_text(string $why): string
    {
        return "The Sold and Synced service can't reach this store. Sales still sync on the regular checks, but the service can't nudge your store the moment a sale comes in, and resetting the connection later needs it. A firewall or security plugin is the usual cause. Send your host this: \"Please allow requests to " . rest_url(Rest::NS . '/') . ' (it answered: ' . $why . ').\"';
    }

    public static function note_old_database(): void
    {
        Attention::resolve_kind('database');
    }

    private const FINGERPRINT = 'soldandsynced_install_fp';

    private static function norm_url(string $u): string
    {
        return strtolower(untrailingslashit((string) preg_replace('#^https?://(www\.)?#i', '', trim($u))));
    }

    // HMAC of this site's address keyed with its secret, so a URL search-replace can't rewrite it
    private static function fingerprint(): ?string
    {
        $secret = Settings::site_secret();
        return $secret ? hash_hmac('sha256', self::norm_url((string) get_option('home')), $secret) : null;
    }

    // a staging copy or clone carries the live store's settings and logins but not the fingerprint, and must not sync
    public static function is_copy(): bool
    {
        if (Settings::site_id() === '') {
            return false;
        }
        if (get_transient('soldandsynced_registering')) {
            return false; // a registration or re-registration is mid-way through writing the secret and fingerprint
        }
        $fp = self::fingerprint();
        if ($fp === null) {
            // the site secret can't be read (security keys changed, or a copy with other keys). at the registered
            // address that's the store itself and Setup offers re-registering. anywhere else it's a copy
            $registered = (string) Settings::get('registered_url', '');
            return $registered !== '' && !self::is_here($registered);
        }
        $stored = (string) get_option(self::FINGERPRINT, '');
        if ($stored === '') {
            // an install with no stored fingerprint adopts this site only if it is the registered address
            if (self::is_here((string) Settings::get('registered_url', ''))) {
                update_option(self::FINGERPRINT, $fp, false);
                return false;
            }
            return true;
        }
        return !hash_equals($stored, $fp) || self::moved_away() !== null;
    }

    // support moved this store's registration when the address the service has on file (from this install's own
    // heartbeat) isn't this one, making this install the old copy. gives the other address, or null
    public static function moved_away(): ?string
    {
        $on_file = (string) Settings::flag('site_url', '');
        return $on_file !== '' && !self::is_here($on_file) ? $on_file : null;
    }

    // scheme, www, a trailing slash, letter case, an internationalised host's spelling and percent-encoding don't count
    private static function same_address(string $a, string $b): bool
    {
        if (self::norm_url($a) === self::norm_url($b)) {
            return true;
        }
        $ascii = static function (string $u): string {
            $n = self::norm_url(rawurldecode($u));
            $host = (string) strtok($n, '/');
            $ace = false;
            if ($host !== '' && function_exists('idn_to_ascii')) {
                $ace = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            } elseif ($host !== '' && class_exists('\WpOrg\Requests\IdnaEncoder')) {
                try {
                    $ace = \WpOrg\Requests\IdnaEncoder::encode($host); // hosts without intl
                } catch (\Throwable $e) {
                    $ace = false;
                }
            }
            return is_string($ace) ? strtolower($ace) . substr($n, strlen($host)) : $n;
        };
        return $ascii($a) === $ascii($b);
    }

    // the address WordPress stores, or the one registration sent (home_url, which a language plugin can extend)
    private static function is_here(string $address): bool
    {
        return self::same_address($address, (string) get_option('home')) || self::same_address($address, home_url('/'));
    }

    public static function adopt_here(): void
    {
        Settings::set('registered_url', home_url('/'));
        delete_option('soldandsynced_copy_paused');
        Alerts::clear('copy', false);
        $fp = self::fingerprint();
        if ($fp !== null) {
            update_option(self::FINGERPRINT, $fp, false);
        } else {
            delete_option(self::FINGERPRINT);
        }
    }

    // "my store moved here". this install adopts the store when the service's address on file (heartbeat flags.site_url) is this site's
    public static function moved_here(string $on_file): bool
    {
        if ($on_file === '' || !self::is_here($on_file) || self::fingerprint() === null) {
            return false;
        }
        $flags = Settings::get('flags', []);
        Settings::set('flags', ['site_url' => $on_file] + (is_array($flags) ? $flags : [])); // the fresh answer, not a cloned one
        self::adopt_here();
        return true;
    }

    // when the registration goes (unregister, "this is a copy")
    public static function forget_copy_state(): void
    {
        delete_option(self::FINGERPRINT);
        delete_option('soldandsynced_copy_paused');
        Alerts::clear('copy', false);
    }

    private static function pause_copy(): void
    {
        $here = (string) get_option('home');
        $done = get_option('soldandsynced_copy_paused', '');
        $done = is_array($done) ? $done : ['host' => (string) $done, 'at' => 0];
        // once per address and at most hourly, so a site whose address follows the request's Host header can't make the
        // live store's jobs churn, and a pause mark cloned from the live database doesn't stop a real copy pausing
        if ($done['host'] === $here || time() - (int) $done['at'] < 3600) {
            return;
        }
        $moved_to = self::moved_away();
        // Action Scheduler isn't up this early, so cancel the copy's jobs once it is, then mark the pause done
        add_action('action_scheduler_init', static function () use ($here, $moved_to): void {
            try {
                Scheduler::unschedule_all();
                update_option('soldandsynced_copy_paused', ['host' => $here, 'at' => time()], false);
                $body = $moved_to !== null
                    ? sprintf("Your store's Sold and Synced registration moved to %s, so the install on %s stopped and won't touch your listings.", $moved_to, $here)
                    : sprintf("Sold and Synced is installed on %s, which is a copy of the store it was set up on. It is paused there and won't touch your listings. If your store really moved to that address, email support@soldandsynced.com and we'll move it.", $here);
                Alerts::raise('copy', 'Sold and Synced paused on a copy of your store', $body, 'high', 'copy', null, Alerts::sent('copy'), 'copy');
            } catch (\Throwable $e) {
                // never break the copy's admin
            }
        });
    }

    // installs nothing it can't run. boot() says why in an admin notice (network-wide, or an old PHP)
    public static function activate(bool $network_wide = false): void
    {
        if ($network_wide || version_compare(PHP_VERSION, SOLDANDSYNCED_MIN_PHP, '<')) {
            return;
        }
        Schema::install();
        Settings::ensure_defaults();
        if (Settings::in_charge()) {
            // it was off for a while and something else (or the seller) handled those sales. start safe and say why
            Settings::set_mode('preview');
            Alerts::raise(
                'mode:reactivated',
                'Sold and Synced restarted in Preview',
                "Sold and Synced was turned off and on again, so it restarted in Preview: sales from while it was off show in Activity but aren't applied. Check them, then switch to Active when you're ready.",
                'high',
                'mode',
                ['label' => 'Setup', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')],
                true
            );
        }
    }

    public static function deactivate(): void
    {
        Scheduler::unschedule_all();
    }

    private static ?string $problem = null;

    public static function floor_notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $network = $screen && $screen->id === 'plugins-network';
        if (self::$problem !== null && current_user_can('activate_plugins') && ($network || Admin::banner_screen())) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html(self::$problem));
        }
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        // the WordPress.org build ships without Updater.php since WordPress.org delivers its updates
        $updater = class_exists(Updater::class);
        if ($updater) {
            Updater::guard(); // whatever else happens below, an update of this plugin is checksum-checked
        }

        $problem = self::floor_problem();
        if ($problem !== null) {
            self::$problem = $problem;
            add_action('admin_notices', [self::class, 'floor_notice']);
            add_action('network_admin_notices', [self::class, 'floor_notice']); // a network-wide activation is undone from there
            return;
        }

        if (self::is_copy()) {
            // paused means nothing syncs, no login is refreshed and no service call is made with the live store's identity.
            // the admin screen still loads to say so and offer "this is a copy" or "my store moved here"
            self::pause_copy();
            try {
                Rest::register(); // /verify lets support check a move to this address and writes nothing. /tick refuses here
                if (is_admin()) {
                    Admin::register();
                }
            } catch (\Throwable $e) {
                error_log('Sold and Synced failed to start (paused copy): ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            return;
        }
        // a problem here must never take the store down. log it, show the admin and stay out of the way
        try {
            Schema::maybe_upgrade();
            Scheduler::register();
            Capture::register();
            Rest::register();
            Heartbeat::register();
            if ($updater) {
                Updater::register();
            }
            if (is_admin()) {
                Admin::register();
            }
        } catch (\Throwable $e) {
            error_log('Sold and Synced failed to start: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            add_action('admin_notices', static function () use ($e): void {
                if (current_user_can('activate_plugins') && Admin::banner_screen()) {
                    printf('<div class="notice notice-error"><p>%s</p></div>', esc_html('Sold and Synced could not start and is paused: ' . $e->getMessage()));
                }
            });
        }
    }
}
