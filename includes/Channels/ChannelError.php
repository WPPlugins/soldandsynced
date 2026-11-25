<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

// transient retries later, auth means the login was rejected and alerted, permanent won't get better with a retry
final class ChannelError extends \RuntimeException
{
    public const TRANSIENT = 'transient';
    public const AUTH = 'auth';
    public const PERMANENT = 'permanent';

    // e.g. eBay 1047
    public string $provider_code = '';

    // a write went out and its outcome is unknown. false means nothing changed (a refusal, 4xx or 429)
    public bool $maybe_sent = false;

    // a full read stopped at its page limit, so nothing may be removed on the strength of it
    public bool $capped = false;

    // eBay's 518 can't succeed before its daily reset, so a retry waits for this time
    public int $retry_at = 0;

    public function __construct(string $message, public readonly string $kind = self::TRANSIENT, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    public static function capped_read(string $who, int $read): self
    {
        $e = new self(sprintf('%s has more active listings than one read covers (it stopped after the first %s)', $who, number_format($read)), self::TRANSIENT);
        $e->capped = true;
        return $e;
    }

    public static function from_status(string $what, int $status, string $detail = ''): self
    {
        $msg = trim("{$what}: HTTP {$status} {$detail}");
        if ($status === 0 || $status === 429 || $status >= 500) {
            return new self($msg, self::TRANSIENT, $status);
        }
        if ($status === 401) {
            return new self($msg, self::AUTH, $status);
        }
        return new self($msg, self::PERMANENT, $status);
    }
}
