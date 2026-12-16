<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Processes and inspects the Sōsharumedia queue.
 */
class Sosharu_CLI {

    /**
     * Sends due jobs.
     *
     * Waits 5 seconds between jobs (60 seconds after Instagram) to stay below rate limits.
     *
     * ## OPTIONS
     *
     * [--force]
     * : Also send jobs that are not due yet, and ignore a running lock.
     *
     * [--all]
     * : Process every matching job (default: 5).
     *
     * ## EXAMPLES
     *
     *     wp sosharu run
     *     wp sosharu run --force --all
     */
    public function run( $args, $assoc_args ) {
        $force = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
        $all   = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );

        WP_CLI::log( sprintf( 'Checking the queue (%s)…', current_time( 'mysql' ) ) );

        $stats = Sosharu_Queue::process( array(
            'force' => $force,
            'limit' => $all ? 0 : 5,
            'pause' => true,
            'log'   => array( 'WP_CLI', 'log' ),
        ) );

        if ( $stats['locked'] ) {
            WP_CLI::warning( 'Another queue runner is active (lock present). Use --force to override.' );
            return;
        }
        if ( 0 === $stats['processed'] ) {
            WP_CLI::success( 'No due jobs.' );
            return;
        }
        WP_CLI::success( sprintf( 'Done: %d sent, %d simulated, %d retry later, %d failed.', $stats['success'], $stats['simulated'], $stats['retry'], $stats['failed'] ) );
    }

    /**
     * Shows the queue status and the active channels.
     *
     * ## EXAMPLES
     *
     *     wp sosharu status
     *
     * @subcommand status
     */
    public function status( $args, $assoc_args ) {
        $counts = Sosharu_Queue::counts();
        $items  = array();
        foreach ( $counts as $status => $n ) {
            $items[] = array( 'status' => $status, 'jobs' => $n );
        }
        WP_CLI\Utils\format_items( 'table', $items, array( 'status', 'jobs' ) );

        $channels = array();
        foreach ( Sosharu_Settings::platforms() as $key => $platform ) {
            $channels[] = array(
                'channel'    => $platform['name'],
                'active'     => Sosharu_Settings::enabled( $key ) ? 'yes' : 'no',
                'configured' => Sosharu_Settings::configured( $key ) ? 'yes' : 'no',
            );
        }
        WP_CLI\Utils\format_items( 'table', $channels, array( 'channel', 'active', 'configured' ) );

        $last = (int) get_option( 'sosharu_last_run', 0 );
        WP_CLI::log( 'Mode:     ' . ( Sosharu_Settings::get( 'debug_mode' ) === '1' ? 'simulation' : 'live' ) );
        WP_CLI::log( 'WP-Cron:  ' . ( Sosharu_Settings::get( 'cron_enabled' ) === '1' ? 'on' : 'off' ) );
        WP_CLI::log( 'Last run: ' . ( $last ? wp_date( 'Y-m-d H:i:s', $last ) : '-' ) );
    }

    /**
     * Puts a failed job back in the queue.
     *
     * ## OPTIONS
     *
     * <id>
     * : Job ID.
     */
    public function retry( $args, $assoc_args ) {
        if ( Sosharu_Queue::retry( (int) $args[0] ) ) {
            WP_CLI::success( sprintf( 'Job #%d is queued again.', (int) $args[0] ) );
        } else {
            WP_CLI::error( 'Job not found or not failed.' );
        }
    }

    /**
     * Deletes waiting or finished jobs.
     *
     * ## OPTIONS
     *
     * <what>
     * : pending or finished
     * ---
     * options:
     *   - pending
     *   - finished
     * ---
     *
     * [--yes]
     * : Do not ask for confirmation.
     */
    public function clear( $args, $assoc_args ) {
        WP_CLI::confirm( 'pending' === $args[0] ? 'Delete all waiting jobs?' : 'Delete all finished jobs? Their posts could be shared again.', $assoc_args );
        $n = 'pending' === $args[0] ? Sosharu_Queue::clear_pending() : Sosharu_Queue::clear_finished();
        WP_CLI::success( sprintf( '%d jobs deleted.', $n ) );
    }

    /**
     * Checks and renews the Facebook, Instagram and Threads tokens.
     *
     * @subcommand check-tokens
     */
    public function check_tokens( $args, $assoc_args ) {
        $health = Sosharu_OAuth::check_tokens();
        unset( $health['checked'] );
        $items = array();
        foreach ( $health as $platform => $state ) {
            $items[] = array( 'platform' => $platform, 'token' => $state );
        }
        WP_CLI\Utils\format_items( 'table', $items, array( 'platform', 'token' ) );
    }

    /**
     * Prints a template for the secrets file (SOSHARU_SECRETS_FILE) with a new encryption key.
     *
     * ## OPTIONS
     *
     * [--with-current]
     * : Fill in the credentials stored in the database (plain text!).
     *
     * ## EXAMPLES
     *
     *     wp sosharu secrets-template --with-current > /path/outside/webroot/sosharumedia-secrets.json
     *
     * @subcommand secrets-template
     */
    public function secrets_template( $args, $assoc_args ) {
        $current = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'with-current', false );
        WP_CLI::line( Sosharu_Secrets::template( $current ) );
    }

    /**
     * Checks the secrets file.
     *
     * @subcommand secrets-check
     */
    public function secrets_check( $args, $assoc_args ) {
        $s = Sosharu_Secrets::status();
        if ( ! $s['active'] ) {
            WP_CLI::log( 'SOSHARU_SECRETS_FILE is not defined: credentials are stored encrypted in the database.' );
            return;
        }
        WP_CLI::log( 'File: ' . $s['path'] );
        if ( '' !== $s['error'] ) {
            WP_CLI::error( $s['error'] );
        }
        WP_CLI::log( 'Encryption key: ' . ( 'ok' === $s['key'] ? 'ok' : ( 'invalid' === $s['key'] ? 'INVALID (base64 of 32 bytes expected)' : 'none (salts are used)' ) ) );
        WP_CLI::log( sprintf( 'Credentials: %d set, %d missing', count( $s['set'] ), count( $s['missing'] ) ) );
        if ( $s['missing'] ) {
            WP_CLI::log( 'Missing: ' . implode( ', ', $s['missing'] ) );
        }
        $left = Sosharu_Secrets::leftovers();
        if ( $left ) {
            WP_CLI::warning( 'Still in the database but missing in the file (not used): ' . implode( ', ', $left ) );
        }
        if ( $s['inside_wp'] ) {
            WP_CLI::warning( 'The file lies inside the WordPress directory. Move it outside the web root.' );
        }
        if ( $s['world_readable'] ) {
            WP_CLI::warning( 'The file is readable for all users of the server.' );
        }
        if ( 'invalid' !== $s['key'] && ! $s['inside_wp'] && ! $s['world_readable'] ) {
            WP_CLI::success( 'Secrets file is usable.' );
        }
    }
}

WP_CLI::add_command( 'sosharu', 'Sosharu_CLI' );
