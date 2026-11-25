<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// tokens and the site secret are encrypted with a key from the WordPress salts, so a copied database alone is
// useless. changed salts or tampered data decrypt to null (Reconnect). the HMAC helpers must match the Bridge byte for byte
final class Crypto
{
    private const PREFIX = 'v1:';

    // set by tests only, production derives the key from wp_salt()
    public static ?string $key_override = null;

    private static function key(): string
    {
        if (self::$key_override !== null) {
            return hash('sha256', self::$key_override, true);
        }
        if (!function_exists('wp_salt')) {
            throw new \RuntimeException('WordPress salts are not loaded yet'); // never fall back to a fixed key
        }
        return hash('sha256', wp_salt('auth') . wp_salt('secure_auth') . '|soldandsynced|v1', true);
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
            $key = self::key();
        } catch (\RuntimeException $e) {
            return null;
        }
        $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'soldandsynced');
        return $plain === false ? null : $plain;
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
