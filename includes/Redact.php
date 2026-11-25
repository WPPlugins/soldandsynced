<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

final class Redact
{
    private const PATTERNS = [
        '/\b(consumer_key|consumer_secret|client_secret|client_id|access_token|refresh_token|refresh_token_wrapped|api_key|apikey|password|secret|signature|token|code|key|t|state)=[^&\s"\']+/i' => '$1=***',
        '/"(access_token|refresh_token|refresh_token_wrapped|code|code_verifier|site_secret|site_key)"\s*:\s*"[^"]*"/i' => '"$1":"***"',
        '/\b(ck|cs)_[0-9a-fA-F]{16,}/' => '$1_***',
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=^#-]{8,}/i' => '$1 ***',
        '/v\^1\.1#[^\s"\']+/' => '***',                 // eBay user tokens
        '/\b\d{5,}\.[A-Za-z0-9_-]{20,}/' => '***',      // Etsy "<user_id>.<token>"
        '/\bv\d+\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/' => '***', // wrapped refresh tokens, any key version
    ];

    public static function text(string $text): string
    {
        foreach (self::PATTERNS as $re => $rep) {
            $text = (string) preg_replace($re, $rep, $text);
        }
        return $text;
    }

    public static function short(string $text, int $limit = 300): string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', self::text($text)));
        return mb_strlen($t) <= $limit ? $t : mb_substr($t, 0, $limit - 3) . '...';
    }
}
