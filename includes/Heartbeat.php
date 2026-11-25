<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// every 30 minutes for fleet flags, and so the service can page when a site goes quiet for 2 hours
// (a site with a dead cron can't alert about itself)
final class Heartbeat
{
    public static function register(): void
    {
        // scheduled by Scheduler, nothing to hook here
    }

    public static function payload(): array
    {
        $counts = Runner::counts();
        $expiry = [];
        $failing = [];
        foreach (Settings::MARKETS as $p) {
            $expiry[$p] = Settings::is_connected($p) ? Tokens::login_expires_in($p) : null;
            $failing[$p] = !empty(Settings::get('auth_failing', [])[$p]);
        }
        $c = Counters::peek(); // settled once the service has them
        $delivery = [];
        foreach (Alerts::delivery() as $way => $d) {
            $delivery[$way] = ['ok' => (bool) ($d['ok'] ?? false), 'at' => (int) ($d['at'] ?? 0)]; // never the error text
        }
        return [
            'plugin_version' => SOLDANDSYNCED_VERSION,
            'mode' => (string) Settings::get('mode'),
            'last_polls' => Settings::get('last_poll_ok', []),
            'pending_actions' => ($counts['pending'] ?? 0) + ($counts['retry'] ?? 0),
            'failed_actions' => $counts['gave_up'] ?? 0,
            'token_expiry' => $expiry,
            'auth_failing' => $failing,
            'alert_delivery' => $delivery,
            'counts' => [
                'hosted_requests' => (int) ($c['hosted_requests'] ?? 0) + 1,
                'ebay_trading_calls' => (int) ($c['ebay_trading_calls'] ?? 0),
                'ebay_call_limit' => (int) ($c['ebay_call_limit'] ?? 0),
            ],
        ];
    }

    private const FAILING_SINCE = 'soldandsynced_heartbeat_fails';
    private const QUIET = 10800; // 3 hours

    // after 3 hours without the service, logins can't be refreshed and Etsy can't be read
    private static function unreachable(string $why): void
    {
        $since = (int) get_option(self::FAILING_SINCE, 0);
        if ($since <= 0) {
            update_option(self::FAILING_SINCE, time(), false);
            return;
        }
        if (time() - $since < self::QUIET) {
            return;
        }
        Alerts::raise(
            'unreachable',
            "Sold and Synced can't reach its service",
            sprintf("This site hasn't reached the Sold and Synced service since %s UTC (%s). Until it does, eBay and Etsy logins can't be refreshed and Etsy can't be read; sales are kept and retried. If it keeps up, email support@soldandsynced.com.", gmdate('Y-m-d H:i', $since), Redact::short($why, 120)),
            'high',
            'unreachable',
            null,
            !Settings::in_charge() || Alerts::sent('unreachable'),
            'unreachable'
        );
    }

    // no check at all for 3 hours, good or failed, means they aren't running (a stuck lock, a stopped job).
    // the failure alerts can't see that, so it's raised here. in Active that's one email, then the banner
    public static function check_stale(): void
    {
        $ok = Settings::get('last_poll_ok', []);
        $fails = Settings::get('poll_failures', []);
        $seen = get_option(self::STALE_SEEN, []);
        $seen = is_array($seen) ? $seen : [];
        $banners = Alerts::raised();
        foreach (Channels\Registry::names() as $ch) {
            $last = (int) ($ok[$ch] ?? 0);
            // a failure streak only covers it while failures are still being raised
            $failing = (int) ($fails[$ch] ?? 0) > 0
                && (time() - (int) ($banners["fetch:{$ch}"]['at'] ?? 0) < self::QUIET || !empty(Settings::get('auth_failing', [])[$ch]));
            $stale = $last > 0 && time() - $last > self::QUIET && !$failing
                && !Settings::service_stopped() && Channels\Registry::get($ch)->ready();
            if (!$stale) {
                unset($seen[$ch]);
                Alerts::clear("stale:{$ch}", false);
                continue;
            }
            // needs two heartbeats at least 25 minutes apart. after a quiet spell a late heartbeat can run just
            // before the late check it's about to complain about
            $seen[$ch] ??= time();
            if (time() - (int) $seen[$ch] < 1500) {
                continue;
            }
            $n = Alerts::name($ch);
            Alerts::raise(
                "stale:{$ch}",
                "{$n} hasn't been checked for sales lately",
                sprintf("Sold and Synced hasn't checked %s for new sales since %s UTC, and no check has failed lately, so the checks aren't running. Sales there could be missed. Try Health > Check for sales now; if it keeps up, email support@soldandsynced.com.", $n, gmdate('Y-m-d H:i', $last)),
                'high',
                'stale',
                ['label' => 'Health', 'url' => admin_url('admin.php?page=soldandsynced&tab=health')],
                !Settings::in_charge() || Alerts::sent("stale:{$ch}"),
                "stale:{$ch}"
            );
        }
        update_option(self::STALE_SEEN, $seen, false);
    }

    private const STALE_SEEN = 'soldandsynced_stale_seen';

    // saved keys unreadable (security keys changed) or a recorded login gone means nothing syncs, so say it plainly
    public static function check_keys(): void
    {
        $preview = !Settings::in_charge();
        if (Settings::site_secret() === null) {
            Alerts::raise('registration', "Sold and Synced can't read its saved keys", "This site's saved Sold and Synced keys can't be read (usually because the WordPress security keys in wp-config.php changed), so nothing is syncing. In Sold and Synced > Setup, click Start to register it again, then reconnect eBay and Etsy. It restarts in Preview, so you can check what was missed before switching to Active.", 'urgent', 'registration', ['label' => 'Setup', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')], $preview);
            return;
        }
        foreach (Settings::MARKETS as $p) {
            $n = Alerts::name($p);
            if (Settings::login_lost($p)) {
                Alerts::raise("login_lost:{$p}", "{$n} login can't be read", "The saved {$n} login is missing or can't be read, so {$n} isn't syncing. Reconnect {$n} in Sold and Synced > Setup; sales made meanwhile are retried once you do.", 'urgent', 'auth', ['label' => 'Setup', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')], $preview);
            } else {
                Alerts::clear("login_lost:{$p}", false);
            }
        }
    }

    // emailed once, and the banner stays until the service turns the store back on. a login refresh that hears the
    // same thing raises this too, so the banner doesn't flip between two titles
    public static function paused(): void
    {
        Alerts::raise('service', 'Sold and Synced is paused for this store', "The Sold and Synced service has paused this store, so nothing syncs for now. Sales made meanwhile are synced once it's back on, unless that takes over a week. Then Attention lists what to check by hand instead. Questions: support@soldandsynced.com.", 'urgent', 'service', null, Alerts::sent('service'));
    }

    public static function send(): void
    {
        if (Settings::site_id() === '') {
            return;
        }
        self::check_keys();
        self::check_stale();
        $payload = self::payload();
        $res = Bridge::heartbeat($payload);
        if ($res['status'] !== 200) {
            Log::warn('heartbeat failed: ' . Bridge::error_message($res));
            // only a network or server error counts as "can't reach". a refusal and unreadable keys have their own alerts
            if ($res['status'] >= 500 || ($res['status'] === 0 && ($res['error'] ?? '') !== 'not_registered')) {
                self::unreachable(Bridge::error_message($res));
            }
            return;
        }
        Counters::settle($payload['counts']); // the heartbeat's own request is the +1 the call just counted
        delete_option(self::FAILING_SINCE);
        Alerts::clear('unreachable');
        if (!Plugin::is_copy()) {
            Alerts::clear('copy', false); // a pause notice that reached the live store's own database
        }
        $j = Http::json($res) ?? [];
        $flags = is_array($j['flags'] ?? null) ? $j['flags'] : [];
        $flags['checked_at'] = time();
        Settings::set('flags', $flags);
        if (($j['inbox_count'] ?? 0) > 0) {
            Scheduler::enqueue_inbox();
        }
        if (!empty($flags['min_plugin_version']) && version_compare(SOLDANDSYNCED_VERSION, (string) $flags['min_plugin_version'], '<')) {
            Alerts::raise('update', 'Sold and Synced needs an update', 'This version of Sold and Synced is older than the minimum the service supports (' . $flags['min_plugin_version'] . '). Update the plugin from the Plugins screen.', 'high', 'update', ['label' => 'Plugins', 'url' => admin_url('plugins.php')]);
        } else {
            Alerts::clear('update');
        }
        foreach (Settings::MARKETS as $p) {
            if (Settings::connected_account($p) === [] || \SoldAndSynced\Channels\Registry::get($p)->ready()) {
                Alerts::clear("switched_off:{$p}", false);
            }
        }
        if (!empty($flags['disabled'])) {
            self::paused();
        } elseif (empty($flags['access_closed'])) {
            Alerts::clear('service', false);
        }
    }
}
