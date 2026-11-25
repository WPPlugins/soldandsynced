<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\Etsy;
use SoldAndSynced\Channels\Registry;

defined('ABSPATH') || exit;

// the first photo is a second opinion on a suggested match, compared by a difference hash that survives the
// channels' resizing. anything going wrong just means no photo info
final class Photos
{
    // up to this many of the 64 bits apart is the same photo
    public const SAME = 8;
    // from this many apart it's different photos, in between can't tell
    public const DIFFER = 20;

    private const MAX_BYTES = 1500000;
    // the only hosts a marketplace photo is fetched from
    private const HOSTS = ['etsystatic.com', 'ebayimg.com', 'ebaystatic.com'];
    private const ETSY_OFF = 'soldandsynced_photos_etsy_off';

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagecopyresampled');
    }

    // 16 hex characters, or null when this host can't read the image
    public static function dhash(string $bytes): ?string
    {
        if ($bytes === '' || !self::available()) {
            return null;
        }
        $src = @imagecreatefromstring($bytes); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that isn't an image is an answer here, not an error
        if (!$src) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if ($w < 16 || $h < 16) {
            return null;
        }
        // 9 x 8 pixels, each bit says whether a pixel is brighter than its right-hand neighbour
        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $src, 0, 0, 0, 0, 9, 8, $w, $h);
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            $prev = null;
            for ($x = 0; $x < 9; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $lum = (($rgb >> 16) & 0xFF) * 299 + (($rgb >> 8) & 0xFF) * 587 + ($rgb & 0xFF) * 114;
                if ($prev !== null) {
                    $bits .= $prev > $lum ? '1' : '0';
                }
                $prev = $lum;
            }
        }
        $hex = '';
        foreach (str_split($bits, 4) as $nibble) {
            $hex .= dechex((int) bindec($nibble));
        }
        return $hex;
    }

    // how many of the 64 bits differ, null when either isn't a fingerprint
    public static function distance(string $a, string $b): ?int
    {
        if (strlen($a) !== 16 || strlen($b) !== 16 || !ctype_xdigit($a) || !ctype_xdigit($b)) {
            return null;
        }
        $d = 0;
        for ($i = 0; $i < 16; $i++) {
            $d += [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4][hexdec($a[$i]) ^ hexdec($b[$i])];
        }
        return $d;
    }

    public static function allowed(string $url): bool
    {
        $p = wp_parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || $host === '') {
            return false;
        }
        foreach (self::HOSTS as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }
        return false;
    }

    // the store's own photo from disk, the medium size (uncropped), never the original
    private static function store_bytes(string $product_id): string
    {
        $p = function_exists('wc_get_product') ? wc_get_product((int) $product_id) : null;
        $id = $p ? (int) $p->get_image_id() : 0;
        if ($id <= 0 || get_option('medium_crop')) {
            return '';
        }
        $size = image_get_intermediate_size($id, 'medium');
        $path = is_array($size) && !empty($size['path']) ? trailingslashit((string) wp_get_upload_dir()['basedir']) . $size['path'] : (string) get_attached_file($id);
        if ($path === '' || !is_file($path) || filesize($path) > self::MAX_BYTES) {
            return '';
        }
        return (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload, read whole
    }

    private static function bytes(array $row): string
    {
        if ($row['channel'] === 'wc') {
            return self::store_bytes((string) $row['remote_id']);
        }
        $url = (string) $row['image_url'];
        if (!self::allowed($url)) {
            return '';
        }
        $res = Http::request('GET', $url, ['Accept' => 'image/jpeg,image/png,image/webp'], null, 10, false, self::MAX_BYTES);
        return $res['status'] === 200 ? (string) $res['body'] : '';
    }

    public static function run(int $time_budget = 20): int
    {
        global $wpdb;
        if (!self::available() || !Suggestions::ready() || Plugin::is_copy()) {
            return 0;
        }
        $ids = Suggestions::photo_rows();
        if (!$ids) {
            return 0;
        }
        $deadline = microtime(true) + $time_budget;
        $t = Schema::table('catalog');
        $args = [$t, ...array_map('intval', $ids)];
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT id, channel, remote_id, image_url, image_key, hashed_key FROM %i WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', ...$args), ARRAY_A);

        // Etsy's listing read carries no photos, so their addresses come from a separate call, 100 at a time
        $etsy = array_values(array_filter($rows, static fn(array $r): bool => $r['channel'] === 'etsy' && (string) $r['image_url'] === '' && (string) $r['hashed_key'] === ''));
        if ($etsy && !Settings::service_stopped() && !get_transient(self::ETSY_OFF)) {
            $ch = Registry::get('etsy');
            try {
                if ($ch instanceof Etsy && $ch->ready()) {
                    $found = $ch->images(array_column($etsy, 'remote_id'));
                    foreach ($rows as &$r) {
                        if ($r['channel'] === 'etsy' && isset($found[(string) $r['remote_id']]) && (string) $r['image_url'] === '') {
                            $url = $found[(string) $r['remote_id']];
                            $r['image_url'] = $url;
                            $r['image_key'] = $url === '' ? '' : sha1($url);
                            // no photo to be had. hashed_key '-' means "looked" so it isn't asked for again each run
                            $wpdb->update($t, ['image_url' => $url, 'image_key' => $r['image_key'], 'hashed_key' => $url === '' ? '-' : ''], ['id' => (int) $r['id']]);
                        }
                    }
                    unset($r);
                }
            } catch (\Throwable $e) {
                set_transient(self::ETSY_OFF, 1, 6 * 3600); // the service may not allow that call, so no Etsy photos for 6 hours
            }
        }

        $done = 0;
        $left = false;
        foreach ($rows as $r) {
            $key = (string) $r['image_key'];
            if ($key === '' || (string) $r['hashed_key'] === $key) {
                continue;
            }
            if (microtime(true) > $deadline) {
                $left = true;
                break;
            }
            $hash = '';
            try {
                $hash = (string) self::dhash(self::bytes($r));
            } catch (\Throwable $e) {
                $hash = '';
            }
            $wpdb->update($t, ['image_hash' => $hash, 'hashed_key' => $key], ['id' => (int) $r['id']]);
            $done++;
        }
        if ($left) {
            Scheduler::photos_soon();
        }
        return $done;
    }
}
