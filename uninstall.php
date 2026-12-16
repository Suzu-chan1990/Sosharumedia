<?php
/**
 * Sōsharumedia – Uninstall
 *
 * Removes the queue table, all sosharu_* options and transients (including the
 * encrypted credentials), the per-post share settings and scheduled events.
 * The Hydro short link cache (_cached_hydro_url) is left alone: it belongs to Hydro Shortlinks.
 *
 * @package Sosharumedia
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

function sosharu_uninstall_site(): void {
    global $wpdb;

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'sosharu_queue' ) );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'sosharu_settings' ) );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE 'sosharu\\_%'
            OR option_name LIKE '\\_transient\\_sosharu\\_%'
            OR option_name LIKE '\\_transient\\_timeout\\_sosharu\\_%'"
    );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_sosharu_share_active' OR meta_key LIKE '\\_sosharu\\_override\\_%'" );

    wp_clear_scheduled_hook( 'sosharu_cron_tick' );
    wp_clear_scheduled_hook( 'sosharu_run_queue_event' );

    wp_cache_flush();
}

if ( is_multisite() ) {
    foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $sosharu_site_id ) {
        switch_to_blog( (int) $sosharu_site_id );
        sosharu_uninstall_site();
        restore_current_blog();
    }
} else {
    sosharu_uninstall_site();
}
