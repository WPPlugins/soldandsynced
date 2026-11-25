<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// every outbound call goes through here so tests can swap $transport
final class Http
{
    /** @var null|callable(string $method, string $url, array $headers, ?string $body, int $timeout): array */
    public static $transport = null;

    // gives ['status', 'headers' (lower-case keys), 'body', 'error' => ?string]. $user_url refuses private and local
    // addresses as the push URL is a setting. $max_bytes refuses a bigger answer (status 0), never cuts it short
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20, bool $user_url = false, int $max_bytes = 0): array
    {
        $res = self::send($method, $url, $headers, $body, $timeout, $user_url, $max_bytes);
        if ($max_bytes > 0 && strlen((string) $res['body']) >= $max_bytes) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'the answer was too large'];
        }
        return $res;
    }

    private static function send(string $method, string $url, array $headers, ?string $body, int $timeout, bool $user_url, int $max_bytes): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body, $timeout);
        }
        $args = [
            'method' => $method,
            'headers' => $headers,
            'timeout' => $timeout,
            'redirection' => 0,
            'reject_unsafe_urls' => $user_url,
            'user-agent' => 'SoldAndSynced/' . SOLDANDSYNCED_VERSION . '; ' . home_url('/'),
        ];
        if ($body !== null) {
            $args['body'] = $body;
        }
        if ($max_bytes > 0) {
            $args['limit_response_size'] = $max_bytes;
        }
        $res = wp_remote_request($url, $args);
        if (is_wp_error($res)) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => $res->get_error_message()];
        }
        $hdrs = self::headers(wp_remote_retrieve_headers($res));
        return [
            'status' => (int) wp_remote_retrieve_response_code($res),
            'headers' => $hdrs,
            'body' => (string) wp_remote_retrieve_body($res),
            'error' => null,
        ];
    }

    // WordPress gives a CaseInsensitiveDictionary, and an array cast of that is its private storage, not the headers
    public static function headers(mixed $h): array
    {
        if (is_object($h) && method_exists($h, 'getAll')) {
            $h = $h->getAll();
        } elseif ($h instanceof \Traversable) {
            $h = iterator_to_array($h);
        }
        $out = [];
        foreach (is_array($h) ? $h : [] as $k => $v) {
            $out[strtolower((string) $k)] = is_array($v) ? implode(', ', $v) : (string) $v;
        }
        return $out;
    }

    public static function json(array $res): ?array
    {
        if ($res['body'] === '') {
            return null;
        }
        $d = json_decode($res['body'], true, 64, JSON_BIGINT_AS_STRING);
        return is_array($d) ? $d : null;
    }
}
