<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Admin screen: dashboard with section tiles, tabbed sub-pages, instant-saving switches.
 */
class Sosharu_Admin {

    /** Page slug. Unchanged since 1.0: the Meta apps use admin.php?page=sosharu as redirect URI. */
    const PAGE  = 'sosharu';
    const NONCE = 'sosharu_admin';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_assets' ) );
        add_action( 'wp_ajax_sosharu_toggle', array( __CLASS__, 'ajax_toggle' ) );
        add_action( 'wp_ajax_sosharu_save', array( __CLASS__, 'ajax_save' ) );
        add_action( 'wp_ajax_sosharu_action', array( __CLASS__, 'ajax_action' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( SOSHARU_FILE ), array( __CLASS__, 'action_links' ) );
    }

    public static function register_menu() {
        // Same slug, icon and position as 1.0.x.
        add_menu_page( 'Sōsharumedia', 'Sōsharumedia', 'manage_options', self::PAGE, array( __CLASS__, 'render_page' ), 'dashicons-share', 30 );
    }

    public static function action_links( $links ) {
        array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'sosharumedia' ) . '</a>' );
        return $links;
    }

    public static function load_assets( $hook ) {
        if ( 'toplevel_page_' . self::PAGE !== $hook ) return;

        wp_enqueue_style( 'sosharu-admin', SOSHARU_URL . 'css/admin.css', array(), SOSHARU_VERSION );
        wp_enqueue_script( 'sosharu-admin', SOSHARU_URL . 'js/admin.js', array(), SOSHARU_VERSION, true );
        wp_localize_script( 'sosharu-admin', 'SosharuAdmin', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( self::NONCE ),
            'i18n'    => array(
                'saved'   => __( 'Saved', 'sosharumedia' ),
                'error'   => __( 'Error', 'sosharumedia' ),
                'working' => __( 'Working…', 'sosharumedia' ),
                'copied'  => __( 'Copied', 'sosharumedia' ),
            ),
        ) );
    }

    private static function url( string $tab = 'dashboard', array $args = array() ): string {
        $query = array( 'page' => self::PAGE );
        if ( 'dashboard' !== $tab ) $query['tab'] = $tab;
        return add_query_arg( array_merge( $query, $args ), admin_url( 'admin.php' ) );
    }

    private static function nav_groups(): array {
        return array(
            'channels' => array(
                'title' => __( 'Channels', 'sosharumedia' ),
                'icon'  => 'dashicons-share-alt',
                'desc'  => __( 'Switch platforms on and off, credentials, Meta login', 'sosharumedia' ),
                'tabs'  => array(
                    'channels'  => __( 'Overview', 'sosharumedia' ),
                    'meta'      => __( 'Meta', 'sosharumedia' ),
                    'micro'     => __( 'Microblogging', 'sosharumedia' ),
                    'visual'    => __( 'Visual', 'sosharumedia' ),
                    'community' => __( 'Community', 'sosharumedia' ),
                ),
            ),
            'queue'    => array(
                'title' => __( 'Queue', 'sosharumedia' ),
                'icon'  => 'dashicons-list-view',
                'desc'  => __( 'Waiting, sent and failed posts, new attempts', 'sosharumedia' ),
                'tabs'  => array(
                    'queue' => __( 'Queue', 'sosharumedia' ),
                ),
            ),
            'settings' => array(
                'title' => __( 'Settings', 'sosharumedia' ),
                'icon'  => 'dashicons-admin-generic',
                'desc'  => __( 'Automation, simulation mode, queue runner', 'sosharumedia' ),
                'tabs'  => array(
                    'settings' => __( 'Automation', 'sosharumedia' ),
                ),
            ),
            'tools'    => array(
                'title' => __( 'Tools', 'sosharumedia' ),
                'icon'  => 'dashicons-admin-tools',
                'desc'  => __( 'Test message, system information', 'sosharumedia' ),
                'tabs'  => array(
                    'test'   => __( 'Quick test', 'sosharumedia' ),
                    'system' => __( 'System', 'sosharumedia' ),
                ),
            ),
        );
    }

    /** Platform keys per admin tab. */
    private static function group_platforms( string $group ): array {
        return array_keys( array_filter( Sosharu_Settings::platforms(), static fn( $p ) => $p['group'] === $group ) );
    }

    // =================================================================
    // AJAX
    // =================================================================

    /** Capability check for the AJAX handlers. The nonce is verified in each handler itself. */
    private static function ajax_guard() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'sosharumedia' ) ), 403 );
        }
    }

    /** Instant-saving switches: settings and "enable_{platform}". */
    public static function ajax_toggle() {
        check_ajax_referer( self::NONCE, 'nonce' );
        self::ajax_guard();

        $key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
        $on  = isset( $_POST['val'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['val'] ) );

        if ( str_starts_with( $key, 'enable_' ) && isset( Sosharu_Settings::platforms()[ substr( $key, 7 ) ] ) ) {
            Sosharu_Settings::set_enabled( substr( $key, 7 ), $on );
            delete_transient( Sosharu_OAuth::HEALTH );
        } elseif ( in_array( $key, Sosharu_Settings::TOGGLES, true ) ) {
            Sosharu_Settings::set( $key, $on ? '1' : '0' );
            if ( 'cron_enabled' === $key ) {
                Sosharu_Plugin::sync_cron();
            }
        } else {
            wp_send_json_error( array( 'message' => __( 'Unknown setting.', 'sosharumedia' ) ), 400 );
        }

        wp_send_json_success( array( 'message' => __( 'Saved', 'sosharumedia' ) ) );
    }

    /** Forms: credentials of one platform, or the quick test. */
    public static function ajax_save() {
        check_ajax_referer( self::NONCE, 'nonce' );
        self::ajax_guard();

        $section   = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
        $platforms = Sosharu_Settings::platforms();

        if ( 'test' === $section ) {
            self::run_test();
        }

        if ( ! isset( $platforms[ $section ] ) ) {
            wp_send_json_error( array( 'message' => __( 'Unknown form.', 'sosharumedia' ) ), 400 );
        }

        $reload = false;
        foreach ( $platforms[ $section ]['fields'] as $field => $def ) {
            if ( ! isset( $_POST[ $field ] ) ) continue;

            if ( 'secret' === $def['type'] && Sosharu_Secrets::handles( $field ) ) {
                continue; // read from the secrets file, never stored
            }
            if ( 'secret' === $def['type'] ) {
                // Credentials: an empty field keeps the stored value. No text sanitizing: secrets must stay exact.
                $value = trim( (string) wp_unslash( $_POST[ $field ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                if ( $value === '' ) continue;
                if ( str_ends_with( $field, '_token' ) ) {
                    $value = Sosharu_Settings::clean_token( $value );
                }
                if ( 'threads_token' === $field ) {
                    $value = Sosharu_OAuth::threads_manual_token( $value );
                }
                if ( ! Sosharu_Settings::set_secret( $field, $value ) ) {
                    // Fail closed: never store a credential unencrypted.
                    wp_send_json_error( array( 'message' => __( 'Encryption (AES-256-GCM) is not available on this server. Nothing was saved.', 'sosharumedia' ) ), 500 );
                }
                $reload = true;
            } elseif ( 'url' === $def['type'] ) {
                Sosharu_Settings::set( $field, esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ), array( 'https' ) ) );
            } else {
                Sosharu_Settings::set( $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
            }
        }

        if ( 'fb' === $section && isset( $_POST['fb_page_id'] ) ) {
            Sosharu_Settings::set( 'fb_page_id', preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['fb_page_id'] ) ) ) );
        }
        if ( in_array( $section, array( 'fb', 'ig', 'th' ), true ) ) {
            delete_transient( Sosharu_OAuth::HEALTH );
            delete_transient( 'sosharu_fb_pages' );
            $reload = true; // connect buttons depend on the app ID
        }

        wp_send_json_success( array( 'message' => __( 'Saved', 'sosharumedia' ), 'reload' => $reload ) );
    }

    /** Sends a test message right away (also in simulation mode). */
    private static function run_test() {
        $job  = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in ajax_save()
        $text = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $post = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        if ( Sosharu_Settings::key_for_job( $job ) === '' ) {
            wp_send_json_error( array( 'message' => __( 'Unknown platform.', 'sosharumedia' ) ), 400 );
        }
        if ( $post > 0 && ( ! get_post( $post ) || ! current_user_can( 'read_post', $post ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Post not found.', 'sosharumedia' ) ), 400 );
        }
        if ( $text === '' ) {
            wp_send_json_error( array( 'message' => __( 'Please enter a message.', 'sosharumedia' ) ), 400 );
        }

        $result = ( new Sosharu_Publisher() )->publish( (object) array( 'post_id' => $post, 'platform' => $job, 'final_text' => $text ) );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => Sosharu_Security::clean_log( $result->get_error_message(), 400 ) ) );
        }
        /* translators: %s: platform name */
        wp_send_json_success( array( 'message' => sprintf( __( 'Sent to %s.', 'sosharumedia' ), Sosharu_Settings::platform_name( $job ) ) ) );
    }

    /** Buttons. */
    public static function ajax_action() {
        check_ajax_referer( self::NONCE, 'nonce' );
        self::ajax_guard();

        $do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
        $arg = isset( $_POST['arg'] ) ? sanitize_key( wp_unslash( $_POST['arg'] ) ) : '';

        switch ( $do ) {
            case 'run_queue':
                if ( Sosharu_Queue::locked_since() ) {
                    wp_send_json_error( array( 'message' => __( 'The queue is being processed right now.', 'sosharumedia' ) ) );
                }
                if ( ! wp_next_scheduled( Sosharu_Plugin::RUN_HOOK ) ) {
                    wp_schedule_single_event( time(), Sosharu_Plugin::RUN_HOOK );
                }
                spawn_cron();
                wp_send_json_success( array( 'message' => __( 'The queue runs in the background now (up to 10 jobs).', 'sosharumedia' ) ) );
                break;

            case 'clear_pending':
                $n = Sosharu_Queue::clear_pending();
                /* translators: %d: number of jobs */
                wp_send_json_success( array( 'message' => sprintf( _n( '%d waiting job deleted.', '%d waiting jobs deleted.', $n, 'sosharumedia' ), $n ), 'reload' => true ) );
                break;

            case 'clear_finished':
                $n = Sosharu_Queue::clear_finished();
                /* translators: %d: number of jobs */
                wp_send_json_success( array( 'message' => sprintf( _n( '%d finished job deleted.', '%d finished jobs deleted.', $n, 'sosharumedia' ), $n ), 'reload' => true ) );
                break;

            case 'retry':
                if ( Sosharu_Queue::retry( absint( $arg ) ) ) {
                    wp_send_json_success( array( 'message' => __( 'The job is queued again.', 'sosharumedia' ), 'reload' => true ) );
                }
                wp_send_json_error( array( 'message' => __( 'The job cannot be retried.', 'sosharumedia' ) ) );
                break;

            case 'delete':
                if ( Sosharu_Queue::delete( absint( $arg ) ) ) {
                    wp_send_json_success( array( 'message' => __( 'Job deleted.', 'sosharumedia' ), 'reload' => true ) );
                }
                wp_send_json_error( array( 'message' => __( 'Job not found.', 'sosharumedia' ) ) );
                break;

            case 'check_tokens':
                Sosharu_OAuth::check_tokens();
                wp_send_json_success( array( 'message' => __( 'Tokens checked.', 'sosharumedia' ), 'reload' => true ) );
                break;

            case 'fb_pages':
                $pages = Sosharu_OAuth::facebook_pages( true );
                if ( is_wp_error( $pages ) ) {
                    wp_send_json_error( array( 'message' => Sosharu_Security::clean_log( $pages->get_error_message(), 300 ) ) );
                }
                wp_send_json_success( array( 'message' => __( 'Pages loaded.', 'sosharumedia' ), 'reload' => true ) );
                break;

            case 'disconnect':
                $platform = Sosharu_Settings::platforms()[ $arg ] ?? null;
                if ( ! $platform ) {
                    wp_send_json_error( array( 'message' => __( 'Unknown platform.', 'sosharumedia' ) ), 400 );
                }
                foreach ( array_keys( $platform['fields'] ) as $field ) {
                    delete_option( 'sosharu_' . $field );
                    delete_option( 'sosharu_' . $field . '_expires_at' );
                }
                if ( 'fb' === $arg ) {
                    delete_option( 'sosharu_fb_page_id' );
                    delete_option( 'sosharu_fb_page_name' );
                    delete_transient( 'sosharu_fb_pages' );
                }
                if ( 'ig' === $arg ) {
                    delete_option( 'sosharu_ig_ig_user_id' );
                    delete_option( 'sosharu_ig_page_id' );
                }
                delete_transient( Sosharu_OAuth::HEALTH );
                /* translators: %s: platform name */
                wp_send_json_success( array( 'message' => sprintf( __( '%s: credentials removed.', 'sosharumedia' ), $platform['name'] ), 'reload' => true ) );
                break;
        }

        wp_send_json_error( array( 'message' => __( 'Unknown action.', 'sosharumedia' ) ), 400 );
    }

    // =================================================================
    // Render helpers
    // =================================================================

    private static function toggle( string $key, bool $checked, string $label, string $desc = '' ) {
        ?>
        <div class="ssm-switch-row">
            <div class="ssm-switch-text">
                <span class="ssm-switch-label"><?php echo esc_html( $label ); ?></span>
                <?php if ( $desc !== '' ) : ?><span class="ssm-switch-desc"><?php echo esc_html( $desc ); ?></span><?php endif; ?>
            </div>
            <label class="ssm-switch">
                <input type="checkbox" data-ssm-toggle="<?php echo esc_attr( $key ); ?>" <?php checked( $checked ); ?> aria-label="<?php echo esc_attr( $label ); ?>">
                <span class="ssm-slider"></span>
            </label>
        </div>
        <?php
    }

    private static function action_button( string $do, string $label, array $args = array() ) {
        $class = empty( $args['primary'] ) ? 'button-secondary' : 'button-primary';
        if ( ! empty( $args['danger'] ) ) $class .= ' ssm-danger';
        if ( ! empty( $args['mini'] ) ) $class .= ' ssm-mini';
        printf(
            '<button type="button" class="button %1$s" data-ssm-do="%2$s"%3$s%4$s%5$s>%6$s</button>',
            esc_attr( $class ),
            esc_attr( $do ),
            isset( $args['arg'] ) ? ' data-ssm-arg="' . esc_attr( (string) $args['arg'] ) . '"' : '',
            ! empty( $args['confirm'] ) ? ' data-ssm-confirm="' . esc_attr( $args['confirm'] ) . '"' : '',
            ! empty( $args['result'] ) ? ' data-ssm-result="' . esc_attr( $args['result'] ) . '"' : '',
            esc_html( $label )
        );
    }

    private static function pill( bool $good, string $label ) {
        echo '<span class="ssm-pill ' . ( $good ? 'good' : 'bad' ) . '">' . esc_html( $label ) . '</span>';
    }

    private static function kv( string $key, string $value, string $state = '' ) {
        echo '<div class="ssm-kv"><span class="k">' . esc_html( $key ) . '</span><span class="v">';
        if ( '' !== $state ) {
            self::pill( 'good' === $state, $value );
        } else {
            echo esc_html( $value );
        }
        echo '</span></div>';
    }

    private static function datetime( int $timestamp ): string {
        return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) : '–';
    }

    /** Site-local MySQL time to a readable date. */
    private static function local_time( string $mysql ): string {
        if ( '' === $mysql ) return '–';
        $date = date_create_immutable( $mysql, wp_timezone() );
        return $date ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $date->getTimestamp() ) : '–';
    }

    /** First problem of the secrets file as one sentence. */
    private static function secrets_problem( array $s ): string {
        if ( '' !== $s['error'] ) return $s['error'];
        if ( 'invalid' === $s['key'] ) return __( 'encryption_key is not a base64 encoded 32-byte key.', 'sosharumedia' );
        if ( $s['inside_wp'] ) return __( 'The file lies inside the WordPress directory. Move it outside the web root.', 'sosharumedia' );
        if ( $s['world_readable'] ) return __( 'The file is readable for all users of the server. Allow only the web server user to read it.', 'sosharumedia' );
        return '';
    }

    private static function secrets_card() {
        $s     = Sosharu_Secrets::status();
        $names = array();
        foreach ( Sosharu_Settings::platforms() as $p ) {
            foreach ( $p['fields'] as $field => $def ) {
                $names[ $field ] = $p['name'] . ': ' . $def['label'];
            }
        }
        ?>
        <div class="ssm-card ssm-span-3">
            <h3><?php esc_html_e( 'Secrets file', 'sosharumedia' ); ?></h3>
            <?php if ( ! $s['active'] ) : ?>
                <p class="ssm-switch-desc"><?php esc_html_e( 'Credentials are stored encrypted in the database (key from the salts in wp-config.php). With a secrets file they are not stored in the database at all: define the path in wp-config.php and put the file outside the web root, readable only by the web server user.', 'sosharumedia' ); ?></p>
                <div class="ssm-code-list">
                    <div><code>define( 'SOSHARU_SECRETS_FILE', '/path/outside/webroot/sosharumedia-secrets.json' );</code></div>
                    <div><code>wp sosharu secrets-template --with-current &gt; /path/outside/webroot/sosharumedia-secrets.json</code> <span><?php esc_html_e( 'template with the stored credentials and a new encryption key', 'sosharumedia' ); ?></span></div>
                </div>
                <div class="ssm-mini-text"><?php esc_html_e( 'The access tokens of Facebook, Instagram and Threads are renewed by the plugin and stay in the database. With "encryption_key" in the file they are encrypted with that key, so the database and wp-config.php alone are not enough to read them.', 'sosharumedia' ); ?></div>
            <?php else : ?>
                <?php
                self::kv( __( 'File', 'sosharumedia' ), $s['path'] );
                if ( '' !== self::secrets_problem( $s ) ) {
                    echo '<div class="ssm-note ssm-note-warn">' . esc_html( self::secrets_problem( $s ) ) . '</div>';
                }
                if ( '' === $s['error'] ) {
                    self::kv( __( 'Encryption key for the Meta tokens', 'sosharumedia' ), 'ok' === $s['key'] ? __( 'Set', 'sosharumedia' ) : ( 'invalid' === $s['key'] ? __( 'Invalid', 'sosharumedia' ) : __( 'None (salts are used)', 'sosharumedia' ) ), 'ok' === $s['key'] ? 'good' : 'bad' );
                    /* translators: 1: credentials in the file, 2: all credentials */
                    self::kv( __( 'Credentials in the file', 'sosharumedia' ), sprintf( __( '%1$d of %2$d', 'sosharumedia' ), count( $s['set'] ), count( $s['set'] ) + count( $s['missing'] ) ) );
                }
                $left = Sosharu_Secrets::leftovers();
                if ( $left ) {
                    echo '<div class="ssm-note ssm-note-warn">' . esc_html( __( 'Still in the database, but missing in the file (not used):', 'sosharumedia' ) . ' ' . implode( ', ', array_map( static fn( $f ) => $names[ $f ] ?? $f, $left ) ) ) . '</div>';
                }
                ?>
                <div class="ssm-mini-text"><?php esc_html_e( 'Fixed credentials are read only from the file and cannot be changed here. Values that the file provides are removed from the database. Changing or removing encryption_key makes the stored Meta tokens unreadable: connect Facebook, Instagram and Threads again afterwards.', 'sosharumedia' ); ?></div>
                <div class="ssm-code-list"><div><code>wp sosharu secrets-check</code> <span><?php esc_html_e( 'check the file', 'sosharumedia' ); ?></span></div></div>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function status_label( string $status ): string {
        return match ( $status ) {
            'pending'    => __( 'Waiting', 'sosharumedia' ),
            'processing' => __( 'Sending', 'sosharumedia' ),
            'success'    => __( 'Sent', 'sosharumedia' ),
            'simulated'  => __( 'Simulated', 'sosharumedia' ),
            'failed'     => __( 'Failed', 'sosharumedia' ),
            default      => $status,
        };
    }

    // =================================================================
    // Page
    // =================================================================

    public static function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab navigation only
        $groups = self::nav_groups();

        $current = null;
        foreach ( $groups as $g_id => $group ) {
            if ( isset( $group['tabs'][ $tab ] ) ) {
                $current = $g_id;
                break;
            }
        }
        if ( null === $current ) $tab = 'dashboard';

        $banner = file_exists( SOSHARU_PATH . 'assets/banner-772x250.png' );
        ?>
        <div id="ssm-toast" role="status" aria-live="polite"></div>
        <div class="ssm-wrap">
            <div class="ssm-header<?php echo $banner ? ' ssm-header-brand' : ''; ?>">
                <div class="ssm-title">
                    <?php if ( $banner ) : ?>
                        <img class="ssm-banner" src="<?php echo esc_url( SOSHARU_URL . 'assets/banner-772x250.png' ); ?>"<?php if ( file_exists( SOSHARU_PATH . 'assets/banner-1544x500.png' ) ) : ?> srcset="<?php echo esc_url( SOSHARU_URL . 'assets/banner-772x250.png' ); ?> 1x, <?php echo esc_url( SOSHARU_URL . 'assets/banner-1544x500.png' ); ?> 2x"<?php endif; ?> width="772" height="250" alt="Sōsharumedia">
                    <?php else : ?>
                        <span class="ssm-kanji">ソーシャル</span> Sōsharumedia
                    <?php endif; ?>
                </div>
                <div class="ssm-badges">
                    <?php if ( Sosharu_Settings::get( 'debug_mode' ) === '1' ) : ?>
                        <span class="ssm-badge ssm-badge-warn"><?php esc_html_e( 'Simulation', 'sosharumedia' ); ?></span>
                    <?php endif; ?>
                    <span class="ssm-badge">v<?php echo esc_html( SOSHARU_VERSION ); ?></span>
                </div>
            </div>

            <?php if ( 'dashboard' === $tab ) : ?>
                <?php self::render_dashboard( $groups ); ?>
            <?php else : ?>
                <div class="ssm-inner-nav">
                    <a href="<?php echo esc_url( self::url() ); ?>" class="ssm-back-btn"><span class="dashicons dashicons-arrow-left-alt2"></span> <?php esc_html_e( 'Dashboard', 'sosharumedia' ); ?></a>
                    <div class="ssm-horizontal-tabs">
                        <?php foreach ( $groups[ $current ]['tabs'] as $t_id => $t_label ) : ?>
                            <a href="<?php echo esc_url( self::url( $t_id ) ); ?>" class="ssm-h-tab<?php echo $tab === $t_id ? ' active' : ''; ?>"><?php echo esc_html( $t_label ); ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php
                switch ( $tab ) {
                    case 'channels':  self::tab_channels(); break;
                    case 'meta':      self::tab_meta(); break;
                    case 'micro':
                    case 'visual':
                    case 'community': self::tab_platforms( $tab ); break;
                    case 'queue':     self::tab_queue(); break;
                    case 'settings':  self::tab_settings(); break;
                    case 'test':      self::tab_test(); break;
                    case 'system':    self::tab_system(); break;
                }
                ?>
            <?php endif; ?>
        </div>
        <?php
    }

    // -----------------------------------------------------------------
    // Dashboard
    // -----------------------------------------------------------------

    private static function status(): array {
        $counts     = Sosharu_Queue::counts();
        $enabled    = Sosharu_Settings::enabled_platforms();
        $unset      = array_values( array_filter( $enabled, static fn( $k ) => ! Sosharu_Settings::configured( $k ) ) );
        $overdue    = Sosharu_Queue::overdue();
        $simulate   = Sosharu_Settings::get( 'debug_mode' ) === '1';
        $health     = get_transient( Sosharu_OAuth::HEALTH );
        $expired    = is_array( $health ) ? array_keys( array_filter( $health, static fn( $v ) => 'expired' === $v ) ) : array();
        $sent       = $counts['success'] + $counts['simulated'];
        $done       = $sent + $counts['failed'];
        $rate       = $done > 0 ? (int) round( $sent / $done * 100 ) : null;
        $recs       = array();

        if ( empty( $enabled ) ) {
            $recs[] = array( 'level' => 'important', 'title' => __( 'No channel is active', 'sosharumedia' ), 'desc' => __( 'Switch on at least one platform, otherwise nothing is shared.', 'sosharumedia' ), 'url' => self::url( 'channels' ), 'action' => __( 'Channels', 'sosharumedia' ) );
        }
        if ( $unset ) {
            $names  = implode( ', ', array_map( static fn( $k ) => Sosharu_Settings::platforms()[ $k ]['name'], $unset ) );
            $recs[] = array( 'level' => 'important', 'title' => __( 'Credentials are missing', 'sosharumedia' ), 'desc' => $names, 'url' => self::url( 'channels' ), 'action' => __( 'Set up', 'sosharumedia' ) );
        }
        if ( $overdue > 0 ) {
            $recs[] = array(
                'level'  => 'important',
                /* translators: %d: number of jobs */
                'title'  => sprintf( _n( '%d job has been waiting for over an hour', '%d jobs have been waiting for over an hour', $overdue, 'sosharumedia' ), $overdue ),
                'desc'   => __( 'Nothing processes the queue. Switch on the WP-Cron runner or run "wp sosharu run" from a system cron job.', 'sosharumedia' ),
                'url'    => self::url( 'settings' ),
                'action' => __( 'Automation', 'sosharumedia' ),
            );
        }
        if ( $expired ) {
            $recs[] = array( 'level' => 'important', 'title' => __( 'A Meta token has expired', 'sosharumedia' ), 'desc' => implode( ', ', array_map( 'ucfirst', $expired ) ), 'url' => self::url( 'meta' ), 'action' => __( 'Reconnect', 'sosharumedia' ) );
        }
        if ( ! Sosharu_Crypto::available() ) {
            $recs[] = array( 'level' => 'important', 'title' => __( 'Encryption is not available', 'sosharumedia' ), 'desc' => __( 'PHP has no OpenSSL with AES-256-GCM. Credentials cannot be saved until it is available.', 'sosharumedia' ), 'url' => self::url( 'system' ), 'action' => __( 'System', 'sosharumedia' ) );
        }
        $plain = Sosharu_Settings::plain_secrets();
        if ( $plain ) {
            $recs[] = array( 'level' => 'important', 'title' => __( 'Credentials stored without encryption', 'sosharumedia' ), 'desc' => implode( ', ', $plain ), 'url' => self::url( 'system' ), 'action' => __( 'System', 'sosharumedia' ) );
        }
        $secrets = Sosharu_Secrets::status();
        if ( $secrets['active'] && ( '' !== $secrets['error'] || 'invalid' === $secrets['key'] || $secrets['inside_wp'] || $secrets['world_readable'] ) ) {
            $recs[] = array( 'level' => 'important', 'title' => __( 'Problem with the secrets file', 'sosharumedia' ), 'desc' => self::secrets_problem( $secrets ), 'url' => self::url( 'settings' ), 'action' => __( 'Details', 'sosharumedia' ) );
        }
        if ( Sosharu_Secrets::leftovers() ) {
            $recs[] = array( 'level' => 'recommended', 'title' => __( 'Credentials left in the database', 'sosharumedia' ), 'desc' => __( 'They are missing in the secrets file and are not used. Add them to the file or remove them.', 'sosharumedia' ), 'url' => self::url( 'settings' ), 'action' => __( 'Details', 'sosharumedia' ) );
        }
        if ( $simulate ) {
            $recs[] = array( 'level' => 'recommended', 'title' => __( 'Simulation mode is on', 'sosharumedia' ), 'desc' => __( 'Jobs are marked as simulated, nothing is posted.', 'sosharumedia' ), 'url' => self::url( 'settings' ), 'action' => __( 'Settings', 'sosharumedia' ) );
        }
        if ( $counts['failed'] > 0 ) {
            $recs[] = array(
                'level'  => 'recommended',
                /* translators: %d: number of jobs */
                'title'  => sprintf( _n( '%d job failed', '%d jobs failed', $counts['failed'], 'sosharumedia' ), $counts['failed'] ),
                'desc'   => __( 'Check the error message and try again.', 'sosharumedia' ),
                'url'    => self::url( 'queue', array( 'status' => 'failed' ) ),
                'action' => __( 'Queue', 'sosharumedia' ),
            );
        }
        if ( ! $secrets['active'] ) {
            $recs[] = array( 'level' => 'optional', 'title' => __( 'Credentials are stored in the database', 'sosharumedia' ), 'desc' => __( 'Encrypted, but a secrets file outside the web root keeps them out of the database entirely.', 'sosharumedia' ), 'url' => self::url( 'settings' ), 'action' => __( 'Secrets file', 'sosharumedia' ) );
        }
        if ( Sosharu_Settings::get( 'cron_enabled' ) !== '1' && ! get_option( 'sosharu_last_run' ) ) {
            $recs[] = array( 'level' => 'optional', 'title' => __( 'The queue has never run', 'sosharumedia' ), 'desc' => __( 'Switch on the WP-Cron runner, or use WP-CLI.', 'sosharumedia' ), 'url' => self::url( 'settings' ), 'action' => __( 'Automation', 'sosharumedia' ) );
        }

        if ( empty( $enabled ) ) {
            $name  = __( 'Not set up', 'sosharumedia' );
            $desc  = __( 'Choose the platforms to share new posts on.', 'sosharumedia' );
            $class = 'ssm-score-danger';
        } elseif ( $overdue > 0 || $expired || $unset ) {
            $name  = __( 'Needs attention', 'sosharumedia' );
            $desc  = __( 'Posts are queued, but some of them cannot be sent.', 'sosharumedia' );
            $class = 'ssm-score-danger';
        } elseif ( $simulate ) {
            $name  = __( 'Simulation', 'sosharumedia' );
            $desc  = __( 'Everything runs, but nothing is posted.', 'sosharumedia' );
            $class = 'ssm-score-warn';
        } else {
            $name  = __( 'Live', 'sosharumedia' );
            $desc  = __( 'New posts are shared on the active channels.', 'sosharumedia' );
            $class = ( null !== $rate && $rate < 80 ) ? 'ssm-score-warn' : '';
        }

        return compact( 'counts', 'enabled', 'rate', 'recs', 'name', 'desc', 'class', 'health', 'simulate' );
    }

    private static function render_dashboard( array $groups ) {
        $s        = self::status();
        $counts   = $s['counts'];
        $recs     = array_slice( $s['recs'], 0, 3 );
        $last     = (int) get_option( 'sosharu_last_run', 0 );
        $cron     = Sosharu_Settings::get( 'cron_enabled' ) === '1';
        $hydro    = function_exists( 'hydro_create_or_get_shortlink' );
        $platform = Sosharu_Settings::platforms();
        ?>
        <div class="ssm-dashboard-hero">
            <div class="ssm-status-card">
                <div class="ssm-status-label"><?php esc_html_e( 'Sharing status', 'sosharumedia' ); ?></div>
                <div class="ssm-status-main">
                    <div class="ssm-score <?php echo esc_attr( $s['class'] ); ?>">
                        <strong><?php echo null === $s['rate'] ? '–' : esc_html( $s['rate'] . '%' ); ?></strong><small><?php esc_html_e( 'success', 'sosharumedia' ); ?></small>
                    </div>
                    <div>
                        <div class="ssm-status-name"><?php echo esc_html( $s['name'] ); ?></div>
                        <div class="ssm-status-desc"><?php echo esc_html( $s['desc'] ); ?></div>
                    </div>
                </div>
                <div class="ssm-status-meta">
                    <span class="ssm-status-chip"><?php echo esc_html( sprintf( /* translators: 1: active channels, 2: all channels */ __( '%1$d / %2$d channels', 'sosharumedia' ), count( $s['enabled'] ), count( $platform ) ) ); ?></span>
                    <span class="ssm-status-chip"><span class="ssm-dot" style="background:<?php echo $cron ? '#10b981' : '#94a3b8'; ?>"></span><?php echo $cron ? esc_html__( 'WP-Cron runner on', 'sosharumedia' ) : esc_html__( 'WP-Cron runner off', 'sosharumedia' ); ?></span>
                    <span class="ssm-status-chip"><span class="ssm-dot" style="background:<?php echo $hydro ? '#10b981' : '#94a3b8'; ?>"></span><?php echo $hydro ? esc_html__( 'Hydro short links', 'sosharumedia' ) : esc_html__( 'Permalinks', 'sosharumedia' ); ?></span>
                </div>
                <div class="ssm-recommendations">
                    <div class="ssm-rec-head">
                        <span class="ssm-rec-title"><?php esc_html_e( 'Recommended actions', 'sosharumedia' ); ?></span>
                        <span class="ssm-rec-count"><?php echo esc_html( (string) count( $s['recs'] ) ); ?></span>
                    </div>
                    <?php if ( empty( $recs ) ) : ?>
                        <div class="ssm-muted"><?php esc_html_e( 'Nothing to do. Everything runs.', 'sosharumedia' ); ?></div>
                    <?php else : ?>
                        <div class="ssm-rec-list">
                            <?php foreach ( $recs as $rec ) : ?>
                                <div class="ssm-rec <?php echo esc_attr( $rec['level'] ); ?>">
                                    <span class="ssm-rec-dot"></span>
                                    <div class="ssm-rec-main">
                                        <div class="ssm-rec-titleline"><?php echo esc_html( $rec['title'] ); ?>
                                            <span class="ssm-rec-badge"><?php echo esc_html( 'important' === $rec['level'] ? __( 'Important', 'sosharumedia' ) : ( 'optional' === $rec['level'] ? __( 'Optional', 'sosharumedia' ) : __( 'Recommended', 'sosharumedia' ) ) ); ?></span>
                                        </div>
                                        <div class="ssm-rec-desc"><?php echo esc_html( $rec['desc'] ); ?></div>
                                    </div>
                                    <a class="ssm-rec-link" href="<?php echo esc_url( $rec['url'] ); ?>"><?php echo esc_html( $rec['action'] ); ?> ›</a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="ssm-away-card">
                <div class="ssm-away-head">
                    <div>
                        <h3><?php esc_html_e( 'Queue', 'sosharumedia' ); ?></h3>
                        <p><?php esc_html_e( 'Published posts wait here until they are sent, platform by platform.', 'sosharumedia' ); ?></p>
                    </div>
                    <a class="button button-secondary ssm-mini" href="<?php echo esc_url( self::url( 'queue' ) ); ?>"><?php esc_html_e( 'Open', 'sosharumedia' ); ?></a>
                </div>
                <?php
                self::kv( __( 'Waiting', 'sosharumedia' ), number_format_i18n( $counts['pending'] ) );
                self::kv( __( 'Next job due', 'sosharumedia' ), self::local_time( Sosharu_Queue::next_due() ) );
                self::kv( __( 'Last run', 'sosharumedia' ), self::datetime( $last ) );
                $locked = Sosharu_Queue::locked_since();
                self::kv( __( 'Runner', 'sosharumedia' ), $locked ? __( 'Running', 'sosharumedia' ) : ( $cron ? __( 'WP-Cron, every 5 minutes', 'sosharumedia' ) : __( 'WP-CLI / manual', 'sosharumedia' ) ) );
                ?>
                <div class="ssm-actions">
                    <?php self::action_button( 'run_queue', __( 'Run queue now', 'sosharumedia' ), array( 'primary' => true, 'result' => 'ssm-run-result' ) ); ?>
                    <span id="ssm-run-result" class="ssm-result"></span>
                </div>
                <?php $per_platform = array_slice( Sosharu_Queue::sent_per_platform(), 0, 6, true ); ?>
                <?php if ( $per_platform ) : ?>
                    <div class="ssm-away-sub"><?php esc_html_e( 'Sent per platform', 'sosharumedia' ); ?></div>
                    <?php
                    foreach ( $per_platform as $job => $n ) {
                        self::kv( Sosharu_Settings::platform_name( (string) $job ), number_format_i18n( $n ) );
                    }
                    ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="ssm-metric-grid">
            <div class="ssm-metric">
                <div class="ssm-metric-label"><?php esc_html_e( 'Waiting', 'sosharumedia' ); ?></div>
                <div class="ssm-metric-value"><?php echo esc_html( number_format_i18n( $counts['pending'] + $counts['processing'] ) ); ?></div>
                <div class="ssm-metric-note"><?php esc_html_e( 'Jobs in the queue', 'sosharumedia' ); ?></div>
            </div>
            <div class="ssm-metric">
                <div class="ssm-metric-label"><?php esc_html_e( 'Sent', 'sosharumedia' ); ?></div>
                <div class="ssm-metric-value"><?php echo esc_html( number_format_i18n( $counts['success'] ) ); ?></div>
                <div class="ssm-metric-note"><?php echo esc_html( sprintf( /* translators: %s: number of simulated jobs */ __( '%s simulated', 'sosharumedia' ), number_format_i18n( $counts['simulated'] ) ) ); ?></div>
            </div>
            <div class="ssm-metric">
                <div class="ssm-metric-label"><?php esc_html_e( 'Failed', 'sosharumedia' ); ?></div>
                <div class="ssm-metric-value"><?php echo esc_html( number_format_i18n( $counts['failed'] ) ); ?></div>
                <div class="ssm-metric-note"><?php esc_html_e( 'After three attempts', 'sosharumedia' ); ?></div>
            </div>
            <div class="ssm-metric">
                <div class="ssm-metric-label"><?php esc_html_e( 'Channels', 'sosharumedia' ); ?></div>
                <div class="ssm-metric-value"><?php echo esc_html( count( $s['enabled'] ) . ' / ' . count( $platform ) ); ?></div>
                <div class="ssm-metric-note"><?php esc_html_e( 'Active platforms', 'sosharumedia' ); ?></div>
            </div>
        </div>

        <div class="ssm-cockpit-grid">
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Channels', 'sosharumedia' ); ?></h3>
                <div class="ssm-protection-list">
                    <?php foreach ( $platform as $key => $p ) : ?>
                        <?php
                        $on  = Sosharu_Settings::enabled( $key );
                        $set = Sosharu_Settings::configured( $key );
                        ?>
                        <div class="ssm-protection-item">
                            <span class="ssm-protection-name"><span class="ssm-dot" style="background:<?php echo esc_attr( $p['color'] ); ?>"></span> <?php echo esc_html( $p['name'] ); ?></span>
                            <span class="ssm-mini-status <?php echo $on ? ( $set ? 'on' : 'warn' ) : 'off'; ?>"><?php echo $on ? ( $set ? esc_html__( 'Active', 'sosharumedia' ) : esc_html__( 'Not set up', 'sosharumedia' ) ) : esc_html__( 'Off', 'sosharumedia' ); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Meta tokens', 'sosharumedia' ); ?></h3>
                <?php self::token_rows( $s['health'] ); ?>
                <div class="ssm-actions">
                    <?php self::action_button( 'check_tokens', __( 'Check and renew', 'sosharumedia' ), array( 'mini' => true ) ); ?>
                    <a class="button button-secondary ssm-mini" href="<?php echo esc_url( self::url( 'meta' ) ); ?>"><?php esc_html_e( 'Meta settings', 'sosharumedia' ); ?></a>
                </div>
            </div>
        </div>

        <div class="ssm-card ssm-recent">
            <h3><?php esc_html_e( 'Recent activity', 'sosharumedia' ); ?></h3>
            <?php self::jobs_table( Sosharu_Queue::rows( '', 1, 8 )['rows'], false ); ?>
        </div>

        <div class="ssm-section-grid">
            <?php foreach ( $groups as $group ) : ?>
                <a href="<?php echo esc_url( self::url( (string) array_key_first( $group['tabs'] ) ) ); ?>" class="ssm-section-card">
                    <div class="ssm-section-icon"><span class="dashicons <?php echo esc_attr( $group['icon'] ); ?>"></span></div>
                    <div class="ssm-section-info">
                        <h3><?php echo esc_html( $group['title'] ); ?></h3>
                        <p><?php echo esc_html( $group['desc'] ); ?></p>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
        <?php
    }

    private static function token_rows( $health ) {
        $labels = array( 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'threads' => 'Threads' );
        if ( ! is_array( $health ) ) {
            echo '<div class="ssm-muted">' . esc_html__( 'Not checked yet.', 'sosharumedia' ) . '</div>';
            return;
        }
        foreach ( $labels as $id => $label ) {
            $state = $health[ $id ] ?? 'off';
            if ( 'off' === $state ) {
                self::kv( $label, __( 'Inactive', 'sosharumedia' ) );
            } else {
                self::kv( $label, 'ok' === $state ? __( 'Valid', 'sosharumedia' ) : __( 'Expired', 'sosharumedia' ), 'ok' === $state ? 'good' : 'bad' );
            }
        }
        if ( ! empty( $health['checked'] ) ) {
            /* translators: %s: date and time */
            echo '<div class="ssm-mini-text">' . esc_html( sprintf( __( 'Checked: %s', 'sosharumedia' ), self::datetime( (int) $health['checked'] ) ) ) . '</div>';
        }
    }

    private static function jobs_table( array $rows, bool $actions ) {
        if ( empty( $rows ) ) {
            echo '<div class="ssm-muted">' . esc_html__( 'No jobs yet.', 'sosharumedia' ) . '</div>';
            return;
        }
        ?>
        <table class="ssm-table">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'ID', 'sosharumedia' ); ?></th>
                    <th><?php esc_html_e( 'Post', 'sosharumedia' ); ?></th>
                    <th><?php esc_html_e( 'Platform', 'sosharumedia' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'sosharumedia' ); ?></th>
                    <th><?php esc_html_e( 'Scheduled', 'sosharumedia' ); ?></th>
                    <th><?php esc_html_e( 'Message', 'sosharumedia' ); ?></th>
                    <?php if ( $actions ) : ?><th></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $rows as $row ) : ?>
                    <?php $post_title = $row->post_id ? Sosharu_Post::title( (int) $row->post_id ) : ''; ?>
                    <tr>
                        <td>#<?php echo esc_html( (string) $row->id ); ?></td>
                        <td class="ssm-cell-post">
                            <?php if ( $post_title !== '' ) : ?>
                                <a href="<?php echo esc_url( (string) get_edit_post_link( (int) $row->post_id ) ); ?>"><?php echo esc_html( $post_title ); ?></a>
                            <?php else : ?>
                                <?php echo $row->post_id ? '#' . esc_html( (string) $row->post_id ) : '–'; ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html( Sosharu_Settings::platform_name( (string) $row->platform ) ); ?></td>
                        <td><span class="ssm-status ssm-status-<?php echo esc_attr( $row->status ); ?>"><?php echo esc_html( self::status_label( (string) $row->status ) ); ?></span><?php echo (int) $row->retry_count > 0 && 'success' !== $row->status ? ' <span class="ssm-tries">' . esc_html( sprintf( /* translators: %d: attempts */ _n( '%d attempt', '%d attempts', (int) $row->retry_count, 'sosharumedia' ), (int) $row->retry_count ) ) . '</span>' : ''; ?></td>
                        <td class="ssm-nowrap"><?php echo esc_html( self::local_time( (string) $row->scheduled_at ) ); ?></td>
                        <td class="ssm-cell-log"><?php echo esc_html( (string) $row->log_excerpt ); ?></td>
                        <?php if ( $actions ) : ?>
                            <td class="ssm-table-actions">
                                <?php
                                if ( in_array( $row->status, array( 'failed', 'simulated' ), true ) ) {
                                    self::action_button( 'retry', __( 'Retry', 'sosharumedia' ), array( 'arg' => $row->id, 'mini' => true ) );
                                }
                                if ( 'processing' !== $row->status ) {
                                    self::action_button( 'delete', __( 'Delete', 'sosharumedia' ), array( 'arg' => $row->id, 'mini' => true, 'danger' => true, 'confirm' => __( 'Delete this job? If it was sent, the post could be shared again.', 'sosharumedia' ) ) );
                                }
                                ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    // -----------------------------------------------------------------
    // Channels
    // -----------------------------------------------------------------

    private static function tab_channels() {
        $groups = array(
            'meta'      => __( 'Meta', 'sosharumedia' ),
            'micro'     => __( 'Microblogging', 'sosharumedia' ),
            'visual'    => __( 'Visual', 'sosharumedia' ),
            'community' => __( 'Community', 'sosharumedia' ),
        );
        ?>
        <div class="ssm-note"><?php esc_html_e( 'Active channels receive every post that is published with "Share on social media" ticked. Switches save immediately.', 'sosharumedia' ); ?></div>
        <div class="ssm-grid ssm-grid-2">
            <?php foreach ( $groups as $group => $title ) : ?>
                <div class="ssm-card">
                    <h3><?php echo esc_html( $title ); ?></h3>
                    <?php foreach ( self::group_platforms( $group ) as $key ) : ?>
                        <?php
                        $p   = Sosharu_Settings::platforms()[ $key ];
                        $set = Sosharu_Settings::configured( $key );
                        ?>
                        <?php self::toggle( 'enable_' . $key, Sosharu_Settings::enabled( $key ), $p['name'], $set ? __( 'Credentials stored', 'sosharumedia' ) : __( 'Credentials missing', 'sosharumedia' ) ); ?>
                    <?php endforeach; ?>
                    <div class="ssm-actions"><a class="button button-secondary ssm-mini" href="<?php echo esc_url( self::url( $group ) ); ?>"><?php esc_html_e( 'Set up', 'sosharumedia' ); ?> ›</a></div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /** Short help per platform: where the credentials come from. */
    private static function platform_help( string $key ): string {
        return match ( $key ) {
            'fb'        => __( 'Facebook app with Facebook Login. After saving, connect with the button; the token is renewed automatically.', 'sosharumedia' ),
            'ig'        => __( 'Instagram business or creator account that is linked to a Facebook page. Posts need an image.', 'sosharumedia' ),
            'th'        => __( 'Threads app (Meta). A token entered by hand is exchanged for a 60-day token and renewed automatically.', 'sosharumedia' ),
            'bsky'      => __( 'Create an app password under Settings > Privacy and security > App passwords. Do not use your login password.', 'sosharumedia' ),
            'masto'     => __( 'Preferences > Development > New application with the scope write:statuses and write:media.', 'sosharumedia' ),
            'misskey'   => __( 'Settings > API > Generate access token with the permissions "Compose or delete notes" and "Access your Drive files". Works with every Misskey instance.', 'sosharumedia' ),
            'twitter'   => __( 'Developer portal app with read and write permission (OAuth 1.0a keys and tokens).', 'sosharumedia' ),
            'tumblr'    => __( 'OAuth 2 access token of a Tumblr app with the scope "write".', 'sosharumedia' ),
            'tiktok'    => __( 'Content Posting API token with video.publish. TikTok only accepts images from a verified domain.', 'sosharumedia' ),
            'pinterest' => __( 'Access token with pins:write and boards:read. The board ID is in the board URL or the API.', 'sosharumedia' ),
            'reddit'    => __( 'Reddit app of the type "script". Link posts go to a subreddit (r/name) or your profile (u/name).', 'sosharumedia' ),
            'discord'   => __( 'Channel settings > Integrations > Webhooks > New webhook > Copy URL.', 'sosharumedia' ),
            'telegram'  => __( 'Create a bot with @BotFather and add it as admin to the channel or group.', 'sosharumedia' ),
            default     => '',
        };
    }

    private static function platform_card( string $key ) {
        $p       = Sosharu_Settings::platforms()[ $key ];
        $set     = Sosharu_Settings::configured( $key );
        $any     = false;
        $form_id = 'ssm-form-' . $key;
        ?>
        <div class="ssm-card ssm-platform" style="--ssm-brand:<?php echo esc_attr( $p['color'] ); ?>">
            <h3><span class="ssm-dot"></span> <?php echo esc_html( $p['name'] ); ?> <?php self::pill( $set, $set ? __( 'Ready', 'sosharumedia' ) : __( 'Not set up', 'sosharumedia' ) ); ?></h3>
            <?php self::toggle( 'enable_' . $key, Sosharu_Settings::enabled( $key ), __( 'Share new posts here', 'sosharumedia' ), $p['image'] ? __( 'Needs an image: YouTube thumbnail or featured image.', 'sosharumedia' ) : '' ); ?>
            <p class="ssm-switch-desc"><?php echo esc_html( self::platform_help( $key ) ); ?></p>

            <form class="ssm-form" id="<?php echo esc_attr( $form_id ); ?>" data-ssm-section="<?php echo esc_attr( $key ); ?>" autocomplete="off">
                <?php foreach ( $p['fields'] as $field => $def ) : ?>
                    <?php
                    $id = 'ssm-' . $field;
                    $in_file = Sosharu_Secrets::handles( $field );
                    if ( 'secret' === $def['type'] ) {
                        $stored = Sosharu_Settings::has_secret( $field );
                        $any    = $any || ( $stored && ! $in_file );
                    } else {
                        $value = (string) Sosharu_Settings::get( $field );
                        $any   = $any || '' !== $value;
                    }
                    ?>
                    <label class="ssm-field-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $def['label'] ); ?></label>
                    <?php if ( 'secret' === $def['type'] && $in_file ) : ?>
                        <input type="text" class="ssm-form-input ssm-from-file" id="<?php echo esc_attr( $id ); ?>" value="" disabled placeholder="<?php echo $stored ? esc_attr__( 'From the secrets file', 'sosharumedia' ) : esc_attr__( 'Missing in the secrets file', 'sosharumedia' ); ?>">
                    <?php elseif ( 'secret' === $def['type'] ) : ?>
                        <input type="password" class="ssm-form-input" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $field ); ?>" value="" autocomplete="new-password" placeholder="<?php echo $stored ? esc_attr__( 'Stored — leave empty to keep', 'sosharumedia' ) : ''; ?>">
                    <?php else : ?>
                        <input type="<?php echo 'url' === $def['type'] ? 'url' : 'text'; ?>" class="ssm-form-input" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $def['placeholder'] ?? '' ); ?>">
                    <?php endif; ?>
                <?php endforeach; ?>

                <?php if ( 'fb' === $key ) self::facebook_page_field(); ?>

                <div class="ssm-actions">
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'sosharumedia' ); ?></button>
                    <?php self::meta_connect( $key ); ?>
                    <?php if ( $any ) self::action_button( 'disconnect', __( 'Remove credentials', 'sosharumedia' ), array( 'arg' => $key, 'danger' => true, 'confirm' => __( 'Remove all stored credentials of this platform?', 'sosharumedia' ) ) ); ?>
                </div>
            </form>
        </div>
        <?php
    }

    private static function meta_connect( string $key ) {
        $provider = array( 'fb' => 'facebook', 'ig' => 'instagram', 'th' => 'threads' )[ $key ] ?? '';
        if ( '' === $provider ) return;
        $url = Sosharu_OAuth::connect_url( $provider );
        if ( '' === $url ) return;
        /* translators: %s: platform name */
        echo '<a class="button button-secondary ssm-connect" href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Connect with %s', 'sosharumedia' ), Sosharu_Settings::platforms()[ $key ]['name'] ) ) . '</a>';
    }

    private static function facebook_page_field() {
        if ( ! Sosharu_Settings::has_secret( 'fb_token' ) ) return;
        $pages    = Sosharu_OAuth::facebook_pages();
        $selected = (string) Sosharu_Settings::get( 'fb_page_id' );
        ?>
        <label class="ssm-field-label" for="ssm-fb_page_id"><?php esc_html_e( 'Facebook page', 'sosharumedia' ); ?></label>
        <?php if ( is_wp_error( $pages ) ) : ?>
            <div class="ssm-note ssm-note-warn"><?php echo esc_html( __( 'The pages could not be loaded:', 'sosharumedia' ) . ' ' . Sosharu_Security::clean_log( $pages->get_error_message(), 200 ) ); ?></div>
        <?php elseif ( empty( $pages ) ) : ?>
            <div class="ssm-note ssm-note-warn"><?php esc_html_e( 'This account manages no Facebook page.', 'sosharumedia' ); ?></div>
        <?php else : ?>
            <div class="ssm-input-row">
                <select class="ssm-form-input" id="ssm-fb_page_id" name="fb_page_id">
                    <option value=""><?php esc_html_e( 'First page of the account', 'sosharumedia' ); ?></option>
                    <?php foreach ( $pages as $page ) : ?>
                        <option value="<?php echo esc_attr( $page['id'] ); ?>" <?php selected( $selected, $page['id'] ); ?>><?php echo esc_html( $page['name'] ); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php self::action_button( 'fb_pages', __( 'Reload', 'sosharumedia' ), array( 'mini' => true ) ); ?>
            </div>
        <?php endif; ?>
        <?php
    }

    private static function oauth_notice() {
        $key    = 'sosharu_oauth_notice_' . get_current_user_id();
        $notice = get_transient( $key );
        if ( ! is_array( $notice ) ) return;
        delete_transient( $key );

        if ( ! empty( $notice['ok'] ) ) {
            $name = array( 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'threads' => 'Threads' )[ $notice['provider'] ?? '' ] ?? '';
            /* translators: %s: platform name */
            echo '<div class="ssm-note ssm-note-ok">' . esc_html( sprintf( __( '%s is connected.', 'sosharumedia' ), $name ) ) . '</div>';
        } else {
            echo '<div class="ssm-note ssm-note-warn">' . esc_html( __( 'The connection failed:', 'sosharumedia' ) . ' ' . (string) ( $notice['msg'] ?? '' ) ) . '</div>';
        }
    }

    private static function tab_meta() {
        self::oauth_notice();
        $redirect = Sosharu_OAuth::redirect_uri();
        ?>
        <div class="ssm-card ssm-span-3 ssm-redirect">
            <h3><?php esc_html_e( 'Meta apps', 'sosharumedia' ); ?></h3>
            <p class="ssm-switch-desc"><?php esc_html_e( 'Enter this address as valid OAuth redirect URI in your Meta apps (Facebook Login and Threads), save the app ID and secret below, then connect.', 'sosharumedia' ); ?></p>
            <div class="ssm-url-row">
                <span class="ssm-url-label"><?php esc_html_e( 'Redirect URI', 'sosharumedia' ); ?></span>
                <code class="ssm-url"><?php echo esc_html( $redirect ); ?></code>
                <button type="button" class="button button-secondary ssm-mini" data-ssm-copy="<?php echo esc_attr( $redirect ); ?>"><?php esc_html_e( 'Copy', 'sosharumedia' ); ?></button>
            </div>
        </div>
        <div class="ssm-grid">
            <?php
            foreach ( self::group_platforms( 'meta' ) as $key ) {
                self::platform_card( $key );
            }
            ?>
        </div>
        <?php
    }

    private static function tab_platforms( string $group ) {
        ?>
        <div class="ssm-grid">
            <?php
            foreach ( self::group_platforms( $group ) as $key ) {
                self::platform_card( $key );
            }
            ?>
        </div>
        <?php
    }

    // -----------------------------------------------------------------
    // Queue
    // -----------------------------------------------------------------

    private static function tab_queue() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filter and paging only
        $status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
        $page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $status, Sosharu_Queue::STATUSES, true ) ) $status = '';

        $counts   = Sosharu_Queue::counts();
        $per_page = 25;
        $data     = Sosharu_Queue::rows( $status, $page, $per_page );
        $pages    = max( 1, (int) ceil( $data['total'] / $per_page ) );
        $filters  = array(
            ''          => array( __( 'All', 'sosharumedia' ), array_sum( $counts ) ),
            'pending'   => array( __( 'Waiting', 'sosharumedia' ), $counts['pending'] ),
            'success'   => array( __( 'Sent', 'sosharumedia' ), $counts['success'] ),
            'simulated' => array( __( 'Simulated', 'sosharumedia' ), $counts['simulated'] ),
            'failed'    => array( __( 'Failed', 'sosharumedia' ), $counts['failed'] ),
        );
        ?>
        <div class="ssm-card ssm-span-3">
            <div class="ssm-toolbar">
                <div class="ssm-filters">
                    <?php foreach ( $filters as $f_id => $f ) : ?>
                        <a class="ssm-filter<?php echo $status === $f_id ? ' active' : ''; ?>" href="<?php echo esc_url( self::url( 'queue', $f_id !== '' ? array( 'status' => $f_id ) : array() ) ); ?>"><?php echo esc_html( $f[0] ); ?> <span><?php echo esc_html( number_format_i18n( $f[1] ) ); ?></span></a>
                    <?php endforeach; ?>
                </div>
                <div class="ssm-actions ssm-actions-tight">
                    <?php self::action_button( 'run_queue', __( 'Run queue now', 'sosharumedia' ), array( 'primary' => true, 'mini' => true ) ); ?>
                    <?php self::action_button( 'clear_pending', __( 'Delete waiting jobs', 'sosharumedia' ), array( 'mini' => true, 'danger' => true, 'confirm' => __( 'Delete all waiting jobs?', 'sosharumedia' ) ) ); ?>
                    <?php self::action_button( 'clear_finished', __( 'Delete finished jobs', 'sosharumedia' ), array( 'mini' => true, 'confirm' => __( 'Delete all finished jobs? Their posts could be shared a second time if they are saved with "Share on social media" ticked.', 'sosharumedia' ) ) ); ?>
                </div>
            </div>
            <?php self::jobs_table( $data['rows'], true ); ?>
            <?php if ( $pages > 1 ) : ?>
                <div class="ssm-pagination">
                    <?php if ( $page > 1 ) : ?><a class="button button-secondary ssm-mini" href="<?php echo esc_url( self::url( 'queue', array_filter( array( 'status' => $status, 'paged' => $page - 1 ) ) ) ); ?>">‹</a><?php endif; ?>
                    <span><?php echo esc_html( sprintf( /* translators: 1: current page, 2: number of pages */ __( 'Page %1$d of %2$d', 'sosharumedia' ), $page, $pages ) ); ?></span>
                    <?php if ( $page < $pages ) : ?><a class="button button-secondary ssm-mini" href="<?php echo esc_url( self::url( 'queue', array_filter( array( 'status' => $status, 'paged' => $page + 1 ) ) ) ); ?>">›</a><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="ssm-mini-text"><?php esc_html_e( 'A failed job is tried three times (after 5, 10 and 20 minutes). Texts of finished jobs are removed after 14 days; the entry stays, so a post is never shared twice.', 'sosharumedia' ); ?></div>
        </div>
        <?php
    }

    // -----------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------

    private static function tab_settings() {
        $cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
        ?>
        <div class="ssm-grid">
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Editor', 'sosharumedia' ); ?></h3>
                <?php self::toggle( 'auto_check_metabox', Sosharu_Settings::get( 'auto_check_metabox' ) === '1', __( 'Tick "Share on social media" for new posts', 'sosharumedia' ), __( 'Only for posts that have never been saved with the box. Already published posts keep their choice, so fixing a typo does not share them again.', 'sosharumedia' ) ); ?>
            </div>
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Queue runner', 'sosharumedia' ); ?></h3>
                <?php self::toggle( 'cron_enabled', Sosharu_Settings::get( 'cron_enabled' ) === '1', __( 'Process the queue with WP-Cron', 'sosharumedia' ), __( 'Every 5 minutes, up to 10 jobs per run. Switch off when a system cron job runs "wp sosharu run".', 'sosharumedia' ) ); ?>
                <?php if ( $cron_off ) : ?>
                    <div class="ssm-note ssm-note-warn"><?php esc_html_e( 'DISABLE_WP_CRON is set: WP-Cron events only run when a system cron job calls wp-cron.php or "wp cron event run --due-now".', 'sosharumedia' ); ?></div>
                <?php endif; ?>
            </div>
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Mode', 'sosharumedia' ); ?></h3>
                <?php self::toggle( 'debug_mode', Sosharu_Settings::get( 'debug_mode' ) === '1', __( 'Simulation mode', 'sosharumedia' ), __( 'Jobs are processed and marked as simulated, but nothing is sent to the platforms.', 'sosharumedia' ) ); ?>
            </div>
            <?php self::secrets_card(); ?>
            <div class="ssm-card ssm-span-3">
                <h3><?php esc_html_e( 'WP-CLI', 'sosharumedia' ); ?></h3>
                <p class="ssm-switch-desc"><?php esc_html_e( 'On large sites a system cron job is more reliable than WP-Cron. WP-CLI waits 5 seconds between two jobs and 60 seconds after Instagram.', 'sosharumedia' ); ?></p>
                <div class="ssm-code-list">
                    <div><code>wp sosharu run</code> <span><?php esc_html_e( 'up to 5 due jobs', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu run --all</code> <span><?php esc_html_e( 'all due jobs', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu run --force --all</code> <span><?php esc_html_e( 'all waiting jobs, also those not due yet', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu status</code> <span><?php esc_html_e( 'queue and channels', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu retry &lt;id&gt;</code> <span><?php esc_html_e( 'try a failed job again', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu clear pending|finished</code> <span><?php esc_html_e( 'delete jobs', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu check-tokens</code> <span><?php esc_html_e( 'check and renew the Meta tokens', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu secrets-template [--with-current]</code> <span><?php esc_html_e( 'template for the secrets file', 'sosharumedia' ); ?></span></div>
                    <div><code>wp sosharu secrets-check</code> <span><?php esc_html_e( 'check the file', 'sosharumedia' ); ?></span></div>
                </div>
            </div>
        </div>
        <?php
    }

    // -----------------------------------------------------------------
    // Tools
    // -----------------------------------------------------------------

    private static function tab_test() {
        $enabled = Sosharu_Settings::enabled_platforms();
        ?>
        <div class="ssm-grid">
            <div class="ssm-card ssm-span-2">
                <h3><?php esc_html_e( 'Quick test', 'sosharumedia' ); ?></h3>
                <div class="ssm-note ssm-note-warn"><?php esc_html_e( 'The message is posted for real, also in simulation mode.', 'sosharumedia' ); ?></div>
                <form class="ssm-form" data-ssm-section="test" data-ssm-result="ssm-test-result" autocomplete="off">
                    <div class="ssm-field-row">
                        <div>
                            <label class="ssm-field-label" for="ssm-test-platform"><?php esc_html_e( 'Platform', 'sosharumedia' ); ?></label>
                            <select class="ssm-form-input" id="ssm-test-platform" name="platform">
                                <?php foreach ( Sosharu_Settings::platforms() as $key => $p ) : ?>
                                    <option value="<?php echo esc_attr( $p['job'] ); ?>" <?php selected( ! empty( $enabled ) && $enabled[0] === $key ); ?>><?php echo esc_html( $p['name'] . ( in_array( $key, $enabled, true ) ? '' : ' (' . __( 'off', 'sosharumedia' ) . ')' ) ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="ssm-field-label" for="ssm-test-post"><?php esc_html_e( 'Post ID (optional)', 'sosharumedia' ); ?></label>
                            <input type="number" min="0" class="ssm-form-input" id="ssm-test-post" name="post_id" value="" placeholder="<?php esc_attr_e( 'for link and image', 'sosharumedia' ); ?>">
                        </div>
                    </div>
                    <label class="ssm-field-label" for="ssm-test-message"><?php esc_html_e( 'Message', 'sosharumedia' ); ?></label>
                    <textarea class="ssm-form-input ssm-textarea-plain" id="ssm-test-message" name="message" rows="3"><?php esc_html_e( 'This is a test message from Sōsharumedia 🚀', 'sosharumedia' ); ?></textarea>
                    <div class="ssm-actions">
                        <button type="submit" class="button button-primary"><?php esc_html_e( 'Send', 'sosharumedia' ); ?></button>
                        <span id="ssm-test-result" class="ssm-result"></span>
                    </div>
                </form>
            </div>
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Notes', 'sosharumedia' ); ?></h3>
                <div class="ssm-mini-text"><?php esc_html_e( 'Instagram, TikTok and Pinterest need an image. Without a post ID the test fails there on purpose, which confirms that the connection reports errors.', 'sosharumedia' ); ?></div>
                <div class="ssm-mini-text"><?php esc_html_e( 'With a post ID, the link and the image of that post are used (Hydro short link or permalink, YouTube thumbnail or featured image).', 'sosharumedia' ); ?></div>
            </div>
        </div>
        <?php
    }

    private static function tab_system() {
        global $wpdb;
        $next     = wp_next_scheduled( Sosharu_Plugin::CRON_HOOK );
        $locked   = Sosharu_Queue::locked_since();
        $video_fn = function_exists( 'jpop_get_turbo_video' );
        ?>
        <div class="ssm-grid ssm-grid-2">
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Plugin', 'sosharumedia' ); ?></h3>
                <?php
                self::kv( __( 'Version', 'sosharumedia' ), SOSHARU_VERSION );
                self::kv( __( 'Queue table', 'sosharumedia' ), Sosharu_Queue::table() );
                self::kv( __( 'Jobs in the table', 'sosharumedia' ), number_format_i18n( Sosharu_Queue::total() ) );
                self::kv( __( 'Encryption (AES-256-GCM)', 'sosharumedia' ), Sosharu_Crypto::available() ? __( 'Available', 'sosharumedia' ) : __( 'Not available', 'sosharumedia' ), Sosharu_Crypto::available() ? 'good' : 'bad' );
                self::kv( __( 'Secrets file', 'sosharumedia' ), Sosharu_Secrets::active() ? ( '' === self::secrets_problem( Sosharu_Secrets::status() ) ? __( 'Active', 'sosharumedia' ) : __( 'Problem', 'sosharumedia' ) ) : __( 'Not used', 'sosharumedia' ), Sosharu_Secrets::active() ? ( '' === self::secrets_problem( Sosharu_Secrets::status() ) ? 'good' : 'bad' ) : '' );
                self::kv( __( 'Hydro Shortlinks', 'sosharumedia' ), function_exists( 'hydro_create_or_get_shortlink' ) ? __( 'Found', 'sosharumedia' ) : __( 'Not installed (permalinks are shared)', 'sosharumedia' ) );
                self::kv( __( 'Video source', 'sosharumedia' ), $video_fn ? __( 'Theme function', 'sosharumedia' ) : __( 'YouTube link in the post content', 'sosharumedia' ) );
                self::kv( __( 'Post types', 'sosharumedia' ), implode( ', ', Sosharu_Settings::post_types() ) );
                ?>
            </div>
            <div class="ssm-card">
                <h3><?php esc_html_e( 'Runner', 'sosharumedia' ); ?></h3>
                <?php
                self::kv( __( 'WP-Cron runner', 'sosharumedia' ), Sosharu_Settings::get( 'cron_enabled' ) === '1' ? __( 'On', 'sosharumedia' ) : __( 'Off', 'sosharumedia' ) );
                self::kv( __( 'Next WP-Cron run', 'sosharumedia' ), $next ? self::datetime( (int) $next ) : '–' );
                self::kv( 'DISABLE_WP_CRON', ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? __( 'Yes', 'sosharumedia' ) : __( 'No', 'sosharumedia' ) );
                self::kv( __( 'Last run', 'sosharumedia' ), self::datetime( (int) get_option( 'sosharu_last_run', 0 ) ) );
                /* translators: %s: date and time */
                self::kv( __( 'Lock', 'sosharumedia' ), $locked ? sprintf( __( 'Held since %s', 'sosharumedia' ), self::datetime( $locked ) ) : __( 'Free', 'sosharumedia' ) );
                self::kv( 'PHP', PHP_VERSION );
                self::kv( 'WordPress', get_bloginfo( 'version' ) );
                self::kv( __( 'Database', 'sosharumedia' ), $wpdb->db_server_info() );
                ?>
            </div>
        </div>
        <?php
    }
}
