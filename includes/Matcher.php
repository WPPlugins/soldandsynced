<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// match suggestions a person accepts, by the same title or one cut off at its channel's limit, with the first
// photo as a second opinion. no WordPress or database here, and nothing here overwrites a SKU
final class Matcher
{
    public const ORDER = ['wc', 'etsy', 'ebay'];

    // eBay titles stop at 80 characters and Etsy's at 140, so one near that may have been cut to fit
    private const LIMITS = ['ebay' => 80, 'etsy' => 140];
    private const NEAR_LIMIT = 5;

    // a gap above this share of the higher price un-ticks a suggestion
    public const PRICE_GAP = 0.25;

    // an apostrophe joins rather than splits, so "1950's" is "1950s"
    public static function key(string $title): string
    {
        $s = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/[\'`\x{2018}\x{2019}]+/u', '', $s) ?? ''; // null: not valid UTF-8, nothing to compare
        $s = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $s) ?? '';
        $s = preg_replace('/\s+/u', ' ', $s) ?? '';
        return trim($s);
    }

    // hashed so grouping is the same on every database, whatever its collation
    public static function key_hash(string $title): string
    {
        $key = self::key($title);
        return $key === '' ? '' : sha1($key);
    }

    public static function ref(array $row): string
    {
        return $row['channel'] . ':' . $row['remote_id'];
    }

    // the way the link map compares SKUs
    private static function sku_key(string $sku): string
    {
        return mb_strtolower(trim($sku), 'UTF-8');
    }

    // $opt: prefix (new SKU start), rejected (group keys said not the same), busy (refs whose SKU is being written).
    // gives suggested groups, why (ref => several, different, rejected, waits or writing) and rows (ids whose photo has a say)
    public static function buckets(array $rows, array $opt = []): array
    {
        $prefix = (string) ($opt['prefix'] ?? 'SS-');
        $rejected = (array) ($opt['rejected'] ?? []);
        $busy = (array) ($opt['busy'] ?? []);
        $rows = array_values($rows);
        $why = [];
        $same = [];
        $cut = [];
        $paired = [];
        $photo_rows = [];

        // key hash => channel => row numbers
        $clusters = [];
        $blanks = 0;
        foreach ($rows as $i => $r) {
            if ((string) $r['key_hash'] === '') {
                continue;
            }
            $clusters[$r['key_hash']][$r['channel']][] = $i;
            $blanks += (string) $r['sku'] === '' ? 1 : 0;
        }
        if ($blanks === 0) {
            return ['suggested' => [], 'why' => [], 'rows' => []];
        }

        $offer = static function (array $group) use (&$why, $rejected, $busy): ?array {
            $targets = $group['writes'];
            foreach ($targets as $ref) {
                if (isset($busy[$ref])) {
                    foreach ($targets as $t) {
                        $why[$t] = ['code' => 'writing'];
                    }
                    return null;
                }
            }
            if (isset($rejected[$group['key']])) {
                foreach ($targets as $t) {
                    $why[$t] = ['code' => 'rejected', 'key' => $group['key']];
                }
                return null;
            }
            return $group;
        };

        // a cluster on its own is 'none' (nothing to do), 'suggest', 'several' or 'different'
        $state = [];
        foreach ($clusters as $hash => $chans) {
            $all = array_merge(...array_values($chans));
            $open = array_values(array_filter($all, static fn($i) => (string) $rows[$i]['sku'] === ''));
            if (count($chans) < 2 || !$open) {
                $state[$hash] = 'none';
                continue;
            }
            foreach ($all as $i) {
                $photo_rows[] = (int) ($rows[$i]['id'] ?? 0);
            }
            if (max(array_map('count', $chans)) > 1) {
                $state[$hash] = 'several';
                // photos that pair them one to one settle which is which, the rest can't be told apart
                $settled = [];
                foreach (self::pair_by_photo(array_map(static fn($i) => $rows[$i], $all)) as $members) {
                    $group = self::group('photo', $members, $prefix);
                    if ($group === null) {
                        continue;
                    }
                    foreach ($members as $m) {
                        $settled[self::ref($m)] = true;
                    }
                    $group = $offer($group);
                    if ($group !== null) {
                        $paired[] = $group;
                    }
                }
                foreach ($open as $i) {
                    if (!isset($settled[self::ref($rows[$i])])) {
                        $why[self::ref($rows[$i])] = ['code' => 'several', 'count' => count($all)];
                    }
                }
                continue;
            }
            $members = array_map(static fn($i) => $rows[$i], $all);
            $group = self::group('same', $members, $prefix);
            if ($group === null) {
                $state[$hash] = 'different';
                $skus = array_values(array_unique(array_filter(array_column($members, 'sku'), static fn($s) => (string) $s !== '')));
                foreach ($open as $i) {
                    $why[self::ref($rows[$i])] = ['code' => 'different', 'skus' => $skus];
                }
                continue;
            }
            $state[$hash] = 'suggest';
            $group = $offer($group);
            if ($group !== null) {
                $same[] = $group;
            }
        }

        // a cut-off title is a listing alone under its title, at its channel's limit, whose title starts one other title
        $shorts = [];
        foreach ($rows as $i => $r) {
            $limit = self::LIMITS[$r['channel']] ?? 0;
            $hash = (string) $r['key_hash'];
            if ($limit === 0 || $hash === '' || mb_strlen((string) $r['title'], 'UTF-8') < $limit - self::NEAR_LIMIT) {
                continue;
            }
            if (count($clusters[$hash]) === 1 && count($clusters[$hash][$r['channel']]) === 1) {
                $shorts[] = $i;
            }
        }
        if ($shorts) {
            $key_of = [];
            $sorted = [];   // channel => every distinct key on it, sorted
            $on = [];       // channel => key => how many listings
            foreach ($rows as $i => $r) {
                if ((string) $r['key_hash'] === '') {
                    continue;
                }
                $k = self::key((string) $r['title']);
                $key_of[$i] = $k;
                $on[$r['channel']][$k] = ($on[$r['channel']][$k] ?? 0) + 1;
            }
            foreach ($on as $c => $keys) {
                $sorted[$c] = array_map('strval', array_keys($keys));
                sort($sorted[$c], SORT_STRING);
            }
            $attach = []; // long title's key hash => short row numbers
            foreach ($shorts as $i) {
                $c = $rows[$i]['channel'];
                $k = $key_of[$i];
                $longer = [];
                foreach ($sorted as $other => $keys) {
                    if ($other !== $c) {
                        foreach (self::extensions($keys, $k) as $x) {
                            $longer[$x] = true;
                        }
                    }
                }
                if (count($longer) !== 1) {
                    continue; // none, or more than one title it could be the start of
                }
                $long = (string) array_key_first($longer);
                $hash = sha1($long);
                $chans = $clusters[$hash] ?? [];
                if (!$chans || isset($chans[$c]) || max(array_map('count', $chans)) > 1) {
                    continue;
                }
                // the other way round, this must be the only listing on its channel that the long title starts with
                $starts = 0;
                for ($p = strlen($long) - 1; $p >= 1 && $starts < 2; $p--) {
                    $starts += $on[$c][substr($long, 0, $p)] ?? 0;
                }
                if ($starts !== 1) {
                    continue;
                }
                if ($state[$hash] === 'suggest') {
                    if ((string) $rows[$i]['sku'] === '') {
                        $why[self::ref($rows[$i])] = ['code' => 'waits'];
                    }
                    continue; // the longer title's own match comes first, this one follows once it has a SKU
                }
                if ($state[$hash] === 'none') {
                    $attach[$hash][] = $i;
                }
            }
            foreach ($attach as $hash => $short_rows) {
                $channels = array_map(static fn($i) => $rows[$i]['channel'], $short_rows);
                if (count($channels) !== count(array_unique($channels))) {
                    continue;
                }
                $members = array_map(static fn($i) => $rows[$i], array_merge(array_merge(...array_values($clusters[$hash])), $short_rows));
                $group = self::group('cutoff', $members, $prefix);
                if ($group === null) {
                    continue;
                }
                foreach ($members as $m) {
                    $photo_rows[] = (int) ($m['id'] ?? 0);
                }
                $group = $offer($group);
                if ($group !== null) {
                    $cut[] = $group;
                }
            }
        }

        $by_title = static fn(array $a, array $b): int => strcmp(self::key((string) $a['title']), self::key((string) $b['title'])) ?: strcmp($a['id'], $b['id']);
        usort($same, $by_title);
        usort($paired, $by_title);
        usort($cut, $by_title);
        return ['suggested' => array_merge($same, $paired, $cut), 'why' => $why, 'rows' => array_values(array_unique(array_filter($photo_rows)))];
    }

    // 'same', 'differ', or null when the first photos can't say
    public static function photo(array $members): ?string
    {
        $hashes = array_values(array_filter(array_map(static fn(array $m): string => (string) ($m['image_hash'] ?? ''), $members), static fn(string $h): bool => $h !== ''));
        if (count($hashes) < 2) {
            return null;
        }
        $same = true;
        for ($i = 0; $i < count($hashes); $i++) {
            for ($j = $i + 1; $j < count($hashes); $j++) {
                $d = Photos::distance($hashes[$i], $hashes[$j]);
                if ($d === null) {
                    return null;
                }
                if ($d >= Photos::DIFFER) {
                    return 'differ';
                }
                $same = $same && $d <= Photos::SAME;
            }
        }
        return $same ? 'same' : null;
    }

    // listings sharing a title, several on one channel, split into sets the photos pair one to one: one listing per
    // channel, all the same photo, and no listing outside the set with it
    private static function pair_by_photo(array $rows): array
    {
        $n = count($rows);
        $parent = range(0, $n - 1);
        $find = static function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) {
                $i = $parent[$i] = $parent[$parent[$i]];
            }
            return $i;
        };
        $same = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = (string) ($rows[$i]['image_hash'] ?? '');
                $b = (string) ($rows[$j]['image_hash'] ?? '');
                $d = $a !== '' && $b !== '' ? Photos::distance($a, $b) : null;
                if ($d !== null && $d <= Photos::SAME) {
                    $same[$i][$j] = $same[$j][$i] = true;
                    $parent[$find($i)] = $find($j);
                }
            }
        }
        $sets = [];
        for ($i = 0; $i < $n; $i++) {
            $sets[$find($i)][] = $i;
        }
        $out = [];
        foreach ($sets as $set) {
            $channels = array_map(static fn(int $i): string => (string) $rows[$i]['channel'], $set);
            if (count($set) < 2 || count($channels) !== count(array_unique($channels))) {
                continue; // alone, or two listings of one channel with the same photo
            }
            foreach ($set as $i) {
                foreach ($set as $j) {
                    if ($i !== $j && !isset($same[$i][$j])) {
                        continue 3; // a chain, not a set. a looks like b and b like c, but a doesn't look like c
                    }
                }
            }
            $out[] = array_map(static fn(int $i): array => $rows[$i], $set);
        }
        return $out;
    }

    // at most two, since one is a match and two is "can't tell"
    private static function extensions(array $sorted, string $key): array
    {
        $lo = 0;
        $hi = count($sorted);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if (strcmp($sorted[$mid], $key) < 0) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        $out = [];
        $len = strlen($key);
        for ($j = $lo; $j < count($sorted) && count($out) < 2 && strncmp($sorted[$j], $key, $len) === 0; $j++) {
            if ($sorted[$j] !== $key) {
                $out[] = $sorted[$j];
            }
        }
        return $out;
    }

    // null when its listings carry more than one SKU or none lacks one. keys: id, key, rule, title, members, sku,
    // new, from, writes, ticked, gap, photo. id changes with anything about the group, key is its listings only
    public static function group(string $rule, array $members, string $prefix = 'SS-'): ?array
    {
        usort($members, static fn(array $a, array $b): int => array_search($a['channel'], self::ORDER, true) <=> array_search($b['channel'], self::ORDER, true));
        $skus = [];
        $writes = [];
        $from = [];
        $refs = [];
        $parts = [];
        $title = '';
        foreach ($members as $m) {
            $sku = trim((string) $m['sku']);
            $refs[] = self::ref($m);
            $parts[] = self::ref($m) . ':' . self::sku_key($sku);
            if ($sku === '') {
                $writes[] = self::ref($m);
            } else {
                $skus[self::sku_key($sku)] ??= $sku; // spelled as the first channel in order has it (the store's, if it has one)
                $from[] = $m['channel'];
            }
            if (mb_strlen((string) $m['title'], 'UTF-8') > mb_strlen($title, 'UTF-8')) {
                $title = (string) $m['title'];
            }
        }
        if (count($skus) > 1 || !$writes) {
            return null;
        }
        $new = !$skus;
        if ($new) {
            $store = array_values(array_filter($members, static fn($m) => $m['channel'] === 'wc'));
            $sku = $prefix . ($store ? $store[0]['remote_id'] : $members[0]['remote_id']);
        } else {
            $sku = (string) reset($skus);
        }
        $gap = self::price_gap($members);
        $photo = self::photo($members);
        $waiting = (bool) array_filter($members, static fn(array $m): bool => !empty($m['photo_pending'])); // ticked only once photos had their say
        sort($refs, SORT_STRING);
        sort($parts, SORT_STRING);
        return [
            'id' => sha1($rule . '|' . self::sku_key($sku) . '|' . implode('|', $parts)),
            'key' => sha1(implode('|', $refs)),
            'rule' => $rule,
            'title' => $title,
            'members' => $members,
            'sku' => $sku,
            'new' => $new,
            'from' => $from,
            'writes' => $writes,
            'ticked' => $rule === 'same' && ($gap === null || $gap <= self::PRICE_GAP) && $photo !== 'differ' && !$waiting,
            'gap' => $gap,
            'photo' => $photo,
        ];
    }

    // as a share of the higher price, within one currency. null when there's nothing to compare
    public static function price_gap(array $members): ?float
    {
        $by_currency = [];
        foreach ($members as $m) {
            if (($m['price'] ?? null) !== null && (float) $m['price'] > 0) {
                $by_currency[strtoupper((string) ($m['currency'] ?? ''))][] = (float) $m['price'];
            }
        }
        $gap = null;
        foreach ($by_currency as $prices) {
            if (count($prices) > 1) {
                $gap = max($gap ?? 0.0, (max($prices) - min($prices)) / max($prices));
            }
        }
        return $gap;
    }
}
