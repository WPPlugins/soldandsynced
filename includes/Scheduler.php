<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\Registry;

defined('ABSPATH') || exit;

// dedupe lives in the plugin's own tables, never Action Scheduler's unique flag. a real system cron is
// recommended since WP-Cron only runs when someone visits
final class Scheduler
{
    public const GROUP = 'soldandsynced';

    // each channel's listing read is its own action, so a store read that dies can't stop Etsy's or eBay's
    private const RECURRING = [
        'soldandsynced_poll' => 600,
        'soldandsynced_run_actions' => 60,
        'soldandsynced_heartbeat' => 1800,
        'soldandsynced_reconcile_wc' => 3600,
        'soldandsynced_reconcile_etsy' => 3600,
        'soldandsynced_reconcile_ebay' => 3600,
        'soldandsynced_daily' => 86400,
    ];

    // an earlier build read all three channels in this one hourly action
    private const RETIRED = ['soldandsynced_reconcile'];

    // the check's transient holds it, so raising it with RECURRING reschedules an updated store on its next request
    private const LAYOUT = 2;

    private const EVERY = ['wc' => 3600, 'etsy' => 18000, 'ebay' => 18000];

    public const KEEP_LISTINGS = 6 * 3600 + 600;

    public static function register(): void
    {
        add_action('soldandsynced_poll', [self::class, 'scheduled_poll']);
        add_action('soldandsynced_poll_now', [self::class, 'poll_now_handler']);
        add_action('soldandsynced_run_actions', [self::class, 'run_actions']);
        add_action('soldandsynced_run_now', [self::class, 'run_actions']);
        add_action('soldandsynced_heartbeat', [Heartbeat::class, 'send']);
        add_action('soldandsynced_reconcile', [self::class, 'reconcile']);
        foreach (array_keys(self::EVERY) as $ch) {
            add_action('soldandsynced_reconcile_' . $ch, static fn() => self::reconcile_channel($ch));
        }
        add_action('soldandsynced_refresh_links', [self::class, 'refresh_links']);
        add_action('soldandsynced_daily', [self::class, 'daily']);
        add_action('soldandsynced_verify_later', [Runner::class, 'verify_later']);
        add_action('soldandsynced_sku_jobs', [SkuJobs::class, 'run_due']);
        add_action('soldandsynced_photos', [Photos::class, 'run']);
        add_action('action_scheduler_init', [self::class, 'ensure']);
    }

    public static function ensure(): void
    {
        if (!function_exists('as_has_scheduled_action') || (int) get_transient('soldandsynced_sched_ok') === self::LAYOUT) {
            return;
        }
        // two requests at once after an update would each find a hook missing and schedule it twice
        if (!Lock::acquire('schedule', 0)) {
            return;
        }
        try {
            set_transient('soldandsynced_sched_ok', self::LAYOUT, 600); // check the schedule at most every 10 minutes
            // every check, since a retired action that was running during the update schedules its next run when it ends
            foreach (self::RETIRED as $hook) {
                as_unschedule_all_actions($hook, [], self::GROUP);
            }
            foreach (self::RECURRING as $hook => $interval) {
                if (!as_has_scheduled_action($hook, [], self::GROUP)) {
                    as_schedule_recurring_action(time() + 30, $interval, $hook, [], self::GROUP);
                }
            }
        } finally {
            Lock::release('schedule');
        }
    }

    public static function unschedule_all(): void
    {
        delete_transient('soldandsynced_sched_ok');
        if (!function_exists('as_unschedule_all_actions')) {
            return;
        }
        // by group, since per-hook calls with [] only cancel actions without arguments (refresh_links and verify_later have some)
        as_unschedule_all_actions('', [], self::GROUP);
    }

    // only a pending copy counts as waiting, since as_has_scheduled_action() also counts the running one and a run
    // asking to continue in a fresh request would queue nothing
    private static function async(string $hook, array $args = []): void
    {
        if (!function_exists('as_enqueue_async_action')) {
            return;
        }
        $waiting = function_exists('as_get_scheduled_actions')
            ? (bool) as_get_scheduled_actions(['hook' => $hook, 'args' => $args, 'group' => self::GROUP, 'status' => 'pending', 'per_page' => 1], 'ids')
            : as_has_scheduled_action($hook, $args, self::GROUP);
        if (!$waiting) {
            as_enqueue_async_action($hook, $args, self::GROUP);
        }
    }

    public static function run_now(): void
    {
        self::async('soldandsynced_run_now');
    }

    public static function enqueue_inbox(): void
    {
        self::async('soldandsynced_poll_now', ['inbox']);
    }

    public static function poll_now(string $reason = 'manual'): void
    {
        self::async('soldandsynced_poll_now', [$reason]);
    }

    public static function refresh_links_soon(string $channel): void
    {
        self::async('soldandsynced_refresh_links', [$channel]);
    }

    public static function sku_jobs_soon(): void
    {
        self::async('soldandsynced_sku_jobs');
    }

    public static function photos_soon(): void
    {
        self::async('soldandsynced_photos');
    }

    public static function poll_now_handler(string $reason = ''): void
    {
        if ($reason === 'inbox') {
            Capture::process_inbox();
            return;
        }
        Capture::poll_all();
    }

    // the recurring check. it running at all means the queue is alive
    public static function scheduled_poll(): void
    {
        Alerts::clear('cron', false);
        Capture::poll_all();
    }

    // a recurring check this far past due means nothing is running the queue right now
    public const QUEUE_DEAD_AFTER = 900;

    // with WP-Cron on a visit runs the queue, so only hours past due means visits don't
    public const CRON_DEAD_AFTER = 10800;

    // seconds the recurring check is past due. 0 while it's ahead, running or not scheduled
    private static function overdue(): int
    {
        if (!function_exists('as_next_scheduled_action')) {
            return 0;
        }
        $next = as_next_scheduled_action('soldandsynced_poll', [], self::GROUP);
        return is_int($next) ? max(0, time() - $next) : 0;
    }

    public static function queue_dead(): bool
    {
        return self::overdue() > self::QUEUE_DEAD_AFTER;
    }

    // WP-Cron off in wp-config.php: only a cron job of the host's runs the queue
    public static function cron_off(): bool
    {
        return (bool) apply_filters('soldandsynced_wp_cron_off', defined('DISABLE_WP_CRON') && DISABLE_WP_CRON);
    }

    // not just waiting for a visit: the host's cron job stopped, or visits and nudges aren't waking it
    public static function cron_dead(): bool
    {
        return self::overdue() > (self::cron_off() ? self::QUEUE_DEAD_AFTER : self::CRON_DEAD_AFTER);
    }

    // why the check is overdue and what to do, for the banner, the email and the Health tab
    public static function cron_advice(): string
    {
        if (!self::cron_dead()) {
            return 'WordPress only runs its background jobs when someone visits your site, so on a quiet day a sale can wait for the next visit, or for the Sold and Synced service to nudge your site. Your host can fix this in a few minutes. Send them this: "Please run wp-cron.php from a real cron job every 5 minutes."';
        }
        return "Your site's background jobs aren't running, so Sold and Synced only checks for sales when someone opens your WordPress dashboard or the Sold and Synced service nudges your site. A sale can wait hours to reach your other channels. Send your host this: \"Please run wp-cron.php from a real cron job every 5 minutes" . (self::cron_off() ? ', and remove DISABLE_WP_CRON from wp-config.php.' : '.') . '"';
    }

    // the service's tick: a check queued on a live queue, done here on a dead one. 'queued' or 'inline'
    public static function tick(): string
    {
        if (!self::queue_dead()) {
            self::poll_now('tick');
            return 'queued';
        }
        self::warn_dead_queue();
        Capture::poll_all();
        Runner::run_due(15);
        return 'inline';
    }

    private const CRON_MAILED = 'soldandsynced_cron_mailed';

    // the banner each time. the email, once a day, only once the queue can't just be waiting for a visit
    private static function warn_dead_queue(): void
    {
        $button = ['label' => 'Health', 'url' => admin_url('admin.php?page=soldandsynced&tab=health')];
        if (!self::cron_dead()) {
            Alerts::raise('cron', "Sold and Synced's checks only run when this site gets visits", self::cron_advice(), 'default', 'cron', $button, true, 'cron');
            return;
        }
        $quiet = !Settings::is_active() || time() - (int) get_option(self::CRON_MAILED, 0) < 86400;
        if (!$quiet) {
            update_option(self::CRON_MAILED, time(), false);
        }
        Alerts::raise('cron', "Sold and Synced's scheduled checks aren't running", self::cron_advice(), 'high', 'cron', $button, $quiet, 'cron');
    }

    // Etsy can show the old count for a minute or two after a write, so it's re-read 2.5 minutes later
    public static function verify_later(int $action_id): void
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + 150, 'soldandsynced_verify_later', [$action_id], self::GROUP);
        }
    }

    public static function run_actions(): void
    {
        Runner::run_due();
        Runner::push_waiting();
        SaleNotice::flush();
        SkuJobs::run_due(15); // SKUs accepted on Matches that are due (a retry, or a marketplace that was away)
    }

    public static function refresh_links(string $channel): void
    {
        $ch = Registry::get($channel);
        if (!$ch->ready() || ($channel !== 'wc' && Settings::service_stopped())) {
            return;
        }
        try {
            $t0 = time();
            $n = Links::refresh($ch);
            // a routine refresh isn't news, so the Log only hears about it when the count moves
            if ((Settings::get('links_count')[$channel] ?? null) !== $n) {
                Log::info(sprintf('%s matches refreshed: %d listing(s) with a SKU', Alerts::name($channel), $n), $channel);
                Settings::set_in('links_count', $channel, $n);
            }
            // record that channel's newest sales first so a sale made just before the read counts as in flight
            // and isn't reported as a difference the sale itself is about to fix
            Capture::poll($channel);
            $diff = Settings::paused($channel) ? 0 : Links::mismatches($channel, $t0); // paused on purpose, so its counts are expected to drift
            if ($diff > 0) {
                Log::info(sprintf('%s: %d SKU(s) with a different count than the store (see Attention)', Alerts::name($channel), $diff), $channel);
            }
            if (Suggestions::photo_rows(true)) {
                self::photos_soon(); // suggested matches whose first photos haven't been compared yet
            }
        } catch (\Throwable $e) {
            Log::warn(Alerts::name($channel) . ' matches refresh failed: ' . $e->getMessage(), $channel);
        }
    }

    // the store hourly, Etsy and eBay every 5 hours, so listing data stays under Etsy's 6-hour limit and the shared
    // daily call limits stay light. a listing added since is still found on the spot when a sale needs it
    public static function reconcile_channel(string $channel): void
    {
        $last = static fn(): int => (int) (Settings::get('links_refreshed', [])[$channel] ?? 0);
        if (time() - $last() >= self::EVERY[$channel] - 60) {
            self::refresh_links($channel);
        }
        // a marketplace that couldn't be re-read in about 6 hours (disconnected, stopped, failing) loses its listing
        // details until the next good read fills them in again
        if (in_array($channel, Settings::MARKETS, true) && time() - $last() > self::KEEP_LISTINGS) {
            Oauth::forget_listings($channel);
        }
    }

    // every channel in one request, for a retired combined action still in flight and the test rigs
    public static function reconcile(): void
    {
        foreach (array_keys(self::EVERY) as $ch) {
            self::reconcile_channel($ch);
        }
    }

    // Review changes waiting over a day get one Attention item, reworded as the count moves, gone when none are left
    private static function nag_waiting(): void
    {
        $old = Runner::waiting_count(time() - 86400);
        if ($old <= 0) {
            Attention::resolve_key('waiting_old');
            return;
        }
        /* translators: %d: how many changes are waiting */
        $msg = sprintf(_n('%d change has been waiting for your OK in Activity for over a day. A sale waiting is a window for a double sale, so approve or skip it.', '%d changes have been waiting for your OK in Activity for over a day. A sale waiting is a window for a double sale, so approve or skip them.', $old, 'soldandsynced'), $old);
        if (!Attention::add('waiting_old', 'waiting_old', $msg, null, null)) {
            Attention::reword('waiting_old', $msg);
        }
    }

    public static function daily(): void
    {
        global $wpdb;
        $cut90 = gmdate('Y-m-d H:i:s', time() - 90 * 86400);
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE seen_at < %s', Schema::table('processed'), $cut90));
        $wpdb->query($wpdb->prepare("DELETE a FROM %i a WHERE a.updated_at < %s AND a.state IN ('applied','skipped','previewed','gave_up')", Schema::table('actions'), $cut90));
        $wpdb->query($wpdb->prepare('DELETE e FROM %i e LEFT JOIN %i a ON a.event_id = e.id WHERE a.id IS NULL AND e.created_at < %s', Schema::table('events'), Schema::table('actions'), $cut90));
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE resolved_at IS NOT NULL AND resolved_at < %s', Schema::table('attention'), $cut90));
        Log::prune(30);
        SkuJobs::prune(30);
        Alerts::digest(Attention::open(15), Attention::count_open());
        self::nag_waiting();
        Oauth::fill_etsy_shop_name();

        // login expiry warnings go out 14 days ahead
        foreach (Settings::MARKETS as $p) {
            if (!Settings::is_connected($p)) {
                continue;
            }
            $left = Tokens::login_expires_in($p);
            if ($left !== null && $left < 14 * 86400) {
                Alerts::expiring($p, $left);
            } else {
                Alerts::clear('expiry:' . $p);
            }
            // keep Etsy's 90-day sliding refresh alive on quiet shops, but not while the service refuses this store
            if ($p === 'etsy' && !Settings::service_stopped()) {
                Tokens::access('etsy');
            }
        }
    }
}
