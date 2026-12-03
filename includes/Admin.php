<?php
declare(strict_types=1);

namespace SoldAndSynced;

use SoldAndSynced\Channels\Ebay;
use SoldAndSynced\Channels\Registry;

defined('ABSPATH') || exit;

// every form posts to admin-post.php with a nonce and a manage_woocommerce check
final class Admin
{
    public const SLUG = 'soldandsynced';
    private const CAP = 'manage_woocommerce';

    // so the styles load on this page only
    private static string $hook = '';

    // below WooCommerce and Products, above Appearance at 60
    private const MENU_POSITION = 56.5;

    // inline rather than a file, so there's nothing to fetch and nothing to cache-bust
    private const CSS = '.soldandsynced .sns-head{margin:10px 0 0}'
        . '.soldandsynced .sns-brand{display:flex;align-items:center;gap:10px}'
        . '.soldandsynced .sns-title{min-width:0}'
        . '.soldandsynced .sns-titlerow{display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px}'
        . '.soldandsynced .sns-brand h1{margin:0;padding:0}'
        . '.soldandsynced .sns-mark{width:32px;height:32px;flex:none}'
        . '.soldandsynced .sns-conn{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:10px 0 0}'
        . '.soldandsynced .sns-tagline{margin:2px 0 0;font-size:14px;line-height:1.4;color:#3c434a}'
        . '.soldandsynced .sns-next{font-size:12px;color:#646970;white-space:nowrap}'
        . '.soldandsynced .sns-pill{display:inline-block;padding:1px 9px;border-radius:999px;font-size:12px;line-height:20px;font-weight:600;white-space:nowrap;vertical-align:middle;background:#f0f0f1;color:#3c434a}'
        . '.soldandsynced .sns-pill.is-ok{background:#e3efdc;color:#1b5e20}'
        . '.soldandsynced .sns-pill.is-warn{background:#fcefe4;color:#a33f00}'
        . '.soldandsynced .sns-pill.is-error{background:#fbe9e9;color:#b71c1c}'
        . '.soldandsynced .sns-pill.is-brand{background:#e8ecf3;color:#182c4e}'
        . '.soldandsynced .sns-badge{display:inline-flex;align-items:center;gap:6px;padding:2px 10px;border:1px solid #dcdcde;border-radius:999px;background:#fff;font-size:12px;line-height:20px;color:#50575e;white-space:nowrap}'
        . '.soldandsynced .sns-badge:before{content:"";width:8px;height:8px;border-radius:50%;background:#a7aaad;flex:none}'
        . '.soldandsynced .sns-badge.is-ok:before{background:#1b5e20}'
        . '.soldandsynced .sns-badge.is-warn:before{background:#a33f00}'
        . '.soldandsynced .sns-badge.is-error:before{background:#b71c1c}'
        . '.soldandsynced .sns-badge strong{color:#1d2327}'
        . '.soldandsynced .sns-mode{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;background:#fff;border:1px solid #dcdcde;border-left:4px solid #1b5e20;padding:8px 14px;margin:12px 0}'
        . '.soldandsynced .sns-mode.is-preview{border-left-color:#dba617;background:#fff8e5}.soldandsynced .sns-mode.is-review{border-left-color:#2271b1;background:#f0f6fc}'
        . '.soldandsynced .sns-mode>span{flex:1 1 320px}.soldandsynced .sns-mode form{margin:0}'
        // one button size outside tables, wide enough that stacked ones line up. small ones are for table rows
        . '.soldandsynced .button:where(:not(.button-small,.button-link,.button-link-delete)){min-width:11em;justify-content:center;text-align:center}'
        . '.soldandsynced .sns-filters .button,.soldandsynced form[method="get"] .button,.soldandsynced table .button{min-width:0}'
        // approve and skip side by side at one width, the per-SKU approve under both
        . '.soldandsynced .sns-rowact{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px;width:max-content;min-width:132px;margin-top:6px}.soldandsynced .sns-rowact:empty{display:none}.soldandsynced .sns-rowact.is-one{grid-template-columns:1fr}'
        . '.soldandsynced .sns-act tbody.sns-sale td{border-top:1px solid #f0f0f1}.soldandsynced .sns-act tbody.sns-sale tr:first-child td{border-top:1px solid #c3c4c7}'
        . '.soldandsynced .sns-act tbody.sns-sale:nth-of-type(even) td{background:#f6f7f7}'
        . '.soldandsynced .sns-rowact form{margin:0}.soldandsynced .sns-rowact .button{width:100%;justify-content:center;text-align:center}'
        . '.soldandsynced .sns-rowact form:nth-child(3){grid-column:1/-1}'
        . '.soldandsynced .sns-scroll{overflow-x:auto}.soldandsynced .sns-act td.sns-item{min-width:160px}.soldandsynced .sns-act td.sns-change{min-width:120px}.soldandsynced .sns-act .sns-sku{white-space:nowrap}'
        . '.soldandsynced .sns-ok-text{color:#1b5e20}'
        . '.soldandsynced .sns-warn-text{color:#a33f00}'
        . '.soldandsynced .sns-error-text{color:#b71c1c}'
        . '.soldandsynced .sns-nowrap{white-space:nowrap}'
        . '.soldandsynced .sns-card{background:#fff;border:1px solid #dcdcde;padding:2px 18px 16px;margin:0 0 16px}'
        . '.soldandsynced .sns-card>h2:first-child{margin:14px 0 10px}'
        . '.soldandsynced .sns-steps{padding:0}'
        . '.soldandsynced .sns-step{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:4px 12px;align-items:start;padding:10px 18px;border-top:1px solid #f0f0f1}'
        . '.soldandsynced .sns-step:first-child{border-top:0}'
        // only the step's own line loses its marker since "Details" says it opens. what opens under it keeps its triangles
        . '.soldandsynced .sns-step>details>summary{cursor:pointer;line-height:26px;list-style:none}'
        . '.soldandsynced .sns-step>details>summary::-webkit-details-marker{display:none}'
        . '.soldandsynced .sns-step-body summary{cursor:pointer;display:list-item}'
        . '.soldandsynced .sns-step-line{line-height:26px}'
        . '.soldandsynced .sns-step-label{display:inline-block;min-width:80px;color:#1d2327}'
        . '.soldandsynced .sns-tick{display:inline-block;width:20px;color:#1b5e20;font-weight:700}'
        . '.soldandsynced .sns-tick.is-off{color:#8c8f94}'
        . '.soldandsynced .sns-more{display:inline-block;margin-left:10px;padding:0 8px;border:1px solid #2271b1;border-radius:3px;background:#fff;color:#2271b1;font-size:12px;line-height:20px;white-space:nowrap}.soldandsynced summary:hover .sns-more{background:#f0f6fc}'
        . '.soldandsynced details[open] .sns-more-show,.soldandsynced details:not([open]) .sns-more-hide{display:none}'
        . '.soldandsynced .sns-step-body{margin:4px 0 6px 20px}'
        . '.soldandsynced .sns-step-act{line-height:26px}'
        . '.soldandsynced .sns-filters{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:0 0 10px}'
        . '.soldandsynced .sns-filters select{vertical-align:middle;min-width:150px}'
        . '.soldandsynced .sns-act td{vertical-align:top}'
        . '.soldandsynced .sns-reason{display:block;margin-top:4px;font-size:12px;line-height:1.5;color:#50575e}'
        . '.soldandsynced .sns-sku{font-size:12px;padding:1px 5px}'
        . '.soldandsynced .sns-prefix{margin:0 0 14px}'
        . '.soldandsynced .sns-actionbar{position:sticky;top:32px;z-index:5;display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;background:#fff;border:1px solid #c3c4c7;border-bottom:0;padding:10px 12px}'
        . '.soldandsynced .sns-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;margin:12px 0 0}'
        . '.soldandsynced .sns-actions form{margin:0}'
        . '.soldandsynced h2.sns-h{margin:28px 0 10px}'
        . '.soldandsynced .sns-table.is-fixed{table-layout:fixed}'
        . '.soldandsynced .sns-table col.sns-c-check{width:32px}'
        . '.soldandsynced .sns-table col.sns-c-on{width:64px}'
        . '.soldandsynced .sns-table col.sns-c-price{width:112px}'
        . '.soldandsynced .sns-table col.sns-c-qty{width:56px}'
        . '.soldandsynced .sns-table col.sns-c-sku{width:150px}'
        . '.soldandsynced .sns-table col.sns-c-act{width:160px}'
        . '.soldandsynced .sns-table td,.soldandsynced .sns-table th{vertical-align:middle}'
        . '.soldandsynced .sns-table thead th{white-space:nowrap}'
        . '.soldandsynced .sns-listing{display:flex;align-items:center;gap:10px}'
        . '.soldandsynced .sns-listing>span{min-width:0}'
        . '.soldandsynced .sns-ttl,.soldandsynced .sns-note{display:block}'
        . '.soldandsynced .sns-ttl{color:#1d2327}'
        . '.soldandsynced .sns-thumb{display:block;flex:none;box-sizing:border-box;width:36px;height:36px;object-fit:cover;border:1px solid #dcdcde;background:#f6f7f7}'
        . '.soldandsynced .sns-qty{font-size:14px;font-weight:600;color:#1d2327}'
        . '.soldandsynced .sns-table tr.sns-why>*{background:#eef1f6;border-top:1px solid #c3c4c7}'
        . '.soldandsynced .sns-table tr.sns-why th.check-column{padding:10px 0 0 10px}'
        . '.soldandsynced .sns-stats{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:0 0 12px}'
        . '.soldandsynced .sns-stat{display:inline-block;padding:2px 10px;border:1px solid #dcdcde;border-radius:999px;background:#fff;font-size:12px;line-height:20px;color:#50575e;white-space:nowrap;text-decoration:none}'
        . '.soldandsynced .sns-stat strong{color:#1d2327}'
        . '.soldandsynced a.sns-stat:hover,.soldandsynced a.sns-stat:focus{border-color:#2271b1;color:#2271b1}'
        . '.soldandsynced .sns-stat.is-ok strong{color:#1b5e20}'
        . '.soldandsynced .sns-stat.is-warn strong{color:#a33f00}'
        . '.soldandsynced .sns-stat.is-error strong{color:#b71c1c}'
        . '.soldandsynced .sns-kv th{width:190px;font-weight:600}'
        . '.soldandsynced .sns-why-line{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 12px}'
        . '.soldandsynced .sns-why-line label,.soldandsynced .sns-why-title{font-size:14px;font-weight:600;color:#1d2327;margin-right:8px}'
        . '.soldandsynced .sns-why-text{color:#182c4e}'
        . '.soldandsynced .sns-why-text:before{content:"";display:inline-block;width:3px;height:14px;background:#b5935a;margin-right:8px;vertical-align:-2px}'
        . '.soldandsynced .sns-none{display:inline-block;padding:1px 8px;border:1px dashed #c3c4c7;border-radius:3px;color:#646970;font-size:12px}'
        . '.soldandsynced .sns-skurow td{padding-bottom:12px}'
        . '.soldandsynced .sns-skurow input{vertical-align:middle}'
        . '.soldandsynced .sns-last{margin:0}'
        . '.soldandsynced .sns-last li{margin:0 0 4px}'
        . '@media screen and (max-width:782px){.soldandsynced .sns-actionbar{top:46px}.soldandsynced .sns-table.is-fixed{table-layout:auto}}'
        . '@media screen and (max-width:600px){.soldandsynced .sns-actionbar{top:0}}';

    // a confirm for any link or button with data-sns-confirm, so no markup needs an onclick
    private const JS = 'document.addEventListener("click",function(e){var t=e.target.closest?e.target.closest("[data-sns-confirm]"):null;if(t&&!window.confirm(t.getAttribute("data-sns-confirm")))e.preventDefault();});';

    // bulk actions have no confirm of their own, so ask before marking anything sold
    private const BULK_JS = '(function(ask){var f=document.getElementById("posts-filter");if(!f)return;f.addEventListener("submit",function(e){var b=e.submitter&&e.submitter.id==="doaction2"?"bottom":"top",s=document.getElementById("bulk-action-selector-"+b);if(s&&s.value==="soldandsynced_mark_sold"&&!window.confirm(ask))e.preventDefault();});})(%s);';

    private const MARK_CUT = '<mask id="sns-mark-cut" maskUnits="userSpaceOnUse" x="0" y="0" width="2048" height="2048">'
        . '<path d="M530.0 453.0L860.3 453.0A85 85 0 0 1 920.4 477.9L1570.0 1127.5A88 88 0 0 1 1570.0 1252.0L1253.7 1568.3A88 88 0 0 1 1129.3 1568.3L476.9 915.9A85 85 0 0 1 452.0 855.8L452.0 531.0A78 78 0 0 1 530.0 453.0Z" fill="#fff" stroke="#fff" stroke-width="87" stroke-linejoin="round"/>'
        . '<path d="M700.0 1302.5L1091.0 1302.5A88 88 0 0 0 1153.3 1152.3L897.7 896.7A88 88 0 0 1 960.0 746.5L1400.0 746.5" fill="none" stroke="#000" stroke-width="87"/>'
        . '<circle cx="644.5" cy="643.0" r="55.5" fill="#000"/></mask>';

    private const MARK = '<svg class="sns-mark" viewBox="390 390 1268 1268" aria-hidden="true" focusable="false"><defs>' . self::MARK_CUT . '</defs>'
        . '<rect x="0" y="0" width="2048" height="2048" fill="#182C4E" mask="url(#sns-mark-cut)"/>'
        . '<circle cx="644.5" cy="643.0" r="72.0" fill="none" stroke="#B5935A" stroke-width="33.0"/></svg>';

    // one colour and no ring, so WordPress can paint it to match the admin colour scheme
    private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="390 390 1268 1268" fill="#a7aaad"><defs>' . self::MARK_CUT . '</defs>'
        . '<rect x="0" y="0" width="2048" height="2048" mask="url(#sns-mark-cut)"/></svg>';

    // everything the helpers below build, so their already escaped HTML goes through wp_kses again where it's echoed
    private const KSES = [
        'a' => ['href' => true, 'class' => true, 'target' => true, 'rel' => true, 'aria-current' => true],
        'circle' => ['cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true],
        'code' => ['class' => true],
        'col' => ['class' => true],
        'colgroup' => [],
        'defs' => [],
        'div' => ['class' => true],
        'img' => ['src' => true, 'alt' => true, 'class' => true, 'width' => true, 'height' => true, 'loading' => true],
        'input' => ['type' => true, 'name' => true, 'value' => true, 'size' => true, 'maxlength' => true, 'aria-label' => true],
        'li' => [],
        'mask' => ['id' => true, 'maskunits' => true, 'x' => true, 'y' => true, 'width' => true, 'height' => true],
        'p' => ['class' => true],
        'path' => ['d' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linejoin' => true],
        'rect' => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'fill' => true, 'mask' => true],
        'span' => ['class' => true, 'aria-hidden' => true],
        'strong' => ['class' => true],
        'svg' => ['class' => true, 'viewbox' => true, 'aria-hidden' => true, 'focusable' => true],
        'table' => ['class' => true],
        'tbody' => ['class' => true],
        'td' => ['class' => true, 'colspan' => true],
        'th' => ['class' => true, 'scope' => true],
        'thead' => [],
        'tr' => ['class' => true],
        'ul' => ['class' => true],
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 60);
        add_filter('submenu_file', [self::class, 'submenu_file']);
        add_action('admin_enqueue_scripts', [self::class, 'styles']);
        add_action('admin_enqueue_scripts', [self::class, 'scripts']);
        add_action('admin_init', [self::class, 'maybe_handle_return']);
        add_action('admin_init', [self::class, 'privacy_text']);
        add_action('admin_notices', [self::class, 'banners']);
        add_filter('plugin_action_links_' . plugin_basename(SOLDANDSYNCED_FILE), [self::class, 'action_links']);
        add_filter('post_row_actions', [self::class, 'product_row_action'], 20, 2);
        add_filter('bulk_actions-edit-product', [self::class, 'product_bulk_action']);
        add_filter('handle_bulk_actions-edit-product', [self::class, 'handle_product_bulk'], 10, 3);
        foreach (['register', 'start', 'connect', 'disconnect', 'settings', 'mode', 'test_alert', 'poll_now', 'refresh_links', 'resolve', 'retry', 'unregister', 'log_csv', 'heartbeat', 'mark_sold', 'dismiss', 'copy_local', 'moved_here', 'match_apply', 'match_pair', 'sku_prefix', 'sku_retry', 'approve', 'skip', 'approve_all', 'pause'] as $a) {
            add_action('admin_post_soldandsynced_' . $a, [self::class, 'post_' . $a]);
        }
    }

    // what a store owner can copy into the site's privacy policy (Settings > Privacy > Policy Guide)
    public static function privacy_text(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        wp_add_privacy_policy_content('Sold and Synced', '<p>Sold and Synced keeps this store\'s stock the same on Etsy and eBay. To do that it reads orders and listings from Etsy and eBay, using the logins the store owner connects, and changes their quantities.</p>'
            . '<p>It keeps no buyer\'s name, email, address or payment details. Etsy\'s answers pass through the Sold and Synced service on the way and aren\'t stored or logged there.</p>'
            . '<p>The service gets this site\'s address, the email the store owner gave at setup and the state of the sync.</p>'
            . '<p>Privacy policy: <a href="https://soldandsynced.com/privacy">https://soldandsynced.com/privacy</a></p>');
    }

    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::url('setup')) . '">' . esc_html__('Settings', 'soldandsynced') . '</a>');
        return $links;
    }

    // "Mark sold everywhere" on the Products list, for in-person sales
    public static function product_row_action(array $actions, $post): array
    {
        if (!$post instanceof \WP_Post || $post->post_type !== 'product' || !current_user_can(self::CAP) || Settings::site_id() === '') {
            return $actions;
        }
        $product = wc_get_product($post->ID);
        if (!$product || !$product->is_type('simple')) {
            return $actions; // a variable, grouped or external product has no stock of its own to mark sold
        }
        // the time stamp names the sale, so the same link opened again (a prefetch, a reload) can't record it twice
        $url = wp_nonce_url(add_query_arg(['action' => 'soldandsynced_mark_sold', 'product' => $post->ID, 't' => time()], admin_url('admin-post.php')), 'soldandsynced_mark_sold');
        $actions['soldandsynced_mark_sold'] = '<a href="' . esc_url($url) . '" data-sns-confirm="' . esc_attr(Settings::is_active()
            ? 'Sold one in person? This takes one off here and updates Etsy and eBay.'
            : (Settings::in_review()
                ? 'Sold one in person? This takes one off here, and the Etsy and eBay changes wait for your OK in Activity.'
                : 'Preview: record this in-person sale and show what would change? Nothing on this store, Etsy or eBay is changed.')) . '">Mark sold everywhere</a>';
        return $actions;
    }

    public static function post_mark_sold(): void
    {
        self::guard('mark_sold');
        $id = isset($_GET['product']) ? (int) $_GET['product'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() checked the nonce
        $stamp = isset($_GET['t']) ? (int) $_GET['t'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guard() checked the nonce
        $r = $stamp > time() - 2 * 86400 && $stamp <= time() + 60
            ? Capture::mark_sold($id, 1, $stamp)
            : ['ok' => false, 'message' => 'That link is out of date. Reload the Products page and try again.'];
        self::flash($r['ok'] ? 'success' : 'error', $r['message']);
        wp_safe_redirect(wp_get_referer() ?: admin_url('edit.php?post_type=product'));
        exit;
    }

    // one of each checked product, one confirm
    public static function product_bulk_action(array $actions): array
    {
        if (current_user_can(self::CAP) && Settings::site_id() !== '') {
            $actions['soldandsynced_mark_sold'] = 'Mark sold everywhere';
        }
        return $actions;
    }

    // WordPress checked the list's own nonce (bulk-posts) before calling this
    public static function handle_product_bulk(string $redirect, string $action, array $ids): string
    {
        if ($action !== 'soldandsynced_mark_sold' || !current_user_can(self::CAP) || Settings::site_id() === '') {
            return $redirect;
        }
        if (Plugin::is_copy()) {
            self::flash('error', 'Nothing was marked sold: Sold and Synced is paused on this site because it is a copy of your store.');
            return $redirect;
        }
        $stamp = time();
        $done = [];
        $problems = [];
        foreach (array_map('intval', $ids) as $id) {
            $r = Capture::mark_sold($id, 1, $stamp);
            if ($r['ok']) {
                $done[] = $r['message'];
            } else {
                $problems[] = get_the_title($id) . ': ' . $r['message'];
            }
        }
        if (count($done) === 1 && !$problems) {
            self::flash('success', $done[0]);
            return $redirect;
        }
        $msg = $done ? sprintf('Marked %d sold.', count($done)) . ' ' . (Settings::is_active() ? 'Etsy and eBay will be updated in a minute or two.' : (Settings::in_review() ? 'The Etsy and eBay changes wait for your OK in Activity.' : 'Preview: nothing was changed. Activity shows what would change.')) : '';
        if ($problems) {
            $msg .= ($msg !== '' ? ' ' : '') . 'Not marked: ' . implode(' ', array_slice($problems, 0, 3)) . (count($problems) > 3 ? sprintf(' (and %d more)', count($problems) - 3) : '');
        }
        self::flash($problems ? 'error' : 'success', $msg);
        return $redirect;
    }

    // on this plugin's page, and on the Products list where the row and bulk actions are
    public static function scripts(string $hook_suffix = ''): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $products = $hook_suffix === 'edit.php' && $screen && $screen->id === 'edit-product' && current_user_can(self::CAP) && Settings::site_id() !== '';
        if (!$products && (self::$hook === '' || $hook_suffix !== self::$hook)) {
            return;
        }
        wp_register_script('soldandsynced-admin', false, [], SOLDANDSYNCED_VERSION, true);
        wp_enqueue_script('soldandsynced-admin');
        wp_add_inline_script('soldandsynced-admin', self::JS);
        if ($products) {
            $ask = Settings::is_active()
                ? 'Sold these in person? This takes one of each off here and updates Etsy and eBay.'
                : (Settings::in_review()
                    ? 'Sold these in person? This takes one of each off here, and the Etsy and eBay changes wait for your OK in Activity.'
                    : 'Preview: record these as sold in person and show what would change? Nothing on this store, Etsy or eBay is changed.');
            wp_add_inline_script('soldandsynced-admin', sprintf(self::BULK_JS, wp_json_encode($ask)));
        }
    }

    public static function url(string $tab = 'setup', array $args = []): string
    {
        // a typed '&' or '#' would cut the value short. ':' and '/' are safe in a query
        $args = array_map(static fn($v): string => str_replace(['%3A', '%2F'], [':', '/'], rawurlencode((string) $v)), $args);
        if ($args) {
            $args[self::VIEW_FIELD] = wp_create_nonce(self::VIEW_NONCE);
        }
        return add_query_arg(array_merge(['page' => self::SLUG, 'tab' => $tab], $args), admin_url('admin.php'));
    }

    // filter and paging values are read only with this nonce
    private const VIEW_NONCE = 'soldandsynced_view';
    private const VIEW_FIELD = '_sns';

    // the nonce check sits in each reader so Plugin Check sees it next to the read
    private static function view_arg(string $k): string
    {
        if (!current_user_can(self::CAP) || !isset($_GET[self::VIEW_FIELD], $_GET[$k]) || !is_string($_GET[self::VIEW_FIELD]) || !is_string($_GET[$k])
            || wp_verify_nonce(sanitize_text_field(wp_unslash($_GET[self::VIEW_FIELD])), self::VIEW_NONCE) === false) {
            return '';
        }
        return sanitize_text_field(wp_unslash($_GET[$k]));
    }

    // a list like with[etsy]=..., each value sanitized
    private static function view_list(string $k): array
    {
        if (!current_user_can(self::CAP) || !isset($_GET[self::VIEW_FIELD], $_GET[$k]) || !is_string($_GET[self::VIEW_FIELD]) || !is_array($_GET[$k])
            || wp_verify_nonce(sanitize_text_field(wp_unslash($_GET[self::VIEW_FIELD])), self::VIEW_NONCE) === false) {
            return [];
        }
        $out = [];
        foreach (array_map('sanitize_text_field', wp_unslash($_GET[$k])) as $key => $v) {
            if ($v !== '') {
                $out[sanitize_key((string) $key)] = $v;
            }
        }
        return $out;
    }

    private static function view_field(): void
    {
        echo '<input type="hidden" name="' . esc_attr(self::VIEW_FIELD) . '" value="' . esc_attr(wp_create_nonce(self::VIEW_NONCE)) . '">';
    }

    public static function menu(): void
    {
        if (current_user_can(self::CAP)) {
            Plugin::note_old_database(); // before the count, so a stale item isn't counted
        }
        $open = current_user_can(self::CAP) ? Attention::count_open() : 0;
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress takes a menu icon as a base64 data URI
        $icon = 'data:image/svg+xml;base64,' . base64_encode(self::MENU_ICON);
        self::$hook = (string) add_menu_page('Sold and Synced', 'Sold and Synced' . self::bubble($open), self::CAP, self::SLUG, [self::class, 'render'], $icon, self::MENU_POSITION);
        // the first item takes the page's slug, so the menu link opens the home tab and WordPress adds no duplicate
        $tabs = self::menu_tabs();
        $home = array_key_first($tabs);
        foreach ($tabs as $tab => $label) {
            add_submenu_page(self::SLUG, 'Sold and Synced', $label . ($tab === 'attention' ? self::bubble($open) : ''), self::CAP, $tab === $home ? self::SLUG : self::menu_slug($tab), [self::class, 'render']);
        }
    }

    // the home tab leads, so the menu's own link opens where the page does
    private static function menu_tabs(): array
    {
        $tabs = ['activity' => 'Activity', 'attention' => 'Attention', 'matches' => 'Matches', 'setup' => 'Setup'];
        $home = self::home_tab();
        return [$home => $tabs[$home]] + $tabs;
    }

    private static function menu_slug(string $tab): string
    {
        return 'admin.php?page=' . self::SLUG . '&tab=' . $tab;
    }

    // count bubble the way core marks Updates, nothing at 0
    private static function bubble(int $n): string
    {
        if ($n < 1) {
            return '';
        }
        /* translators: %s: number of open items */
        $words = sprintf(_n('%s item needs attention', '%s items need attention', $n, 'soldandsynced'), number_format_i18n($n));
        return ' <span class="update-plugins count-' . $n . '"><span class="plugin-count" aria-hidden="true">' . number_format_i18n($n) . '</span><span class="screen-reader-text">' . esc_html($words) . '</span></span>';
    }

    // WordPress marks the sub-item whose slug is the page's, so point it at the one for the open tab
    public static function submenu_file($file)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a menu item to highlight
        if (!isset($_GET['page']) || sanitize_key(wp_unslash((string) $_GET['page'])) !== self::SLUG) {
            return $file;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : self::landing();
        $tabs = self::menu_tabs();
        if (!isset($tabs[$tab])) {
            return '';
        }
        return $tab === array_key_first($tabs) ? self::SLUG : self::menu_slug($tab);
    }

    public static function styles(string $hook_suffix = ''): void
    {
        if (self::$hook === '' || $hook_suffix !== self::$hook) {
            return;
        }
        wp_register_style('soldandsynced-admin', false, [], SOLDANDSYNCED_VERSION);
        wp_enqueue_style('soldandsynced-admin');
        wp_add_inline_style('soldandsynced-admin', self::CSS);
    }

    // Store, Etsy, eBay, the same names alerts and the log use
    private static function chan(string $channel): string
    {
        return Alerts::name($channel);
    }

    // $tone is ok, warn, error, brand, or '' for grey
    private static function pill(string $text, string $tone = ''): string
    {
        return '<span class="sns-pill' . ($tone !== '' ? ' is-' . esc_attr($tone) : '') . '">' . esc_html($text) . '</span>';
    }

    private static function flash(string $type, string $message): void
    {
        set_transient('soldandsynced_flash_' . get_current_user_id(), ['type' => $type, 'message' => $message], 120);
    }

    private static function take_flash(): ?array
    {
        $k = 'soldandsynced_flash_' . get_current_user_id();
        $f = get_transient($k);
        delete_transient($k);
        return is_array($f) ? $f : null;
    }

    private static function guard(string $action): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to do that.', 'soldandsynced'), 403);
        }
        check_admin_referer('soldandsynced_' . $action);
        if (Plugin::is_copy() && !in_array($action, ['copy_local', 'moved_here', 'settings', 'log_csv'], true)) {
            self::back('setup', 'error', 'Sold and Synced is paused on this site because it is a copy of your store. Use "This is a copy" below, or email support@soldandsynced.com if your store really moved here.');
        }
    }

    private static function back(string $tab, string $type = '', string $message = '', array $args = []): never
    {
        if ($message !== '') {
            self::flash($type, $message);
        }
        wp_safe_redirect(self::url($tab, $args));
        exit;
    }

    public static function maybe_handle_return(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        if ($page !== self::SLUG || empty($_GET['ss_return']) || empty($_GET['ss_provider']) || empty($_GET['ss_nonce'])) {
            return;
        }
        if (!current_user_can(self::CAP)) {
            return;
        }
        $provider = sanitize_key(wp_unslash((string) $_GET['ss_provider']));
        $ss_nonce = sanitize_key(wp_unslash((string) $_GET['ss_nonce']));
        // the first 10 characters are the wp_create_nonce() from Oauth::start()
        if (!in_array($provider, Settings::MARKETS, true) || strlen($ss_nonce) <= 10
            || wp_verify_nonce(substr(sanitize_text_field(wp_unslash((string) $_GET['ss_nonce'])), 0, 10), Oauth::return_action($provider)) === false) {
            self::back('setup', 'error', 'That sign-in link has expired or didn\'t start from this screen. Click Connect again.');
        }
        $raw = static fn(string $k): string => isset($_GET[$k]) ? sanitize_text_field(wp_unslash((string) $_GET[$k])) : '';
        $q = [
            'ss_provider' => $provider,
            'ss_nonce' => preg_match('/^[a-f0-9]{16,64}$/', $ss_nonce) ? $ss_nonce : '',
            'ss_code' => preg_match('/^[\x21-\x7E]{1,4096}$/', $raw('ss_code')) ? $raw('ss_code') : '',
            'ss_error' => preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $raw('ss_error')) ? $raw('ss_error') : '',
            'ss_sig' => preg_match('/^[a-f0-9]{64}$/', $raw('ss_sig')) ? $raw('ss_sig') : '',
        ];
        $r = Oauth::handle_return($q);
        // redirect so the one-time code never sits in the address bar or browser history
        self::back('setup', $r['ok'] ? 'success' : 'error', $r['message']);
    }

    // the Dashboard, Plugins, WooCommerce's own screens and this plugin's page, where a broken sync matters
    public static function banner_screen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return false;
        }
        $store = function_exists('wc_get_screen_ids') ? (array) wc_get_screen_ids() : [];
        return in_array($screen->id, ['dashboard', 'plugins', 'toplevel_page_' . self::SLUG], true) || in_array($screen->id, $store, true);
    }

    public static function banners(): void
    {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && $screen->id === 'edit-product' && ($flash = self::take_flash())) {
            echo '<div class="notice notice-' . esc_attr($flash['type'] === 'success' ? 'success' : 'error') . ' is-dismissible"><p>Sold and Synced: ' . esc_html((string) $flash['message']) . '</p></div>';
        }
        if (!self::banner_screen()) {
            return;
        }
        $own = $screen && $screen->id === 'toplevel_page_' . self::SLUG;
        // the plugin screens already say it in the mode box and on Activity
        if (!$own && Settings::in_review() && ($waiting = Runner::waiting_count()) > 0) {
            echo '<div class="notice notice-info"><p><strong>Sold and Synced: ' . esc_html(Runner::changes((int) $waiting)) . ' waiting for your OK.</strong> <a href="' . esc_url(self::url('activity')) . '">Approve or skip them in Activity</a>.</p></div>';
        }
        foreach (Alerts::banners() as $sig => $b) {
            $class = in_array($b['priority'] ?? '', ['urgent', 'high'], true) ? 'notice-error' : 'notice-warning';
            echo '<div class="notice ' . esc_attr($class) . '"><p><strong>Sold and Synced: ' . esc_html((string) $b['title']) . '</strong><br>' . nl2br(esc_html((string) $b['body'])) . '</p>';
            echo '<p>';
            if (!empty($b['button'])) {
                echo '<a class="button button-primary" href="' . esc_url((string) $b['button']['url']) . '">' . esc_html((string) $b['button']['label']) . '</a> ';
            }
            $dismiss = wp_nonce_url(add_query_arg(['action' => 'soldandsynced_dismiss', 'sig' => rawurlencode((string) $sig)], admin_url('admin-post.php')), 'soldandsynced_dismiss');
            echo '<a class="button" href="' . esc_url($dismiss) . '">Dismiss</a></p>';
            echo '</div>';
        }
    }

    public static function render(): void
    {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : self::landing(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tabs =['setup' => 'Setup', 'health' => 'Health', 'activity' => 'Activity', 'attention' => 'Attention (' . Attention::count_open() . ')', 'matches' => 'Matches'];
        // the technical log opens from Health, no tab of its own
        if (!isset($tabs[$tab]) && $tab !== 'log') {
            $tab = 'setup';
        }
        echo '<div class="wrap soldandsynced">';
        self::page_head();
        if (Plugin::is_copy()) {
            echo '<div class="notice notice-error inline" style="margin:12px 0"><p><strong>Paused: this looks like a copy of your store</strong> (a staging site, a test copy or a restored backup). This site (' . esc_html(home_url('/')) . ') isn\'t the one Sold and Synced was set up on, so nothing syncs here and your live listings are safe.</p><p>';
            self::button('copy_local', 'This is a copy (staging/test): forget the live store here', [], 'button button-primary');
            echo '</p><p class="description">If your live store really moved to this address, email support@soldandsynced.com and we\'ll move it for you. Then click:</p><p>';
            self::button('moved_here', 'My store moved here');
            echo '</p></div>';
        }
        if (!Plugin::is_copy()) {
            self::mode_box();
        }
        $flash = self::take_flash();
        if ($flash) {
            $type = $flash['type'] === 'success' ? 'success' : ($flash['type'] === 'error' ? 'error' : 'info');
            // "inline" keeps WordPress from moving it to the top of the page, away from what it's about
            echo '<div class="notice notice-' . esc_attr($type) . ' inline is-dismissible" style="margin:12px 0 16px"><p style="font-size:14px"><strong>' . ($type === 'success' ? '&#10003; ' : '') . esc_html((string) $flash['message']) . '</strong></p></div>';
        }
        // core moves other plugins' notices to just after this, so they sit under the whole header and above the tabs
        echo '<hr class="wp-header-end"><nav class="nav-tab-wrapper">';
        foreach ($tabs as $k => $label) {
            echo '<a class="nav-tab' . ($k === $tab || ($k === 'health' && $tab === 'log') ? ' nav-tab-active' : '') . '" href="' . esc_url(self::url($k)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav><div style="max-width:1100px;margin-top:16px">';
        match ($tab) {
            'health' => self::tab_health(),
            'activity' => self::tab_activity(),
            'attention' => self::tab_attention(),
            'matches' => self::tab_matches(),
            'log' => self::tab_log(),
            default => self::tab_setup(),
        };
        echo '</div><p class="description" style="margin-top:32px">The term \'Etsy\' is a trademark of Etsy, Inc. This Application uses Etsy\'s API, but is not endorsed or certified by Etsy. eBay is a trademark of eBay Inc. Support: <a href="mailto:support@soldandsynced.com">support@soldandsynced.com</a></p></div>';
    }

    // Activity once the store is Active and Setup's steps 1-3 need nothing, Setup until then. every redirect back
    // here names its tab, so this never overrides one
    private static function landing(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether a return from Connect is in the address
        if (!empty($_GET['ss_return'])) {
            return 'setup';
        }
        return self::home_tab();
    }

    // landing() without the Connect return, so the menu order doesn't change on those requests
    private static function home_tab(): string
    {
        $registered = Settings::site_id() !== '' && Settings::site_secret() !== null;
        return $registered && !Plugin::is_copy() && Settings::in_charge() && self::setup_done() !== null ? 'activity' : 'setup';
    }

    // only from what the plugin already keeps, no extra calls
    private static function page_head(): void
    {
        $state = Plugin::is_copy() ? self::pill('Paused', 'error') : (Settings::is_active() ? self::pill('Active', 'ok') : (Settings::in_review() ? self::pill('Review', 'brand') : self::pill('Preview', 'warn')));
        echo '<div class="sns-head"><div class="sns-brand">' . wp_kses(self::MARK, self::KSES) . '<div class="sns-title"><div class="sns-titlerow"><h1>Sold and Synced</h1>' . wp_kses($state, self::KSES) . '</div><p class="sns-tagline">One sells. Sync the rest.</p></div></div>';
        echo '<div class="sns-conn">';
        $registered = Settings::site_id() !== '' && Settings::site_secret() !== null;
        $lp = (array) Settings::get('last_poll_ok', []);
        $pf = (array) Settings::get('poll_failures', []);
        $af = (array) Settings::get('auth_failing', []);
        $any = false;
        $dead = $registered && !Plugin::is_copy() && Scheduler::queue_dead(); // worked out on page load, since a dead queue never reports itself
        $cron = $dead && Scheduler::cron_dead();
        foreach (['etsy', 'ebay'] as $p) {
            $checked = isset($lp[$p]) ? (int) $lp[$p] : null;
            if ($registered && $p === 'etsy' && !Settings::flag('etsy_enabled', false)) {
                [$tone, $text] = ['', 'not switched on yet'];
            } elseif (!Settings::is_connected($p)) {
                [$tone, $text] = ['', 'not connected'];
            } elseif (!empty($af[$p])) {
                [$tone, $text] = ['error', 'login rejected'];
            } elseif (Settings::paused($p)) {
                [$tone, $text] = ['warn', 'paused by you'];
            } elseif ((int) ($pf[$p] ?? 0) > 0) {
                [$tone, $text] = ['warn', 'last good check ' . self::ago($checked)];
                $any = true;
            } elseif ($dead) {
                [$tone, $text] = ['warn', 'last check ' . self::ago($checked) . ($cron ? ", checks aren't running" : ', next check overdue')];
                $any = true;
            } else {
                [$tone, $text] = ['ok', 'connected' . ($checked ? ', checked ' . self::ago($checked) : '')];
                $any = true;
            }
            echo '<span class="sns-badge' . ($tone !== '' ? ' is-' . esc_attr($tone) : '') . '"><strong>' . esc_html(self::chan($p)) . '</strong> ' . esc_html($text) . '</span>';
        }
        if ($any && $registered && !Plugin::is_copy() && function_exists('as_next_scheduled_action')) {
            $next = as_next_scheduled_action('soldandsynced_poll', [], Scheduler::GROUP);
            if ($next === true) {
                echo '<span class="sns-next">Checking now</span>';
            } elseif ($dead) {
                echo '<span class="sns-next sns-warn-text">' . esc_html('Scheduled check ' . human_time_diff((int) $next, time()) . ' overdue (see Health)') . '</span>';
            } elseif (is_int($next)) {
                echo '<span class="sns-next">' . esc_html($next > time() ? 'Next check in ' . human_time_diff(time(), $next) : 'Next check due now') . '</span>';
            }
        }
        echo '</div></div>';
    }

    // on every tab so nobody takes Preview for a running sync
    private static function mode_box(): void
    {
        $paused = array_values(array_filter(Settings::MARKETS, static fn(string $p): bool => Settings::paused($p) && Settings::is_connected($p)));
        if ($paused) {
            $names = implode(' and ', array_map(static fn(string $p): string => self::chan($p), $paused));
            echo '<div class="sns-mode is-preview"><span><strong class="sns-warn-text">' . esc_html($names) . ' paused by you.</strong> Sales there still count, but nothing is changed there until you resume it in Setup.</span></div>';
        }
        if (Settings::is_active()) {
            echo '<div class="sns-mode"><span><strong class="sns-ok-text">Active.</strong> A sale on one channel changes stock on the others.</span>';
            self::button('mode', 'Switch to Review', ['mode' => 'review'], 'button', 'Switch to Review? From now on each change waits for your OK in Activity before it is made.');
            self::button('mode', 'Back to Preview', ['mode' => 'preview'], 'button', 'Stop changing stock and go back to Preview?');
            echo '</div>';
            return;
        }
        if (Settings::in_review()) {
            $n = Runner::waiting_count();
            echo '<div class="sns-mode is-review"><span><strong>Review.</strong> Each change waits for your OK in Activity' . ($n > 0 ? ' (' . (int) $n . ' waiting)' : '') . '. Nothing changes until you approve it.</span>';
            self::button('mode', 'Switch to Active', ['mode' => 'active'], 'button button-primary', 'Switch to Active? Everything still waiting is applied, and from now on a sale on one channel changes stock on the others on its own.');
            self::button('mode', 'Back to Preview', ['mode' => 'preview'], 'button', 'Go back to Preview? Changes still waiting are left for you to make by hand.');
            echo '</div>';
            return;
        }
        $ready = self::can_go_active();
        echo '<div class="sns-mode is-preview"><span><strong class="sns-warn-text">Preview: no stock is being changed yet.</strong> Sales are recorded, and Activity shows what would change on your store, Etsy and eBay.' . ($ready ? '' : ' Finish Setup first.') . '</span>';
        if ($ready) {
            self::button('mode', 'Switch to Review', ['mode' => 'review'], 'button', 'Switch to Review? Each change then waits for your OK in Activity before it is made.');
            self::button('mode', 'Switch to Active', ['mode' => 'active'], 'button button-primary', 'Switch to Active? From now on, a sale on one channel will change stock on the others.');
        }
        echo '</div>';
    }

    // Active before registering would skip Preview once the store registers
    private static function can_go_active(): bool
    {
        return Bridge::registered();
    }

    private static function form_open(string $action, string $id = ''): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline"' . ($id !== '' ? ' id="' . esc_attr($id) . '"' : '') . '>';
        echo '<input type="hidden" name="action" value="soldandsynced_' . esc_attr($action) . '">';
        wp_nonce_field('soldandsynced_' . $action);
    }

    private static function button(string $action, string $label, array $hidden = [], string $class = 'button', string $confirm = ''): void
    {
        self::form_open($action);
        foreach ($hidden as $k => $v) {
            echo '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr((string) $v) . '">';
        }
        echo '<button type="submit" class="' . esc_attr($class) . '"' . ($confirm !== '' ? ' data-sns-confirm="' . esc_attr($confirm) . '"' : '') . '>' . esc_html($label) . '</button></form> ';
    }

    // a stored UTC time ('Y-m-d H:i:s') in the store's timezone, like "Oct 5, 4:06 pm"
    private static function when(?string $utc, string $format = 'M j, g:i a'): string
    {
        $ts = $utc ? strtotime($utc . ' UTC') : false;
        return $ts ? (string) wp_date($format, $ts) : '';
    }

    // as a column heading shows it, like "CDT"
    private static function zone(): string
    {
        return (string) wp_date('T');
    }

    private static function ago(?int $ts): string
    {
        if (!$ts) {
            return 'never';
        }
        return human_time_diff($ts, time()) . ' ago';
    }

    private static function tab_setup(): void
    {
        self::old_database_notice();
        $registered = Settings::site_id() !== '' && Settings::site_secret() !== null;

        $done = $registered ? self::setup_done() : null;
        if ($done !== null) {
            self::setup_done_rows($done);
        } else {
            echo '<div class="sns-card"><h2>1. Register</h2>';
            if (!$registered && Settings::site_id() !== '') {
                echo '<div class="notice notice-warning inline"><p>This site was registered, but its saved keys can no longer be read (usually because the WordPress security keys in wp-config.php changed). Click Start below to register it again, then reconnect eBay and Etsy. It restarts in Preview. Nothing on your listings has changed.</p></div>';
            }
            if (!$registered) {
                self::register_start();
            } else {
                self::register_status();
            }

            echo '</div><div class="sns-card"><h2>2. eBay</h2>';
            self::provider_row('ebay', $registered);

            echo '</div><div class="sns-card"><h2>3. Etsy</h2>';
            if ($registered && !Settings::flag('etsy_enabled', false)) {
                echo '<p>Etsy isn\'t switched on for this store yet. Your store and eBay sync in the meantime.</p>';
            } else {
                self::provider_row('etsy', $registered);
            }
            echo '</div>';
        }

        echo '<div class="sns-card"><h2>4. Match your listings</h2>';
        self::setup_matches();

        echo '</div><div class="sns-card"><h2>5. Alerts</h2>';
        self::form_open('settings', 'sns-alerts');
        $s = Settings::all();
        echo '<table class="form-table"><tr><th>Email alerts to</th><td><input type="email" name="alert_email" class="regular-text" value="' . esc_attr((string) $s['alert_email']) . '"></td></tr>';
        echo '<tr><th>Push URL (optional)</th><td><input type="url" name="push_url" class="regular-text" value="' . esc_attr((string) $s['push_url']) . '" placeholder="https://ntfy.sh/your-topic"><p class="description">An ntfy topic or any URL that accepts a POST. Urgent alerts also go here, and in Review each sale waiting for your OK, with a button that opens Activity.<br>For alerts on your phone, get the free <a href="https://ntfy.sh/" target="_blank" rel="noopener">ntfy</a> app (Android or iPhone), subscribe to a topic name only you know, and paste https://ntfy.sh/that-name here. No app? Open that address in a browser.</p></td></tr>';
        $on = SaleNotice::channels();
        echo '<tr><th>Tell me when something sells</th><td>';
        foreach (['ebay' => 'On eBay', 'etsy' => 'On Etsy', 'wc' => 'In the store'] as $ch => $label) {
            echo '<label style="margin-right:1.5em"><input type="checkbox" name="sale_notices[]" value="' . esc_attr($ch) . '"' . checked(in_array($ch, $on, true), true, false) . '> ' . esc_html($label) . '</label>';
        }
        echo '<p class="description">One email and push per order, to the addresses above, with the item, SKU and order total. Etsy, eBay and WooCommerce still send their own, so you may get both.</p></td></tr>';
        echo '<tr><th>Email about read failures after</th><td><input type="number" min="1" max="12" name="fail_threshold" value="' . esc_attr((string) $s['fail_threshold']) . '"> failed checks in a row <p class="description">A banner shows at once; email and push wait for this many failed checks.</p></td></tr>';
        $mode = (string) ($s['woo_end_mode'] ?? 'outofstock');
        echo '<tr><th>When a store item sells out elsewhere</th><td><label><input type="radio" name="woo_end_mode" value="outofstock"' . checked($mode, 'outofstock', false) . '> Keep it visible as out of stock</label><br><label><input type="radio" name="woo_end_mode" value="draft"' . checked($mode, 'draft', false) . '> Hide it (set to draft)</label></td></tr>';
        $ebay_mode = (string) ($s['ebay_end_mode'] ?? 'end') === 'zero' ? 'zero' : 'end';
        echo '<tr><th>When an eBay item sells out elsewhere</th><td><label><input type="radio" name="ebay_end_mode" value="end"' . checked($ebay_mode, 'end', false) . '> End the listing</label><br><label><input type="radio" name="ebay_end_mode" value="zero"' . checked($ebay_mode, 'zero', false) . '> Keep it at 0 with eBay\'s out-of-stock option</label>';
        echo '<p class="description">At 0 the listing stays on eBay, hidden from search, with its item number and sales history, and shows again when you raise the quantity. eBay ends a listing that stays at 0 for 180 days. This needs eBay\'s out-of-stock option: in eBay\'s Selling preferences, turn on "Listings stay active when you\'re out of stock". It covers your whole eBay account, so a listing that sells out on eBay itself stays at 0 too. Without it, and for auctions, the listing is ended.</p>';
        $oos = self::oos_line();
        if ($oos !== '') {
            echo '<p class="description">' . wp_kses($oos, self::KSES) . '</p>';
        }
        echo '</td></tr>';
        echo '<tr><th>When the last one sells</th><td>' . wp_kses(self::last_one($s), self::KSES) . '</td></tr></table>';
        echo '</form><div class="sns-actions"><button form="sns-alerts" class="button button-primary">Save alerts</button>';
        self::button('test_alert', 'Send a test alert');
        echo '</div>';

        echo '</div><div class="sns-card"><h2>6. Start syncing</h2>';
        if (!Settings::in_charge()) {
            echo '<p>Sold and Synced is in <strong>Preview</strong>. It records every sale and writes down what it <em>would</em> do (see Activity) without changing any stock. Linking listings under Matches still fills in their SKUs when you press it. When the previews look right, switch to Active. If another sync tool is running, switch here first, then turn the other tool off once it has run one last time: sales recorded in Preview are left to it.</p>';
            echo '<p>Not sure yet? <strong>Review</strong> is the middle ground: it works out each change and waits for your OK in Activity, so nothing changes until you approve it. Go Active whenever approving gets old.</p>';
            if (self::can_go_active()) {
                self::button('mode', 'Switch to Review', ['mode' => 'review'], 'button', 'Switch to Review? Each change then waits for your OK in Activity before it is made.');
                self::button('mode', 'Switch to Active', ['mode' => 'active'], 'button button-primary', 'Switch to Active? From now on, a sale on one channel will change stock on the others.');
            } else {
                echo '<p class="description">Register this store in step 1 first.</p>';
            }
        } elseif (Settings::in_review()) {
            echo '<p><strong>Review.</strong> Each change waits for your OK in Activity, and an approved one is made within a couple of minutes from a fresh look at the listing. Switching to Active applies whatever is still waiting, and from then on it works on its own.</p>';
            self::button('mode', 'Switch to Active', ['mode' => 'active'], 'button button-primary', 'Switch to Active? Everything still waiting is applied, and from now on a sale on one channel changes stock on the others on its own.');
            self::button('mode', 'Back to Preview', ['mode' => 'preview'], 'button', 'Go back to Preview? Changes still waiting are left for you to make by hand.');
        } else {
            echo '<p><strong>Active.</strong> A sale on one channel ends or reduces the item on the others within a couple of minutes.</p>';
            self::button('mode', 'Switch to Review', ['mode' => 'review'], 'button', 'Switch to Review? From now on each change waits for your OK in Activity before it is made.');
            self::button('mode', 'Back to Preview', ['mode' => 'preview'], 'button', 'Stop changing stock and go back to Preview?');
        }
        echo '</div>';

        if ($registered) {
            echo '<h2 style="margin-top:40px">Remove this site</h2><p>Disconnects eBay and Etsy from this site and unregisters it from the service, so you can set Sold and Synced up on another store instead (connect eBay and Etsy again there). Your listings are not touched.</p>';
            self::button('unregister', 'Disconnect and unregister', [], 'button button-link-delete', 'Disconnect Etsy and eBay and unregister this site?');
        }
    }

    // eBay's out-of-stock option as eBay last said, as escaped HTML ('' without eBay). saving alerts with "Keep it
    // at 0", or keeping a listing at 0, asks eBay again at most once an hour
    private static function oos_line(): string
    {
        if (!Settings::is_connected('ebay')) {
            return '';
        }
        $st = Ebay::oos_status();
        $user = (string) (Settings::connected_account('ebay')['username'] ?? '');
        if ($st['at'] <= 0 || $st['user'] !== $user) {
            return esc_html('Your eBay account: the out-of-stock option isn\'t checked yet. Save with "Keep it at 0" chosen to check it.');
        }
        $when = ' (checked ' . self::ago($st['at']) . ')';
        if ($st['on'] === true) {
            return '<span class="sns-ok-text">' . esc_html('Your eBay account: the out-of-stock option is on' . $when . '.') . '</span>';
        }
        if ($st['on'] === false) {
            return '<span class="sns-warn-text">' . esc_html('Your eBay account: the out-of-stock option is off' . $when . ', so eBay listings are ended until you turn it on.') . '</span>';
        }
        return esc_html('Your eBay account: the out-of-stock option couldn\'t be checked' . $when . ($st['error'] !== '' ? ': ' . $st['error'] : '') . '. A listing is kept at 0 if eBay allows it, and ended if not.');
    }

    // what each channel does when an item sells out elsewhere, in the words Activity uses. escaped HTML
    private static function last_one(array $s): string
    {
        $store = (string) ($s['woo_end_mode'] ?? 'outofstock') === 'outofstock'
            ? 'Out of stock (stock 0), still visible in your shop.'
            : 'Hidden (set to draft), stock 0. A variation is only set out of stock, never hidden.';
        $etsy = 'The listing is deactivated. On a listing with variations, only that variation is turned off, or the whole listing once none are left.';
        if ((string) ($s['ebay_end_mode'] ?? 'end') !== 'zero') {
            $ebay = 'The listing is ended.';
        } else {
            $st = Ebay::oos_status();
            $on = $st['user'] === (string) (Settings::connected_account('ebay')['username'] ?? '') ? $st['on'] : null;
            $ebay = match ($on) {
                true => 'Kept at 0, hidden from search, until you raise the quantity. An auction is ended.',
                false => 'The listing is ended: eBay\'s out-of-stock option is off in your eBay account.',
                default => 'Kept at 0, hidden from search, if eBay allows it; ended if not.',
            };
        }
        $out = '<ul class="sns-last">';
        foreach (['wc' => $store, 'etsy' => $etsy, 'ebay' => $ebay] as $ch => $text) {
            $out .= '<li><strong>' . esc_html(self::chan($ch)) . ':</strong> ' . esc_html($text) . '</li>';
        }
        return $out . '</ul><p class="description">' . esc_html('Activity shows exactly this for each sale. A sale that leaves some in stock lowers the quantity instead.') . '</p>';
    }

    // steps 1-3 as [label, line (escaped HTML), what opens under it] once none needs anything, null while any
    // still needs doing or has gone wrong
    private static function setup_done(): ?array
    {
        if (Settings::service_stopped()) {
            return null;
        }
        $rows = [['1. Register', esc_html('Registered.'), 'register']];
        foreach (['ebay' => '2. eBay', 'etsy' => '3. Etsy'] as $p => $label) {
            if ($p === 'etsy' && !Settings::flag('etsy_enabled', false)) {
                $rows[] = [$label, esc_html('Not switched on for this store yet. Your store and eBay sync in the meantime.'), ''];
                continue;
            }
            if (!Settings::is_connected($p) || !empty(Settings::get('auth_failing', [])[$p])) {
                return null;
            }
            $left = Tokens::login_expires_in($p);
            $rows[] = [$label, 'Connected as <strong>' . esc_html(self::account($p)) . '</strong>.' . ($left !== null ? esc_html(' Login good for ' . max(0, (int) floor($left / 86400)) . ' more days.') : ''), $p];
        }
        return $rows;
    }

    private static function setup_done_rows(array $rows): void
    {
        echo '<div class="sns-card sns-steps">';
        foreach ($rows as [$label, $line, $more]) {
            $head = '<span class="sns-tick' . ($more === '' ? ' is-off' : '') . '" aria-hidden="true">' . ($more === '' ? '&ndash;' : '&#10003;') . '</span><strong class="sns-step-label">' . esc_html($label) . '</strong> ' . $line;
            echo '<div class="sns-step">';
            if ($more === '') {
                echo '<div class="sns-step-line">' . wp_kses($head, self::KSES) . '</div><div></div></div>';
                continue;
            }
            if ($more === 'register') {
                $reach = Settings::get('verified') ? ' The service can reach this store.' : '';
                echo '<details><summary>' . wp_kses($head . esc_html($reach), self::KSES) . ' <span class="sns-more">Troubleshooting <span class="sns-more-show">&#9662;</span><span class="sns-more-hide">&#9652;</span></span></summary><div class="sns-step-body">';
                self::register_tools(false);
                echo '</div></details><div class="sns-step-act">';
            } else {
                echo '<div class="sns-step-line">' . wp_kses($head, self::KSES) . '</div><div class="sns-step-act sns-actions" style="margin:0">';
                self::button('connect', 'Reconnect ' . self::chan($more), ['provider' => $more], 'button');
                self::pause_button($more);
                self::button('disconnect', 'Disconnect', ['provider' => $more], 'button-link button-link-delete', 'Disconnect ' . self::chan($more) . '? Its login is removed from this site and sales there stop syncing.');
            }
            echo '</div></div>';
        }
        echo '</div>';
    }

    private static function pause_button(string $p): void
    {
        if (Settings::paused($p)) {
            self::button('pause', 'Resume ' . self::chan($p), ['provider' => $p], 'button button-primary', 'Resume syncing to ' . self::chan($p) . '? Sales from now on change stock there again. What sold while it was paused is not caught up, so check its counts.');
        } else {
            self::button('pause', 'Pause ' . self::chan($p), ['provider' => $p, 'on' => 1], 'button', 'Pause syncing to ' . self::chan($p) . '? It stays connected and its sales still count, but sales elsewhere are not taken off ' . self::chan($p) . ' until you resume.');
        }
    }

    private static function account(string $p): string
    {
        $a = Settings::connected_account($p);
        if ($p === 'ebay') {
            return (string) ($a['username'] ?? '');
        }
        return (string) ($a['shop_name'] ?? '') !== '' ? (string) $a['shop_name'] : 'shop ' . ($a['shop_id'] ?? '');
    }

    // optional, nothing else waits on it
    private static function setup_matches(): void
    {
        echo '<p>Items are matched by SKU: the same SKU on the store product and on its Etsy and eBay listings. A listing with no SKU isn\'t synced.</p>';
        $counts = Suggestions::ready() ? Catalog::counts() : [];
        if (!array_intersect_key($counts, array_flip(Settings::MARKETS))) {
            echo '<p class="description">Missing some? Once eBay or Etsy is connected and its listings have been read, this step shows which ones look like the same item and offers to fill in their SKUs.</p>';
            return;
        }
        $found = Suggestions::compute();
        $n = count($found['suggested']);
        $bare = max(0, array_sum(array_column($counts, 'no_sku')) - array_sum(array_map(static fn(array $g): int => count($g['writes']), $found['suggested'])));
        $s = Links::summary();
        $linked = (int) ($s['all_three'] + $s['store_and_one'] + $s['etsy_and_ebay']);
        /* translators: %s: how many items share a SKU across channels */
        $items = sprintf(_n('%s item', '%s items', $linked, 'soldandsynced'), number_format_i18n($linked));
        echo '<p>Linked by SKU so far: <strong>' . esc_html($items) . '</strong>.';
        if ($n > 0) {
            echo ' <strong>' . (int) $n . '</strong> more look like the same item on two or more channels but don\'t share a SKU yet.</p><p><a class="button button-primary" href="' . esc_url(self::url('matches', ['view' => 'suggested'])) . '">Review suggested matches</a> <span class="description">Link the ones that are right and their SKUs are filled in for you. Optional: anything you leave is simply not synced.</span></p>';
        } elseif ($bare > 0) {
            /* translators: %s: how many listings have no SKU and no twin */
            $alone = sprintf(_n('%s listing has no SKU and no twin on another channel.', '%s listings have no SKU and no twin on another channel.', $bare, 'soldandsynced'), number_format_i18n($bare));
            echo ' ' . esc_html($alone) . '</p>';
            echo '<p><a class="button button-primary" href="' . esc_url(self::url('matches', ['view' => 'unmatched'])) . '">Match the rest</a> <span class="description">Pair each one with the same item on another channel, or leave it out of the sync.</span></p>';
        } else {
            echo ' Every listing has a SKU. &#10003;</p><p><a class="button" href="' . esc_url(self::url('matches')) . '">See your matches</a></p>';
        }
    }

    private static function register_start(): void
    {
        $email = (string) Settings::get('alert_email', '');
        echo '<p>Start registers this store with the Sold and Synced service, which signs you in to eBay and Etsy and carries the sync\'s Etsy calls. Then connect eBay and Etsy below. It starts in Preview: it records every sale and Activity shows what it would change, without touching any stock. Switch it on whenever the previews look right.</p>';
        self::form_open('start');
        echo '<p><label>Your email <input type="email" name="email" class="regular-text" value="' . esc_attr($email) . '" required></label></p>';
        echo '<p class="description" style="margin-top:-6px">Notices about the service go here.</p>';
        self::terms_box();
        echo '<p><button class="button button-primary">Start</button></p></form>';
    }

    private static function terms_box(): void
    {
        echo '<p><label><input type="checkbox" name="terms" value="1" required> I agree to the <a href="https://soldandsynced.com/terms" target="_blank" rel="noopener">Terms</a> and the <a href="https://soldandsynced.com/privacy" target="_blank" rel="noopener">Privacy Policy</a>.</label></p>';
    }

    private static function register_status(): void
    {
        $verified = Settings::get('verified') ? 'yes' : 'not yet, and that\'s fine: Sold and Synced checks for sales on its own schedule';
        echo '<p>Registered. Site id <code>' . esc_html(substr(Settings::site_id(), 0, 8)) . '...</code>. Reachable by the service: ' . esc_html($verified) . '.</p>';
        self::register_tools(true);
    }

    // a fresh secret for the same store. folds in the open step, a heading in the folded one
    private static function register_tools(bool $nested): void
    {
        echo $nested ? '<details style="margin-top:14px"><summary>Troubleshooting</summary>' : '<h4 style="margin:6px 0 4px">Reset the connection</h4>';
        echo '<p>Only if support asks you to: gives this store a new password for its connection to the Sold and Synced service. eBay and Etsy stay connected. Your store\'s ID for support: <code>' . esc_html(substr(Settings::site_id(), 0, 8)) . '</code>.</p><p>';
        self::button('register', 'Reset this store\'s connection to Sold and Synced', ['rotate' => 1]);
        echo '</p>' . ($nested ? '</details>' : '');
    }

    private static function provider_row(string $p, bool $registered): void
    {
        $label = $p === 'ebay' ? 'eBay' : 'Etsy';
        if (!$registered) {
            echo '<p>Register this store (step 1) first.</p>';
            return;
        }
        if (Settings::flag('access_closed', false) && !Settings::is_connected($p)) {
            echo '<p>The Sold and Synced service has turned this store\'s access off, so connecting is paused. Email support@soldandsynced.com.</p>';
            return;
        }
        if (Settings::is_connected($p)) {
            $who = self::account($p);
            $failing = !empty(Settings::get('auth_failing', [])[$p]);
            echo '<p>' . ($failing ? '<span style="color:#b71c1c">&#9679;</span> Login rejected. Reconnect to resume.' : '<span style="color:#1b5e20">&#9679;</span> Connected') . ' as <strong>' . esc_html((string) $who) . '</strong>.';
            $left = Tokens::login_expires_in($p);
            if ($left !== null) {
                echo ' Login good for ' . esc_html((string) max(0, (int) floor($left / 86400))) . ' more days.';
            }
            echo '</p>';
            self::button('connect', 'Reconnect ' . $label, ['provider' => $p]);
            // the steps show while anything needs attention, and a paused one still resumes here
            self::pause_button($p);
            self::button('disconnect', 'Disconnect', ['provider' => $p], 'button button-link-delete', "Disconnect {$label}? Sales there will stop syncing.");
        } else {
            echo '<p>You\'ll approve access on ' . esc_html($label) . '\'s own site; your password never passes through here.</p>';
            self::button('connect', 'Connect ' . $label, ['provider' => $p], 'button button-primary');
        }
    }

    private static function old_database_notice(): void
    {
        $db = Plugin::old_database();
        if ($db === null) {
            return;
        }
        [$lead, $rest] = explode('. ', Plugin::old_database_text($db), 2);
        echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p><strong>' . esc_html($lead) . '.</strong> ' . esc_html($rest) . '</p></div>';
    }

    // the service reaches the store at the REST address the plugin sent it. when that doesn't answer, say so here
    private static function rest_notice(): void
    {
        $why = Settings::site_id() !== '' ? Plugin::rest_unreachable() : null;
        if ($why !== null) {
            echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' . esc_html(Plugin::rest_unreachable_text($why)) . '</p></div>';
        }
    }

    private static function tab_health(): void
    {
        $lp = Settings::get('last_poll_ok', []);
        $pf = Settings::get('poll_failures', []);
        $lr = Settings::get('links_refreshed', []);
        $af = Settings::get('auth_failing', []);
        $registered = Settings::site_id() !== '' && Settings::site_secret() !== null;
        $flags = Settings::get('flags', []);
        self::old_database_notice();
        self::rest_notice();
        if (Settings::service_stopped()) {
            echo '<div class="notice notice-error inline" style="margin:0 0 12px"><p><strong>The Sold and Synced service is refusing this store:</strong> Etsy and eBay wait. Sales made meanwhile are synced once it answers again, unless that takes over a week. Then Attention lists what to check by hand instead. Your store\'s own changes still run.</p></div>';
        }
        echo '<table class="widefat striped sns-table"><thead><tr><th scope="col">Channel</th><th scope="col">Status</th><th scope="col">Last good check</th><th scope="col">Login</th><th scope="col">Matches refreshed</th></tr></thead><tbody>';
        foreach (Registry::names() as $ch) {
            echo '<tr><td><strong>' . esc_html(self::chan($ch)) . '</strong></td>';
            if (!Registry::get($ch)->ready()) {
                $off = $registered && $ch === 'etsy' && !Settings::flag('etsy_enabled', false);
                echo '<td>' . wp_kses(self::pill($off ? 'Not switched on' : 'Not connected'), self::KSES) . '</td><td colspan="3"><span class="description">';
                echo $off ? esc_html('Not switched on for this store yet. Your store and eBay sync in the meantime.') : 'Connect it in <a href="' . esc_url(self::url('setup')) . '">Setup</a>.';
                echo '</span></td></tr>';
                continue;
            }
            $fail = (int) ($pf[$ch] ?? 0);
            [$label, $tone] = !empty($af[$ch]) ? ['Login rejected', 'error'] : ($fail > 0 ? ['Checks failing', 'warn'] : ($ch !== 'wc' && Settings::paused($ch) ? ['Paused by you', 'warn'] : ['OK', 'ok']));
            echo '<td>' . wp_kses(self::pill($label, $tone), self::KSES) . ($fail > 0 ? '<span class="sns-reason">' . esc_html('Failed checks in a row: ' . $fail) . '</span>' : '') . '</td>';
            echo '<td>' . esc_html(self::ago(isset($lp[$ch]) ? (int) $lp[$ch] : null)) . '</td><td>';
            if ($ch === 'wc') {
                echo '<span class="description">None needed</span>';
            } elseif (($left = Tokens::login_expires_in($ch)) !== null) {
                echo esc_html('Expires in ' . max(0, (int) floor($left / 86400)) . ' days');
            }
            echo '</td><td>' . esc_html(self::ago(isset($lr[$ch]) ? (int) $lr[$ch] : null)) . '</td></tr>';
        }
        echo '</tbody></table><div class="sns-actions">';
        self::button('poll_now', 'Check for sales now', [], 'button button-primary');
        self::button('refresh_links', 'Refresh matches now');
        if (function_exists('as_next_scheduled_action')) {
            $next = as_next_scheduled_action('soldandsynced_poll', [], Scheduler::GROUP);
            $when = !is_int($next) ? 'not scheduled yet. ' . Scheduler::cron_advice() : ($next > time() ? human_time_diff(time(), $next) . ' from now' : 'due now');
            if (is_int($next) && Scheduler::queue_dead()) {
                echo '<span class="description sns-warn-text">' . esc_html('Next check: ' . human_time_diff($next, time()) . ' overdue. ' . Scheduler::cron_advice()) . '</span>';
            } else {
                echo '<span class="description">' . esc_html('Next check: ' . $when . '.') . '</span>';
            }
        }
        echo '</div>';

        // the same results Activity filters by
        $c = Runner::counts();
        $tones = ['done' => 'ok', 'retrying' => 'warn', 'failed' => 'error'];
        echo '<h2 class="sns-h">Activity</h2><p class="sns-stats">';
        foreach (self::RESULTS as $k => [$label, $state]) {
            $n = (int) ($c[$state] ?? 0);
            echo '<a class="sns-stat' . ($n > 0 && isset($tones[$k]) ? ' is-' . esc_attr($tones[$k]) : '') . '" href="' . esc_url(self::url('activity', ['result' => $k])) . '">' . esc_html($label) . ' <strong>' . (int) $n . '</strong></a>';
        }
        echo '</p>';

        echo '<h2 class="sns-h">Service</h2><table class="widefat striped sns-table sns-kv"><tbody>';
        echo '<tr><th scope="row">Last check-in with Sold and Synced</th><td><div class="sns-actions" style="margin:0"><span>' . esc_html(self::ago(isset($flags['checked_at']) ? (int) $flags['checked_at'] : null)) . '</span>';
        self::button('heartbeat', 'Check in now', [], 'button');
        echo '</div></td></tr>';
        $delivery = Alerts::delivery();
        foreach (['email' => 'Last alert email', 'push' => 'Last push'] as $way => $label) {
            $d = $delivery[$way] ?? null;
            if ($d === null) {
                continue;
            }
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . ($d['ok']
                ? esc_html('Sent ' . self::ago((int) $d['at']))
                : '<span class="sns-error-text">' . esc_html("Couldn't be sent " . self::ago((int) $d['at']) . ' (' . $d['error'] . ')') . '</span>') . '</td></tr>';
        }
        if (!Crypto::keys_in_config()) {
            echo '<tr><th scope="row">Security keys</th><td><span class="sns-warn-text">This site is missing its WordPress security keys, so your saved eBay and Etsy logins are only as safe as your site\'s database. Send your host this: &quot;Please add the WordPress security keys to wp-config.php.&quot;</span></td></tr>';
        }
        if (!empty($flags['owner_message'])) {
            echo '<tr><th scope="row">Message from Sold and Synced</th><td>' . esc_html((string) $flags['owner_message']) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h2 class="sns-h">Technical log</h2><p>A record of what Sold and Synced read, decided and changed on this site over the last 30 days. If something went wrong, download it and email it to support@soldandsynced.com so we can see what happened.</p><div class="sns-actions"><a class="button" href="' . esc_url(self::url('log')) . '">View the technical log</a>';
        self::button('log_csv', 'Download the last 30 days (CSV)');
        echo '</div>';
    }

    // address value => [label, the action state it shows]
    private const RESULTS = [
        'done' => ['Done', 'applied'],
        'preview' => ['Preview only', 'previewed'],
        'skipped' => ['Skipped', 'skipped'],
        'retrying' => ['Retrying', 'retry'],
        'failed' => ['Failed', 'gave_up'],
        'waiting' => ['Waiting', 'pending'],
        'review' => ['Awaiting your OK', 'waiting'],
    ];

    // [label, tone] for the pill
    private static function result(array $r): array
    {
        return match ((string) $r['state']) {
            'applied' => [$r['verified_at'] ? 'Done, verified' : 'Done', 'ok'],
            'previewed' => ['Preview only', 'brand'],
            'waiting' => ['Awaiting your OK', 'warn'],
            'skipped' => ['Skipped', ''],
            'retry' => ['Retrying', 'warn'],
            'gave_up' => ['Failed', 'error'],
            'pending' => ['Waiting', ''],
            default => [(string) $r['state'], ''],
        };
    }

    // [label, note or '']. done and Preview rows use the Outcome recorded at the time. without one, the store says
    // "Out of stock" (true of every ended store product) rather than read today's setting into older rows
    private static function change(array $r): array
    {
        $code = (string) ($r['outcome'] ?? '');
        $state = (string) $r['state'];
        if ($code !== '' && in_array($state, ['applied', 'previewed', 'waiting'], true)) {
            $words = Outcome::words((string) $r['target'], $code, $state !== 'applied');
            if ($words !== null) {
                return $words;
            }
        }
        $label = match ((string) ($r['decision'] ?? '')) {
            'end' => (string) $r['target'] === 'wc' ? 'Out of stock' : 'End listing',
            'decrement' => 'Lower quantity',
            default => (string) ($r['decision'] ?? ''),
        };
        return [$label, ''];
    }

    private static function tab_activity(): void
    {
        $q = self::view_arg('q');
        $channel = sanitize_key(self::view_arg('channel'));
        $result = sanitize_key(self::view_arg('result'));
        $channel = in_array($channel, Registry::names(), true) ? $channel : '';
        $result = isset(self::RESULTS[$result]) ? $result : '';
        $filters = array_filter(['q' => $q, 'channel' => $channel, 'result' => $result], static fn(string $v): bool => $v !== '');
        $per = 100;
        $page = self::paged();
        $rows = Runner::recent($per + 1, ($page - 1) * $per, $q, $channel, $result !== '' ? self::RESULTS[$result][1] : '');
        $more = count($rows) > $per;
        // what waits for the seller's OK comes first, on the first page of an unfiltered list
        $waiting = $page === 1 && $result === '' ? Runner::recent(200, 0, $q, $channel, 'waiting') : [];
        if (!$rows && !$waiting && !$filters && $page === 1) {
            echo '<p>No sales recorded yet. They appear here after the next check (seconds for store orders).</p>';
            return;
        }
        echo '<form method="get" class="sns-filters"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="activity">';
        self::view_field();
        echo '<label class="screen-reader-text" for="sns-q">Search sales</label><input type="search" id="sns-q" name="q" value="' . esc_attr($q) . '" placeholder="SKU, order or title">';
        echo '<label class="screen-reader-text" for="sns-channel">Channel</label><select id="sns-channel" name="channel"><option value="">All channels</option>';
        foreach (Registry::names() as $ch) {
            echo '<option value="' . esc_attr($ch) . '"' . selected($channel, $ch, false) . '>' . esc_html(self::chan($ch)) . '</option>';
        }
        echo '</select><label class="screen-reader-text" for="sns-result">Result</label><select id="sns-result" name="result"><option value="">All results</option>';
        foreach (self::RESULTS as $k => [$label]) {
            echo '<option value="' . esc_attr($k) . '"' . selected($result, $k, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select> <button class="button">Search</button>';
        if ($filters) {
            echo ' <a href="' . esc_url(self::url('activity')) . '">Clear</a>';
        }
        echo '</form>';
        if (!$rows && !$waiting) {
            echo '<p>' . ($q !== '' ? 'No sales match that search.' : ($filters ? 'No sales match these filters.' : 'Nothing on this page.')) . '</p>';
            self::pager($filters, $page, false, 'activity');
            return;
        }
        $rows = array_slice($rows, 0, $per);
        if ($waiting) {
            $ids = array_map('intval', array_column($waiting, 'id'));
            $rows = array_values(array_filter($rows, static fn(array $r): bool => !in_array((int) $r['id'], $ids, true)));
            echo '<div class="sns-mode is-review"><span><strong>' . esc_html(Runner::changes(count($waiting))) . ' waiting for your OK.</strong> Approve each below, or all at once. An approved change is made from a fresh look at the listing.</span>';
            // a search or channel filter approves only the changes it shows
            $narrowed = $q !== '' || $channel !== '';
            self::button('approve_all', $narrowed ? 'Approve these' : 'Approve all', $narrowed ? ['ids' => implode(',', $ids)] : [], 'button button-primary');
            echo '</div>';
        }
        if ($waiting) {
            self::activity_table($waiting, true);
            if ($rows) {
                echo '<h2 class="sns-h">Earlier</h2>';
            }
        }
        if ($rows) {
            self::activity_table($rows, false);
        }
        self::pager($filters, $page, $more, 'activity');
    }

    // one block per sale: the sale and its item once, then a line for each channel it changed
    private static function activity_table(array $rows, bool $waiting): void
    {
        // the per-SKU button approves the SKU everywhere, so count every waiting row
        $per_sku = $waiting ? Runner::waiting_per_sku() : [];
        $sales = [];
        foreach ($rows as $r) {
            $sales[(int) $r['event_id']][] = $r;
        }
        echo '<div class="sns-scroll"><table class="widefat sns-act"><thead><tr><th>Sale, when (' . esc_html(self::zone()) . ')</th><th>Item</th><th>On</th><th>Change</th><th>Qty</th><th>' . ($waiting ? 'Your OK' : 'Result') . '</th></tr></thead>';
        foreach ($sales as $event => $lines) {
            echo '<tbody class="sns-sale">';
            foreach ($lines as $i => $r) {
                [$change, $note] = self::change($r);
                $qty = $r['before_qty'] !== null ? (int) $r['before_qty'] . " \u{2192} " . (int) $r['after_qty'] : '';
                echo '<tr>';
                if ($i === 0) {
                    $span = count($lines);
                    echo '<td class="sns-nowrap"' . ($span > 1 ? ' rowspan="' . esc_attr((string) $span) . '"' : '') . '>' . esc_html(self::chan((string) $r['origin']) . ' #' . $r['order_ref']) . '<span class="sns-reason">' . esc_html(self::when((string) $r['updated_at'])) . '</span>';
                    if ($waiting && count($lines) > 1 && Settings::in_charge()) {
                        echo '<div class="sns-rowact is-one">';
                        self::button('approve_all', 'Approve this sale', ['event' => $event], 'button button-small');
                        echo '</div>';
                    }
                    echo '</td><td class="sns-item"' . ($span > 1 ? ' rowspan="' . esc_attr((string) $span) . '"' : '') . '>' . esc_html((string) ($r['title'] ?: '')) . '<br><code class="sns-sku">' . esc_html((string) $r['sku']) . '</code></td>';
                }
                echo '<td>' . esc_html(self::chan((string) $r['target'])) . '</td><td class="sns-change">' . esc_html($change) . ($note !== '' ? '<span class="sns-reason">' . esc_html($note) . '</span>' : '') . '</td><td class="sns-nowrap">' . esc_html($qty) . '</td><td>';
                if ($waiting) {
                    if (Settings::in_charge()) {
                        echo '<div class="sns-rowact">';
                        self::button('approve', 'Approve', ['id' => $r['id']], 'button button-primary button-small');
                        self::button('skip', 'Skip', ['id' => $r['id']], 'button button-small');
                        // only when the SKU has more waiting than this sale's own lines
                        $sku_waiting = (int) ($per_sku[strtolower((string) $r['sku'])] ?? 0);
                        if ($sku_waiting > count($lines)) {
                            self::button('approve_all', 'Approve all ' . $sku_waiting . ' for SKU', ['sku' => $r['sku']], 'button button-small');
                        }
                        echo '</div>';
                    }
                } else {
                    [$label, $tone] = self::result($r);
                    // why it was skipped, is retrying or failed, or what went wrong after a write landed
                    $reason = $r['state'] !== 'pending' && trim((string) ($r['last_error'] ?? '')) !== '' ? Alerts::plain((string) $r['last_error'], (string) $r['target']) : '';
                    echo wp_kses(self::pill($label, $tone), self::KSES) . ($reason !== '' ? '<span class="sns-reason">' . esc_html($reason) . '</span>' : '');
                    if (in_array($r['state'], ['gave_up', 'retry'], true) && Settings::in_charge() && !Runner::before_active($r)) {
                        echo '<div class="sns-rowact is-one">';
                        self::button('retry', 'Retry', ['id' => $r['id']], 'button button-small');
                        echo '</div>';
                    }
                }
                echo '</td></tr>';
            }
            echo '</tbody>';
        }
        echo '</table></div>';
    }

    private static function tab_attention(): void
    {
        $rows = Attention::open();
        if (!$rows) {
            echo '<p>Nothing needs you. &#10003;</p>';
            return;
        }
        foreach ($rows as $r) {
            echo '<div style="background:#fff;border-left:4px solid #dba617;padding:10px 14px;margin:0 0 10px"><p>' . esc_html((string) $r['message']) . '</p><p class="description">' . esc_html(self::when((string) $r['created_at']) . ' ' . self::zone()) . '</p>';
            self::button('resolve', 'Mark handled', ['id' => $r['id']], 'button button-small');
            echo '</div>';
        }
    }

    private static function tab_matches(): void
    {
        // a paused copy keeps the tables it was copied with, and without the catalogue only the SKU map shows
        $views = Suggestions::ready() ? ['matched' => 'Matched', 'suggested' => 'Suggested', 'unmatched' => 'Not matched'] : ['matched' => 'Matched'];
        $view = sanitize_key(self::view_arg('view')) ?: 'matched';
        if (!isset($views[$view]) && !($view === 'pair' && count($views) > 1)) { // pair is reached from a row under Not matched
            $view = 'matched';
        }
        $counts = [];
        $found = ['suggested' => [], 'why' => []];
        if (count($views) > 1) {
            $counts = Catalog::counts();
            $found = Suggestions::compute();
            $covered = array_sum(array_map(static fn(array $g): int => count($g['writes']), $found['suggested']));
            $views['suggested'] .= ' (' . count($found['suggested']) . ')';
            $views['unmatched'] .= ' (' . max(0, array_sum(array_column($counts, 'no_sku')) - $covered) . ')';
            $links = [];
            foreach ($views as $k => $label) {
                $links[] = '<a href="' . esc_url(self::url('matches', ['view' => $k])) . '"' . ($k === ($view === 'pair' ? 'unmatched' : $view) ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
            }
            echo '<ul class="subsubsub" style="float:none;margin:0 0 8px"><li>' . wp_kses(implode(' | </li><li>', $links), self::KSES) . '</li></ul>';
        }
        match ($view) {
            'suggested' => self::matches_suggested($found['suggested']),
            'unmatched' => self::matches_unmatched($counts, $found),
            'pair' => self::matches_pair(),
            default => self::matches_matched(count($views) > 1),
        };
    }

    private static function paged(): int
    {
        return max(1, absint(self::view_arg('paged')));
    }

    private static function pager(array $args, int $page, bool $more, string $tab = 'matches'): void
    {
        if ($page <= 1 && !$more) {
            return;
        }
        echo '<p>';
        if ($page > 1) {
            echo '<a class="button" href="' . esc_url(self::url($tab, $args + ['paged' => $page - 1])) . '">&larr; Previous</a> ';
        }
        echo 'Page ' . (int) $page . ' ';
        if ($more) {
            echo '<a class="button" href="' . esc_url(self::url($tab, $args + ['paged' => $page + 1])) . '">Next &rarr;</a>';
        }
        echo '</p>';
    }

    private static function matches_matched(bool $views): void
    {
        $s = Links::summary();
        echo '<p class="sns-stats">';
        foreach (['SKUs seen' => $s['skus'], 'Linked on all three' => $s['all_three'], 'Store + one marketplace' => $s['store_and_one'], 'Etsy + eBay only' => $s['etsy_and_ebay'], 'Store only' => $s['store_only'], 'On a marketplace only' => $s['marketplace_only']] as $label => $n) {
            echo '<span class="sns-stat">' . esc_html($label) . ' <strong>' . (int) $n . '</strong></span>';
        }
        echo '</p><p class="description">Items are matched by exact SKU. A listing without a SKU (or with a different one) isn\'t synced.' . ($views ? ' Suggested lists the ones that look like the same item, so their SKU can be filled in; Not matched lists the rest.' : '') . '</p>';
        $q = self::view_arg('q');
        echo '<form method="get" class="sns-filters" style="margin-top:12px"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="matches">';
        self::view_field();
        echo '<label class="screen-reader-text" for="sns-mq">Search SKUs</label><input type="search" id="sns-mq" name="q" value="' . esc_attr($q) . '" placeholder="SKU or title"> <button class="button">Search</button>';
        echo ($q !== '' ? ' <a href="' . esc_url(self::url('matches')) . '">Clear</a>' : '') . '</form>';
        $per = 300;
        $page = self::paged();
        $rows = Links::table_rows($per + 1, ($page - 1) * $per, $q);
        $more = count($rows) > $per;
        $rows = array_slice($rows, 0, $per);
        if (!$rows) {
            echo '<p>' . ($q !== '' ? 'No SKU or title matches that search.' : 'No SKUs seen yet. They are read at the next refresh (hourly for the store, every 5 hours for Etsy and eBay).') . '</p>';
            self::pager($q !== '' ? ['q' => $q] : [], $page, false);
            return;
        }
        // columns for a channel that's connected or has something on this page (a paused copy)
        $show = array_values(array_filter(Registry::names(), static fn(string $c): bool => Registry::get($c)->ready() || array_filter(array_column($rows, $c))));
        echo '<table class="widefat striped sns-table"><thead><tr><th scope="col">SKU</th><th scope="col">Item</th>';
        foreach ($show as $ch) {
            echo '<th scope="col">' . esc_html(self::chan($ch)) . '</th><th scope="col">Qty</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td><code class="sns-sku sns-nowrap">' . esc_html((string) $r['sku']) . '</code></td><td>' . esc_html((string) $r['title']) . '</td>';
            foreach ($show as $ch) {
                if ((string) ($r[$ch] ?? '') === '') {
                    echo '<td colspan="2">' . wp_kses(self::none_cell($ch), self::KSES) . '</td>';
                    continue;
                }
                $qty = $r[$ch . '_qty'];
                // the cell shows one listing, and a sale may leave the other one for sale
                $n = (int) ($r[$ch . '_n'] ?? 0);
                $twice = $n > 1 ? '<span class="description sns-note">' . esc_html(sprintf('On %d %s listings', $n, self::chan($ch))) . '</span>' : '';
                echo '<td><a class="sns-nowrap" href="' . esc_url(self::listing_url($ch, (string) $r[$ch])) . '" target="_blank" rel="noopener">' . esc_html((string) $r[$ch]) . '</a>' . wp_kses($twice, self::KSES) . '</td><td class="sns-qty">' . esc_html($qty !== null ? (string) (int) $qty : '') . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
        self::pager($q !== '' ? ['q' => $q] : [], $page, $more);
    }

    private static function listing_url(string $channel, string $remote_id): string
    {
        if ($channel === 'etsy') {
            return 'https://www.etsy.com/listing/' . rawurlencode($remote_id);
        }
        if ($channel === 'ebay') {
            return 'https://www.ebay.com/itm/' . rawurlencode($remote_id);
        }
        $id = (int) $remote_id;
        return admin_url('post.php?post=' . (wp_get_post_parent_id($id) ?: $id) . '&action=edit'); // a variation is edited on its parent
    }

    // an empty square when there's no photo, so the listings beside it line up. an Etsy listing's photo is only
    // known once a suggestion was about it
    private static function thumb(array $row): string
    {
        if ((string) ($row['image_url'] ?? '') === '') {
            return '<span class="sns-thumb" aria-hidden="true"></span>';
        }
        return '<img src="' . esc_url((string) $row['image_url']) . '" alt="" class="sns-thumb" width="36" height="36" loading="lazy">';
    }

    private static function listing_cell(array $row, string $title = '', string $note = ''): string
    {
        $ch = (string) $row['channel'];
        return '<div class="sns-listing">' . self::thumb($row) . '<span>'
            . ($title !== '' ? '<span class="sns-ttl">' . esc_html($title) . '</span>' : '')
            . '<a class="sns-nowrap" href="' . esc_url(self::listing_url($ch, (string) $row['remote_id'])) . '" target="_blank" rel="noopener">' . esc_html((string) $row['remote_id']) . '</a>'
            . ($note !== '' ? '<span class="description sns-note">' . esc_html($note) . '</span>' : '')
            . '</span></div>';
    }

    private static function sku_now(array $row): string
    {
        return (string) $row['sku'] !== '' ? '<code>' . esc_html((string) $row['sku']) . '</code>' : '<span class="description">no SKU</span>';
    }

    private static function none_cell(string $ch, string $what = 'Not listed'): string
    {
        return '<span class="sns-none">' . esc_html($ch === 'wc' ? ($what === 'Not listed' ? 'Not in your store' : $what . ' in your store') : $what . ' on ' . self::chan($ch)) . '</span>';
    }

    // like "24.50 USD", or '' when the price isn't known
    private static function price(array $row): string
    {
        return $row['price'] !== null ? trim(number_format((float) $row['price'], 2) . ' ' . $row['currency']) : '';
    }

    // SKUs being filled in after an accept
    private static function sku_jobs_panel(): void
    {
        $c = SkuJobs::counts();
        if ($c['queued'] + $c['failed'] + $c['done_today'] === 0) {
            return;
        }
        $parts = [];
        if ($c['queued'] > 0) {
            $parts[] = $c['queued'] . ' waiting';
        }
        if ($c['done_today'] > 0) {
            $parts[] = $c['done_today'] . ' done today';
        }
        if ($c['failed'] > 0) {
            $parts[] = $c['failed'] . ' didn\'t go through';
        }
        echo '<div class="notice notice-' . ($c['failed'] > 0 ? 'warning' : 'info') . ' inline" style="margin:0 0 12px"><p><strong>Filling in SKUs:</strong> ' . esc_html(implode(', ', $parts)) . '.'
            . ($c['queued'] > 0 ? ' This goes on in the background: reload to see where it\'s at.' : '') . '</p>';
        $rows = $c['queued'] + $c['failed'] > 0 ? SkuJobs::problems(50) : [];
        if ($rows) {
            echo '<table class="widefat striped" style="margin:0 0 10px"><thead><tr><th>Listing</th><th>SKU</th><th>What happened</th><th></th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $ch = (string) $r['channel'];
                echo '<tr><td><a href="' . esc_url(self::listing_url($ch, (string) $r['remote_id'])) . '" target="_blank" rel="noopener">' . esc_html(self::chan($ch) . ' ' . $r['remote_id']) . '</a> ' . esc_html((string) $r['title']) . '</td><td><code>' . esc_html((string) $r['sku']) . '</code></td><td>' . esc_html((string) $r['last_error']) . '</td><td>';
                if ($r['state'] === 'failed') {
                    self::button('sku_retry', 'Try again', ['id' => $r['id']], 'button button-small');
                }
                echo '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    // listings that look alike but share no SKU, one group each for the seller to link or not
    private static function matches_suggested(array $groups): void
    {
        self::sku_jobs_panel();
        if (!$groups) {
            echo '<p>Nothing to suggest. &#10003;</p><p class="description">A suggestion appears when the same title is on two or more channels and at least one of those listings has no SKU. Listings with no SKU and no twin are under Not matched.</p>';
            return;
        }
        echo '<p>Each group below looks like one item listed on two or more channels, but its listings don\'t share a SKU, so nothing syncs them yet. Check a group and press <strong>Link checked items</strong>: Sold and Synced fills in the SKU shown on the listings that lack one. From then on they sync.</p>';
        echo '<p class="description">Nothing is written until you press Link checked items, and a SKU that is already there is never changed. Where none of the listings has a SKU yet, the box holds the new one: change it to whatever you like. Not sure about a group? Check the prices and open the listings first. Linked one by mistake? Take the SKU off that listing on Etsy or eBay: Sold and Synced never removes one.</p>';
        $per = 200;
        $page = self::paged();
        $shown = array_slice($groups, ($page - 1) * $per, $per);
        $blocked = Suggestions::blockers($shown);
        if (Suggestions::photo_rows(true)) {
            Scheduler::photos_soon();
            echo '<p class="description">The first photos of these listings are being compared in the background. Reload in a minute to see what they say.</p>';
        }
        if (array_filter($shown, static fn(array $g): bool => (bool) $g['new'])) {
            echo '<div class="sns-prefix">';
            self::form_open('sku_prefix');
            echo '<label>New SKUs start with <input type="text" name="prefix" value="' . esc_attr(Suggestions::prefix()) . '" size="8" maxlength="10"></label> <button class="button">Save</button> <span class="description">For items where none of the listings has a SKU yet. Letters, numbers, - and _.</span></form></div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="soldandsynced_match_apply">';
        wp_nonce_field('soldandsynced_match_apply');
        // the one button that writes comes first in the form, so Enter in a SKU box links (after the confirm)
        // rather than pressing a group's "Not the same item"
        echo '<div class="sns-actionbar"><button type="submit" name="accept" value="1" class="button button-primary" data-sns-confirm="' . esc_attr('Fill in the SKUs for the checked rows? This writes to those listings.') . '">Link checked items</button>';
        echo '<span class="description">Fills in the SKUs of the checked groups. Nothing is written before you press it.</span></div>';
        echo '<table class="widefat sns-table is-fixed sns-suggest"><colgroup><col class="sns-c-check"><col class="sns-c-on"><col><col class="sns-c-price"><col class="sns-c-qty"><col class="sns-c-sku"></colgroup>';
        echo '<thead><tr><td class="check-column"><span class="screen-reader-text">Link</span></td><th scope="col">On</th><th scope="col">Listing</th><th scope="col">Price</th><th scope="col">Qty</th><th scope="col">SKU now</th></tr></thead>';
        // a channel with nothing in a group says so, unless it isn't connected and so has nothing anywhere
        $live = array_values(array_filter(Registry::names(), static fn(string $c): bool => Registry::get($c)->ready()));
        foreach ($shown as $g) {
            $by = array_column($g['members'], null, 'channel');
            $stop = $blocked[$g['id']] ?? null;
            $box = 'sns-g-' . (string) $g['id'];
            $why = match ($g['rule']) {
                'cutoff' => 'Shortened title. One title is the start of the other.',
                'photo' => 'Same title. Same first photo as one of the others.',
                default => 'Same title.',
            };
            if ($g['rule'] !== 'photo' && $g['photo'] !== null) {
                $why .= $g['photo'] === 'same' ? ' Same first photo.' : ' The first photos differ.';
            }
            $gap = $g['gap'] !== null && $g['gap'] > Matcher::PRICE_GAP ? 'Prices differ by ' . (int) round($g['gap'] * 100) . '%.' : '';
            echo '<tbody class="sns-group"><tr class="sns-why"><th scope="row" class="check-column">';
            if ($stop === null) {
                echo '<input type="checkbox" id="' . esc_attr($box) . '" name="g[]" value="' . esc_attr((string) $g['id']) . '"' . ($g['ticked'] ? ' checked' : '') . '>';
            }
            echo '</th><td colspan="5"><div class="sns-why-line"><span><label' . ($stop === null ? ' for="' . esc_attr($box) . '"' : '') . '>' . esc_html((string) $g['title']) . '</label>';
            echo '<span class="sns-why-text">' . esc_html($why) . '</span>' . ($gap !== '' ? ' ' . wp_kses(self::pill($gap, 'warn'), self::KSES) : '') . '</span>';
            echo '<button type="submit" class="button button-small" name="reject" value="' . esc_attr((string) $g['key']) . '">Not the same item</button></div></td></tr>';
            foreach (Registry::names() as $ch) {
                $m = $by[$ch] ?? null;
                if ($m === null) {
                    if (in_array($ch, $live, true)) {
                        echo '<tr><td></td><td>' . esc_html(self::chan($ch)) . '</td><td colspan="4">' . wp_kses(self::none_cell($ch), self::KSES) . '</td></tr>';
                    }
                    continue;
                }
                $other = Matcher::key((string) $m['title']) !== Matcher::key((string) $g['title']) ? "\u{201C}" . $m['title'] . "\u{201D}" : '';
                echo '<tr><td></td><td>' . esc_html(self::chan($ch)) . '</td><td>' . wp_kses(self::listing_cell($m, '', $other), self::KSES) . '</td>';
                echo '<td class="sns-nowrap">' . esc_html(self::price($m)) . '</td><td class="sns-qty">' . esc_html($m['qty'] !== null ? (string) (int) $m['qty'] : '') . '</td>';
                echo '<td>' . wp_kses(self::sku_now($m), self::KSES) . '</td></tr>';
            }
            $where = implode(', ', array_map(static fn(string $ref): string => Suggestions::LABEL[explode(':', $ref)[0]] ?? '', $g['writes']));
            $source = $g['new'] ? 'new' : 'from ' . implode(' and ', array_map(static fn(string $c): string => Suggestions::LABEL[$c] ?? $c, $g['from']));
            // a SKU that doesn't exist yet can be changed here. one already on a listing is copied as it is
            $sku_cell = $g['new']
                ? '<input type="text" name="sku[' . esc_attr((string) $g['id']) . ']" value="' . esc_attr((string) $g['sku']) . '" size="16" maxlength="50" aria-label="' . esc_attr('SKU for ' . $g['title']) . '">'
                : '<code>' . esc_html((string) $g['sku']) . '</code> ' . esc_html($source) . '.';
            echo '<tr class="sns-skurow"><td></td><td colspan="5"><strong>SKU it will get</strong> ' . wp_kses($sku_cell, self::KSES) . ' <span class="description">' . esc_html(($g['new'] ? 'New. ' : '') . 'Goes on: ' . $where) . '</span>';
            if ($stop !== null) {
                echo '<br><span class="sns-error-text">' . esc_html("Can't be linked: " . $stop) . '</span>';
            }
            echo '</td></tr></tbody>';
        }
        echo '</table></form>';
        self::pager(['view' => 'suggested'], $page, count($groups) > $page * $per);
    }

    private static function why_unmatched(array $row, ?array $why): string
    {
        $ch = (string) $row['channel'];
        if (!empty($row['variations'])) {
            return match ($ch) {
                'ebay' => 'Has variations. eBay listings with variations aren\'t synced yet.',
                'etsy' => 'Has variations and none has a SKU. Give each variation its own SKU.',
                default => 'A variation with no SKU.',
            };
        }
        return match ($why['code'] ?? '') {
            'several' => sprintf('%d listings share this title, so they can\'t be told apart. Use Pair to say which goes with which.', (int) $why['count']),
            'different' => sprintf('Same title as listings with different SKUs (%s). If this is the same item, use Pair to give it the matching SKU.', implode(', ', (array) $why['skus'])),
            'rejected' => 'You said this isn\'t the same item as the listing with its title.',
            'waits' => 'Looks like the shortened title of a match under Suggested. Link that one first.',
            'writing' => 'Its SKU is being filled in.',
            default => 'No SKU, and no listing with this title on your other channels.',
        };
    }

    // listings with no SKU and nothing to suggest. nothing links them, so nothing syncs them
    private static function matches_unmatched(array $counts, array $found): void
    {
        $lr = Settings::get('links_refreshed', []);
        $read = [];
        foreach (Registry::names() as $ch) {
            if (isset($counts[$ch])) {
                $read[] = '<span class="sns-stat">' . esc_html(self::chan($ch)) . ' <strong>' . (int) $counts[$ch]['listings'] . '</strong> ' . esc_html('read ' . self::ago(isset($lr[$ch]) ? (int) $lr[$ch] : null)) . '</span>';
            }
        }
        if (!$read) {
            echo '<p>No listings read yet. They are read at the next refresh (hourly for the store, every 5 hours for Etsy and eBay), or now:</p>';
            self::button('refresh_links', 'Refresh matches now', [], 'button button-primary');
            return;
        }
        echo '<p class="sns-stats">Listings read: ' . wp_kses(implode('', $read), self::KSES) . '</p>';
        $per = 200;
        $page = self::paged();
        $covered = [];
        foreach ($found['suggested'] as $g) {
            foreach ($g['members'] as $m) {
                if ((string) $m['sku'] === '') {
                    $covered[] = (int) $m['id'];
                }
            }
        }
        $rows = Catalog::unmatched($per + 1, ($page - 1) * $per, $covered);
        $more = count($rows) > $per;
        if (!$rows) {
            echo '<p>' . ($covered ? 'Every listing with no SKU has a match under Suggested.' : 'Every listing has a SKU. &#10003;') . '</p>';
            self::pager(['view' => 'unmatched'], $page, false);
            return;
        }
        self::sku_jobs_panel();
        echo '<p class="description">These listings have no SKU and nothing to suggest for them, so nothing syncs them. If one is also listed on another channel, press <strong>Pair with a listing</strong> to pick the same item there: both get one SKU and sync from then on. Or give both the same SKU yourself. This list is as of the last refresh.</p>';
        echo '<table class="widefat striped sns-table is-fixed" style="margin-top:10px"><colgroup><col class="sns-c-on"><col><col class="sns-c-price"><col class="sns-c-qty"><col><col class="sns-c-act"></colgroup>';
        echo '<thead><tr><th scope="col">On</th><th scope="col">Listing</th><th scope="col">Price</th><th scope="col">Qty</th><th scope="col">Why</th><td><span class="screen-reader-text">Pair</span></td></tr></thead><tbody>';
        foreach (array_slice($rows, 0, $per) as $r) {
            $ch = (string) $r['channel'];
            $why = $found['why'][Matcher::ref($r)] ?? null;
            echo '<tr><td>' . esc_html(self::chan($ch)) . '</td><td>' . wp_kses(self::listing_cell($r, (string) $r['title']), self::KSES) . '</td>';
            echo '<td class="sns-nowrap">' . esc_html(self::price($r)) . '</td><td class="sns-qty">' . esc_html($r['qty'] !== null ? (string) (int) $r['qty'] : '') . '</td><td>' . esc_html(self::why_unmatched($r, $why));
            if (($why['code'] ?? '') === 'rejected') {
                echo ' ';
                self::button('match_apply', 'Undo', ['undo' => (string) $why['key']], 'button button-small');
            }
            echo '</td><td>';
            if (empty($r['variations'])) {
                echo '<a class="button button-small" href="' . esc_url(self::url('matches', ['view' => 'pair', 'ref' => Matcher::ref($r)])) . '">Pair with a listing</a>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        self::pager(['view' => 'unmatched'], $page, $more);
    }

    // 'channel:remote_id' from an address or a form, or '' when it isn't one
    private static function ref_param(string $v): string
    {
        return preg_match('/^(wc|etsy|ebay):\S{1,64}$/', $v) ? $v : '';
    }

    private static function pair_cells(array $r, string $note = ''): string
    {
        return '<td>' . esc_html(self::chan((string) $r['channel'])) . '</td><td>' . self::listing_cell($r, (string) $r['title'], $note) . '</td>'
            . '<td class="sns-nowrap">' . esc_html(self::price($r)) . '</td><td class="sns-qty">' . esc_html($r['qty'] !== null ? (string) (int) $r['qty'] : '') . '</td><td>' . self::sku_now($r) . '</td>';
    }

    // $after is escaped HTML, $lead is the cells before it
    private static function pair_heading(string $title, string $text = '', string $after = '', string $lead = ''): string
    {
        return '<tr class="sns-why">' . $lead . '<td colspan="5"><div class="sns-why-line"><span><span class="sns-why-title">' . esc_html($title) . '</span>'
            . ($text !== '' ? '<span class="sns-why-text">' . esc_html($text) . '</span>' : '') . $after . '</span></div></td></tr>';
    }

    // two steps and no script. the picks go in the address and the second step works out the SKU
    private static function matches_pair(): void
    {
        $get = static fn(string $k): string => self::view_arg($k);
        $picked = self::view_list('with');
        $ref = self::ref_param($get('ref'));
        $listing = $ref !== '' ? Catalog::find(...explode(':', $ref, 2)) : null;
        echo '<p><a href="' . esc_url(self::url('matches', ['view' => 'unmatched'])) . '">&larr; Not matched</a></p>';
        if ($listing === null) {
            echo '<p>That listing is no longer in the list. Not matched is as of the last refresh.</p>';
            return;
        }
        if (!empty($listing['variations']) || (int) $listing['skus'] > 1) {
            echo '<p>That listing has variations, so it can\'t be paired here. Give each variation its own SKU.</p>';
            return;
        }
        $q = $get('q');

        $with = [];
        foreach (Matcher::ORDER as $c) {
            $id = (string) ($picked[$c] ?? '');
            if ($id !== '') {
                $with[$c] = $c . ':' . $id;
            }
        }
        if ($get('review') !== '' && $with) {
            self::pair_review($listing, $with, $q, $get('sku'));
            return;
        }
        if ($get('review') !== '') {
            echo '<div class="notice notice-error inline" style="margin:12px 0"><p>Pick a listing to pair it with.</p></div>';
        }

        echo '<p class="description">Pick the same item on your other channels, one listing for each, then continue. Listings with the same title come first. Not there? Search by a word from its title. Listings with variations aren\'t shown.</p>';
        echo '<form method="get" class="sns-filters" style="margin-top:12px"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="matches"><input type="hidden" name="view" value="pair"><input type="hidden" name="ref" value="' . esc_attr($ref) . '">';
        self::view_field();
        echo '<label class="screen-reader-text" for="sns-pq">Words in the title</label><input type="search" id="sns-pq" name="q" value="' . esc_attr($q) . '" placeholder="Words in the title"> <button class="button">Search</button></form>';
        $per = 50;
        $page = self::paged();
        $rows = Catalog::partners($listing, $q, $per + 1, ($page - 1) * $per);
        $more = count($rows) > $per;
        $args = ['view' => 'pair', 'ref' => $ref] + ($q !== '' ? ['q' => $q] : []);
        $table = '<table class="widefat sns-table is-fixed"><colgroup><col class="sns-c-check"><col class="sns-c-on"><col><col class="sns-c-price"><col class="sns-c-qty"><col class="sns-c-sku"></colgroup>'
            . '<thead><tr><td class="check-column"><span class="screen-reader-text">Pick</span></td><th scope="col">On</th><th scope="col">Listing</th><th scope="col">Price</th><th scope="col">Qty</th><th scope="col">SKU now</th></tr></thead>'
            . '<tbody>' . self::pair_heading('Pair this listing', '', '', '<td></td>') . '<tr><td></td>' . self::pair_cells($listing) . '</tr></tbody>';
        if (!$rows) {
            echo wp_kses($table, self::KSES) . '</table>';
            echo '<p>' . ($q !== '' ? 'Nothing on your other channels has all of those words in its title.' : 'There is nothing on your other channels to pair it with.') . '</p>';
            self::pager($args, $page, false);
            return;
        }
        $busy = SkuJobs::busy();
        echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="matches"><input type="hidden" name="view" value="pair"><input type="hidden" name="ref" value="' . esc_attr($ref) . '"><input type="hidden" name="q" value="' . esc_attr($q) . '">';
        self::view_field();
        echo '<div class="sns-actionbar"><button type="submit" class="button button-primary" name="review" value="1">Continue</button> <button type="reset" class="button-link">Clear what I picked</button>';
        echo '<span class="description">Pick one listing on each channel that has this item. Nothing is linked before the next step.</span></div>';
        echo wp_kses($table, self::KSES);
        $rows = array_slice($rows, 0, $per);
        foreach (Matcher::ORDER as $c) {
            $mine = array_filter($rows, static fn(array $r): bool => (string) $r['channel'] === $c);
            if (!$mine) {
                continue;
            }
            echo '<tbody>' . wp_kses(self::pair_heading($c === 'wc' ? 'In your store' : 'On ' . self::chan($c), 'Pick the same item.', '', '<td></td>'), self::KSES);
            foreach ($mine as $r) {
                $taken = isset($busy[Matcher::ref($r)]);
                $note = trim(((string) $r['key_hash'] !== '' && $r['key_hash'] === $listing['key_hash'] ? 'Same title.' : '') . ($taken ? ' Its SKU is being filled in.' : ''));
                echo '<tr><th scope="row" class="check-column">';
                if (!$taken) {
                    echo '<input type="radio" name="with[' . esc_attr($c) . ']" value="' . esc_attr((string) $r['remote_id']) . '" aria-label="' . esc_attr('Pair with ' . self::chan($c) . ' ' . $r['remote_id'] . ': ' . $r['title']) . '">';
                }
                echo '</th>' . wp_kses(self::pair_cells($r, $note), self::KSES) . '</tr>';
            }
            echo '</tbody>';
        }
        echo '</table></form>';
        self::pager($args, $page, $more);
    }

    // $typed is what the seller typed last time when linking was refused, so it needn't be typed again
    private static function pair_review(array $listing, array $with, string $q, string $typed = ''): void
    {
        $refs = array_merge([Matcher::ref($listing)], array_values($with));
        $made = Suggestions::manual_group($refs);
        $again = self::url('matches', ['view' => 'pair', 'ref' => Matcher::ref($listing)] + ($q !== '' ? ['q' => $q] : []));
        $rows = [$listing];
        foreach ($with as $c => $r) {
            $row = Catalog::find($c, (string) substr($r, strlen($c) + 1));
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        $by = array_column($rows, null, 'channel');
        $gap = Matcher::price_gap($rows);
        $g = $made['group'];
        if ($g !== null) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="soldandsynced_match_pair">';
            wp_nonce_field('soldandsynced_match_pair');
            foreach ($refs as $r) {
                echo '<input type="hidden" name="refs[]" value="' . esc_attr($r) . '">';
            }
            // the one button that writes comes first in the form, so Enter in the SKU box links (after the confirm)
            echo '<div class="sns-actionbar"><button type="submit" class="button button-primary" data-sns-confirm="' . esc_attr('Link these as one item? This fills in the SKU on the listings that lack one.') . '">Link these as one item</button> <a class="button" href="' . esc_url($again) . '">Pick again</a>';
            echo '<span class="description">Fills in the SKU on the listings that lack one. Nothing is written before you press it.</span></div>';
        }
        echo '<table class="widefat sns-table is-fixed"><colgroup><col class="sns-c-on"><col><col class="sns-c-price"><col class="sns-c-qty"><col class="sns-c-sku"></colgroup>';
        echo '<thead><tr><th scope="col">On</th><th scope="col">Listing</th><th scope="col">Price</th><th scope="col">Qty</th><th scope="col">SKU now</th></tr></thead><tbody class="sns-group">';
        $warn = $gap !== null && $gap > Matcher::PRICE_GAP ? ' ' . self::pill('Prices differ by ' . (int) round($gap * 100) . '%. Check that it is the same item.', 'warn') : '';
        echo wp_kses(self::pair_heading((string) $listing['title'], 'You picked these.', $warn), self::KSES);
        foreach (Registry::names() as $ch) {
            if (isset($by[$ch])) {
                echo '<tr>' . wp_kses(self::pair_cells($by[$ch]), self::KSES) . '</tr>';
            } elseif (Registry::get($ch)->ready()) {
                echo '<tr><td>' . esc_html(self::chan($ch)) . '</td><td colspan="4">' . wp_kses(self::none_cell($ch, 'Nothing picked'), self::KSES) . '</td></tr>';
            }
        }
        if ($g === null) {
            echo '</tbody></table><div class="notice notice-error inline" style="margin:12px 0"><p>' . esc_html((string) $made['error']) . '</p></div><p><a class="button" href="' . esc_url($again) . '">Pick again</a></p>';
            return;
        }
        $where = implode(', ', array_map(static fn(string $r): string => Suggestions::LABEL[explode(':', $r)[0]] ?? '', $g['writes']));
        echo '<tr class="sns-skurow"><td colspan="5">';
        if ($g['new']) {
            // none of them has a SKU yet, so the box holds the one they'll get, to keep or change
            echo '<label><strong>SKU for this item</strong> <input type="text" name="sku" value="' . esc_attr($typed !== '' ? mb_substr($typed, 0, 50, 'UTF-8') : (string) $g['sku']) . '" size="16" maxlength="50"></label> <span class="description">' . esc_html('New: none of these listings has one. Letters, numbers, - _ and . only. Goes on: ' . $where . '.') . '</span>';
        } else {
            echo '<strong>SKU for this item</strong> <code>' . esc_html((string) $g['sku']) . '</code> <span class="description">' . esc_html('From ' . implode(' and ', array_map(static fn(string $c): string => Suggestions::LABEL[$c] ?? $c, $g['from'])) . '. A SKU that is already there is copied, never changed. Goes on: ' . $where . '.') . '</span>';
        }
        echo '</td></tr></tbody></table></form>';
    }

    private static function tab_log(): void
    {
        echo '<p><a href="' . esc_url(self::url('health')) . '">&larr; Health</a></p><h2 class="sns-h" style="margin-top:8px">Technical log</h2><p>What Sold and Synced read, decided and changed here, newest first. Support may ask you for the download.</p><div class="sns-actions">';
        self::button('log_csv', 'Download the last 30 days (CSV)');
        echo '</div><table class="widefat striped" style="margin-top:10px"><thead><tr><th>When (' . esc_html(self::zone()) . ')</th><th>Level</th><th>Channel</th><th>Message</th></tr></thead><tbody>';
        foreach (Log::recent(200) as $r) {
            echo '<tr><td>' . esc_html(self::when((string) $r['created_at'], 'M j, g:i:s a')) . '</td><td>' . esc_html((string) $r['level']) . '</td><td>' . esc_html(self::chan((string) $r['channel'])) . '</td><td>' . esc_html((string) $r['message']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- every admin-post handler below starts with self::guard() (capability and its own check_admin_referer) or does both itself

    // Troubleshooting's reset: a fresh secret for the same store
    public static function post_register(): void
    {
        self::guard('register');
        $key = (string) Settings::site_key();
        if ($key === '') {
            self::back('setup', 'error', 'This store\'s saved key can\'t be read. Click Start to register it again.');
        }
        $r = Bridge::register($key, Bridge::agreement());
        if (!$r['ok']) {
            self::back('setup', 'error', $r['message']);
        }
        Scheduler::ensure();
        Heartbeat::send();
        foreach (Settings::MARKETS as $p) {
            Runner::requeue_given_up($p); // sales stopped by a registration problem get another go
        }
        self::back('setup', 'success', 'Connection reset. eBay and Etsy stay connected.');
    }

    public static function post_start(): void
    {
        self::guard('start');
        if (Settings::site_id() !== '' && Settings::site_secret() !== null) {
            self::back('setup', 'error', 'This store is already registered.');
        }
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash((string) $_POST['email'])) : '';
        if ($email === '' || !is_email($email)) {
            self::back('setup', 'error', 'Enter your email address.');
        }
        if (empty($_POST['terms'])) {
            self::back('setup', 'error', 'Tick the box to agree to the Terms and the Privacy Policy.');
        }
        $agreement = Bridge::agreement($email);
        // one Start at a time, so a double click can't send two (a request that dies frees it)
        if (!Lock::acquire('start', 0)) {
            self::back('setup', 'error', 'Start is already on its way. Give it a few seconds, then reload this page.');
        }
        try {
            $r = Bridge::start($email, $agreement);
        } finally {
            Lock::release('start');
        }
        if (!$r['ok']) {
            self::back('setup', 'error', $r['message']);
        }
        Settings::set('terms', $agreement);
        if ((string) Settings::get('alert_email', '') === '') {
            Settings::set('alert_email', $email);
        }
        Scheduler::ensure();
        Heartbeat::send();
        Log::info('Registered with the service. It starts in Preview: sales are recorded and no stock changes until you switch it on.');
        self::back('setup', 'success', 'Registered. Next: connect eBay' . (Settings::flag('etsy_enabled', false) ? ' and Etsy' : '') . '. It starts in Preview, so Activity shows what each sale would change before anything does.');
    }

    public static function post_connect(): void
    {
        self::guard('connect');
        $p = isset($_POST['provider']) ? sanitize_key(wp_unslash((string) $_POST['provider'])) : '';
        try {
            $url = Oauth::start($p);
        } catch (\Throwable $e) {
            self::back('setup', 'error', $e->getMessage());
        }
        // the service is an external host, so wp_redirect (not wp_safe_redirect) to exactly the URL built above
        wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    public static function post_disconnect(): void
    {
        self::guard('disconnect');
        $p = isset($_POST['provider']) ? sanitize_key(wp_unslash((string) $_POST['provider'])) : '';
        if (in_array($p, Settings::MARKETS, true)) {
            Oauth::disconnect($p);
        }
        self::back('setup', 'success', ($p === 'ebay' ? 'eBay' : 'Etsy') . ' disconnected.');
    }

    public static function post_pause(): void
    {
        self::guard('pause');
        $p = isset($_POST['provider']) ? sanitize_key(wp_unslash((string) $_POST['provider'])) : '';
        if (!in_array($p, Settings::MARKETS, true)) {
            self::back('setup', 'error', 'Nothing to pause.');
        }
        $on = !empty($_POST['on']);
        Settings::set_in('paused', $p, $on ? true : null);
        Log::info(self::chan($p) . ($on ? ' paused' : ' resumed') . Settings::by(), $p);
        self::back('setup', 'success', $on ? self::chan($p) . ' paused. Its sales still count, but nothing is changed there until you resume.' : self::chan($p) . ' resumed. Sales from now on change stock there again.');
    }

    public static function post_settings(): void
    {
        self::guard('settings');
        $typed_email = isset($_POST['alert_email']) ? sanitize_text_field(wp_unslash((string) $_POST['alert_email'])) : '';
        // kept separate so a non-https URL is told apart from a blank box
        $typed_push = isset($_POST['push_url']) ? sanitize_text_field(wp_unslash((string) $_POST['push_url'])) : '';
        $email = sanitize_email($typed_email);
        $push = isset($_POST['push_url']) ? esc_url_raw(wp_unslash((string) $_POST['push_url']), ['https']) : '';
        // a typo would otherwise save as blank and alerts would quietly stop, so the old value stays
        $bad = [];
        if ($typed_email !== '' && ($email === '' || !is_email($email))) {
            $bad[] = '"' . sanitize_text_field($typed_email) . "\" isn't a full email address, so the alert email wasn't changed.";
            $email = (string) Settings::get('alert_email', '');
        }
        if ($typed_push !== '' && $push === '') {
            $bad[] = 'The push URL has to start with https://, so it wasn\'t changed.';
            $push = (string) Settings::get('push_url', '');
        }
        $threshold = isset($_POST['fail_threshold']) ? max(1, min(12, (int) $_POST['fail_threshold'])) : 3;
        $mode = isset($_POST['woo_end_mode']) && sanitize_key(wp_unslash((string) $_POST['woo_end_mode'])) === 'draft' ? 'draft' : 'outofstock';
        $ebay_mode = isset($_POST['ebay_end_mode']) && sanitize_key(wp_unslash((string) $_POST['ebay_end_mode'])) === 'zero' ? 'zero' : 'end';
        $picked = isset($_POST['sale_notices']) && is_array($_POST['sale_notices']) ? array_map('sanitize_key', wp_unslash($_POST['sale_notices'])) : [];
        Settings::set('sale_notices', implode(',', array_values(array_intersect(Settings::CHANNELS, $picked))));
        Settings::set('alert_email', $email);
        Settings::set('push_url', $push);
        Settings::set('fail_threshold', $threshold);
        Settings::set('woo_end_mode', $mode);
        Settings::set('ebay_end_mode', $ebay_mode);
        $type = 'success';
        $msg = 'Saved.';
        $ebay = Registry::get('ebay');
        if ($ebay_mode === 'zero' && $ebay instanceof Ebay && Settings::is_connected('ebay') && !Plugin::is_copy()) {
            // a copy never calls eBay with the live store's login
            $on = $ebay->oos(true);
            if ($on === false) {
                $type = 'warning';
                $msg = 'Saved. eBay\'s out-of-stock option is off in your eBay account, so sold-out eBay listings will still be ended. To keep them at 0, turn on "Listings stay active when you\'re out of stock" in eBay\'s Selling preferences, then save here again.';
            }
            if ($on === true) {
                $msg = 'Saved. eBay\'s out-of-stock option is on, so sold-out eBay listings will be kept at 0.';
            }
        }
        if ($email === '') {
            $type = $type === 'success' ? 'warning' : $type;
            $msg .= ' No alert email is set, so problems only show here' . ($push !== '' ? ' and on your push URL.' : '.');
        }
        if ($bad) {
            $type = 'error';
            $msg = implode(' ', $bad) . ' Everything else was saved.' . substr($msg, strlen('Saved.'));
        }
        self::back('setup', $type, $msg);
    }

    public static function post_test_alert(): void
    {
        self::guard('test_alert');
        $start = time();
        Alerts::raise('test:' . time(), 'Test alert', 'This is a test from Sold and Synced. If you got it, alerts reach you.', 'default', 'test');
        $notices = get_option('soldandsynced_notices', []);
        foreach (array_keys((array) $notices) as $k) {
            if (str_starts_with((string) $k, 'test:')) {
                unset($notices[$k]);
            }
        }
        update_option('soldandsynced_notices', $notices, false);
        $d = Alerts::delivery();
        $failed = [];
        foreach (['email' => "your site couldn't send the email", 'push' => "the push URL didn't take it"] as $way => $what) {
            if (isset($d[$way]) && (int) $d[$way]['at'] >= $start && !$d[$way]['ok']) {
                $failed[] = $what . ' (' . $d[$way]['error'] . ')';
            }
        }
        if ($failed) {
            self::back('setup', 'error', 'Test alert not delivered: ' . implode('; ', $failed) . ". If it's the email, an SMTP plugin usually fixes it.");
        }
        self::back('setup', 'success', 'Test alert sent to ' . (Settings::get('alert_email') ?: 'nobody (no email set)') . (Settings::get('push_url') ? ' and your push URL.' : '.'));
    }

    public static function post_mode(): void
    {
        self::guard('mode');
        $want = isset($_POST['mode']) ? sanitize_key(wp_unslash((string) $_POST['mode'])) : 'preview';
        $mode = in_array($want, ['active', 'review'], true) ? $want : 'preview';
        $closed = 0;
        $applied = 0;
        $active_since = null;
        if ($mode === 'active' && Settings::in_review()) {
            $applied = Runner::approve_all(); // going hands-off means "do it"
        } elseif ($mode === 'preview' && Settings::in_review()) {
            $closed = Runner::close_waiting();
        } elseif ($mode !== 'preview' && !Settings::in_charge()) {
            if (!self::can_go_active()) {
                self::back('setup', 'error', 'Not switched: register this store in step 1 first. It starts in Preview, so you can check it before going Active.');
            }
            if (Settings::service_stopped()) {
                self::back('setup', 'error', 'Not switched: the Sold and Synced service is refusing this store, so Etsy and eBay can\'t be checked first (see the notice above).');
            }
            // flip without a gap or a replay. record everything so far in Preview first, then go Active
            $t0 = time();
            Capture::poll_all();
            foreach (Registry::names() as $name) {
                $ch = Registry::get($name);
                if (!$ch->ready()) {
                    continue;
                }
                $ok = (int) (Settings::get('last_poll_started_ok', [])[$name] ?? 0);
                if ($ok < $t0 || (int) (Settings::get('poll_failures', [])[$name] ?? 0) > 0) {
                    self::back('setup', 'error', 'Not switched: ' . self::chan($name) . " couldn't be checked for new sales just now, so a sale there could slip through the switch. Try again in a minute.");
                }
            }
            Runner::run_due(20);
            // whatever is still queued was recorded in Preview, when something else handled those sales. close it and
            // mark the moment so a later retry of a Preview-era row can never write either
            $closed = Runner::close_preview_queue(); // judged against the previous Active spell, so before the new stamp
            $active_since = time();
            Alerts::clear_kind('propagate', false); // Preview's "couldn't check" banners don't apply in Active
            Alerts::clear('mode:reactivated', false);
            Alerts::clear('mode:reregistered', false);
        }
        // Active -> Preview leaves Active-era alerts alone since they describe listings that are really still live
        Settings::set_mode($mode, $active_since); // mode and its timestamp in one write
        Log::info('Mode set to ' . $mode . ($closed ? " ({$closed} action(s) closed unapplied)" : '') . ($applied ? " ({$applied} waiting change(s) approved)" : ''));
        $left = $closed && $active_since !== null ? " {$closed} sale(s) recorded in Preview were closed without changes (see Activity): if no other sync handled them, fix those by hand." : '';
        $msg = match ($mode) {
            'active' => 'Active. New sales now change stock on your other channels.' . $left . ($applied ? ' ' . Runner::changes($applied) . ' that were waiting are being made now.' : ''),
            'review' => 'Review. Each change now waits for your OK in Activity.' . $left,
            default => 'Back in Preview. No stock will be changed.' . ($closed ? ' ' . Runner::changes($closed) . ' that were waiting were left for you to make by hand (see Attention).' : ''),
        };
        self::back('setup', 'success', $msg);
    }

    public static function post_approve(): void
    {
        self::guard('approve');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!Runner::approve($id)) {
            self::back('activity', 'info', 'Nothing to approve: that change is no longer waiting.');
        }
        self::back('activity', 'success', 'Approved. It is made in a minute or two, from a fresh look at the listing.');
    }

    public static function post_skip(): void
    {
        self::guard('skip');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!Runner::skip($id)) {
            self::back('activity', 'info', 'Nothing to skip: that change is no longer waiting.');
        }
        self::back('activity', 'success', 'Skipped. Nothing was changed there.');
    }

    public static function post_approve_all(): void
    {
        self::guard('approve_all');
        $sku = isset($_POST['sku']) ? sanitize_text_field(wp_unslash((string) $_POST['sku'])) : '';
        $event = isset($_POST['event']) ? absint(wp_unslash($_POST['event'])) : 0;
        $ids = isset($_POST['ids']) ? array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) $_POST['ids'])))) : null;
        if ($ids !== null) {
            $n = Runner::approve_ids($ids); // a filtered view's own changes, never the rest
        } else {
            $n = $event > 0 ? Runner::approve_sale($event) : Runner::approve_all($sku !== '' ? $sku : null);
        }
        if ($n <= 0) {
            self::back('activity', 'info', 'Nothing was waiting.');
        }
        self::back('activity', 'success', 'Approved ' . Runner::changes($n) . ". They are made in a minute or two, each from a fresh look at its listing.");
    }

    public static function post_poll_now(): void
    {
        self::guard('poll_now');
        $t0 = time();
        Capture::poll_all();
        Runner::run_due(20);
        if (Settings::service_stopped()) {
            self::back('health', 'error', 'Only the store was checked: the Sold and Synced service is refusing this store.');
        }
        // a channel whose read failed or was skipped is named, not reported as checked
        $checked = [];
        $missed = [];
        foreach (Registry::names() as $name) {
            if (!Registry::get($name)->ready()) {
                continue;
            }
            if ((int) (Settings::get('last_poll_started_ok', [])[$name] ?? 0) >= $t0) {
                $checked[] = self::chan($name);
            } else {
                $missed[] = self::chan($name);
            }
        }
        if ($missed) {
            self::back('health', 'error', ($checked ? 'Checked ' . self::names($checked) . ' for new sales, but ' : 'Nothing was checked: ') . self::names($missed) . " couldn't be checked just now (see the status above).");
        }
        self::back('health', 'success', 'Checked ' . self::names($checked) . ' for new sales.');
    }

    // a marketplace read spends calls every seller shares, so one that just ran isn't run again by hand
    private const REFRESH_AGAIN_AFTER = 300;

    public static function post_refresh_links(): void
    {
        self::guard('refresh_links');
        $stopped = Settings::service_stopped();
        $read = (array) Settings::get('links_refreshed', []);
        $queued = [];
        $skipped = [];
        // queued per channel, so a big catalogue can't time out this page or hold up the other reads
        foreach (Registry::names() as $ch) {
            if (!Registry::get($ch)->ready() || ($ch !== 'wc' && $stopped)) {
                continue;
            }
            if ($ch !== 'wc' && time() - (int) ($read[$ch] ?? 0) < self::REFRESH_AGAIN_AFTER) {
                $skipped[] = self::chan($ch) . ' was read ' . self::ago((int) $read[$ch]);
                continue;
            }
            Scheduler::refresh_links_soon($ch);
            $queued[] = self::chan($ch);
        }
        $parts = [];
        if ($queued) {
            $parts[] = 'Refreshing ' . implode(', ', $queued) . ' matches in the background. Reload this page in a minute or two to see them.';
        }
        if ($skipped) {
            $parts[] = implode('; ', $skipped) . ', so ' . (count($skipped) > 1 ? "they weren't" : "it wasn't") . ' read again.';
        }
        if ($stopped) {
            $parts[] = "Etsy and eBay can't be read while the Sold and Synced service is refusing this store (see Health).";
        }
        self::back('matches', $stopped || !$queued ? 'error' : 'success', implode(' ', $parts));
    }

    // "Store", "Store and Etsy", "Store, Etsy and eBay"
    private static function names(array $names): string
    {
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ' and ' . $last : (string) $last;
    }

    public static function post_match_apply(): void
    {
        self::guard('match_apply');
        $undo = isset($_POST['undo']) ? sanitize_key(wp_unslash((string) $_POST['undo'])) : '';
        if ($undo !== '') {
            Suggestions::unreject($undo);
            self::back('matches', 'success', 'Put back under Suggested.', ['view' => 'suggested']);
        }
        $reject = isset($_POST['reject']) ? sanitize_key(wp_unslash((string) $_POST['reject'])) : '';
        if ($reject !== '') {
            // only a suggestion that's still there can be turned down, since the page may be older than the last read
            if (!in_array($reject, array_column(Suggestions::compute()['suggested'], 'key'), true)) {
                self::back('matches', 'error', 'That suggestion has changed since the page loaded. Have another look.', ['view' => 'suggested']);
            }
            Suggestions::reject($reject);
            self::back('matches', 'success', 'Noted: not the same item. It won\'t be suggested again (Not matched has an Undo).', ['view' => 'suggested']);
        }
        if (isset($_POST['accept'])) {
            $ids = isset($_POST['g']) && is_array($_POST['g']) ? array_map('sanitize_key', wp_unslash($_POST['g'])) : [];
            if (!$ids) {
                self::back('matches', 'error', 'Check at least one row to link.', ['view' => 'suggested']);
            }
            $typed = isset($_POST['sku']) && is_array($_POST['sku']) ? array_map('sanitize_text_field', wp_unslash($_POST['sku'])) : [];
            $r = Suggestions::accept($ids, $typed);
            if ($r['error'] !== null) {
                self::back('matches', 'error', $r['error'], ['view' => 'suggested']);
            }
            SkuJobs::run_due(15);
            $left = SkuJobs::counts()['queued'];
            $msg = [];
            if ($r['accepted'] > 0) {
                $msg[] = sprintf('Linked %d.', $r['accepted']) . ($r['queued'] > 0 ? ($left > 0 ? sprintf(' %d SKU(s) are still being filled in, in the background.', $left) : ' Their SKUs are filled in.') : '');
            }
            if ($r['changed'] > 0) {
                $msg[] = sprintf('%d had changed since the page loaded and were left alone: have another look.', $r['changed']);
            }
            if ($r['blocked']) {
                $msg[] = 'Not linked: ' . implode(' ', array_slice($r['blocked'], 0, 5)) . (count($r['blocked']) > 5 ? sprintf(' (and %d more)', count($r['blocked']) - 5) : '');
            }
            self::back('matches', $r['accepted'] > 0 && !$r['blocked'] ? 'success' : ($r['accepted'] > 0 ? 'info' : 'error'), implode(' ', $msg), ['view' => 'suggested']);
        }
        self::back('matches', '', '', ['view' => 'suggested']);
    }

    public static function post_match_pair(): void
    {
        self::guard('match_pair');
        $posted = isset($_POST['refs']) && is_array($_POST['refs']) ? array_map('sanitize_text_field', wp_unslash($_POST['refs'])) : [];
        $refs = [];
        foreach ($posted as $v) {
            $ref = self::ref_param($v);
            if ($ref !== '') {
                $refs[] = $ref;
            }
        }
        if (count($refs) < 2) {
            self::back('matches', 'error', 'Pick a listing to pair it with.', ['view' => 'unmatched']);
        }
        $typed = isset($_POST['sku']) ? sanitize_text_field(wp_unslash((string) $_POST['sku'])) : '';
        $r = Suggestions::accept_manual($refs, $typed);
        if ($r['error'] !== null) {
            // back to the picks (the first ref is the listing paired from), where the same reason shows if it stands
            $with = [];
            foreach (array_slice($refs, 1) as $other) {
                $with[explode(':', $other, 2)[0]] = explode(':', $other, 2)[1];
            }
            self::back('matches', 'error', $r['error'], ['view' => 'pair', 'ref' => $refs[0], 'with' => $with, 'review' => 1] + ($typed !== '' ? ['sku' => $typed] : []));
        }
        SkuJobs::run_due(15);
        $left = SkuJobs::counts()['queued'];
        $msg = sprintf('Linked as one item with the SKU %s.', $r['sku']) . ($r['queued'] > 0 ? ($left > 0 ? sprintf(' %d SKU(s) are still being filled in, in the background.', $left) : ' The SKUs are filled in.') : '');
        self::back('matches', 'success', $msg, ['view' => 'unmatched']);
    }

    public static function post_sku_prefix(): void
    {
        self::guard('sku_prefix');
        $raw = isset($_POST['prefix']) ? sanitize_text_field(wp_unslash((string) $_POST['prefix'])) : '';
        $prefix = substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $raw), 0, 10);
        Settings::set('sku_prefix', $prefix !== '' ? $prefix : 'SS-');
        self::back('matches', 'success', 'Saved.', ['view' => 'suggested']);
    }

    public static function post_sku_retry(): void
    {
        self::guard('sku_retry');
        if (!SkuJobs::retry(isset($_POST['id']) ? (int) $_POST['id'] : 0)) {
            self::back('matches', 'error', 'That one is no longer waiting for another try.', ['view' => 'suggested']);
        }
        SkuJobs::run_due(10);
        self::back('matches', 'success', 'Trying again.', ['view' => 'suggested']);
    }

    public static function post_heartbeat(): void
    {
        self::guard('heartbeat');
        Heartbeat::send();
        self::back('health', 'success', 'Contacted the service.');
    }

    public static function post_resolve(): void
    {
        self::guard('resolve');
        $key = Attention::resolve(isset($_POST['id']) ? (int) $_POST['id'] : 0);
        if ($key !== null) {
            Alerts::clear($key, false); // a banner for the same problem goes with it, with no "recovered" mail since the seller handled it
        }
        self::back('attention');
    }

    // forget the live store's identity and logins here without telling the service anything
    public static function post_copy_local(): void
    {
        self::guard('copy_local');
        if (!Plugin::is_copy()) {
            self::back('setup', 'error', 'This site is the registered store, not a copy. To remove it, use Disconnect and unregister.');
        }
        foreach (Settings::MARKETS as $p) {
            Settings::set_token($p, null);
            Catalog::forget($p);
        }
        Settings::set('connected', []);
        Settings::set_mode('preview');
        Settings::set('site_id', '');
        delete_option(Settings::SECRET);
        Settings::forget_site_key();
        Plugin::forget_copy_state();
        Log::info('This copy was disconnected locally (the live store is untouched).');
        self::back('setup', 'success', 'Done: this copy no longer has your live store\'s logins. Your live store is untouched. To test Sold and Synced here, click Start to register it as a store of its own.');
    }

    // one signed call for the address on file, since a copy's saved flags may be search-replaced. if it's this one,
    // this install becomes the store in Preview with a fresh secret, so the old address can't act for it
    public static function post_moved_here(): void
    {
        self::guard('moved_here');
        if (!Plugin::is_copy()) {
            self::back('setup', 'success', 'This site is already the registered store.');
        }
        // nothing else is reported or saved (the login-failure map keeps the service's 24-hour clock where it was)
        $failing = [];
        foreach (Settings::MARKETS as $p) {
            $failing[$p] = !empty(Settings::get('auth_failing', [])[$p]);
        }
        $res = Bridge::heartbeat(['plugin_version' => SOLDANDSYNCED_VERSION, 'auth_failing' => $failing]);
        if ($res['status'] !== 200) {
            self::back('setup', 'error', "Couldn't ask the Sold and Synced service: " . Bridge::error_message($res) . ' Try again in a minute.');
        }
        $flags = (Http::json($res) ?? [])['flags'] ?? [];
        if (!Plugin::moved_here(is_array($flags) ? (string) ($flags['site_url'] ?? '') : '')) {
            self::back('setup', 'error', 'The service still has your store at another address. Email support@soldandsynced.com to move it here, then click this again.');
        }
        Settings::set_mode('preview');
        $key = (string) Settings::site_key();
        $rotated = $key !== '' && Bridge::register($key, Bridge::agreement())['ok'];
        Alerts::raise('mode:reregistered', 'Sold and Synced restarted in Preview', "Your store moved to this address, so Sold and Synced restarted here in Preview. Check Activity and Attention, then switch to Active when you're ready.", 'high', 'mode', ['label' => 'Setup', 'url' => self::url('setup')], true);
        delete_transient('soldandsynced_sched_ok');
        Scheduler::ensure();
        Log::info('The store moved to ' . home_url('/') . ': it runs here now, in Preview' . ($rotated ? ', with a new site secret.' : '; re-register it to change the site secret.'));
        self::back('setup', 'success', 'Moved: Sold and Synced runs on this address now, in Preview.' . ($rotated ? '' : ' In Setup, open Change key or reset and click "Reset this store\'s connection to Sold and Synced" so the old address can\'t act for your store.'));
    }

    public static function post_dismiss(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to do that.', 'soldandsynced'), 403);
        }
        check_admin_referer('soldandsynced_dismiss');
        $sig = isset($_GET['sig']) ? sanitize_text_field(wp_unslash((string) $_GET['sig'])) : '';
        if ($sig !== '' && isset(Alerts::banners()[$sig])) {
            Alerts::dismiss($sig);
        }
        wp_safe_redirect(wp_get_referer() ?: self::url('setup'));
        exit;
    }

    public static function post_retry(): void
    {
        self::guard('retry');
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!Runner::retry($id)) {
            // only a Preview-era row gets the fix-by-hand advice. one that already ran would be changed twice
            $a = Runner::load($id);
            if ($a === null) {
                self::back('activity', 'error', 'That sale is no longer in Activity, so nothing was queued.');
            }
            if (in_array((string) $a['state'], ['gave_up', 'retry'], true) && Runner::before_active($a)) {
                self::back('activity', 'error', 'That sale was recorded before Sold and Synced was switched to Active, so it is not re-run as a real change. If a listing still needs fixing, fix it by hand.');
            }
            self::back('activity', 'info', 'Nothing to retry: that sale was already handled and now reads "' . self::result($a)[0] . '" in Activity. Nothing was queued.');
        }
        self::back('activity', 'success', 'Queued for another try.');
    }

    public static function post_unregister(): void
    {
        self::guard('unregister');
        // a failed call keeps the secret, the only thing that can unregister it later
        $res = Bridge::unregister();
        $signed = ($res['error'] ?? '') !== 'not_registered';
        if ($signed && $res['status'] !== 200 && Bridge::error_code($res) !== 'unknown_site') {
            self::back('setup', 'error', 'Nothing was removed: ' . Bridge::error_message($res) . ' Try again in a minute. If it keeps failing, email support@soldandsynced.com.');
        }
        foreach (Settings::MARKETS as $p) {
            if (Settings::is_connected($p)) {
                Oauth::disconnect($p, false); // unregistering removed its routes
            }
            Catalog::forget($p);
        }
        foreach (['site_id' => '', 'verified' => false, 'connected' => [], 'flags' => []] as $k => $v) {
            Settings::set($k, $v);
        }
        Settings::set_mode('preview');
        Plugin::forget_copy_state();
        delete_option(Settings::SECRET);
        Settings::forget_site_key();
        if (!$signed) {
            self::back('setup', 'warning', "Unregistered here, but this site's saved keys couldn't be read, so the Sold and Synced service wasn't told and may still list it. Email support@soldandsynced.com to remove it.");
        }
        self::back('setup', 'success', 'Unregistered.');
    }

    public static function post_log_csv(): void
    {
        self::guard('log_csv');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="soldandsynced-log-' . gmdate('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['created_at_utc', 'level', 'channel', 'message']);
        foreach (Log::recent(20000) as $r) {
            fputcsv($out, [$r['created_at'], $r['level'], $r['channel'], $r['message']]);
        }
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output for the CSV download, not a file on disk
        exit;
    }
    // phpcs:enable
}
