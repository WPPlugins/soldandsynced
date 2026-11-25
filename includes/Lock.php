<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// two refreshes at once burn Etsy's rotating grant, and two sales on one SKU can't share a stale read. named
// locks when the server has them, else an INSERT IGNORE options row with expiry and owner (add_option isn't atomic)
final class Lock
{
    // option name and value held through the fallback in this request
    private static array $option_locks = [];

    private static ?bool $named_available = null;

    // named locks are server-wide, so the name is bound to this database and site, unguessable by a neighbour
    private static function name(string $key): string
    {
        global $wpdb;
        $scope = (defined('DB_NAME') ? (string) DB_NAME : '') . '|' . $wpdb->prefix . '|' . $key;
        $salt = function_exists('wp_salt') ? wp_salt('nonce') : '';
        return 'sns_' . substr(hash_hmac('sha256', $scope, 'soldandsynced/lock|' . $salt), 0, 40);
    }

    private static function named_locks_available(): bool
    {
        global $wpdb;
        if (self::$named_available === null) {
            // an old server drops a named lock on taking another. the MariaDB lock test loads Lock alone
            if (class_exists(Plugin::class) && Plugin::old_database() !== null) {
                return self::$named_available = false;
            }
            $suppress = method_exists($wpdb, 'suppress_errors') ? $wpdb->suppress_errors(true) : null;
            $v = $wpdb->get_var("SELECT IS_FREE_LOCK('sns_probe')");
            if ($suppress !== null) {
                $wpdb->suppress_errors($suppress);
            }
            self::$named_available = $v !== null;
        }
        return self::$named_available;
    }

    public static function acquire(string $key, int $timeout = 10): bool
    {
        global $wpdb;
        $name = self::name($key);
        if (self::named_locks_available()) {
            return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $timeout)) === 1;
        }
        $option = '_soldandsynced_lock_' . $name;
        $token = bin2hex(random_bytes(8));
        $deadline = microtime(true) + max(0, $timeout);
        for ($spins = 0; $spins < 200; $spins++) {
            $value = (time() + 300) . ':' . $token; // a crashed holder's lock frees itself after 5 minutes
            $added = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, $option, $value));
            if ($added === false) {
                return false; // database error, don't spin on it
            }
            if ((int) $added === 1) {
                self::$option_locks[$key] = [$option, $value];
                return true;
            }
            $held = (string) $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option));
            if ($held !== '' && (int) explode(':', $held)[0] < time()) {
                // crashed holder. delete exactly its row, never one a new holder just wrote
                $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $option, $held));
                continue;
            }
            if ($held === '' || microtime(true) >= $deadline) {
                if ($held === '') {
                    continue; // released between the insert and the read, so try again at once
                }
                return false;
            }
            usleep(250000);
        }
        return false;
    }

    public static function release(string $key): void
    {
        global $wpdb;
        if (isset(self::$option_locks[$key])) {
            [$option, $value] = self::$option_locks[$key];
            unset(self::$option_locks[$key]);
            // only this holder's row. if it overran the expiry and another took over, that lock stays
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $option, $value));
            return;
        }
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::name($key)));
    }

    // null without running $fn when the lock can't be taken
    public static function with(string $key, callable $fn, int $timeout = 10): mixed
    {
        if (!self::acquire($key, $timeout)) {
            return null;
        }
        try {
            return $fn();
        } finally {
            self::release($key);
        }
    }
}
