<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// tokens and the site secret are encrypted with a key from the WordPress salts, so a copied database alone is
// useless. changed salts or tampered data decrypt to null (Reconnect). the HMAC helpers must match the Bridge byte for byte
final class Crypto
{
    private const PREFIX = 'v1:';

    // set by tests only, production derives the key from the salts
    public static ?string $key_override = null;

    // the last decrypt() needed an older key
    private static bool $stale = false;

    private static function key(): string
    {
        return self::keys()[0];
    }

    // the current key first. wp_salt() is filterable and some security plugins rotate it, so the wp-config constants
    // come first and the filtered salt only reads what older versions saved
    private static function keys(): array
    {
        if (self::$key_override !== null) {
            return [hash('sha256', self::$key_override, true)];
        }
        $keys = [];
        if (self::keys_in_config()) {
            // the same bytes an unfiltered wp_salt() gives, so what stores saved before reads as it is
            $keys[] = hash('sha256', constant('AUTH_KEY') . constant('AUTH_SALT') . constant('SECURE_AUTH_KEY') . constant('SECURE_AUTH_SALT') . '|soldandsynced|v1', true);
        }
        if (function_exists('wp_salt')) {
            $keys[] = hash('sha256', wp_salt('auth') . wp_salt('secure_auth') . '|soldandsynced|v1', true);
        }
        if ($keys === []) {
            throw new \RuntimeException('WordPress salts are not loaded yet'); // never fall back to a fixed key
        }
        return array_values(array_unique($keys));
    }

    // the salts must be real constants in wp-config.php, not stored in the database and not placeholders
    public static function keys_in_config(): bool
    {
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT'] as $c) {
            if (!defined($c) || (string) constant($c) === '' || (string) constant($c) === 'put your unique phrase here') {
                return false;
            }
        }
        return true;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'soldandsynced', 16);
        if ($ct === false) {
            throw new \RuntimeException('encryption failed');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $stored): ?string
    {
        self::$stale = false;
        if ($stored === null || $stored === '' || strncmp($stored, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            return null;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        try {
            $keys = self::keys();
        } catch (\RuntimeException $e) {
            return null;
        }
        foreach ($keys as $i => $key) {
            $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'soldandsynced');
            if ($plain !== false) {
                self::$stale = $i > 0;
                return $plain;
            }
        }
        return null;
    }

    // a secret saved under an older key is saved again under the current one, before a salt rotation strands it
    public static function option(string $name): ?string
    {
        $stored = (string) get_option($name, '');
        $plain = self::decrypt($stored);
        if ($plain !== null && self::$stale) {
            self::resave($name, $stored, self::encrypt($plain));
        }
        return $plain;
    }

    public static function option_array(string $name): ?array
    {
        $plain = self::option($name);
        if ($plain === null) {
            return null;
        }
        $data = json_decode($plain, true, 16, JSON_BIGINT_AS_STRING);
        return is_array($data) ? $data : null;
    }

    // only while the row still holds what was read, so a token another request just refreshed is never put back
    private static function resave(string $name, string $was, string $now): void
    {
        global $wpdb;
        try {
            if ((int) $wpdb->update($wpdb->options, ['option_value' => $now], ['option_name' => $name, 'option_value' => $was]) > 0 && function_exists('wp_cache_delete')) {
                wp_cache_delete($name, 'options');
            }
        } catch (\Throwable $e) {
            // the old key still reads it next time
        }
    }

    public static function encrypt_array(array $data): string
    {
        return self::encrypt((string) wp_json_encode($data));
    }

    public static function decrypt_array(?string $stored): ?array
    {
        $plain = self::decrypt($stored);
        if ($plain === null) {
            return null;
        }
        $data = json_decode($plain, true, 16, JSON_BIGINT_AS_STRING);
        return is_array($data) ? $data : null;
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64url_decode(string $s): ?string
    {
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode(strtr($s, '-_', '+/'), true);
        return $out === false ? null : $out;
    }

    public static function purpose_key(string $secret, string $purpose): string
    {
        return hash_hmac('sha256', 'soldandsynced/' . $purpose, $secret, true);
    }

    public static function sign_payload(array $payload, string $key): string
    {
        $body = self::b64url((string) wp_json_encode($payload, JSON_UNESCAPED_SLASHES));
        return $body . '.' . self::b64url(hash_hmac('sha256', $body, $key, true));
    }

    public static function canonical(string $method, string $path_with_query, int $timestamp, string $body): string
    {
        return strtoupper($method) . "\n" . $path_with_query . "\n" . $timestamp . "\n" . hash('sha256', $body);
    }

    public static function sign_request(string $secret, string $method, string $path_with_query, string $body, int $timestamp): string
    {
        return hash_hmac('sha256', self::canonical($method, $path_with_query, $timestamp, $body), $secret);
    }

    // [verifier, S256 challenge] for Etsy's PKCE
    public static function pkce(): array
    {
        $verifier = self::b64url(random_bytes(48)); // 64 chars, within 43..128
        return [$verifier, self::b64url(hash('sha256', $verifier, true))];
    }
}
