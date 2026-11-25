<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// a new or changed problem pages at once, a repeat every 2 hours at most, and one recovery closes it.
// banner, email and an optional ntfy push. never throws, a broken mail setup can't stop the sync
final class Alerts
{
    private const STATE = 'soldandsynced_alert_state';
    private const NOTICES = 'soldandsynced_notices';
    public const COOLDOWN = 7200;

    public const NAMES = ['wc' => 'Store', 'etsy' => 'Etsy', 'ebay' => 'eBay'];

    public static function name(string $channel): string
    {
        return self::NAMES[$channel] ?? $channel;
    }

    // lower case for running text, but channel names keep their spelling ("ebay" would read wrong)
    private static function lower(string $s): string
    {
        return str_replace(['etsy', 'ebay'], ['Etsy', 'eBay'], strtolower($s));
    }

    public static function auth(string $provider, string $detail): void
    {
        $n = self::name($provider);
        if (!Settings::in_charge()) {
            self::raise(
                "auth:{$provider}",
                "Preview can't read {$n}: login rejected",
                "{$n} rejected Sold and Synced's login, so Preview isn't seeing its sales. Nothing was changed, and your current sync is still in charge. Reconnect before switching to Active.\n"
                . 'What happened: ' . self::plain($detail, $provider),
                'high',
                'auth',
                ['label' => 'Reconnect', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')],
                true
            );
            return;
        }
        self::raise(
            "auth:{$provider}",
            "{$n} sales not syncing: login rejected",
            "{$n} rejected Sold and Synced's login, so its orders aren't being read and sales elsewhere aren't taken off {$n}. Either way an item can sell twice. Attention lists any sale that couldn't be changed there for a day.\n"
            . "Fix: Sold and Synced > Setup > Reconnect {$n}.\n"
            . 'What happened: ' . self::plain($detail, $provider),
            'urgent',
            'auth',
            ['label' => 'Reconnect', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')],
            false,
            self::same_problem($detail)
        );
    }

    public static function propagate(array $action, string $origin, string $detail): void
    {
        $target = self::name((string) $action['target']);
        $from = self::name($origin);
        $title = (string) ($action['title'] ?: $action['sku']);
        if (!Settings::in_charge()) {
            // Preview only reads, so a failure here means "couldn't preview", not "sold item still listed". banner only
            self::raise(
                'propagate:' . $action['target'] . ':' . $action['sku'],
                "Preview couldn't check {$target}",
                "'{$title}' (SKU {$action['sku']}) sold on {$from}. Preview only reads {$target}, and that read failed, so there's no preview for it. Nothing was changed, and your current sync is still in charge.\n"
                . 'What happened: ' . self::plain($detail, (string) $action['target']),
                'high',
                'propagate',
                ['label' => 'See Activity', 'url' => admin_url('admin.php?page=soldandsynced&tab=activity')],
                true
            );
            return;
        }
        self::raise(
            'propagate:' . $action['target'] . ':' . $action['sku'],
            "Sold item still listed on {$target}",
            "'{$title}' (SKU {$action['sku']}) sold on {$from} but Sold and Synced couldn't "
            . ($action['decision'] === 'decrement' ? 'reduce its quantity' : 'end it') . " on {$target}. Remove or adjust it there by hand.\n"
            . 'What happened: ' . self::plain($detail, (string) $action['target']),
            'urgent',
            'propagate',
            ['label' => 'See Activity', 'url' => admin_url('admin.php?page=soldandsynced&tab=activity')],
            false,
            self::same_problem($detail)
        );
    }

    // one email in Active, and the banner stays until the service switches it back on
    public static function switched_off(string $target): void
    {
        $n = self::name($target);
        self::raise(
            "switched_off:{$target}",
            "{$n} not syncing: switched off for this store",
            "{$n} is connected, but the Sold and Synced service has switched it off for this store, so sales elsewhere aren't taken off {$n}. Attention lists each item that sold. Questions: support@soldandsynced.com.",
            Settings::in_charge() ? 'urgent' : 'high',
            'switched_off',
            ['label' => 'See Attention', 'url' => admin_url('admin.php?page=soldandsynced&tab=attention')],
            !Settings::in_charge() || self::sent("switched_off:{$target}")
        );
    }

    // a write that reads back wrong. only Active pages since Preview never writes
    public static function verify(string $target, string $remote, string $message): void
    {
        if (!Settings::in_charge()) {
            return;
        }
        $n = self::name($target);
        self::raise(
            "verify:{$target}:{$remote}",
            "Check {$n}: a sync didn't stick",
            $message,
            'urgent',
            'verify',
            ['label' => 'See Attention', 'url' => admin_url('admin.php?page=soldandsynced&tab=attention')]
        );
    }

    // once a day in Active, open Attention items by email. no push, they aren't emergencies
    public static function digest(array $items, int $total): void
    {
        if (!Settings::in_charge() || $total <= 0) {
            return;
        }
        $lines = array_map(static fn(array $r): string => '- ' . (string) $r['message'], array_slice($items, 0, 15));
        $more = $total > count($lines) ? "\n...and " . ($total - count($lines)) . ' more.' : '';
        try {
            self::deliver(
            "{$total} item(s) need a look",
            "These are waiting in Sold and Synced > Attention:\n\n" . implode("\n", $lines) . $more,
            'default',
            ['label' => 'Attention', 'url' => admin_url('admin.php?page=soldandsynced&tab=attention')],
            false,
            'soldandsynced',
            [
                'tone' => 'warn',
                'eyebrow' => 'Attention',
                'paragraphs' => ['These are waiting in Sold and Synced > Attention.'],
                'steps' => array_map(static fn(array $r): string => Redact::text((string) $r['message']), array_slice($items, 0, 15)),
                'notes' => $more !== '' ? [trim($more)] : [],
            ]
            );
        } catch (\Throwable $e) {
            // alerting never throws
        }
    }

    private const WAITING_MAILED = 'soldandsynced_waiting_mailed';

    // Review changes waiting for the seller's OK: an email at most hourly
    public static function waiting(): void
    {
        try {
            if (!Settings::in_review() || time() - (int) get_option(self::WAITING_MAILED, 0) < 3600) {
                return;
            }
            $n = Runner::waiting_count();
            if ($n <= 0) {
                return;
            }
            update_option(self::WAITING_MAILED, time(), false);
            $body = "Sold and Synced is in Review, so these changes wait in Activity until you approve them. A sale waiting is a window for a double sale, so look when you can.";
            self::deliver(
                Runner::changes($n) . ' waiting for your OK',
                $body,
                'default',
                ['label' => 'Activity', 'url' => admin_url('admin.php?page=soldandsynced&tab=activity')],
                false,
                'soldandsynced',
                ['tone' => 'info', 'eyebrow' => 'Review', 'paragraphs' => [$body]]
            );
        } catch (\Throwable $e) {
            // alerting never throws
        }
    }

    private const DISMISSED = 'soldandsynced_alert_dismissed';
    private const KEEP_DISMISSED = 86400;

    // dismissed problems that cleared in the last day, so a flaky connection doesn't bring the banner straight back
    private static function kept_dismissed(): array
    {
        $kept = get_option(self::DISMISSED, []);
        return array_filter(is_array($kept) ? $kept : [], static fn($k): bool => is_array($k) && (int) ($k['until'] ?? 0) > time());
    }

    // hidden until its problem changes, or a day after it clears. the alert state stays, so a repeat still pages
    // after the cooldown
    public static function dismiss(string $signature): void
    {
        self::locked(static function () use ($signature) {
            $notices = self::notices();
            if (isset($notices[$signature]) && is_array($notices[$signature])) {
                $notices[$signature]['dismissed'] = true;
                update_option(self::NOTICES, $notices, false);
            }
            return null;
        });
    }

    // alert state and notices are shared option rows, so one process at a time changes them
    private static function locked(callable $fn): mixed
    {
        $ran = false;
        $out = Lock::with('alerts', static function () use ($fn, &$ran) {
            $ran = true;
            return $fn();
        }, 5);
        return $ran ? $out : $fn(); // no lock in 5 s. better a rare lost update than a lost alert
    }

    public static function fetch(string $channel, string $detail, int $streak): void
    {
        $n = self::name($channel);
        $threshold = max(1, (int) Settings::get('fail_threshold', 3));
        if (!Settings::in_charge()) {
            self::raise(
                "fetch:{$channel}",
                "Preview can't read {$n} orders",
                "Preview couldn't read new {$n} orders ({$streak} tries in a row), so it may miss sales there. Nothing was changed, and your current sync is still in charge.\n"
                . 'What happened: ' . self::plain($detail, $channel),
                'high',
                'fetch',
                null,
                true
            );
            return;
        }
        self::raise(
            "fetch:{$channel}",
            "{$n} orders not syncing",
            "Sold and Synced couldn't read new {$n} orders ({$streak} tries in a row). Usually a hiccup on their side; if this keeps coming back, sales there are going unsynced.\n"
            . 'What happened: ' . self::plain($detail, $channel),
            'high',
            'fetch',
            null,
            $streak < $threshold, // banner only until the threshold, then email/push too
            self::same_problem($detail)
        );
    }

    // $left in seconds. emailed once at 14 days, once under 3 and once on expiry, the banner counts down daily
    public static function expiring(string $provider, int $left): void
    {
        $n = self::name($provider);
        $days = max(0, intdiv($left, 86400));
        $step = $left <= 0 ? 'expired' : ($left < 3 * 86400 ? '3' : '14');
        $when = $days === 0 ? 'today' : "in {$days} day" . ($days === 1 ? '' : 's');
        self::raise(
            "expiry:{$provider}",
            $left <= 0 ? "{$n} login has expired" : "{$n} login expires {$when}",
            $left <= 0 ? "Your {$n} connection has expired, so sales there aren't syncing. Reconnect it in Setup." : "Your {$n} connection expires {$when}. Reconnect it before then so sales keep syncing.",
            'default',
            'expiry',
            ['label' => 'Reconnect', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')],
            self::sent("expiry:{$provider}", $step),
            $step
        );
    }

    // $kind is the signature prefix ("propagate", "fetch", ...). any that paged get the usual recovery message
    public static function clear_kind(string $kind, bool $recovered = true): void
    {
        foreach (array_keys(self::notices() + self::state()) as $sig) {
            if (str_starts_with((string) $sig, $kind . ':')) {
                self::clear((string) $sig, $recovered);
            }
        }
    }

    // $recovered false drops it silently with no RECOVERED mail (the seller handled it, disconnected or switched mode)
    public static function clear(string $signature, bool $recovered = true): void
    {
        $had = self::locked(static function () use ($signature) {
            $state = self::state();
            $notices = self::notices();
            $had = $state[$signature] ?? null;
            if ($had === null && !isset($notices[$signature])) {
                return null;
            }
            $n = $notices[$signature] ?? null;
            if (is_array($n) && !empty($n['dismissed'])) {
                $kept = self::kept_dismissed();
                $kept[$signature] = ['problem' => (string) ($n['problem'] ?? ''), 'until' => time() + self::KEEP_DISMISSED];
                update_option(self::DISMISSED, $kept, false);
            }
            unset($state[$signature], $notices[$signature]);
            update_option(self::STATE, $state, false);
            update_option(self::NOTICES, $notices, false);
            return $had;
        });
        if ($recovered && is_array($had) && !empty($had['sent'])) {
            $kind = explode(':', $signature)[0];
            if (in_array($kind, ['auth', 'fetch', 'propagate', 'verify'], true)) {
                try {
                    self::deliver('RECOVERED: ' . $had['title'], 'Sold and Synced is working again: ' . self::lower((string) $had['title']) . ' is resolved.', 'default');
                } catch (\Throwable $e) {
                    // alerting never throws
                }
            }
        }
    }

    // sent by email or push and not cleared since, for alerts that mail once. with $identity, only if it was
    // that same problem (the 3-day warning after the 14-day one, say)
    public static function sent(string $signature, ?string $identity = null): bool
    {
        $s = self::state()[$signature] ?? null;
        if (!is_array($s) || empty($s['sent'])) {
            return false;
        }
        return $identity === null || ($s['body_hash'] ?? '') === md5($identity);
    }

    public static function last_sent(string $signature, string $identity): ?int
    {
        $s = self::state()[$signature] ?? null;
        if (!is_array($s) || empty($s['sent']) || ($s['body_hash'] ?? '') !== md5($identity)) {
            return null;
        }
        return (int) ($s['last_sent'] ?? 0);
    }

    public static function banners(): array
    {
        $n = array_filter(self::notices(), static fn($b): bool => is_array($b) && empty($b['dismissed']));
        uasort($n, static fn($a, $b) => ($b['at'] ?? 0) <=> ($a['at'] ?? 0));
        return $n;
    }

    // dismissed ones too, for checks that ask whether a problem is still being raised
    public static function raised(): array
    {
        return self::notices();
    }

    // $identity decides what counts as the same problem for the 2-hour quiet period (the body by default). pass the
    // underlying error so counters in the text don't make every repeat look new
    public static function raise(string $signature, string $title, string $body, string $priority, string $kind, ?array $button = null, bool $banner_only = false, ?string $identity = null): void
    {
        try {
            $title = self::ascii($title);
            // the title stands for the problem when no identity is given, since bodies carry counts and times
            $problem = md5($identity ?? $title);
            self::locked(static function () use ($signature, $title, $body, $kind, $priority, $button, $problem) {
                $notices = self::notices();
                $was = $notices[$signature] ?? null;
                $notices[$signature] = ['title' => $title, 'body' => $body, 'kind' => $kind, 'priority' => $priority, 'button' => $button, 'at' => time(), 'problem' => $problem];
                $kept = self::kept_dismissed();
                if (is_array($was) && !empty($was['dismissed']) && ($was['problem'] ?? '') === $problem) {
                    $notices[$signature]['dismissed'] = true;
                } elseif (!is_array($was) && ($kept[$signature]['problem'] ?? '') === $problem) {
                    $notices[$signature]['dismissed'] = true;
                }
                update_option(self::NOTICES, $notices, false);
                return null;
            });
            if ($banner_only) {
                return;
            }

            $hash = md5($identity ?? $body);
            $send = self::locked(static function () use ($signature, $title, $hash) {
                $state = self::state();
                $prev = $state[$signature] ?? null;
                $now = time();
                $changed = !is_array($prev) || ($prev['body_hash'] ?? '') !== $hash;
                $due = !is_array($prev) || empty($prev['sent']) || $now - (int) ($prev['last_sent'] ?? 0) >= self::COOLDOWN;
                $streak = is_array($prev) ? (int) ($prev['streak'] ?? 0) + 1 : 1;
                // what was last delivered stays on record until this one is, so a failed send is tried again
                $entry = ['title' => $title, 'first' => $prev['first'] ?? $now, 'streak' => $streak, 'body_hash' => $prev['body_hash'] ?? '', 'sent' => $prev['sent'] ?? false, 'last_sent' => $prev['last_sent'] ?? 0];
                $go = $changed || $due;
                $state[$signature] = $entry;
                update_option(self::STATE, $state, false);
                return $go ? ['streak' => $streak, 'first' => (int) $entry['first']] : null;
            });
            if (is_array($send)) {
                $suffix = $send['streak'] > 1 ? "\n\n(ongoing since " . gmdate('Y-m-d H:i', $send['first']) . ' UTC, ' . $send['streak'] . ' checks)' : '';
                if (self::deliver($title, $body . $suffix, $priority, $button)) {
                    self::locked(static function () use ($signature, $hash) {
                        $state = self::state();
                        if (isset($state[$signature])) {
                            $state[$signature] = ['body_hash' => $hash, 'sent' => true, 'last_sent' => time()] + $state[$signature];
                            update_option(self::STATE, $state, false);
                        }
                        return null;
                    });
                }
            }
        } catch (\Throwable $e) {
            // never let alerting break the sync
        }
    }

    // news, not a problem: no banner, no quiet period, no recovery
    public static function sale(string $title, string $body, ?array $button = null, ?array $look = null): void
    {
        try {
            self::deliver(self::ascii($title), $body, 'default', $button, true, 'moneybag', $look);
        } catch (\Throwable $e) {
            // alerting never throws
        }
    }

    // true when the email or the push took it
    private static function deliver(string $title, string $body, string $priority, ?array $button = null, bool $push_too = true, string $tags = 'soldandsynced', ?array $look = null): bool
    {
        $body = Redact::text($body);
        $email = (string) Settings::get('alert_email', '');
        $took = false;
        if ($email !== '' && function_exists('wp_mail')) {
            $text = $body . ($button ? "\n\n{$button['label']}: {$button['url']}" : '') . "\n\n-- Sold and Synced on " . home_url('/');
            $html = Email::html(self::look($title, $body, $priority, $button, $look));
            $why = '';
            $listen = static function ($e) use (&$why): void {
                $why = is_object($e) && method_exists($e, 'get_error_message') ? (string) $e->get_error_message() : 'unknown error';
            };
            // Email escapes every value, so titles and error text never become markup, and the plain text rides along
            // as the alternative part. the hooks are added for this one send only
            $as_html = static fn(): string => 'text/html';
            $alt = static function ($mailer) use ($text): void {
                if (is_object($mailer)) {
                    $mailer->AltBody = $text;
                }
            };
            if (function_exists('add_action')) {
                add_action('wp_mail_failed', $listen);
                add_filter('wp_mail_content_type', $as_html, PHP_INT_MAX);
                add_action('phpmailer_init', $alt);
            }
            try {
                $ok = @wp_mail($email, '[Sold and Synced] ' . $title, $html, ['Content-Type: text/html; charset=UTF-8']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            } catch (\Throwable $e) {
                $ok = false; // a mail plugin that throws still leaves the push
                $why = $e->getMessage();
            } finally {
                if (function_exists('remove_action')) {
                    remove_action('wp_mail_failed', $listen);
                    remove_filter('wp_mail_content_type', $as_html, PHP_INT_MAX);
                    remove_action('phpmailer_init', $alt);
                }
            }
            self::delivered('email', (bool) $ok, $ok ? '' : ($why !== '' ? $why : 'wp_mail returned false'));
            $took = (bool) $ok;
        }
        $push = $push_too ? (string) Settings::get('push_url', '') : '';
        if ($push !== '' && !wp_http_validate_url($push)) {
            self::delivered('push', false, 'WordPress refuses that address (only ports 80, 443 and 8080, and no private or local addresses)');
        } elseif ($push !== '') {
            $headers = ['Title' => $title, 'Priority' => $priority === 'urgent' ? 'urgent' : ($priority === 'high' ? 'high' : 'default'), 'Tags' => $tags];
            if ($button) {
                $headers['Click'] = $button['url'];
            }
            $r = Http::request('POST', $push, $headers, $body, 10, true);
            $ok = $r['status'] >= 200 && $r['status'] < 300;
            self::delivered('push', $ok, $ok ? '' : ($r['status'] === 0 ? (string) ($r['error'] ?? 'no answer') : 'HTTP ' . $r['status']));
            $took = $took || $ok;
        }
        return $took;
    }

    // a waiting sale on the phone: Approve (one use, a day) and Open, as ntfy action buttons
    public static function review_push(int $event_id, string $origin, string $order_ref, string $title, string $sku, array $lines, string $token): void
    {
        try {
            $push = (string) Settings::get('push_url', '');
            if ($push === '' || !wp_http_validate_url($push)) {
                return;
            }
            $approve = add_query_arg(['event' => $event_id, 't' => $token], rest_url(Rest::NS . '/approve'));
            $open = admin_url('admin.php?page=soldandsynced&tab=activity');
            $where = $origin === self::NAMES['wc'] ? 'in your store' : "on {$origin}";
            $body = sprintf("'%s' (SKU %s) sold %s, order %s. Waiting for your OK:\n- %s", $title, $sku, $where, $order_ref, implode("\n- ", $lines));
            $headers = [
                'Title' => "Sold {$where}: waiting for your OK",
                'Priority' => 'default',
                'Tags' => 'soldandsynced',
                'Click' => $open,
                'Actions' => "http, Approve, {$approve}, method=POST, clear=true; view, Open, {$open}",
            ];
            $r = Http::request('POST', $push, $headers, $body, 10, true);
            $ok = $r['status'] >= 200 && $r['status'] < 300;
            self::delivered('push', $ok, $ok ? '' : ($r['status'] === 0 ? (string) ($r['error'] ?? 'no answer') : 'HTTP ' . $r['status']));
        } catch (\Throwable $e) {
            // alerting never throws
        }
    }

    // the email's sections from the alert's text: "Fix:" and "What happened:" lines become labelled rows, the streak a footnote
    private static function look(string $title, string $body, string $priority, ?array $button, ?array $given): array
    {
        $recovered = str_starts_with($title, 'RECOVERED: ');
        $tone = $recovered ? 'ok' : (in_array($priority, ['urgent', 'high'], true) ? 'problem' : 'info');
        $m = [
            'tone' => $tone,
            'eyebrow' => ['ok' => 'Resolved', 'problem' => 'Needs attention', 'info' => 'Notice'][$tone],
            'heading' => $recovered ? 'All clear' : $title,
            'paragraphs' => [],
            'facts' => [],
            'notes' => [],
        ];
        foreach (preg_split("/\n{2,}/", trim($body)) ?: [] as $para) {
            $keep = [];
            foreach (explode("\n", $para) as $line) {
                if (preg_match('/^(Fix|What happened): (.+)$/', $line, $x)) {
                    $m['facts'][] = [$x[1], $x[2]];
                } elseif (preg_match('/^\((ongoing since .+)\)$/', $line, $x)) {
                    $m['notes'][] = ucfirst($x[1]);
                } else {
                    $keep[] = $line;
                }
            }
            if ($keep !== []) {
                $m['paragraphs'][] = implode("\n", $keep);
            }
        }
        $m = array_merge($m, $given ?? []);
        $host = (string) (wp_parse_url(home_url('/'), PHP_URL_HOST) ?: home_url('/'));
        return array_merge($m, [
            'subject' => '[Sold and Synced] ' . $title,
            'preheader' => mb_substr(str_replace("\n", ' ', (string) ($m['preheader'] ?? ($m['paragraphs'][0] ?? ''))), 0, 140),
            'button' => $button,
            'footer' => [
                ['text' => 'Sold and Synced on ' . $host, 'url' => home_url('/')],
                ['text' => 'Choose what you get in Setup > Alerts', 'url' => admin_url('admin.php?page=soldandsynced&tab=setup')],
            ],
        ]);
    }

    private const DELIVERY = 'soldandsynced_delivery';

    private static function delivered(string $way, bool $ok, string $error): void
    {
        $d = get_option(self::DELIVERY, []);
        $d = is_array($d) ? $d : [];
        $d[$way] = ['ok' => $ok, 'at' => time(), 'error' => mb_substr(Redact::short($error), 0, 300), 'for' => self::way_setting($way)];
        update_option(self::DELIVERY, $d, false);
    }

    // hashed, so a result is tied to its address without keeping the address twice
    private static function way_setting(string $way): string
    {
        return md5(trim((string) Settings::get($way === 'email' ? 'alert_email' : 'push_url', '')));
    }

    // the last try per way, for that way's current address, so a fixed setup stops reading as failing. an earlier
    // build's result has no address and stands. ['email' => ['ok', 'at', 'error'], 'push' => same], each optional
    public static function delivery(): array
    {
        $d = get_option(self::DELIVERY, []);
        $d = is_array($d) ? $d : [];
        foreach ($d as $way => $r) {
            $set = trim((string) Settings::get($way === 'email' ? 'alert_email' : 'push_url', ''));
            if (!is_array($r) || $set === '' || (isset($r['for']) && $r['for'] !== md5($set))) {
                unset($d[$way]);
            }
        }
        return $d;
    }

    // a timeout's millisecond count changes on every try, so numbers don't make it a new problem
    // an error in seller words. plain ones pass as they are, a raw reply is put into words
    public static function plain(string $raw, string $channel = ''): string
    {
        $t = trim((string) preg_replace('/^\s*\[[a-z_]+\]\s*/i', '', Redact::short($raw)));
        if (str_starts_with($t, 'applied; a later step failed: ')) {
            return 'The change went through, then a check afterwards failed. ' . self::plain(substr($t, 30), $channel);
        }
        if (!preg_match('/HTTP \d{3}|application\/|\{id\}|curl|timed? ?out|SQL|Exception|TypeError|could not resolve|SSL|invalid_grant|<\?xml|Ack>|errorId/i', $t)) {
            return $t;
        }
        $n = $channel !== '' ? self::name($channel) : 'The marketplace';
        $code = preg_match('/HTTP (\d{3})/', $t, $m) ? (int) $m[1] : 0;
        $what = match (true) {
            $code === 429 => "{$n} asked Sold and Synced to slow down for a moment.",
            $code >= 500 || preg_match('/curl|timed? ?out|could not resolve|SSL/i', $t) === 1 => "{$n} couldn't be reached just then.",
            in_array($code, [401, 403], true) || stripos($t, 'invalid_grant') !== false => "{$n} didn't accept the login. Reconnect it in Setup.",
            $code === 404 => "{$n} says that listing isn't there anymore.",
            $code >= 400 => "{$n} turned the change down.",
            default => 'Something went wrong on this site while doing it.',
        };
        return $what . ' The technical log under Health has the detail for support.';
    }

    private static function same_problem(string $detail): string
    {
        return (string) preg_replace('/\d+/', '#', Redact::short($detail));
    }

    private static function ascii(string $s): string
    {
        return (string) preg_replace('/[^\x20-\x7E]/', '?', $s);
    }

    private static function state(): array
    {
        $s = get_option(self::STATE, []);
        return is_array($s) ? $s : [];
    }

    private static function notices(): array
    {
        $n = get_option(self::NOTICES, []);
        return is_array($n) ? $n : [];
    }
}
