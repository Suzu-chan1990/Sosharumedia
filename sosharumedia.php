<?php
/**
 * Plugin Name:       Sōsharumedia
 * Plugin URI:        https://anime-mitsuketa.tokyo/
 * Description:       Shares new posts automatically on Facebook, Instagram, Threads, Bluesky, Mastodon, Misskey, X, Discord, Telegram, TikTok, Pinterest, Reddit and Tumblr through a queue.
 * Version:           1.1.3
 * Requires at least: 7.2
 * Requires PHP:      8.2
 * Author:            Saguya
 * Author URI:        https://github.com/Suzu-chan1990
 * Text Domain:       sosharumedia
 * Domain Path:       /languages
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'SOSHARU_VERSION', '1.1.3' );
define( 'SOSHARU_FILE', __FILE__ );
define( 'SOSHARU_PATH', plugin_dir_path( __FILE__ ) );
define( 'SOSHARU_URL', plugin_dir_url( __FILE__ ) );

/** Schema version of the queue table and the stored settings. */
const SOSHARU_DB_VERSION = 2;

require_once SOSHARU_PATH . 'includes/class-sosharu-crypto.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-security.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-secrets.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-settings.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-queue.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-post.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-oauth.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-publisher.php';
require_once SOSHARU_PATH . 'includes/class-sosharu-metabox.php';

if ( is_admin() ) {
    require_once SOSHARU_PATH . 'includes/class-sosharu-admin.php';
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    require_once SOSHARU_PATH . 'includes/class-sosharu-cli.php';
}

/**
 * Main plugin class: hooks, activation, upgrades and the WP-Cron runner.
 */
final class Sosharu_Plugin {

    /** Recurring WP-Cron event that processes the queue. */
    const CRON_HOOK = 'sosharu_cron_tick';

    /** One-off WP-Cron event scheduled by the "Run queue" button. */
    const RUN_HOOK = 'sosharu_run_queue_event';

    public static function init() {
        add_action( 'init', array( __CLASS__, 'load_textdomain' ), 1 );
        add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ), 5 );
        add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
        add_action( self::CRON_HOOK, array( __CLASS__, 'run_cron' ) );
        add_action( self::RUN_HOOK, array( __CLASS__, 'run_requested' ) );
        add_action( 'init', array( __CLASS__, 'sync_cron' ), 20 );
        add_action( 'init', array( __CLASS__, 'sync_secrets' ), 21 );

        Sosharu_Metabox::init();
        Sosharu_OAuth::init();

        if ( is_admin() ) {
            Sosharu_Admin::init();
        }
    }

    /** Outside WordPress.org, translations are loaded from the plugin's own languages folder. */
    public static function load_textdomain() {
        load_plugin_textdomain( 'sosharumedia', false, dirname( plugin_basename( SOSHARU_FILE ) ) . '/languages' );
    }

    public static function activate() {
        Sosharu_Queue::upgrade();
        self::sync_cron();
    }

    public static function deactivate() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
        wp_clear_scheduled_hook( self::RUN_HOOK );
    }

    /** Runs the schema and settings migration once after an update. */
    public static function maybe_upgrade() {
        if ( (int) get_option( 'sosharu_db_version', 0 ) < SOSHARU_DB_VERSION ) {
            Sosharu_Queue::upgrade();
        }
    }

    /** Five-minute interval for the queue runner. The name is not translated: it is read before init. */
    public static function cron_schedules( $schedules ) {
        if ( ! isset( $schedules['sosharu_5min'] ) ) {
            $schedules['sosharu_5min'] = array(
                'interval' => 5 * MINUTE_IN_SECONDS,
                'display'  => 'Every 5 minutes (Sōsharumedia)',
            );
        }
        return $schedules;
    }

    /** Keeps the recurring event in line with the "Process the queue with WP-Cron" switch. */
    public static function sync_cron() {
        $enabled = Sosharu_Settings::get( 'cron_enabled' ) === '1';
        $next    = wp_next_scheduled( self::CRON_HOOK );

        if ( $enabled && ! $next ) {
            wp_schedule_event( time() + MINUTE_IN_SECONDS, 'sosharu_5min', self::CRON_HOOK );
        } elseif ( ! $enabled && $next ) {
            wp_clear_scheduled_hook( self::CRON_HOOK );
        }
    }

    /** Applies a changed secrets file (admin, cron and WP-CLI only; frontend requests never read it here). */
    public static function sync_secrets() {
        if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            Sosharu_Secrets::sync();
            Sosharu_Settings::encrypt_plain_leftovers();
        }
    }

    /** Recurring runner. */
    public static function run_cron() {
        if ( Sosharu_Settings::get( 'cron_enabled' ) !== '1' ) return;
        Sosharu_Queue::process( array( 'limit' => 10 ) );
    }

    /** One-off runner started from the admin screen. */
    public static function run_requested() {
        Sosharu_Queue::process( array( 'limit' => 10 ) );
    }
}

register_activation_hook( __FILE__, array( 'Sosharu_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Sosharu_Plugin', 'deactivate' ) );

Sosharu_Plugin::init();

/**
 * GitHub update checker (public repository).
 *
 * Loaded only in the admin, during cron and in WP-CLI (update checks usually run via wp-cron),
 * so there is no frontend overhead.
 *
 * Runs on init, not on plugins_loaded: the library registers its cron event right away, and
 * wp_schedule_event() runs every 'cron_schedules' filter. Plugins that translate their schedule
 * names there would otherwise load their translations too early.
 */
add_action( 'init', function () {

    $should_load =
        is_admin()
        || ( defined( 'DOING_CRON' ) && DOING_CRON )
        || ( defined( 'WP_CLI' ) && WP_CLI );

    if ( ! $should_load ) {
        return;
    }

    // Always load the bundled copy. Every class in the library is guarded, and its factory
    // hands out the newest registered version, so several plugins can ship their own copy.
    $puc = SOSHARU_PATH . 'lib/plugin-update-checker/plugin-update-checker.php';
    if ( ! file_exists( $puc ) ) {
        return; // Library missing -> do nothing.
    }
    require_once $puc;

    $updateChecker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
        'https://github.com/Suzu-chan1990/Sosharumedia/',
        SOSHARU_FILE,
        'sosharumedia' // must stay stable: it names the stored update state and the release folder
    );

    // Use release assets (ZIP) instead of the auto-generated "Source code.zip".
    $updateChecker->getVcsApi()->enableReleaseAssets();
}, 20 );
