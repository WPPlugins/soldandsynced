<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// the same markup as the Bridge's brand-email.ts, byte for byte (tests/fixtures/email-golden.html checks both)
final class Email
{
    private const SERIF = "Newsreader,'Iowan Old Style','Palatino Linotype',Georgia,serif";
    private const SANS = "'Plus Jakarta Sans',-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    private const MONO = 'ui-monospace,SFMono-Regular,Menlo,Consolas,monospace';
    private const TONES = [
        'ok' => ['#e3efdc', '#1b5e20'],
        'problem' => ['#f6dcdc', '#b71c1c'],
        'warn' => ['#f8e4d4', '#a33f00'],
        'info' => ['#f1e3c4', '#8a6934'],
    ];

    // values are plain text, escaped here. keys: subject, preheader, tone (ok|problem|warn|info), eyebrow, heading,
    // paragraphs[], code, facts[[label, value]], steps[], button{label, url}, notes[], footer[{text, url?}]
    public static function html(array $m): string
    {
        $sans = self::SANS;
        [$soft, $ink] = self::TONES[$m['tone'] ?? 'info'] ?? self::TONES['info'];
        $card = '';
        if (($m['eyebrow'] ?? '') !== '') {
            $card .= '<span style="display:inline-block;padding:4px 10px;border-radius:999px;background:' . $soft . ';color:' . $ink . ";font:700 11px/1.4 {$sans};letter-spacing:.12em;text-transform:uppercase\">" . self::e($m['eyebrow']) . '</span>';
        }
        if (($m['heading'] ?? '') !== '') {
            $card .= '<h1 style="margin:14px 0 12px;font:600 26px/1.22 ' . self::SERIF . ';color:#182c4e;letter-spacing:-.01em">' . self::e($m['heading']) . '</h1>';
        }
        foreach ((array) ($m['paragraphs'] ?? []) as $p) {
            $card .= "<p style=\"margin:0 0 16px;font:16px/1.6 {$sans};color:#09111e\">" . self::br($p) . '</p>';
        }
        if (($m['code'] ?? '') !== '') {
            $card .= '<div style="margin:4px 0 20px;padding:14px 16px;background:#f4ead6;border:1px solid #e4d8bf;border-radius:8px;font:600 18px/1.4 ' . self::MONO . ';color:#09111e;word-break:break-all">' . self::e($m['code']) . '</div>';
        }
        $facts = (array) ($m['facts'] ?? []);
        if ($facts !== []) {
            $card .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0 20px;background:#f4ead6;border-radius:8px">';
            foreach (array_values($facts) as $i => [$label, $value]) {
                $card .= '<tr><td style="padding:12px 16px' . ($i > 0 ? ';border-top:1px solid #e4d8bf' : '') . "\"><div style=\"font:700 11px/1.4 {$sans};letter-spacing:.12em;text-transform:uppercase;color:#8a6934\">" . self::e($label) . "</div><div style=\"margin-top:2px;font:600 15px/1.5 {$sans};color:#09111e;word-break:break-word\">" . self::br($value) . '</div></td></tr>';
            }
            $card .= '</table>';
        }
        $steps = (array) ($m['steps'] ?? []);
        if ($steps !== []) {
            $card .= "<ol style=\"margin:0 0 20px;padding:0 0 0 22px;font:16px/1.6 {$sans};color:#09111e\">";
            foreach ($steps as $s) {
                $card .= '<li style="margin:0 0 8px">' . self::e($s) . '</li>';
            }
            $card .= '</ol>';
        }
        if (!empty($m['button']['url'])) {
            $card .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 4px"><tr><td style="background:#182c4e;border-radius:8px"><a href="' . self::e($m['button']['url']) . "\" style=\"display:inline-block;padding:14px 24px;font:600 15px/1.2 {$sans};color:#faf2e1;text-decoration:none;border-radius:8px\">" . self::e($m['button']['label'] ?? 'Open') . '</a></td></tr></table>';
        }
        $notes = (array) ($m['notes'] ?? []);
        if ($notes !== []) {
            $card .= "<p style=\"margin:20px 0 0;padding-top:16px;border-top:1px solid #e4d8bf;font:14px/1.6 {$sans};color:#55677a\">" . implode('<br>', array_map(static fn($n): string => self::br($n), $notes)) . '</p>';
        }
        $foot = [];
        foreach ((array) ($m['footer'] ?? []) as $f) {
            $foot[] = !empty($f['url'])
                ? '<a href="' . self::e($f['url']) . '" style="color:#182c4e;text-decoration:underline">' . self::e($f['text']) . '</a>'
                : self::e($f['text']);
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light only"><title>' . self::e($m['subject'] ?? '') . '</title></head>'
            . '<body style="margin:0;padding:0;background:#faf2e1;-webkit-text-size-adjust:100%">'
            . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#faf2e1">' . self::e($m['preheader'] ?? '') . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#faf2e1"><tr><td align="center" style="padding:28px 12px 40px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px">'
            . '<tr><td style="padding:0 4px 16px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td style="vertical-align:middle;font:600 24px/1.2 ' . self::SERIF . ';color:#182c4e;letter-spacing:-.01em">Sold and Synced</td></tr></table></td></tr>'
            // the site's double rule: 1px gold, 2px gap, 1px pale gold
            . '<tr><td style="height:1px;line-height:1px;font-size:1px;background:#b5935a">&nbsp;</td></tr><tr><td style="height:2px;line-height:2px;font-size:2px">&nbsp;</td></tr><tr><td style="height:1px;line-height:1px;font-size:1px;background:#d8c39e">&nbsp;</td></tr><tr><td style="height:24px;line-height:24px;font-size:24px">&nbsp;</td></tr>'
            . '<tr><td style="background:#fffcf5;border:1px solid #e4d8bf;border-radius:12px;padding:28px 26px">' . $card . '</td></tr>'
            . ($foot !== [] ? "<tr><td style=\"padding:20px 8px 0;font:12px/1.6 {$sans};color:#55677a\">" . implode('<br>', $foot) . '</td></tr>' : '')
            . '</table></td></tr></table></body></html>';
    }

    // matches the Bridge's escapeHtml, so both sides write identical bytes
    private static function e(mixed $s): string
    {
        return strtr((string) $s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }

    private static function br(mixed $s): string
    {
        return str_replace("\n", '<br>', self::e($s));
    }
}
