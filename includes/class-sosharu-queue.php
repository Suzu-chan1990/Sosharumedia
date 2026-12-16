<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The queue table: one row per post and platform.
 *
 * Finished rows are kept (their texts are emptied after 14 days), so a post is never
 * sent twice to the same platform. Times in scheduled_at are site-local (current_time).
 */
class Sosharu_Queue {

    const LOCK_OPTION = 'sosharu_queue_lock';
    const LOCK_TTL    = 15 * MINUTE_IN_SECONDS;
    const MAX_TRIES   = 3;
    const STATUSES    = array( 'pending', 'processing', 'success', 'simulated', 'failed' );

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'sosharu_queue';
    }

    private static function table_exists( string $table ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
    }

    // =================================================================
    // Install and upgrade
    // =================================================================

    /**
     * Creates or updates the table and migrates data from 1.0.x:
     *  - the queue table "{prefix}social_queue" is renamed to "{prefix}sosharu_queue",
     *  - the old settings table "{prefix}sosharu_settings" is emptied into wp_options and removed,
     *  - existing sites keep their Discord headline and process the queue as before (no WP-Cron runner).
     */
    public static function upgrade(): void {
        global $wpdb;

        $table  = self::table();
        $legacy = $wpdb->prefix . 'social_queue';

        $is_update = self::table_exists( $legacy ) || self::table_exists( $table ) || false !== get_option( 'sosharu_debug_mode' );

        if ( self::table_exists( $legacy ) && ! self::table_exists( $table ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
            $wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $legacy, $table ) );
        }

        $charset = $wpdb->get_charset_collate();
        $sql     = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            platform varchar(50) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            scheduled_at datetime NULL DEFAULT NULL,
            final_text longtext NOT NULL,
            media_type varchar(20) DEFAULT 'image',
            media_path text,
            retry_count tinyint(3) unsigned NOT NULL DEFAULT 0,
            log longtext,
            log_excerpt varchar(512),
            PRIMARY KEY  (id),
            KEY status (status),
            KEY scheduled_at (scheduled_at),
            KEY post_platform (post_id,platform)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        self::migrate_settings_table();

        add_option( 'sosharu_debug_mode', '0' );
        if ( $is_update ) {
            // 1.0.x had no WP-Cron runner and a fixed Discord headline: keep both as they were.
            add_option( 'sosharu_cron_enabled', '0', '', false );
            add_option( 'sosharu_discord_intro', '📢 **Neuer Release auf vTubes!**', '', false );
        } else {
            add_option( 'sosharu_cron_enabled', '1', '', false );
        }

        // Leftovers of 1.0.x.
        delete_option( 'sosharu_settings_migrated' );
        delete_option( 'sosharu_queue_run_requested' );
        delete_transient( 'sosharu_api_health' );

        update_option( 'sosharu_db_version', SOSHARU_DB_VERSION );
    }

    /**
     * 1.0.0 kept refreshed Facebook/Threads tokens in "{prefix}sosharu_settings". 1.0.1 moved them
     * to wp_options; this repeats that step for sites that never ran 1.0.1 and removes the table.
     */
    private static function migrate_settings_table(): void {
        global $wpdb;
        $old = $wpdb->prefix . 'sosharu_settings';
        if ( ! self::table_exists( $old ) ) return;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT setting_key, setting_value FROM %i', $old ), OBJECT_K );
        foreach ( array( 'fb_token', 'threads_token' ) as $field ) {
            $opt = 'sosharu_' . $field;
            $exp = $opt . '_expires_at';
            if ( empty( $rows[ $opt ] ) || empty( $rows[ $exp ] ) ) continue;
            $token   = (string) maybe_unserialize( $rows[ $opt ]->setting_value );
            $expires = (int) maybe_unserialize( $rows[ $exp ]->setting_value );
            if ( $token !== '' && $expires > (int) get_option( $exp, 0 ) ) {
                Sosharu_Settings::set_secret( $field, Sosharu_Crypto::decrypt( $token ) );
                update_option( $exp, $expires, false );
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old ) );
        wp_cache_delete( 'sosharu_all', 'sosharu' );
    }

    // =================================================================
    // Adding jobs
    // =================================================================

    /**
     * Adds a job unless the post already has one for this platform that is waiting,
     * running or done. Jobs of one platform are spaced by $buffer seconds.
     */
    public static function add( int $post_id, string $platform, string $text, string $media_path, int $buffer ): bool {
        global $wpdb;
        $table = self::table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM %i WHERE post_id = %d AND platform = %s AND status IN ('pending','processing','success','simulated') LIMIT 1",
            $table, $post_id, $platform
        ) );
        if ( $exists ) return false;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $last = $wpdb->get_var( $wpdb->prepare(
            "SELECT scheduled_at FROM %i WHERE platform = %s AND status = 'pending' ORDER BY scheduled_at DESC LIMIT 1",
            $table, $platform
        ) );

        $now  = current_time( 'mysql' );
        $base = ( $last && $last > $now ) ? strtotime( $last ) : strtotime( $now );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        return (bool) $wpdb->insert(
            $table,
            array(
                'post_id'      => $post_id,
                'platform'     => $platform,
                'status'       => 'pending',
                'scheduled_at' => gmdate( 'Y-m-d H:i:s', $base + $buffer ),
                'final_text'   => $text,
                'media_path'   => $media_path,
                'media_type'   => 'image',
            ),
            array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
        );
    }

    // =================================================================
    // Processing
    // =================================================================

    /** Takes the runner lock. add_option() fails if the row exists, so two runners cannot both win. */
    private static function lock( bool $force ): bool {
        if ( add_option( self::LOCK_OPTION, (string) time(), '', false ) ) return true;

        $since = (int) get_option( self::LOCK_OPTION, 0 );
        if ( $force || ( time() - $since ) >= self::LOCK_TTL ) {
            update_option( self::LOCK_OPTION, (string) time(), false );
            return true;
        }
        return false;
    }

    private static function unlock(): void {
        delete_option( self::LOCK_OPTION );
    }

    public static function locked_since(): int {
        $since = (int) get_option( self::LOCK_OPTION, 0 );
        return ( $since && ( time() - $since ) < self::LOCK_TTL ) ? $since : 0;
    }

    /**
     * Sends due jobs.
     *
     * @param array $args {
     *     @type bool          $force Ignore the schedule and the lock.
     *     @type int           $limit Maximum number of jobs (0 = all).
     *     @type bool          $pause Wait between jobs (WP-CLI only: 60 s after Instagram, 5 s otherwise).
     *     @type callable|null $log   Receives progress messages.
     * }
     * @return array{locked:bool,processed:int,success:int,failed:int,retry:int,simulated:int}
     */
    public static function process( array $args = array() ): array {
        global $wpdb;

        $args  = wp_parse_args( $args, array( 'force' => false, 'limit' => 10, 'pause' => false, 'log' => null ) );
        $log   = is_callable( $args['log'] ) ? $args['log'] : static function () {};
        $stats = array( 'locked' => false, 'processed' => 0, 'success' => 0, 'failed' => 0, 'retry' => 0, 'simulated' => 0 );
        $table = self::table();

        if ( ! self::lock( (bool) $args['force'] ) ) {
            $stats['locked'] = true;
            return $stats;
        }

        try {
            $now = current_time( 'mysql' );
            update_option( 'sosharu_last_run', time(), false );

            // Finished jobs older than 14 days keep only their status (duplicate protection), no texts.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET final_text = '', log = '', log_excerpt = '', media_path = ''
                 WHERE scheduled_at < %s AND status NOT IN ('pending','processing')
                   AND ( final_text <> '' OR log <> '' OR log_excerpt <> '' OR media_path <> '' )",
                $table, wp_date( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS )
            ) );

            // Jobs left in "processing" by a runner that died (fatal error, timeout) are retried.
            // Safe here: this runner holds the lock, so no other runner is working on them.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $recovered = $wpdb->query( $wpdb->prepare(
                "UPDATE %i SET status = 'pending', scheduled_at = %s,
                        log = CONCAT( IFNULL(log,''), ' [RECOVERED] ', %s ),
                        log_excerpt = LEFT( CONCAT( IFNULL(log_excerpt,''), ' [RECOVERED]' ), 512 )
                 WHERE status = 'processing' AND scheduled_at < %s LIMIT 25",
                $table, $now, $now, wp_date( 'Y-m-d H:i:s', time() - 20 * MINUTE_IN_SECONDS )
            ) );
            if ( $recovered ) {
                /* translators: %d: number of jobs */
                $log( sprintf( __( 'Recovered stuck jobs: %d', 'sosharumedia' ), (int) $recovered ) );
            }

            $limit = (int) $args['limit'];
            $sql   = "SELECT * FROM %i WHERE status = 'pending'" . ( $args['force'] ? '' : ' AND scheduled_at <= %s' ) . ' ORDER BY scheduled_at ASC, id ASC' . ( $limit > 0 ? ' LIMIT %d' : '' );
            $vals  = array( $table );
            if ( ! $args['force'] ) $vals[] = $now;
            if ( $limit > 0 ) $vals[] = $limit;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders only, built above
            $jobs = $wpdb->get_results( $wpdb->prepare( $sql, $vals ) );

            if ( empty( $jobs ) ) return $stats;

            $simulate  = Sosharu_Settings::get( 'debug_mode' ) === '1';
            $publisher = new Sosharu_Publisher();
            $last      = end( $jobs );

            foreach ( $jobs as $job ) {
                // Claim atomically: only the runner that flips pending -> processing sends the job.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $claimed = $wpdb->update( $table, array( 'status' => 'processing' ), array( 'id' => $job->id, 'status' => 'pending' ) );
                if ( ! $claimed ) continue;

                $stats['processed']++;
                $name = Sosharu_Settings::platform_name( (string) $job->platform );

                if ( $simulate ) {
                    self::finish( (int) $job->id, 'simulated', '[SIMULATED] ' . $name . ' | ' . mb_substr( (string) $job->final_text, 0, 40 ) . '…' );
                    $stats['simulated']++;
                    /* translators: 1: job ID, 2: platform name */
                    $log( sprintf( __( '#%1$d %2$s: simulated', 'sosharumedia' ), $job->id, $name ) );
                    continue;
                }

                $result = $publisher->publish( $job );

                if ( is_wp_error( $result ) ) {
                    $tries = (int) $job->retry_count + 1;
                    $extra = array( 'retry_count' => $tries );
                    if ( $tries >= self::MAX_TRIES ) {
                        $status = 'failed';
                        $stats['failed']++;
                    } else {
                        // Back off 5, 10, 20 minutes, so three runs in a row do not use up all tries.
                        $status                = 'pending';
                        $extra['scheduled_at'] = wp_date( 'Y-m-d H:i:s', time() + min( 5 * ( 2 ** ( $tries - 1 ) ), 60 ) * MINUTE_IN_SECONDS );
                        $stats['retry']++;
                    }
                    self::finish( (int) $job->id, $status, 'ERROR: ' . $result->get_error_message(), $extra );
                    /* translators: 1: job ID, 2: platform name, 3: error message */
                    $log( sprintf( __( '#%1$d %2$s: %3$s', 'sosharumedia' ), $job->id, $name, Sosharu_Security::clean_log( $result->get_error_message(), 300 ) ) );
                } else {
                    self::finish( (int) $job->id, 'success', sprintf( 'OK: %s', current_time( 'mysql' ) ) );
                    $stats['success']++;
                    /* translators: 1: job ID, 2: platform name */
                    $log( sprintf( __( '#%1$d %2$s: sent', 'sosharumedia' ), $job->id, $name ) );
                }

                // Drip feed against rate limits (WP-CLI only).
                if ( $args['pause'] && $job !== $last ) {
                    $wait = 'instagram' === $job->platform ? 60 : 5;
                    /* translators: %d: seconds */
                    $log( sprintf( __( 'Waiting %d seconds (rate limit protection)…', 'sosharumedia' ), $wait ) );
                    sleep( $wait );
                }
            }
        } finally {
            self::unlock();
        }

        return $stats;
    }

    private static function finish( int $id, string $status, string $message, array $extra = array() ): void {
        global $wpdb;
        $clean = Sosharu_Security::clean_log( $message );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            self::table(),
            array_merge( array( 'status' => $status, 'log' => $clean, 'log_excerpt' => mb_substr( $clean, 0, 512 ) ), $extra ),
            array( 'id' => $id )
        );
    }

    // =================================================================
    // Admin helpers
    // =================================================================

    /** @return array<string,int> Number of jobs per status. */
    public static function counts(): array {
        global $wpdb;
        $counts = array_fill_keys( self::STATUSES, 0 );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', self::table() ) );
        foreach ( (array) $rows as $row ) {
            $counts[ $row->status ] = (int) $row->n;
        }
        return $counts;
    }

    /** @return array<string,int> Sent jobs per platform. */
    public static function sent_per_platform(): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT platform, COUNT(*) AS n FROM %i WHERE status IN ('success','simulated') GROUP BY platform ORDER BY n DESC", self::table() ) );
        $out  = array();
        foreach ( (array) $rows as $row ) {
            $out[ $row->platform ] = (int) $row->n;
        }
        return $out;
    }

    /** Site-local time of the next waiting job, or ''. */
    public static function next_due(): string {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(scheduled_at) FROM %i WHERE status = 'pending'", self::table() ) );
    }

    /** Number of waiting jobs that are overdue by more than an hour. */
    public static function overdue(): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE status = 'pending' AND scheduled_at < %s",
            self::table(), wp_date( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS )
        ) );
    }

    /** @return array{rows:array,total:int} */
    public static function rows( string $status = '', int $page = 1, int $per_page = 25 ): array {
        global $wpdb;
        $table  = self::table();
        $where  = in_array( $status, self::STATUSES, true ) ? $wpdb->prepare( 'WHERE status = %s', $status ) : '';
        $offset = max( 0, ( $page - 1 ) * $per_page );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above
        $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, post_id, platform, status, scheduled_at, retry_count, log_excerpt FROM %i {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $table, $per_page, $offset ) );

        return array( 'rows' => (array) $rows, 'total' => $total );
    }

    /** Puts a job back in the queue for an immediate new attempt. */
    public static function retry( int $id ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->query( $wpdb->prepare(
            "UPDATE %i SET status = 'pending', retry_count = 0, scheduled_at = %s WHERE id = %d AND status IN ('failed','simulated')",
            self::table(), current_time( 'mysql' ), $id
        ) );
    }

    public static function delete( int $id ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
    }

    /** Deletes all waiting jobs. */
    public static function clear_pending(): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status = 'pending'", self::table() ) );
    }

    /**
     * Deletes finished jobs. Posts whose job is deleted could be shared again
     * if they are saved with "Share now" ticked.
     */
    public static function clear_finished(): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status IN ('success','simulated','failed')", self::table() ) );
    }

    public static function total(): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
    }
}
