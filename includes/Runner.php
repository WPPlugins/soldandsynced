<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\Channel;
use SoldAndSynced\Channels\ChannelError;
use SoldAndSynced\Channels\Ebay;
use SoldAndSynced\Channels\EndPreview;
use SoldAndSynced\Channels\Registry;
use SoldAndSynced\Channels\Woo;

defined('ABSPATH') || exit;

// one action is one sale line on one channel, under a per-SKU lock so racing sales never share a stale
// read. the Preview/Active gate is here and only here (SkuJobs has its own queue)
final class Runner
{
    private const BATCH = 25;

    // set right before a row runs and replaced on every way out. still there means that try died
    private const IN_PROGRESS = '[transient] in progress';

    public static function run_due(int $time_budget = 40): int
    {
        global $wpdb;
        // while the service refuses this store, Etsy and eBay changes wait and the store's own still run
        $local_only = Settings::service_stopped() || Settings::long_stop(); // after a week, until a poll hands the held ones over
        if ($local_only) {
            update_option(self::STOPPED_AT, time(), false); // their retry clock starts once it's back
        }
        $t = Schema::table('actions');
        $deadline = microtime(true) + $time_budget;
        $done = 0;
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM %i WHERE state IN ('pending','retry') AND (next_attempt_at IS NULL OR next_attempt_at <= %s) AND (%d = 0 OR target = 'wc') ORDER BY id ASC LIMIT %d",
            $t,
            gmdate('Y-m-d H:i:s'),
            (int) $local_only,
            self::BATCH
        ));
        foreach ($ids as $id) {
            if (microtime(true) > $deadline) {
                break;
            }
            $row = self::load((int) $id);
            if ($row === null || !in_array($row['state'], ['pending', 'retry'], true)) {
                continue;
            }
            if ($row['target'] !== 'wc' && (Settings::service_stopped() || Settings::long_stop())) {
                update_option(self::STOPPED_AT, time(), false); // refused partway through, so the rest waits too
                continue;
            }
            $ran = Lock::with('sku:' . strtolower(trim((string) $row['sku'])), static function () use ($row): bool {
                $fresh = self::load((int) $row['id']); // another worker may have finished or rescheduled it during the wait
                if ($fresh === null || !in_array($fresh['state'], ['pending', 'retry'], true)
                    || ($fresh['next_attempt_at'] !== null && (int) strtotime((string) $fresh['next_attempt_at'] . ' UTC') > time())) {
                    return false;
                }
                if ((string) $fresh['last_error'] === self::IN_PROGRESS) {
                    // the last try never finished (a time limit or fatal error). counting it as a failed try means one
                    // bad sale can't stall the queue unseen, and it retries, pages and gives up on the usual schedule
                    self::failed($fresh, ChannelError::TRANSIENT, 'the last try stopped before it finished (the server ended the request)', true);
                    return true;
                }
                self::update((int) $fresh['id'], ['last_error' => self::IN_PROGRESS, 'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 600)]);
                self::process($fresh);
                return true;
            }, 15);
            if ($ran) {
                $done++;
            }
        }
        if (count($ids) === self::BATCH || microtime(true) > $deadline) {
            Scheduler::run_now(); // more may be due, carry on in a fresh request
        }
        return $done;
    }

    public static function load(int $id): ?array
    {
        global $wpdb;
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $row = $wpdb->get_row($wpdb->prepare('SELECT a.*, e.origin, e.order_ref, e.line_ref FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.id = %d', $t, $e, $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    private static function update(int $id, array $fields): void
    {
        global $wpdb;
        $fields['updated_at'] = gmdate('Y-m-d H:i:s');
        $wpdb->update(Schema::table('actions'), $fields, ['id' => $id]);
    }

    public static function process(array $a): void
    {
        $id = (int) $a['id'];
        $target = (string) $a['target'];
        $sku = (string) $a['sku'];
        $ch = Registry::get($target);
        Settings::refresh(); // the seller may have switched mode while this worker was running

        if ($target !== 'wc' && self::held_through_stop($a)) {
            if (self::stopped_unapplied($a)) {
                self::file_stopped(Settings::long_stop_began(), $target, $sku);
            }
            return;
        }
        if (Settings::in_charge() && self::before_active($a)) {
            // recorded in Preview, so the old sync handled it. no reads, no refresh, no paging
            self::update($id, ['state' => 'previewed', 'next_attempt_at' => null, 'last_error' => 'recorded before Active; not applied']);
            return;
        }
        if ($target !== 'wc' && Settings::paused($target)) {
            self::update($id, ['state' => 'skipped', 'next_attempt_at' => null, 'last_error' => Alerts::name($target) . ' is paused by you; nothing was changed there']);
            return;
        }
        if (!$ch->ready()) {
            $lost = $target !== 'wc' && Settings::login_lost($target);
            if (Settings::in_charge() && $lost) {
                // connected but the login is missing or unreadable (WordPress security keys changed, say). it retries
                // and is re-queued after reconnecting, never skipped silently
                self::failed($a, ChannelError::AUTH, Alerts::name($target) . "'s login can't be read or is missing; reconnect it in Setup", false);
                return;
            }
            if ($target !== 'wc' && !$lost && Settings::connected_account($target) !== []) {
                // connected and logged in but switched off for this store (Etsy turned off by the service)
                self::switched_off($a);
                return;
            }
            self::update($id, ['state' => 'skipped', 'last_error' => 'not connected']);
            return;
        }
        if (!Settings::in_charge() && self::active_era($a)) {
            // recorded while Active or Review, then switched back to Preview before it applied. Preview never writes,
            // and calling it "previewed" would hide a sale nobody applied, so it's left for a person
            self::leave_for_person($a);
            return;
        }

        $intent = false;        // a plan from an earlier attempt whose write may have landed
        $intent_saved = false;  // this attempt saved a new plan and is about to write
        $written = false;       // this attempt's write call returned, so nothing after it may undo "applied"
        $outcome = null;        // exactly what the write did (Outcome), once it returned
        try {
            $writing = self::may_write($a);
            // an approved Review plan was never sent, so it decides again from a fresh read like a first attempt
            $sent = ($a['approved_at'] ?? null) === null || ($a['planned_at'] ?? null) !== null;
            $intent = $writing && $sent && $a['decision'] !== null && $a['after_qty'] !== null && (string) ($a['remote_id'] ?? '') !== '';
            $remote = $intent ? (string) $a['remote_id'] : self::resolve($a);
            if ($remote === null) {
                if ($target === 'wc' && (int) wc_get_product_id_by_sku($sku) > 0) {
                    // the SKU is in the store but on a product type with no stock of its own (Woo::find_id filed Attention)
                    self::failed($a, ChannelError::PERMANENT, "SKU {$sku} is on a variable (or other non-stock) product in your store, so it can't be ended here. Mark it sold by hand.", false);
                    return;
                }
                $job = $target !== 'wc' ? SkuJobs::waiting_for($target, $sku) : null;
                if ($job !== null) {
                    // an accepted match's SKU fill hasn't landed, so the SKU can't find its listing yet
                    $listing = (string) $job['remote_id'];
                    $where = Alerts::name($target);
                    self::update($id, ['state' => 'skipped', 'last_error' => "{$where} listing {$listing} doesn't have this SKU yet (still being filled in from the match you accepted), so end or lower it there by hand"]);
                    if (Settings::in_charge()) {
                        Attention::add('sku_pending', "sku_pending:{$target}:{$listing}:{$a['event_id']}", sprintf("'%s' (SKU %s) sold, but %s listing %s doesn't have that SKU yet: it's filled in after you accepted the match, and that hasn't landed. So it wasn't changed there. End or lower it on %s by hand.", $a['title'] ?: $sku, $sku, $where, $listing, $where), $sku, $target, ['remote_id' => $listing]);
                    }
                    self::clear_propagate($target, $sku, $id);
                    return;
                }
                self::update($id, ['state' => 'skipped', 'last_error' => self::not_found($target)]);
                self::clear_propagate($target, $sku, $id);
                return;
            }
            $stock = $ch->read($remote, $sku);
            if ($intent && $a['decision'] === 'end' && $stock['state'] !== 'active') {
                // the listing to end is already ended, so the earlier write went through. never chase a second listing
                self::update($id, ['state' => 'applied', 'applied_at' => gmdate('Y-m-d H:i:s'), 'attempts' => (int) $a['attempts'] + 1, 'last_error' => null, 'verified_at' => gmdate('Y-m-d H:i:s')]);
                Log::info(self::sale_line($a, $target, 'found ended on a retry, so the earlier try went through'), $target);
                self::clear_propagate($target, $sku, $id);
                return;
            }
            if ($stock['state'] !== 'active' && $target !== 'wc' && !$intent) {
                // a relist gets a new listing id while the map still points at the ended one, so look again once.
                // not under a saved plan though. that plan describes this listing and it's settled as not for sale
                $again = self::relisted($a, $remote);
                if ($again !== null) {
                    $remote = $again;
                    $stock = $ch->read($remote, $sku);
                    $intent = false; // a different listing, the saved plan doesn't describe it
                }
            }
            if ($stock['state'] !== 'active') {
                self::update($id, ['state' => 'skipped', 'remote_id' => $remote, 'before_qty' => 0, 'after_qty' => 0, 'last_error' => 'already not for sale there (' . $stock['state'] . ')']);
                Log::info(self::sale_line($a, $target, $target === 'wc' ? 'already out of stock, no change' : lcfirst((string) Outcome::words($target, Outcome::ALREADY_ENDED, false)[0])), $target);
                self::double_sale($a);
                self::clear_propagate($target, $sku, $id);
                return;
            }
            if ($intent && $a['decision'] === 'decrement' && $stock['qty'] !== null) {
                // live == planned after proves the write landed only if nothing else changed this listing since the
                // plan, meaning no other applied sync of the SKU there and no sale on that channel itself
                $since = (string) ($a['planned_at'] ?: $a['updated_at']);
                $others = self::touched_since($target, $sku, $id, $remote, $since);
                if ((int) $stock['qty'] === (int) $a['after_qty'] && !$others) {
                    // only a poll of that channel's sales after this read rules out a native sale behind the match, so
                    // run one (one a minute at most). no page, the count shows the write. after a day it settles unconfirmed
                    $read_at = time();
                    if ($read_at - (int) (Settings::get('last_poll', [])[$target] ?? 0) >= 60) {
                        Capture::poll($target);
                    }
                    $fresh = (int) (Settings::get('last_poll_started_ok', [])[$target] ?? 0) >= $read_at;
                    $others = self::touched_since($target, $sku, $id, $remote, $since);
                    if (!$fresh && !$others) {
                        if (time() - self::started($a) >= Engine::GIVE_UP_AFTER) {
                            self::update($id, ['state' => 'applied', 'applied_at' => gmdate('Y-m-d H:i:s'), 'attempts' => (int) $a['attempts'] + 1, 'next_attempt_at' => null, 'last_error' => 'applied, unconfirmed: ' . Alerts::name($target) . "'s own sales couldn't be checked for a day"]);
                            Attention::add('verify', "verify:{$target}:{$remote}", sprintf("%s: '%s' (SKU %s) reads %d, as Sold and Synced set it, but %s's own sales couldn't be checked to confirm no sale there explains it. Check it by hand.", Alerts::name($target), $a['title'] ?: $sku, $sku, (int) $stock['qty'], Alerts::name($target)), $sku, $target);
                            self::clear_propagate($target, $sku, $id);
                        } else {
                            $n = (int) $a['attempts'] + 1;
                            self::update($id, ['state' => 'retry', 'attempts' => $n, 'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + Engine::retry_delay($n)), 'last_error' => '[transient] waiting for a fresh check of ' . Alerts::name($target) . ' sales before confirming the earlier write']);
                        }
                        return;
                    }
                }
                if ((int) $stock['qty'] === (int) $a['after_qty'] && !$others) {
                    self::update($id, ['state' => 'applied', 'applied_at' => gmdate('Y-m-d H:i:s'), 'attempts' => (int) $a['attempts'] + 1, 'last_error' => null, 'verified_at' => gmdate('Y-m-d H:i:s')]);
                    Log::info(self::sale_line($a, $target, sprintf('found at %d on a retry, so the earlier try went through', (int) $a['after_qty'])), $target);
                    self::clear_propagate($target, $sku, $id);
                    return;
                }
                if ($others || ($a['before_qty'] !== null && (int) $stock['qty'] !== (int) $a['before_qty'])) {
                    // something else changed it too. decide again from the live count (never oversells) and ask the
                    // seller to look, since if the earlier write landed as well it's one too low there
                    Attention::add('retry_changed', "retry_changed:{$target}:{$remote}:{$id}", sprintf("%s: while retrying '%s' (SKU %s) the quantity was %d (planned %d -> %d) and something else changed it too. Sold and Synced took the sale off the live count; check it.", Alerts::name($target), $a['title'] ?: $sku, $sku, (int) $stock['qty'], (int) $a['before_qty'], (int) $a['after_qty']), $sku, $target);
                }
            }
            if ($target === 'etsy' && $stock['qty'] !== null) {
                // for a minute or two Etsy can still answer with the count from before a write made here. when it
                // shows exactly the count that write started from, a second sale of the SKU counts from what it left
                $w = self::recent_writes($target, $remote, $id)[strtolower($sku)] ?? null;
                if ($w !== null && $w['before'] === (int) $stock['qty'] && $w['after'] < (int) $stock['qty']) {
                    $stock['qty'] = $w['after'];
                }
            }
            if ($stock['qty'] !== null && (int) $stock['qty'] <= 0) {
                self::double_sale($a); // still listed at 0, like eBay's out-of-stock option keeps it
            }
            $d = Engine::decide($stock['qty'], (int) $a['qty_sold']);
            $fields = ['decision' => $d['decision'], 'remote_id' => $remote, 'before_qty' => $stock['qty'], 'after_qty' => $d['after']];

            if (!$writing) {
                $would = self::would($ch, $remote, $sku, $d['decision']);
                if ($would !== null && Outcome::ready()) {
                    $fields['outcome'] = $would; // what Active would do with the settings as they stand
                }
                if (Settings::in_review() && !self::before_active($a)) {
                    // the plan waits for the seller's OK. once approved it runs again from a fresh read
                    self::update($id, $fields + ['state' => 'waiting', 'next_attempt_at' => null, 'last_error' => null]);
                    Log::info(self::sale_line($a, $target, self::plan_words($d, $stock) . ', waiting for your OK'), $target);
                    Alerts::waiting();
                    return;
                }
                // a sale recorded in Preview (or before the latest switch to Active) is never applied, the old sync
                // handled it. without this a Preview row still retrying at the switch would write twice
                self::update($id, $fields + ['state' => 'previewed', 'last_error' => Settings::in_charge() ? 'recorded before Active; not applied' : null]);
                self::clear_propagate($target, $sku, $id);
                Log::info(self::sale_line($a, $target, 'Preview, would ' . self::plan_words($d, $stock)), $target);
                return;
            }

            // save the plan before writing so a retry after a lost reply can tell whether the write went through
            self::update($id, $fields + ['planned_at' => gmdate('Y-m-d H:i:s')]);
            $intent_saved = true;
            if ($d['decision'] === 'end') {
                $outcome = $ch->end($remote, $sku);
            } elseif ($ch instanceof Woo) {
                // atomic, so a checkout at the same moment isn't lost. if that leaves none it was ended instead
                $outcome = $ch->decrease($remote, $sku, (int) $a['qty_sold']) ?? Outcome::LOWERED;
            } else {
                $ch->set_qty($remote, $sku, $d['after']);
                $outcome = Outcome::LOWERED;
            }
            $written = true;
            $fields['state'] = 'applied';
            $fields['applied_at'] = gmdate('Y-m-d H:i:s');
            $fields['attempts'] = (int) $a['attempts'] + 1;
            $fields['last_error'] = null;

            // re-read to verify. eBay's ReviseInventoryStatus doesn't echo the quantity and store reads are cheap.
            // Etsy is eventually consistent right after a write, so it's re-read a couple of minutes later
            if ($target === 'etsy') {
                Scheduler::verify_later($id);
            } else {
                try {
                    $after = $ch->read($remote, $sku);
                    $outcome = Outcome::settle($outcome, $after);
                    if (self::looks_done($target, $d, $after)) {
                        $fields['verified_at'] = gmdate('Y-m-d H:i:s');
                    } else {
                        self::not_verified($a, $target, $remote, $d, $after);
                    }
                } catch (\Throwable $e) {
                    // the write went through and only the check failed. never retry the write for that
                    $fields['last_error'] = 'applied; the check read failed: ' . mb_substr(Redact::text($e->getMessage()), 0, 200);
                    Attention::add('verify', "verify:{$target}:{$remote}", sprintf("%s: Sold and Synced %s '%s' (SKU %s) but couldn't read it back to confirm. Check it by hand.", Alerts::name($target), $d['decision'] === 'end' ? 'ended' : 'reduced', $a['title'] ?: $sku, $sku), $sku, $target);
                }
            }
            if ($outcome !== null && Outcome::ready()) {
                $fields['outcome'] = $outcome;
            }
            self::update($id, $fields);
            $words = $outcome !== null ? Outcome::words($target, $outcome, false) : null;
            $what = $words !== null ? lcfirst($words[0]) : ($d['decision'] === 'end' ? 'took it off sale' : 'lowered quantity');
            if ($d['decision'] === 'decrement') {
                $what .= sprintf(' from %s to %d', $stock['qty'] ?? '?', $d['after']);
            }
            Log::info(self::sale_line($a, $target, $what) . ($words !== null && $words[1] !== '' ? ' ' . $words[1] : ''), $target);
            self::not_kept($a, $target, $remote, $outcome, $ch);
            self::clear_propagate($target, $sku, $id);
        } catch (ChannelError $e) {
            if ($written) {
                self::landed($id, $a, $e->getMessage(), $outcome);
                return;
            }
            // an earlier plan stays until an attempt settles it (a failed read settles nothing). a new plan stays
            // only when its own write may have landed
            self::failed($a, $e->kind, $e->getMessage(), $intent_saved ? $e->maybe_sent : $intent, $e->retry_at);
        } catch (\Throwable $e) {
            if ($written) {
                self::landed($id, $a, get_class($e) . ': ' . $e->getMessage(), $outcome);
                return;
            }
            self::failed($a, ChannelError::TRANSIENT, get_class($e) . ': ' . $e->getMessage(), $intent_saved || $intent);
        }
    }

    private static function leave_for_person(array $a): void
    {
        $id = (int) $a['id'];
        $target = (string) $a['target'];
        $sku = (string) $a['sku'];
        self::update($id, ['state' => 'gave_up', 'next_attempt_at' => null, 'last_error' => '[mode] recorded while Sold and Synced was switched on, but not made here before you went back to Preview. Make it by hand, or let your other sync cover it']);
        Attention::add('mode_unapplied', "mode_unapplied:{$id}", sprintf("%s: '%s' (SKU %s) sold on %s while Sold and Synced was switched on, but it wasn't changed here before you went back to Preview. Adjust it by hand.", Alerts::name($target), $a['title'] ?: $sku, $sku, Alerts::name((string) ($a['origin'] ?? ''))), $sku, $target);
    }

    // Preview only notes it, the old sync being in charge. in Active a person must end or adjust it there,
    // and since the map isn't refreshed while switched off, even an unmapped SKU is flagged
    private static function switched_off(array $a): void
    {
        $id = (int) $a['id'];
        $target = (string) $a['target'];
        $sku = (string) $a['sku'];
        $n = Alerts::name($target);
        if (!Settings::in_charge() || self::before_active($a)) {
            self::update($id, ['state' => 'skipped', 'last_error' => "{$n} is switched off for this store (Preview: nothing to do)"]);
            return;
        }
        $listed = Links::remote_ids($target, $sku) !== [];
        self::update($id, ['state' => 'gave_up', 'next_attempt_at' => null, 'last_error' => "[permanent] {$n} is switched off for this store, so this sale wasn't synced there"]);
        Attention::add('switched_off', "switched_off:{$id}", sprintf("%s: '%s' (SKU %s) sold on %s, but %s is switched off for this store, so %s End or adjust it there by hand.", $n, $a['title'] ?: $sku, $sku, Alerts::name((string) ($a['origin'] ?? '')), $n, $listed ? 'it is still listed there.' : "it wasn't changed there if it's listed."), $sku, $target);
        Alerts::switched_off($target);
    }

    // a sale's sync is retried for a day, so two sales further apart than that never raced each other
    private const DOUBLE_SALE_WINDOW = Engine::GIVE_UP_AFTER;

    // the target was at 0. a sale there not yet synced back here when this one happened means both buyers
    // got the last one. one item per pair of sales
    private static function double_sale(array $a): void
    {
        global $wpdb;
        if (!Settings::in_charge() || self::before_active($a)) {
            return; // the old sync was in charge, so its timing can't be judged here
        }
        $e = Schema::table('events');
        $t = Schema::table('actions');
        $target = (string) $a['target'];
        $origin = (string) $a['origin'];
        $ev = $wpdb->get_row($wpdb->prepare('SELECT created_at, COALESCE(sold_at, created_at) AS sold FROM %i WHERE id = %d', $e, (int) $a['event_id']), ARRAY_A);
        if (!is_array($ev)) {
            return;
        }
        $sold = (int) strtotime((string) $ev['sold'] . ' UTC');
        $recorded = (int) strtotime((string) $ev['created_at'] . ' UTC');
        if ($sold <= 0 || $recorded <= 0) {
            return;
        }
        // a line's copies for other listings are the same sale, not another one
        $line = Capture::copied_from((string) ($a['line_ref'] ?? '')) ?: (int) $a['event_id'];
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT e.id, e.order_ref, COALESCE(e.sold_at, e.created_at) AS sold, s.state, COALESCE(s.applied_at, s.updated_at) AS settled, s.before_qty, s.qty_sold, s.applied_at FROM %i e LEFT JOIN %i s ON s.event_id = e.id AND s.target = %s WHERE e.origin = %s AND e.sku = %s AND e.id <> %d AND e.line_ref NOT LIKE %s AND e.created_at >= %s AND COALESCE(e.sold_at, e.created_at) BETWEEN %s AND %s ORDER BY e.id DESC LIMIT 20',
            $e,
            $t,
            $origin,
            $target,
            (string) $a['sku'],
            $line,
            'listing:%',
            gmdate('Y-m-d H:i:s', (int) Settings::get('active_since', 0)),
            gmdate('Y-m-d H:i:s', $sold - self::DOUBLE_SALE_WINDOW),
            gmdate('Y-m-d H:i:s', $sold + self::DOUBLE_SALE_WINDOW)
        ), ARRAY_A);
        $other = null;
        foreach ($rows as $r) {
            $synced = in_array((string) $r['state'], ['applied', 'skipped', 'gave_up'], true) && (int) strtotime((string) $r['settled'] . ' UTC') <= $sold;
            if ($synced) {
                continue; // that sale had reached this channel before this one, so this buyer saw the right count
            }
            $covered = (string) $r['state'] === 'applied' && $r['before_qty'] !== null && (int) $r['before_qty'] >= (int) $r['qty_sold']
                && $r['applied_at'] !== null && (int) strtotime((string) $r['applied_at'] . ' UTC') >= $recorded;
            if ($covered) {
                continue; // its sync here came after this sale and still found enough, so both orders were covered
            }
            $at = (int) strtotime((string) $r['sold'] . ' UTC');
            if ($other === null || abs($at - $sold) < abs($other['at'] - $sold)) {
                $other = ['id' => (int) $r['id'], 'ref' => (string) $r['order_ref'], 'at' => $at];
            }
        }
        if ($other === null) {
            return;
        }
        $sku = (string) $a['sku'];
        $mine = ['ch' => $origin, 'ref' => (string) $a['order_ref'], 'at' => $sold];
        $theirs = ['ch' => $target, 'ref' => $other['ref'], 'at' => $other['at']];
        [$first, $second] = $theirs['at'] <= $mine['at'] ? [$theirs, $mine] : [$mine, $theirs];
        $pair = min($line, $other['id']) . ':' . max($line, $other['id']);
        $in_person = array_values(array_filter([$first, $second], static fn(array $s): bool => $s['ch'] === 'wc' && str_starts_with($s['ref'], 'manual-')));
        $online = array_values(array_filter([$first, $second], static fn(array $s): bool => !($s['ch'] === 'wc' && str_starts_with($s['ref'], 'manual-'))));
        // an in-person sale has already left the building, so only the online order can be cancelled
        $advice = count($in_person) === 1 && count($online) === 1
            ? 'cancel ' . self::order_name($online[0]['ch'], $online[0]['ref'])
            : 'cancel one of the orders';
        Attention::add('double_sale', 'double_sale:' . $pair, sprintf("'%s' (SKU %s) sold twice before the sync caught up: %s and %s. There wasn't enough for both, so %s.", $a['title'] ?: $sku, $sku, self::order_name($first['ch'], $first['ref']), self::order_name($second['ch'], $second['ref']), $advice), $sku, $target, [], true);
    }

    private static function order_name(string $channel, string $ref): string
    {
        if ($channel === 'wc') {
            return str_starts_with($ref, 'manual-') ? 'a sale marked sold in person' : "store order #{$ref}";
        }
        return Alerts::name($channel) . " order {$ref}";
    }

    // a read that stopped at its page cap can miss a SKU that is still listed
    private static function not_found(string $target): string
    {
        $capped = get_option('soldandsynced_links_capped', []);
        if ($target !== 'wc' && is_array($capped) && isset($capped[$target])) {
            return "couldn't be checked: your shop has more listings on " . Alerts::name($target) . ' than Sold and Synced can read, so it may still be listed there';
        }
        return 'not listed there';
    }

    // writes made here to one listing in the last 2 minutes, newest per SKU, as [sku => [before, after]], since
    // Etsy may still show the count from before them for a minute or two
    public static function recent_writes(string $target, string $remote, int $except = 0): array
    {
        global $wpdb;
        $t = Schema::table('actions');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT sku, before_qty, after_qty FROM %i WHERE target = %s AND remote_id = %s AND id <> %d AND state = 'applied' AND before_qty IS NOT NULL AND after_qty IS NOT NULL AND applied_at >= %s ORDER BY applied_at DESC, id DESC",
            $t,
            $target,
            $remote,
            $except,
            gmdate('Y-m-d H:i:s', time() - 120)
        ), ARRAY_A);
        $out = [];
        foreach ($rows as $r) {
            $k = strtolower(trim((string) $r['sku']));
            $out[$k] ??= ['before' => (int) $r['before_qty'], 'after' => (int) $r['after_qty']];
        }
        return $out;
    }

    // the 24-hour retry clock starts at the sale, or when a service stop ended if that's later, so sales held
    // through the stop get a full day once it's back
    private static function started(array $a): int
    {
        return max((int) strtotime((string) $a['created_at'] . ' UTC'), (int) get_option(self::STOPPED_AT, 0));
    }

    private const STOPPED_AT = 'soldandsynced_stopped_at';

    // waiting since before the last stop of over a week ended. a retry by hand starts it afresh
    private static function held_through_stop(array $a): bool
    {
        $ended = Settings::long_stop_ended();
        return $ended > 0 && (int) strtotime((string) $a['created_at'] . ' UTC') < $ended;
    }

    private const STOPPED = '[stopped] Sold and Synced was stopped for over a week, so this was left for you to check';

    // every Etsy and eBay change still waiting from before $ended, as [target => sales filed]
    public static function hand_over_held(int $began, int $ended): array
    {
        global $wpdb;
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, e.origin, e.order_ref FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.target <> 'wc' AND a.state IN ('pending','retry') AND a.created_at < %s ORDER BY a.id ASC",
            $t,
            $e,
            gmdate('Y-m-d H:i:s', $ended)
        ), ARRAY_A);
        foreach ($rows as $a) {
            self::stopped_unapplied($a);
        }
        return self::file_stopped($began);
    }

    // the seller fixed stock by hand through the stop, so it's theirs to check. true when given up
    private static function stopped_unapplied(array $a): bool
    {
        global $wpdb;
        $active = Settings::in_charge() ? !self::before_active($a) : self::active_era($a);
        $fields = $active
            ? ['state' => 'gave_up', 'last_error' => self::STOPPED]
            : ['state' => 'previewed', 'last_error' => 'held while Sold and Synced was stopped; not applied'];
        // only from the state it was read in, so a row handed over twice counts once
        $moved = (int) $wpdb->update(Schema::table('actions'), $fields + ['next_attempt_at' => null, 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $a['id'], 'state' => (string) $a['state']]);
        return $moved > 0 && $active;
    }

    // read back from the table, so a hand-over cut short and run again still counts what it moved
    private static function file_stopped(int $began, string $target = '', string $sku = ''): array
    {
        global $wpdb;
        $t = Schema::table('actions');
        $e = Schema::table('events');
        // '' for $target means every channel
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.target, a.sku, a.event_id, e.line_ref FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.state = 'gave_up' AND a.last_error = %s AND a.updated_at >= %s AND (%s = '' OR a.target = %s) ORDER BY a.id ASC",
            $t,
            $e,
            self::STOPPED,
            gmdate('Y-m-d H:i:s', $began),
            $target,
            $target
        ), ARRAY_A);
        $groups = [];
        foreach ($rows as $r) {
            $k = strtolower(trim((string) $r['sku']));
            if ($sku !== '' && $k !== strtolower(trim($sku))) {
                continue;
            }
            $g = $r['target'] . ':' . $k;
            $groups[$g] ??= ['target' => (string) $r['target'], 'sku' => (string) $r['sku'], 'sales' => []];
            // a sale on several listings there is still one sale
            $groups[$g]['sales'][Capture::copied_from((string) $r['line_ref']) ?: (int) $r['event_id']] = true;
        }
        $out = [];
        foreach ($groups as $g => $x) {
            $n = count($x['sales']);
            $msg = sprintf("SKU %s: %d %s during the stop %s applied on %s. Check that listing and lower or end it by hand, or press Retry on %s in Activity.", $x['sku'], $n, $n === 1 ? 'sale' : 'sales', $n === 1 ? "wasn't" : "weren't", Alerts::name($x['target']), $n === 1 ? 'it' : 'each');
            Attention::add('gap', "stopped:{$began}:{$g}", $msg, $x['sku'], $x['target'], [], true);
            Attention::reword("stopped:{$began}:{$g}", $msg); // a change handed over later joins the item, so its count moves
            $out[$x['target']] = array_merge($out[$x['target']] ?? [], array_keys($x['sales']));
        }
        return $out;
    }

    // what Active would do there. never fails the preview, a channel that can't tell or a failed read leaves the
    // generic label
    private static function would(Channel $ch, string $remote, string $sku, string $decision): ?string
    {
        if ($decision !== 'end') {
            return Outcome::LOWERED;
        }
        if (!$ch instanceof EndPreview) {
            return null;
        }
        try {
            return $ch->would_end($remote, $sku);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // Setup says keep sold-out eBay listings at 0 but this one was ended. while eBay's out-of-stock option is off
    // it's a single Attention item so it isn't repeated for every sale
    private static function not_kept(array $a, string $target, string $remote, ?string $outcome, Channel $ch): void
    {
        $sku = (string) $a['sku'];
        $item = sprintf("'%s' (SKU %s)", $a['title'] ?: $sku, $sku);
        if ($outcome === Outcome::ENDED_OOS_OFF) {
            Attention::add('not_kept', 'not_kept:' . $target, sprintf("%s: %s was ended, not kept at 0 as Setup says, because eBay's out-of-stock option is off in your eBay account. Turn on \"Listings stay active when you're out of stock\" in eBay's Selling preferences, or choose \"End the listing\" in Setup. Until then, sold-out eBay listings are ended.", Alerts::name($target), $item), $sku, $target);
        } elseif ($outcome === Outcome::ENDED_NOT_KEPT) {
            $said = $ch instanceof Ebay && $ch->refused !== '' ? ' eBay said: ' . $ch->refused : " eBay keeps only Good 'Til Cancelled fixed-price listings at 0, and this one isn't.";
            Attention::add('not_kept', "not_kept:{$target}:{$remote}", sprintf('%s: %s was ended, not kept at 0 as Setup says.%s', Alerts::name($target), $item, $said), $sku, $target);
        }
    }

    // Activity reads "SKU X sold in the store. eBay: ended the listing.", what sold where and then what was done
    // "end it" or "lower it from 3 to 2", for a plan nothing has done yet
    private static function plan_words(array $d, array $stock): string
    {
        return $d['decision'] === 'end' ? 'end it' : sprintf('lower it from %s to %d', $stock['qty'] ?? '?', $d['after']);
    }

    private static function sale_line(array $a, string $target, string $what): string
    {
        $origin = (string) $a['origin'];
        $where = $origin === 'wc' ? 'in the store' : 'on ' . Alerts::name($origin);
        return sprintf('SKU %s sold %s. %s: %s.', $a['sku'], $where, Alerts::name($target), rtrim($what, '.'));
    }

    // the write landed and a later step failed. it counts as applied (unverified) and is never retried
    private static function landed(int $id, array $a, string $message, ?string $outcome = null): void
    {
        $fields = ['state' => 'applied', 'applied_at' => gmdate('Y-m-d H:i:s'), 'attempts' => (int) $a['attempts'] + 1, 'next_attempt_at' => null, 'last_error' => 'applied; a later step failed: ' . mb_substr(Redact::text($message), 0, 200)];
        if ($outcome !== null && Outcome::ready()) {
            $fields['outcome'] = $outcome;
        }
        self::update($id, $fields);
        Log::warn(self::sale_line($a, (string) $a['target'], 'the change went through, then: ' . $message), (string) $a['target']);
        self::clear_propagate((string) $a['target'], (string) $a['sku'], $id);
    }

    // recorded after the latest switch to Active and before any switch back to Preview
    private static function active_era(array $a): bool
    {
        $as = (int) Settings::get('active_since', 0);
        if ($as <= 0) {
            return false;
        }
        $ps = (int) Settings::get('preview_since', 0);
        $c = (int) strtotime((string) $a['created_at'] . ' UTC');
        return $c >= $as && ($ps <= $as || $c < $ps);
    }

    // the "still listed" alert stays while any other sale of the SKU is still stuck on that channel
    private static function clear_propagate(string $target, string $sku, int $id): void
    {
        global $wpdb;
        $t = Schema::table('actions');
        $stuck = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE target = %s AND sku = %s AND id <> %d AND (state = 'retry' OR (state = 'gave_up' AND updated_at >= %s))",
            $t,
            $target,
            $sku,
            $id,
            gmdate('Y-m-d H:i:s', time() - 7 * 86400)
        ));
        if ($stuck === 0) {
            Alerts::clear('propagate:' . $target . ':' . $sku);
        }
    }

    // another sync of this SKU applied to that listing, or a sale on that channel itself (by its sale time).
    // either makes live == planned after prove nothing
    private static function touched_since(string $target, string $sku, int $id, string $remote, string $since): bool
    {
        global $wpdb;
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $synced = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE target = %s AND sku = %s AND remote_id = %s AND id <> %d AND state = 'applied' AND COALESCE(applied_at, updated_at) >= %s",
            $t,
            $target,
            $sku,
            $remote,
            $id,
            $since
        ));
        if ($synced > 0) {
            return true;
        }
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE origin = %s AND sku = %s AND (created_at >= %s OR sold_at >= %s)',
            $e,
            $target,
            $sku,
            $since,
            $since
        )) > 0;
    }

    private static function looks_done(string $target, array $d, array $after): bool
    {
        if ($d['decision'] === 'end' && $target === 'wc') {
            // at 0 on backorder it can still be bought, so only the saved stock status counts
            $status = (string) ($after['stock_status'] ?? ($after['state'] === 'active' ? 'instock' : 'outofstock'));
            return !in_array($status, ['instock', 'onbackorder'], true);
        }
        if ($d['decision'] === 'end') {
            return $after['state'] !== 'active' || (int) $after['qty'] === 0;
        }
        if ($after['qty'] === null) {
            return false;
        }
        return (int) $after['qty'] <= (int) $d['after']; // lower than planned means another sale since, not a failure
    }

    // the item may still be for sale there, so an Attention item and (in Active) an urgent page
    private static function not_verified(array $a, string $target, string $remote, array $d, array $after): void
    {
        $sku = (string) $a['sku'];
        $what = $d['decision'] === 'end' ? 'ended' : 'set the quantity of';
        $msg = sprintf("%s: after the sync %s '%s' (SKU %s), it reads back as %s / qty %s. Check it by hand.", Alerts::name($target), $what, $a['title'] ?: $sku, $sku, $after['state'], $after['qty'] ?? '?');
        Attention::add('verify', "verify:{$target}:{$remote}", $msg, $sku, $target);
        Alerts::verify($target, $remote, $msg);
    }

    // runs a minute after an Etsy write since Etsy is eventually consistent right after one
    public static function verify_later(int $id): void
    {
        $a = self::load($id);
        if (!$a || $a['state'] !== 'applied' || !empty($a['verified_at']) || $a['remote_id'] === null || $a['decision'] === null) {
            return;
        }
        $ch = Registry::get((string) $a['target']);
        if (!$ch->ready()) {
            return;
        }
        $d = ['decision' => (string) $a['decision'], 'after' => (int) $a['after_qty']];
        try {
            $after = $ch->read((string) $a['remote_id'], (string) $a['sku']);
        } catch (\Throwable $e) {
            Log::warn(sprintf('%s check read for SKU %s failed: %s', Alerts::name((string) $a['target']), $a['sku'], $e->getMessage()), (string) $a['target']);
            return; // not a sign the write failed, the next sale re-reads it anyway
        }
        if (self::looks_done((string) $a['target'], $d, $after)) {
            self::update($id, ['verified_at' => gmdate('Y-m-d H:i:s')]);
            return;
        }
        self::not_verified($a, (string) $a['target'], (string) $a['remote_id'], $d, $after);
    }

    // the mapped listing reads as not for sale, so refresh the map once (at most every 2 minutes per channel)
    // to find another live listing for the SKU
    private static function relisted(array $a, string $remote): ?string
    {
        $target = (string) $a['target'];
        Links::mark_gone($target, $remote); // it just read as not for sale
        if ($target === (string) ($a['origin'] ?? '')) {
            return null; // a twin on the sale's own channel: the live listing of this SKU there is the one that sold
        }
        try {
            $ids = Links::lookup(Registry::get($target), (string) $a['sku'], $remote);
        } catch (\Throwable $e) {
            return null; // can't look, so skip it as not for sale and a later retry finds it
        }
        // the sale's other listings there have actions of their own, so taking one would change it twice
        return array_values(array_diff($ids, self::taken($a)))[0] ?? null;
    }

    // the service's refusals of a marketplace call, which a reconnect clears (the shop not routed to this store)
    private const SERVICE_REFUSED = 'Sold and Synced service: ';

    // login give-ups and the service's refusals, since a reconnect fixes both. one the seller marked handled stays put
    public static function requeue_given_up(string $target): int
    {
        global $wpdb;
        if (!Settings::in_charge()) {
            return 0;
        }
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $active = (int) Settings::get('active_since', 0);
        $cut = time() - 7 * 86400;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, e.origin FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.target = %s AND a.state = 'gave_up' AND a.created_at >= %s AND (a.last_error LIKE %s OR a.last_error LIKE %s)",
            $t,
            $e,
            $target,
            gmdate('Y-m-d H:i:s', $active),
            '[auth]%',
            '[permanent] ' . self::SERVICE_REFUSED . '%'
        ), ARRAY_A);
        $n = 0;
        foreach ($rows as $a) {
            $key = 'auth_gave_up:' . (int) $a['id'];
            if (Attention::handled($key)) {
                continue;
            }
            if ((int) strtotime((string) $a['created_at'] . ' UTC') < $cut) {
                $why = (string) preg_replace('/^\[\w+\] /', '', (string) $a['last_error']);
                self::auth_gave_up($a, $why, !str_starts_with($why, self::SERVICE_REFUSED));
                continue;
            }
            $now = gmdate('Y-m-d H:i:s');
            $n += (int) $wpdb->update($t, ['state' => 'retry', 'next_attempt_at' => null, 'created_at' => $now, 'updated_at' => $now], ['id' => (int) $a['id'], 'state' => 'gave_up']);
            Attention::resolve_key($key);
        }
        return $n;
    }

    // the store live by SKU, marketplaces from the link map with an on-the-spot lookup for a SKU added since.
    // a SKU on several listings there keeps one here and queues an action for each of the others
    private static function resolve(array &$a): ?string
    {
        $target = (string) $a['target'];
        $sku = (string) $a['sku'];
        if ($target === 'wc') {
            return Woo::find_id($sku);
        }
        $mine = Capture::listing_of((string) ($a['line_ref'] ?? ''));
        if ($mine !== null) {
            return $mine;
        }
        $ids = Links::remote_ids($target, $sku);
        if (!$ids) {
            $ids = Links::lookup(Registry::get($target), $sku);
        }
        $taken = self::taken($a);
        $free = array_values(array_diff($ids, $taken));
        $was = (string) ($a['remote_id'] ?? '');
        if (!$free) {
            return $taken !== [] && $was !== '' ? $was : null; // its own listing left the map, the read decides
        }
        // the listing an earlier try picked stays this action's, so a reordered map can't swap it for another's
        $pick = in_array($was, $free, true) ? $was : $free[0];
        $rest = array_values(array_diff($free, [$pick]));
        if (!$rest || ($taken === [] && self::told_by_hand($a))) {
            return $pick;
        }
        foreach ($rest as $other) {
            Capture::queue_listing($a, $other, self::titled((string) $a['title'], $other));
        }
        $a['title'] = self::titled((string) $a['title'], $pick);
        self::update((int) $a['id'], ['remote_id' => $pick, 'title' => $a['title']]);
        Scheduler::run_now();
        return $pick;
    }

    // the listings the sale line's other actions on that channel are for, as queued and as last written
    private static function taken(array $a): array
    {
        global $wpdb;
        $line = Capture::copied_from((string) ($a['line_ref'] ?? '')) ?: (int) $a['event_id'];
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT a.event_id, a.remote_id, e.line_ref FROM %i a JOIN %i e ON e.id = a.event_id WHERE e.origin = %s AND e.order_ref = %s AND a.target = %s AND a.id <> %d',
            $t,
            $e,
            (string) ($a['origin'] ?? ''),
            (string) ($a['order_ref'] ?? ''),
            (string) $a['target'],
            (int) $a['id']
        ), ARRAY_A);
        $out = [];
        foreach ($rows as $r) {
            $ref = (string) $r['line_ref'];
            if ((int) $r['event_id'] !== $line && Capture::copied_from($ref) !== $line) {
                continue; // another line of the order
            }
            array_push($out, (string) Capture::listing_of($ref), (string) ($r['remote_id'] ?? ''));
        }
        return array_values(array_unique(array_filter($out, 'strlen')));
    }

    // an earlier try told the seller to change the other listings by hand, so they may be changed already
    private static function told_by_hand(array $a): bool
    {
        global $wpdb;
        $t = Schema::table('attention');
        $key = mb_substr("duplicate:{$a['target']}:{$a['sku']}:{$a['event_id']}", 0, 191);
        return (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE dedupe_key = %s LIMIT 1', $t, $key));
    }

    // one sale on two listings of a channel has two Activity rows, so each says which listing it changed
    private static function titled(string $title, string $remote): string
    {
        return mb_substr(ltrim((string) preg_replace('/ \(listing [^()]*\)$/', '', $title) . " (listing {$remote})"), 0, 500);
    }

    // $maybe_sent keeps the saved plan for the retry to check, else it's dropped and the retry decides fresh.
    // $retry_at: nothing can work before then (eBay's 518), so it waits quietly, never past its day
    private static function failed(array $a, string $kind, string $message, bool $maybe_sent = false, int $retry_at = 0): void
    {
        $id = (int) $a['id'];
        $attempts = (int) $a['attempts'] + 1;
        if ((string) $a['target'] !== 'wc' && Settings::service_stopped()) {
            update_option(self::STOPPED_AT, time(), false); // this try was refused by the service, so it's held
        }
        $age = time() - self::started($a);
        $give_up = $kind === ChannelError::PERMANENT || $age >= Engine::GIVE_UP_AFTER;
        $delay = $kind === ChannelError::AUTH ? 900 : Engine::retry_delay($attempts);
        $held = !$give_up && $retry_at > time();
        if ($held) {
            $delay = max(60, min($retry_at, self::started($a) + Engine::GIVE_UP_AFTER) - time());
        }
        $fields = [
            'state' => $give_up ? 'gave_up' : 'retry',
            'attempts' => $attempts,
            'next_attempt_at' => $give_up ? null : gmdate('Y-m-d H:i:s', time() + $delay),
            'last_error' => mb_substr('[' . $kind . '] ' . Redact::text($message), 0, 1000), // requeue_given_up reads the kind prefix
        ];
        if (!$maybe_sent) {
            $fields += ['decision' => null, 'before_qty' => null, 'after_qty' => null, 'planned_at' => null];
        }
        self::update($id, $fields);
        Log::error(sprintf('ERR %s -> %s sku=%s attempt %d: %s', Alerts::name((string) $a['origin']), Alerts::name((string) $a['target']), $a['sku'], $attempts, $message), (string) $a['target']);
        if ($kind === ChannelError::AUTH) {
            if ($give_up && Settings::in_charge()) {
                self::auth_gave_up($a, $message);
            }
            return; // the login alert covers the channel, so no page per item
        }
        if ($held) {
            return;
        }
        if ($give_up && Settings::in_charge() && $kind === ChannelError::PERMANENT && str_starts_with($message, self::SERVICE_REFUSED)) {
            self::auth_gave_up($a, $message, false); // a reconnect retries it, so the seller can say if it was done by hand first
        }
        if ($give_up || Engine::should_page($kind, $attempts)) { // a give-up always pages
            Alerts::propagate(array_merge($a, ['decision' => $a['decision'] ?: 'end']), (string) $a['origin'], $message);
        }
    }

    // a reconnect retries it unless the seller marks it handled first. $login: a rejected login, retried for a day
    private static function auth_gave_up(array $a, string $message, bool $login = true): void
    {
        $target = (string) $a['target'];
        $sku = (string) $a['sku'];
        $n = Alerts::name($target);
        $sold = sprintf("%s: '%s' (SKU %s) sold on %s, but", $n, $a['title'] ?: $sku, $sku, Alerts::name((string) ($a['origin'] ?? '')));
        $why = $login
            ? sprintf("for a day it couldn't be changed on %s (%s), so it may still be listed there. Once that's fixed in Setup it's retried.", $n, rtrim($message, '.'))
            : sprintf("the change on %s was turned down (%s), so it may still be listed there. Once %s is reconnected in Setup it's retried.", $n, rtrim(substr($message, strlen(self::SERVICE_REFUSED)), '.'), $n);
        Attention::add('auth_gave_up', 'auth_gave_up:' . (int) $a['id'], "{$sold} {$why} If you end or adjust it there by hand first, mark this handled.", $sku, $target, [], true);
    }

    // recorded before the latest switch out of Preview (Preview-era), so it must never write
    public static function before_active(array $a): bool
    {
        $since = (int) Settings::get('active_since', 0);
        return $since > 0 && (int) strtotime((string) $a['created_at'] . ' UTC') < $since;
    }

    // Active writes on its own. Review writes only what the seller approved, and never a Preview-era row
    private static function may_write(array $a): bool
    {
        if (self::before_active($a)) {
            return false;
        }
        return Settings::is_active() || (Settings::in_review() && ($a['approved_at'] ?? null) !== null);
    }

    // the seller's OK on a waiting change, which then runs from a fresh read
    public static function approve(int $id): bool
    {
        global $wpdb;
        $a = self::load($id);
        if (!$a || (string) $a['state'] !== 'waiting' || !Settings::in_charge() || self::before_active($a)) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $n = (int) $wpdb->update(Schema::table('actions'), ['state' => 'pending', 'approved_at' => $now, 'next_attempt_at' => null, 'updated_at' => $now], ['id' => $id, 'state' => 'waiting']);
        if ($n > 0) {
            Scheduler::run_now();
        }
        return $n > 0;
    }

    // every waiting change, or every one for a SKU. how many were approved
    public static function approve_all(?string $sku = null): int
    {
        global $wpdb;
        $t = Schema::table('actions');
        $ids = $sku === null
            ? (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE state = 'waiting' ORDER BY id", $t))
            : (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE state = 'waiting' AND sku = %s ORDER BY id", $t, $sku));
        $n = 0;
        foreach ($ids as $id) {
            if (self::approve((int) $id)) {
                $n++;
            }
        }
        return $n;
    }

    public static function approve_ids(array $ids): int
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id > 0 && self::approve($id)) {
                $n++;
            }
        }
        return $n;
    }

    // lower-case SKU => how many changes wait for it, across every channel
    public static function waiting_per_sku(): array
    {
        global $wpdb;
        $out = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT sku, COUNT(*) AS n FROM %i WHERE state = 'waiting' GROUP BY sku", Schema::table('actions')), ARRAY_A) as $r) {
            $k = strtolower((string) $r['sku']);
            $out[$k] = ($out[$k] ?? 0) + (int) $r['n'];
        }
        return $out;
    }

    // every change one sale made that still waits
    public static function approve_sale(int $event_id): int
    {
        global $wpdb;
        $t = Schema::table('actions');
        $n = 0;
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE event_id = %d AND state = 'waiting' ORDER BY id", $t, $event_id)) as $id) {
            if (self::approve((int) $id)) {
                $n++;
            }
        }
        return $n;
    }

    private const OK_PUSHED = 'soldandsynced_ok_pushed';

    // one push per waiting sale once all its changes are worked out, with an Open button
    public static function push_waiting(int $limit = 10): void
    {
        global $wpdb;
        if (!Settings::in_review() || (string) Settings::get('push_url', '') === '') {
            return;
        }
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $pushed = array_filter((array) get_option(self::OK_PUSHED, []), static fn($at): bool => (int) $at > time() - 2 * 86400);
        $events = (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT event_id FROM %i w WHERE w.state = 'waiting' AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.event_id = w.event_id AND o.state IN ('pending','retry') AND o.approved_at IS NULL) ORDER BY event_id LIMIT %d", $t, $t, $limit + count($pushed)));
        $sent = 0;
        foreach ($events as $event_id) {
            $event_id = (int) $event_id;
            if (isset($pushed[$event_id]) || $sent >= $limit) {
                continue;
            }
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT a.*, e.origin, e.order_ref FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.event_id = %d AND a.state = 'waiting' ORDER BY a.id", $t, $e, $event_id), ARRAY_A);
            if (!$rows) {
                continue;
            }
            $lines = array_map(static fn(array $r): string => Alerts::name((string) $r['target']) . ': ' . ($r['decision'] === 'end' ? 'end it' : sprintf('lower it from %s to %s', $r['before_qty'] ?? '?', $r['after_qty'] ?? '?')), $rows);
            $r = $rows[0];
            Alerts::review_push($event_id, Alerts::name((string) $r['origin']), (string) $r['order_ref'], (string) ($r['title'] ?: $r['sku']), (string) $r['sku'], $lines);
            $pushed[$event_id] = time();
            $sent++;
        }
        update_option(self::OK_PUSHED, $pushed, false);
    }

    // declined, so it never runs. the listing stays as it is there
    public static function skip(int $id): bool
    {
        global $wpdb;
        $a = self::load($id);
        if (!$a || (string) $a['state'] !== 'waiting') {
            return false;
        }
        return (int) $wpdb->update(Schema::table('actions'), ['state' => 'skipped', 'next_attempt_at' => null, 'last_error' => 'declined by you in Review; nothing was changed there', 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => $id, 'state' => 'waiting']) > 0;
    }

    // "1 change", "4 changes"
    public static function changes(int $n): string
    {
        /* translators: %s: how many changes */
        return sprintf(_n('%s change', '%s changes', $n, 'soldandsynced'), number_format_i18n($n));
    }

    public static function waiting_count(?int $older_than = null): int
    {
        global $wpdb;
        $t = Schema::table('actions');
        if ($older_than === null) {
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE state = 'waiting'", $t));
        }
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE state = 'waiting' AND updated_at < %s", $t, gmdate('Y-m-d H:i:s', $older_than)));
    }

    // Review to Preview: what still waits is left for a person, like an Active-era row
    public static function close_waiting(): int
    {
        global $wpdb;
        $t = Schema::table('actions');
        $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT a.*, e.origin FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.state = 'waiting'", $t, Schema::table('events')), ARRAY_A);
        foreach ($rows as $a) {
            self::leave_for_person($a);
        }
        return count($rows);
    }

    // manual retry from the Activity screen. a Preview-era action is refused, re-running it in Active would apply a
    // sale the old sync handled
    public static function retry(int $id): bool
    {
        $a = self::load($id);
        if (!$a || !in_array((string) $a['state'], ['gave_up', 'retry'], true) || self::before_active($a)) {
            return false;
        }
        $fields = ['state' => 'retry', 'next_attempt_at' => null, 'created_at' => gmdate('Y-m-d H:i:s')];
        if ((string) $a['last_error'] === self::IN_PROGRESS) {
            $fields['last_error'] = '[transient] retried by hand'; // the seller's retry runs, it isn't counted as a crash
        }
        self::update($id, $fields);
        Scheduler::run_now();
        return true;
    }

    // on the switch to Active, everything still waiting or retrying was recorded in Preview and the old sync handled
    // those sales, so they close as previewed and none of them writes
    public static function close_preview_queue(): int
    {
        global $wpdb;
        $t = Schema::table('actions');
        $closed = 0;
        $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT a.*, e.origin FROM %i a JOIN %i e ON e.id = a.event_id WHERE a.state IN ('pending','retry')", $t, Schema::table('events')), ARRAY_A);
        foreach ($rows as $a) {
            if (self::active_era($a)) {
                // recorded during an earlier Active spell and never applied. not the old sync's, so not "previewed"
                self::leave_for_person($a);
                continue;
            }
            $closed += (int) $wpdb->update($t, ['state' => 'previewed', 'next_attempt_at' => null, 'last_error' => 'recorded in Preview; not applied', 'updated_at' => gmdate('Y-m-d H:i:s')], ['id' => (int) $a['id']]);
        }
        return $closed;
    }

    public static function counts(): array
    {
        global $wpdb;
        $t = Schema::table('actions');
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT state, COUNT(*) AS n FROM %i GROUP BY state', $t), ARRAY_A);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['state']] = (int) $r['n'];
        }
        return $out;
    }

    // newest first, '' skips a filter. $q is part of a SKU, order number or title, $channel the sales
    // or changes made on it, $state that state only
    public static function recent(int $limit = 100, int $offset = 0, string $q = '', string $channel = '', string $state = ''): array
    {
        global $wpdb;
        $t = Schema::table('actions');
        $e = Schema::table('events');
        $like = $q === '' ? '' : '%' . $wpdb->esc_like($q) . '%';
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, e.origin, e.order_ref, e.source FROM %i a JOIN %i e ON e.id = a.event_id
             WHERE (%s = '' OR a.sku LIKE %s OR e.order_ref LIKE %s OR a.title LIKE %s)
             AND (%s = '' OR e.origin = %s OR a.target = %s)
             AND (%s = '' OR a.state = %s)
             ORDER BY a.id DESC LIMIT %d OFFSET %d",
            $t,
            $e,
            $like,
            $like,
            $like,
            $like,
            $channel,
            $channel,
            $channel,
            $state,
            $state,
            $limit,
            $offset
        ), ARRAY_A);
    }
}
