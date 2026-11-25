<?php
// unregister from the service, then drop the plugin's tables and options on every site. listings are left alone
declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/soldandsynced.php';

$soldandsynced_cleanup = static function (): void {
    try {
        // a staging copy or clone must never unregister the live store it came from
        if (\SoldAndSynced\Settings::site_id() !== '' && !\SoldAndSynced\Plugin::is_copy()) {
            \SoldAndSynced\Bridge::unregister();
        }
    } catch (\Throwable $e) {
        // uninstall must finish even when the service is unreachable
    }
    \SoldAndSynced\Scheduler::unschedule_all();
    \SoldAndSynced\Schema::drop_all();
    \SoldAndSynced\Settings::delete_all();
    delete_option('soldandsynced_pending_secret');
    delete_option('soldandsynced_links_capped');
    delete_option('soldandsynced_waiting_mailed');
    delete_option('soldandsynced_ok_links');
    delete_option('soldandsynced_ok_pushed');
    delete_option('soldandsynced_alert_dismissed');
    delete_transient('soldandsynced_update_info');
    delete_post_meta_by_key('_soldandsynced_drafted');
    global $wpdb;
    // leftover lock rows (hosts without MySQL named locks) and short-lived transients
    foreach (['_soldandsynced_lock_', '_transient_soldandsynced_', '_transient_timeout_soldandsynced_'] as $prefix) {
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like($prefix) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $soldandsynced_blog) {
        switch_to_blog((int) $soldandsynced_blog);
        $soldandsynced_cleanup();
        restore_current_blog();
    }
} else {
    $soldandsynced_cleanup();
}
