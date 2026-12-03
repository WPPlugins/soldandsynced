<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

use SoldAndSynced\Alerts;
use SoldAndSynced\Attention;
use SoldAndSynced\Lock;
use SoldAndSynced\Log;
use SoldAndSynced\Schema;

defined('ABSPATH') || exit;

// a marketplace order cancelled or refunded after it synced leaves its changes elsewhere, so each gets an
// Attention item. store orders are handled in Capture
final class Reversals
{
    // $how: 'cancelled' or 'fully refunded', as the seller reads it
    public static function check(string $origin, string $order_ref, string $how): void
    {
        global $wpdb;
        if ($order_ref === '') {
            return;
        }
        $at = Schema::table('actions');
        $et = Schema::table('events');
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT a.event_id, a.target, a.sku, a.title, a.decision, a.remote_id, a.state FROM %i a JOIN %i e ON e.id = a.event_id WHERE e.origin = %s AND e.order_ref = %s AND a.state IN ('applied', 'pending', 'retry', 'waiting')",
            $at,
            $et,
            $origin,
            $order_ref
        ), ARRAY_A);
        if (!$rows) {
            return;
        }
        $n = Alerts::name($origin);
        if ($how === 'cancelled') {
            foreach ($rows as $r) {
                if (!in_array((string) $r['state'], ['pending', 'retry', 'waiting'], true)) {
                    continue;
                }
                // under the SKU lock, as a Runner on that SKU may be about to act on it
                $closed = Lock::with('sku:' . strtolower(trim((string) $r['sku'])), static fn() => $wpdb->query($wpdb->prepare(
                    "UPDATE %i SET state = 'skipped', next_attempt_at = NULL, last_error = %s, updated_at = %s WHERE event_id = %d AND target = %s AND state IN ('pending', 'retry', 'waiting')",
                    $at,
                    'the order was cancelled before it synced',
                    gmdate('Y-m-d H:i:s'),
                    (int) $r['event_id'],
                    (string) $r['target']
                )), 15);
                if ($closed === null) {
                    Log::warn("{$n} order {$order_ref} was cancelled, but SKU {$r['sku']} was busy, so a change still waiting for it may run", $origin);
                }
            }
        }
        $per = [];
        foreach ($rows as $r) {
            if ((string) $r['state'] === 'applied') {
                $per[$r['target'] . ':' . $r['sku']] = ($per[$r['target'] . ':' . $r['sku']] ?? 0) + 1;
            }
        }
        $filed = 0;
        foreach ($rows as $r) {
            if ((string) $r['state'] !== 'applied') {
                continue;
            }
            $target = (string) $r['target'];
            $where = $target === 'wc' ? 'in your store' : 'on ' . Alerts::name($target);
            $what = $r['decision'] === 'end' ? ($target === 'wc' ? "is still out of stock {$where}" : "is still ended {$where}") : "still has the reduced quantity {$where}";
            $title = $r['title'] ?: $r['sku'];
            // a sale that changed two listings with the same SKU needs both named
            $listing = $per[$target . ':' . $r['sku']] > 1 ? ':' . $r['remote_id'] : '';
            $new = Attention::add(
                'reversal',
                "reversal:{$origin}:{$order_ref}:{$target}:{$r['sku']}{$listing}",
                sprintf("%s order %s was %s, but '%s' (SKU %s) %s. If the item is back with you, restock or relist it there by hand.", $n, $order_ref, $how, $title, $r['sku'], $what),
                (string) $r['sku'],
                $target,
                ['remote_id' => $r['remote_id']],
                true
            );
            if ($new) {
                $filed++;
            }
        }
        // the look-back reads the same order on every poll for two days: only the poll that filed something says so
        if ($filed > 0) {
            Log::info(sprintf('%s order %s was %s after it synced: %d change(s) elsewhere to look at (see Attention)', $n, $order_ref, $how, $filed), $origin);
        }
    }
}
