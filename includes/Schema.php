<?php
declare(strict_types=1);

namespace SoldAndSynced;

defined('ABSPATH') || exit;

// marketplace ids are strings since Etsy ids are 64-bit. no buyer data is stored, only order reference, SKU,
// quantity and title
final class Schema
{
    public const VERSION = 7;
    private const OPTION = 'soldandsynced_schema_version';

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'sns_' . $name;
    }

    // a paused copy keeps the version it was copied with
    public static function version(): int
    {
        return (int) get_option(self::OPTION, 0);
    }

    public static function maybe_upgrade(): void
    {
        if ((int) get_option(self::OPTION, 0) < self::VERSION) {
            self::install();
        }
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $links = self::table('links');
        $events = self::table('events');
        $actions = self::table('actions');
        $processed = self::table('processed');
        $attention = self::table('attention');
        $log = self::table('log');
        $catalog = self::table('catalog');
        $rejects = self::table('rejects');
        $sku_jobs = self::table('sku_jobs');

        dbDelta("CREATE TABLE {$links} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  sku varchar(191) NOT NULL,
  channel varchar(8) NOT NULL,
  remote_id varchar(64) NOT NULL,
  title text NULL,
  last_qty int(11) NULL,
  state varchar(16) NOT NULL DEFAULT 'active',
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY channel_remote_sku (channel, remote_id, sku),
  KEY sku (sku)
) {$charset};");

        dbDelta("CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  origin varchar(8) NOT NULL,
  order_ref varchar(64) NOT NULL,
  line_ref varchar(64) NOT NULL,
  sku varchar(191) NOT NULL,
  qty int(11) NOT NULL,
  title text NULL,
  source varchar(16) NOT NULL,
  sold_at datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY origin_order_line (origin, order_ref, line_ref),
  KEY sku (sku)
) {$charset};");

        // outcome: exactly what was done there, or in Preview what would be (Outcome)
        dbDelta("CREATE TABLE {$actions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  target varchar(8) NOT NULL,
  sku varchar(191) NOT NULL,
  qty_sold int(11) NOT NULL,
  title text NULL,
  decision varchar(12) NULL,
  remote_id varchar(64) NULL,
  before_qty int(11) NULL,
  after_qty int(11) NULL,
  outcome varchar(24) NULL,
  state varchar(12) NOT NULL DEFAULT 'pending',
  attempts int(11) NOT NULL DEFAULT 0,
  next_attempt_at datetime NULL,
  last_error text NULL,
  verified_at datetime NULL,
  planned_at datetime NULL,
  applied_at datetime NULL,
  approved_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_target (event_id, target),
  KEY state_next (state, next_attempt_at),
  KEY sku (sku)
) {$charset};");

        dbDelta("CREATE TABLE {$processed} (
  channel varchar(8) NOT NULL,
  order_ref varchar(64) NOT NULL,
  seen_at datetime NOT NULL,
  PRIMARY KEY  (channel, order_ref),
  KEY seen_at (seen_at)
) {$charset};");

        dbDelta("CREATE TABLE {$attention} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(24) NOT NULL,
  dedupe_key varchar(191) NOT NULL,
  sku varchar(191) NULL,
  channel varchar(8) NULL,
  message text NOT NULL,
  details longtext NULL,
  created_at datetime NOT NULL,
  resolved_at datetime NULL,
  PRIMARY KEY  (id),
  KEY open_items (resolved_at, created_at),
  KEY dedupe_key (dedupe_key)
) {$charset};");

        dbDelta("CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  level varchar(8) NOT NULL,
  channel varchar(8) NULL,
  message text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at)
) {$charset};");

        // every listing as last read, SKU or not, one row each. key_hash is the title as Matcher compares it
        // image_key names the photo address and hashed_key the one image_hash was made from
        dbDelta("CREATE TABLE {$catalog} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  channel varchar(8) NOT NULL,
  remote_id varchar(64) NOT NULL,
  sku varchar(191) NOT NULL DEFAULT '',
  skus smallint(6) NOT NULL DEFAULT 0,
  title text NULL,
  key_hash varchar(40) NOT NULL DEFAULT '',
  price decimal(12,2) NULL,
  currency varchar(3) NOT NULL DEFAULT '',
  qty int(11) NULL,
  variations tinyint(1) NOT NULL DEFAULT 0,
  image_url text NULL,
  image_key varchar(40) NOT NULL DEFAULT '',
  image_hash varchar(16) NOT NULL DEFAULT '',
  hashed_key varchar(40) NOT NULL DEFAULT '',
  last_seen datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY channel_remote (channel, remote_id),
  KEY key_hash (key_hash)
) {$charset};");

        // suggested matches the seller said aren't the same item, keyed by Matcher's group key (the listings, nothing else)
        dbDelta("CREATE TABLE {$rejects} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  group_key varchar(40) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY group_key (group_key)
) {$charset};");

        // SKUs to fill in on listings after the seller accepted a match (SkuJobs), one row per listing
        dbDelta("CREATE TABLE {$sku_jobs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  channel varchar(8) NOT NULL,
  remote_id varchar(64) NOT NULL,
  sku varchar(191) NOT NULL,
  title text NULL,
  state varchar(12) NOT NULL DEFAULT 'queued',
  attempts int(11) NOT NULL DEFAULT 0,
  next_attempt_at datetime NULL,
  last_error text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY channel_remote (channel, remote_id),
  KEY state_next (state, next_attempt_at)
) {$charset};");

        update_option(self::OPTION, self::VERSION, false);
    }

    public static function drop_all(): void
    {
        global $wpdb;
        foreach (['links', 'events', 'actions', 'processed', 'attention', 'log', 'catalog', 'rejects', 'sku_jobs'] as $t) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', self::table($t)));
        }
        delete_option(self::OPTION);
    }
}
