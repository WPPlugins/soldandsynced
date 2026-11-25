<?php
declare(strict_types=1);

namespace SoldAndSynced\Channels;

defined('ABSPATH') || exit;

final class EbayXml
{
    public const NS = 'urn:ebay:apis:eBLBaseComponents';
    public const COMPAT = '1477';

    // error codes that mean the token is dead, gathered from years of eBay behaviour
    private const AUTH_CODES = ['21916984', '931', '16110', '932', '17470', '21916981', '21917053'];

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function envelope(string $call, string $inner): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><' . $call . 'Request xmlns="' . self::NS . '">' . $inner . '</' . $call . 'Request>';
    }

    public static function parse(string $xml): ?\SimpleXMLElement
    {
        if ($xml === '') {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $doc === false ? null : $doc;
    }

    // a path like 'Item/SellingStatus/QuantitySold', read through the eBay default namespace
    private static function node(?\SimpleXMLElement $el, string $path): ?\SimpleXMLElement
    {
        if ($el === null) {
            return null;
        }
        $cur = $el;
        foreach (explode('/', $path) as $part) {
            $children = $cur->children(self::NS);
            if (!isset($children->{$part})) {
                return null;
            }
            $cur = $children->{$part}[0];
        }
        return $cur;
    }

    public static function text(?\SimpleXMLElement $el, string $path): ?string
    {
        $cur = self::node($el, $path);
        if ($cur === null) {
            return null;
        }
        $v = trim((string) $cur);
        return $v === '' ? null : $v;
    }

    public static function attr(?\SimpleXMLElement $el, string $path, string $name): ?string
    {
        $cur = self::node($el, $path);
        if ($cur === null) {
            return null;
        }
        // attributes carry no namespace, so $cur['currencyID'] reads '' on a node fetched through the eBay namespace
        $v = trim((string) ($cur->attributes()[$name] ?? ''));
        return $v === '' ? null : $v;
    }

    public static function all(?\SimpleXMLElement $el, string $path): array
    {
        if ($el === null) {
            return [];
        }
        $parts = explode('/', $path);
        $last = array_pop($parts);
        $cur = $el;
        foreach ($parts as $part) {
            $children = $cur->children(self::NS);
            if (!isset($children->{$part})) {
                return [];
            }
            $cur = $children->{$part}[0];
        }
        $out = [];
        foreach ($cur->children(self::NS)->{$last} ?? [] as $node) {
            $out[] = $node;
        }
        return $out;
    }

    // ['ack' => string, 'code' => ?string, 'message' => ?string, 'auth' => bool, 'errors' => list]
    public static function status(?\SimpleXMLElement $doc): array
    {
        if ($doc === null) {
            return ['ack' => 'Failure', 'code' => null, 'message' => 'unreadable response', 'auth' => false, 'errors' => []];
        }
        $ack = self::text($doc, 'Ack') ?? 'Failure';
        $errors = [];
        foreach (self::all($doc, 'Errors') as $e) {
            $errors[] = [
                'code' => self::text($e, 'ErrorCode'),
                'severity' => self::text($e, 'SeverityCode'),
                'message' => self::text($e, 'LongMessage') ?? self::text($e, 'ShortMessage'),
            ];
        }
        $first = null;
        foreach ($errors as $e) {
            if (($e['severity'] ?? '') === 'Error') {
                $first = $e;
                break;
            }
        }
        $first ??= $errors[0] ?? null;
        $msg = strtolower((string) ($first['message'] ?? ''));
        $auth = $first !== null && (
            in_array((string) $first['code'], self::AUTH_CODES, true)
            || str_contains($msg, 'hard expired')
            || (str_contains($msg, 'auth token') && str_contains($msg, 'expired'))
            || str_contains($msg, 'user needs to generate a new token')
            || str_contains($msg, 'iaf token')
        );
        return ['ack' => $ack, 'code' => $first['code'] ?? null, 'message' => $first['message'] ?? null, 'auth' => $auth, 'errors' => $errors];
    }

    // QuantityAvailable when eBay sends it, else Quantity - QuantitySold
    public static function available(?\SimpleXMLElement $doc): ?int
    {
        $avail = self::text($doc, 'Item/QuantityAvailable');
        if ($avail !== null && is_numeric($avail)) {
            return (int) $avail;
        }
        $qty = self::text($doc, 'Item/Quantity');
        if ($qty === null || !is_numeric($qty)) {
            return null;
        }
        $sold = self::text($doc, 'Item/SellingStatus/QuantitySold');
        return max(0, (int) $qty - (int) ($sold ?? 0));
    }

    // GetItem's Active, Completed or Ended, lower-cased
    public static function listing_status(?\SimpleXMLElement $doc): string
    {
        return strtolower(self::text($doc, 'Item/SellingStatus/ListingStatus') ?? 'unknown');
    }

    public static function has_variations(?\SimpleXMLElement $doc): bool
    {
        return count(self::all($doc, 'Item/Variations/Variation')) > 0;
    }
}
