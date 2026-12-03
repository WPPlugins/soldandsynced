<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\ChannelError;
use SoldAndSynced\Channels\Ebay;
use SoldAndSynced\Channels\Registry;
use SoldAndSynced\Channels\SkuWriter;

defined('ABSPATH') || exit;

// SKUs to fill in after an accepted match, one row per listing. it runs in Preview too since the seller
// asked for exactly this, but stops on a paused copy or refused store and waits out a disconnected marketplace
final class SkuJobs
{
    private const BATCH = 25;
    private const MAX_ATTEMPTS = 6;

    // a finished write keeps its listing out of Suggested until the next reads show the SKU for sure
    private const SETTLE = 6 * 3600;

    // eBay tries per Pacific day and per hour, failed ones too. the daily call limit is shared app-wide,
    // and the service holds fills once the fleet has used its share (flag ebay_fills_paused)
    public static int $ebay_daily = 200;
    public static int $ebay_hourly = 25;
    private const EBAY_TRIES = 'soldandsynced_ebay_fill_tries';

    // a paused copy never upgrades its tables
    public static function ready(): bool
    {
        return Schema::version() >= 5;
    }

    // a write already waiting for that listing is replaced and a failed one starts over
    public static function enqueue(string $channel, string $remote_id, string $sku, string $title = ''): void
    {
        global $wpdb;
        $t = Schema::table('sku_jobs');
        $now = gmdate('Y-m-d H:i:s');
        $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (channel, remote_id, sku, title, state, attempts, next_attempt_at, last_error, created_at, updated_at) VALUES (%s, %s, %s, %s, 'queued', 0, NULL, NULL, %s, %s)
             ON DUPLICATE KEY UPDATE sku = VALUES(sku), title = VALUES(title), state = VALUES(state), attempts = VALUES(attempts), next_attempt_at = VALUES(next_attempt_at), last_error = VALUES(last_error), updated_at = VALUES(updated_at)",
            $t,
            $channel,
            $remote_id,
            $sku,
            mb_substr($title, 0, 500),
            $now,
            $now
        ));
    }

    // listings to keep out of Suggested, keyed channel:remote_id, while a write waits or finished too recently to trust the read
    public static function busy(): array
    {
        global $wpdb;
        if (!self::ready()) {
            return [];
        }
        $t = Schema::table('sku_jobs');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT channel, remote_id FROM %i WHERE state = 'queued' OR (state = 'done' AND updated_at >= %s)",
            $t,
            gmdate('Y-m-d H:i:s', time() - self::SETTLE)
        ), ARRAY_A);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['channel'] . ':' . $r['remote_id']] = true;
        }
        return $out;
    }

    // the listing an accepted match still has to give this SKU, or null
    public static function waiting_for(string $channel, string $sku): ?array
    {
        global $wpdb;
        if (!self::ready()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT remote_id, title FROM %i WHERE channel = %s AND sku = %s AND state IN ('queued', 'failed') ORDER BY id DESC LIMIT 1",
            Schema::table('sku_jobs'),
            $channel,
            $sku
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function counts(): array
    {
        global $wpdb;
        $out = ['queued' => 0, 'failed' => 0, 'done_today' => 0];
        if (!self::ready()) {
            return $out;
        }
        $t = Schema::table('sku_jobs');
        $out['queued'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE state = 'queued'", $t));
        $out['failed'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE state = 'failed'", $t));
        $out['done_today'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE state = 'done' AND updated_at >= %s", $t, gmdate('Y-m-d 00:00:00')));
        return $out;
    }

    public static function problems(int $limit = 100): array
    {
        global $wpdb;
        $t = Schema::table('sku_jobs');
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i WHERE state = 'failed' OR (state = 'queued' AND last_error IS NOT NULL) ORDER BY updated_at DESC, id DESC LIMIT %d",
            $t,
            $limit
        ), ARRAY_A);
    }

    public static function retry(int $id): bool
    {
        global $wpdb;
        $t = Schema::table('sku_jobs');
        $n = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET state = 'queued', attempts = 0, next_attempt_at = NULL, last_error = NULL, updated_at = %s WHERE id = %d AND state = 'failed'",
            $t,
            gmdate('Y-m-d H:i:s'),
            $id
        ));
        return (int) $n > 0;
    }

    public static function run_due(int $time_budget = 40): int
    {
        global $wpdb;
        if (!self::ready() || Plugin::is_copy()) {
            return 0;
        }
        $t = Schema::table('sku_jobs');
        $deadline = microtime(true) + $time_budget;
        $tried = 0;
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i WHERE state = 'queued' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id ASC LIMIT %d",
            $t,
            gmdate('Y-m-d H:i:s'),
            self::BATCH
        ));
        foreach ($ids as $id) {
            if (microtime(true) > $deadline) {
                break;
            }
            $ran = Lock::with('sku-job:' . $id, static fn(): bool => self::process((int) $id), 0);
            $tried += $ran ? 1 : 0;
        }
        if (count($ids) === self::BATCH || microtime(true) > $deadline) {
            Scheduler::sku_jobs_soon(); // more to do, continue in a fresh request
        }
        return $tried;
    }

    private static function load(int $id): ?array
    {
        global $wpdb;
        $t = Schema::table('sku_jobs');
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', $t, $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    private static function update(int $id, array $fields): void
    {
        global $wpdb;
        $wpdb->update(Schema::table('sku_jobs'), $fields + ['updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
    }

    // no try is counted because nothing was attempted
    private static function hold(array $job, int $seconds, string $why): bool
    {
        self::update((int) $job['id'], ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $seconds), 'last_error' => $why]);
        return false;
    }

    private static function process(int $id): bool
    {
        $job = self::load($id);
        if ($job === null || $job['state'] !== 'queued' || ($job['next_attempt_at'] !== null && (int) strtotime($job['next_attempt_at'] . ' UTC') > time())) {
            return false;
        }
        $channel = (string) $job['channel'];
        $name = Alerts::name($channel);
        if ($channel !== 'wc' && Settings::service_stopped()) {
            return self::hold($job, 1800, 'Waiting: the Sold and Synced service is refusing this store.');
        }
        $ch = Registry::get($channel);
        if (!$ch instanceof SkuWriter || !$ch->ready()) {
            return self::hold($job, 1800, "Waiting: {$name} isn't connected.");
        }
        if ($channel === 'ebay') {
            $tomorrow = max(300, Ebay::limit_resets_at() - time());
            $tries = self::ebay_tries();
            if (!empty(Settings::get('flags', [])['ebay_fills_paused'])) {
                return self::hold($job, 1800, "Waiting: eBay's daily call limit is shared by every store and today's is running low, so SKUs go on tomorrow. Sales still sync.");
            }
            if ($tries['n'] >= self::$ebay_daily) {
                return self::hold($job, $tomorrow, "Waiting: today's share of eBay calls for filling in SKUs is used. The rest go on tomorrow.");
            }
            if ($tries['h'] >= self::$ebay_hourly) {
                return self::hold($job, max(60, strtotime(gmdate('Y-m-d H:01:00', time() + 3600) . ' UTC') - time()), sprintf('Waiting: SKUs go onto eBay %d an hour at most. The rest go on shortly.', self::$ebay_hourly));
            }
        }
        // counted before the call, so a try that dies with the request (time limit, fatal error) still counts and
        // waits ten minutes instead of running again at once
        $attempts = (int) $job['attempts'] + 1;
        if ($attempts > self::MAX_ATTEMPTS) {
            self::update($id, ['state' => 'failed', 'last_error' => trim((string) $job['last_error']) ?: 'It kept failing.']);
            return true;
        }
        self::update($id, ['attempts' => $attempts, 'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 600)]);
        if ($channel === 'ebay') {
            $tries['n']++;
            $tries['h']++;
            update_option(self::EBAY_TRIES, $tries, false);
        }
        try {
            $ch->set_sku((string) $job['remote_id'], (string) $job['sku']);
        } catch (ChannelError $e) {
            if ($e->kind === ChannelError::AUTH || ($e->kind === ChannelError::TRANSIENT && ($e->status === 0 || $e->status >= 500))) {
                // the login or the service was the problem, not this listing, so the try is given back and the fill
                // waits it out instead of failing after six tries of one outage
                $detail = mb_substr(Redact::text($e->getMessage()), 0, 200);
                $why = $e->kind === ChannelError::AUTH
                    ? sprintf("Waiting: the %s login isn't working (%s). Reconnect %s in Setup if this stays.", $name, $detail, $name)
                    : sprintf("Waiting: %s couldn't be reached (%s). It's tried again in 30 minutes.", $name, $detail);
                self::update($id, ['attempts' => $attempts - 1, 'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 1800), 'last_error' => mb_substr($why, 0, 500)]);
                return true;
            }
            if ($e->kind === ChannelError::PERMANENT || $attempts >= self::MAX_ATTEMPTS) {
                self::update($id, ['state' => 'failed', 'last_error' => mb_substr(Redact::text($e->getMessage()), 0, 500)]);
                Log::warn(sprintf('SKU %s was not filled in on %s listing %s: %s', $job['sku'], $name, $job['remote_id'], $e->getMessage()), $channel);
            } else {
                // a lost answer may have landed. the next try reads the listing first, where the same SKU counts as done
                self::update($id, ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() + Engine::retry_delay($attempts)), 'last_error' => mb_substr(Redact::text($e->getMessage()), 0, 500)]);
            }
            return true;
        } catch (\Throwable $e) {
            self::update($id, ['state' => 'failed', 'last_error' => mb_substr(Redact::text($e->getMessage()), 0, 500)]);
            Log::warn(sprintf('SKU %s was not filled in on %s listing %s: %s', $job['sku'], $name, $job['remote_id'], $e->getMessage()), $channel);
            return true;
        }
        self::update($id, ['state' => 'done', 'next_attempt_at' => null, 'last_error' => null]);
        self::wrote($channel, (string) $job['remote_id'], (string) $job['sku']);
        return true;
    }

    // eBay resets its daily limits at midnight Pacific
    public static function ebay_day(int $t): string
    {
        return (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone('America/Los_Angeles'))->format('Y-m-d');
    }

    // tries so far this Pacific day (n) and this UTC hour (h)
    private static function ebay_tries(): array
    {
        $t = get_option(self::EBAY_TRIES, []);
        $t = is_array($t) ? $t : [];
        $day = self::ebay_day(time());
        $hour = gmdate('Y-m-d H');
        $n = ($t['day'] ?? '') === $day ? (int) ($t['n'] ?? 0) : 0;
        $h = ($t['hour'] ?? '') === $hour ? (int) ($t['h'] ?? 0) : 0;
        return ['day' => $day, 'n' => $n, 'hour' => $hour, 'h' => $h];
    }

    // the catalogue and link map learn the SKU at once instead of waiting for the next read
    public static function wrote(string $channel, string $remote_id, string $sku): void
    {
        $row = Catalog::set_sku($channel, $remote_id, $sku);
        Links::upsert($channel, [
            'remote_id' => $remote_id,
            'sku' => $sku,
            'qty' => $row !== null && $row['qty'] !== null ? (int) $row['qty'] : null,
            'state' => 'active',
            'title' => (string) ($row['title'] ?? ''),
        ], gmdate('Y-m-d H:i:s'));
        Log::info(sprintf('SKU %s filled in on %s listing %s (a match accepted on Matches).', $sku, Alerts::name($channel), $remote_id), $channel);
    }

    public static function prune(int $days = 30): void
    {
        global $wpdb;
        if (!self::ready()) {
            return;
        }
        $t = Schema::table('sku_jobs');
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE state IN ('done','failed') AND updated_at < %s", $t, gmdate('Y-m-d H:i:s', time() - $days * 86400)));
    }
}
