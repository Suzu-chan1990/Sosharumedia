<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Meta login (Facebook, Instagram, Threads): connect links, the OAuth callback,
 * long-lived tokens and the token check.
 *
 * The callback URL is the plugin screen itself: admin.php?page=sosharu
 * (enter it as "Valid OAuth Redirect URI" in the Meta app).
 */
class Sosharu_OAuth {

    const HEALTH = 'sosharu_token_health';

    /** Graph API version (v27.0: released 4 November 2026). */
    const GRAPH_VERSION = 'v27.0';

    public static function init() {
        add_action( 'admin_init', array( __CLASS__, 'callback' ) );
    }

    /** Graph API version. Filter: sosharu_graph_version. */
    public static function graph(): string {
        $version = (string) apply_filters( 'sosharu_graph_version', self::GRAPH_VERSION );
        return 'https://graph.facebook.com/' . ( preg_match( '/^v\d+\.\d+$/', $version ) ? $version : self::GRAPH_VERSION );
    }

    public static function redirect_uri(): string {
        return admin_url( 'admin.php?page=sosharu' );
    }

    // =================================================================
    // Connect links
    // =================================================================

    private static function create_state( string $provider ): string {
        $user = get_current_user_id();
        if ( ! $user ) return '';
        $token = wp_generate_password( 32, false, false );
        set_transient( 'sosharu_oauth_state_' . $token, array( 'uid' => $user, 'provider' => $provider ), 15 * MINUTE_IN_SECONDS );
        return $token;
    }

    private static function consume_state( string $token ): string {
        $token = preg_replace( '/[^A-Za-z0-9]/', '', $token );
        if ( $token === '' ) return '';
        $data = get_transient( 'sosharu_oauth_state_' . $token );
        delete_transient( 'sosharu_oauth_state_' . $token );
        if ( ! is_array( $data ) || (int) ( $data['uid'] ?? 0 ) !== get_current_user_id() ) return '';
        return in_array( $data['provider'] ?? '', array( 'facebook', 'instagram', 'threads' ), true ) ? $data['provider'] : '';
    }

    /** Login URL for a provider, or '' when its app ID is missing. */
    public static function connect_url( string $provider ): string {
        $prefix = array( 'facebook' => 'fb', 'instagram' => 'ig', 'threads' => 'threads' )[ $provider ] ?? '';
        $app_id = $prefix ? (string) Sosharu_Settings::get( $prefix . '_app_id' ) : '';
        if ( $app_id === '' ) return '';

        $args = array(
            'client_id'     => $app_id,
            'redirect_uri'  => self::redirect_uri(),
            'state'         => self::create_state( $provider ),
            'response_type' => 'code',
        );

        if ( 'threads' === $provider ) {
            $args['scope'] = 'threads_basic,threads_content_publish';
            return add_query_arg( array_map( 'rawurlencode', $args ), 'https://threads.net/oauth/authorize' );
        }

        $args['scope'] = 'facebook' === $provider
            ? 'pages_manage_posts,pages_read_engagement,pages_show_list'
            : 'instagram_basic,instagram_content_publish,pages_show_list,pages_read_engagement';
        if ( 'facebook' === $provider ) {
            $args['auth_type'] = 'rerequest';
        }
        $dialog = str_replace( 'graph.facebook.com', 'www.facebook.com', self::graph() ) . '/dialog/oauth';
        return add_query_arg( array_map( 'rawurlencode', $args ), $dialog );
    }

    // =================================================================
    // Callback
    // =================================================================

    /** Handles the return from the Meta login (admin.php?page=sosharu&code=…&state=…). */
    public static function callback() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth callback, protected by the one-time state token
        if ( ! isset( $_GET['page'], $_GET['code'], $_GET['state'] ) || 'sosharu' !== $_GET['page'] ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;

        $code     = sanitize_text_field( wp_unslash( $_GET['code'] ) );
        $provider = self::consume_state( sanitize_text_field( wp_unslash( $_GET['state'] ) ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $result = $provider === ''
            ? new WP_Error( 'state', __( 'The login link has expired. Please start the connection again.', 'sosharumedia' ) )
            : self::exchange_code( $provider, $code );

        if ( is_wp_error( $result ) ) {
            set_transient( 'sosharu_oauth_notice_' . get_current_user_id(), array( 'ok' => false, 'msg' => Sosharu_Security::clean_log( $result->get_error_message(), 400 ) ), 5 * MINUTE_IN_SECONDS );
        } else {
            set_transient( 'sosharu_oauth_notice_' . get_current_user_id(), array( 'ok' => true, 'provider' => $provider ), 5 * MINUTE_IN_SECONDS );
            delete_transient( self::HEALTH );
            delete_transient( 'sosharu_fb_pages' );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=sosharu&tab=meta' ) );
        exit;
    }

    /** @return true|WP_Error */
    private static function exchange_code( string $provider, string $code ) {
        if ( 'threads' === $provider ) {
            $app_id = (string) Sosharu_Settings::get( 'threads_app_id' );
            $secret = Sosharu_Settings::secret( 'threads_app_secret' );
            if ( $app_id === '' || $secret === '' ) return new WP_Error( 'creds', __( 'App ID or app secret is missing.', 'sosharumedia' ) );

            $short = self::json( wp_remote_post( 'https://graph.threads.net/oauth/access_token', array(
                'timeout' => 20,
                'body'    => array(
                    'client_id'     => $app_id,
                    'client_secret' => $secret,
                    'grant_type'    => 'authorization_code',
                    'redirect_uri'  => self::redirect_uri(),
                    'code'          => $code,
                ),
            ) ) );
            if ( is_wp_error( $short ) ) return $short;

            $long = self::threads_long_lived( (string) $short['access_token'], $secret );
            if ( is_wp_error( $long ) ) return $long;
            return self::store_token( 'threads_token', $long['access_token'], (int) ( $long['expires_in'] ?? 5184000 ) ) ? true : self::encryption_error();
        }

        $prefix = 'facebook' === $provider ? 'fb' : 'ig';
        $app_id = (string) Sosharu_Settings::get( $prefix . '_app_id' );
        $secret = Sosharu_Settings::secret( $prefix . '_app_secret' );
        if ( $app_id === '' || $secret === '' ) return new WP_Error( 'creds', __( 'App ID or app secret is missing.', 'sosharumedia' ) );

        $short = self::json( wp_remote_get( add_query_arg( array_map( 'rawurlencode', array(
            'client_id'     => $app_id,
            'redirect_uri'  => self::redirect_uri(),
            'client_secret' => $secret,
            'code'          => $code,
        ) ), self::graph() . '/oauth/access_token' ), array( 'timeout' => 20 ) ) );
        if ( is_wp_error( $short ) ) return $short;

        $long = self::fb_long_lived( (string) $short['access_token'], $app_id, $secret );
        if ( is_wp_error( $long ) ) return $long;
        return self::store_token( $prefix . '_token', $long['access_token'], 'fb' === $prefix ? (int) ( $long['expires_in'] ?? 5184000 ) : 0 ) ? true : self::encryption_error();
    }

    // =================================================================
    // Tokens
    // =================================================================

    /**
     * Decodes a JSON answer that must contain an access_token.
     *
     * @return array|WP_Error
     */
    private static function json( $response ) {
        if ( is_wp_error( $response ) ) return $response;
        $body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( is_array( $body ) && ! empty( $body['access_token'] ) ) return $body;

        $msg = is_array( $body ) ? ( $body['error']['message'] ?? $body['error_message'] ?? $body['error'] ?? '' ) : '';
        if ( ! is_string( $msg ) || $msg === '' ) {
            /* translators: %d: HTTP status code */
            $msg = sprintf( __( 'Unexpected answer (HTTP %d).', 'sosharumedia' ), (int) wp_remote_retrieve_response_code( $response ) );
        }
        return new WP_Error( 'token', $msg );
    }

    /** @return array|WP_Error */
    private static function fb_long_lived( string $token, string $app_id, string $secret ) {
        return self::json( wp_remote_get( add_query_arg( array_map( 'rawurlencode', array(
            'grant_type'        => 'fb_exchange_token',
            'client_id'         => $app_id,
            'client_secret'     => $secret,
            'fb_exchange_token' => $token,
        ) ), self::graph() . '/oauth/access_token' ), array( 'timeout' => 20 ) ) );
    }

    /** @return array|WP_Error */
    private static function threads_long_lived( string $token, string $secret ) {
        return self::json( wp_remote_get( add_query_arg( array_map( 'rawurlencode', array(
            'grant_type'    => 'th_exchange_token',
            'client_secret' => $secret,
            'access_token'  => $token,
        ) ), 'https://graph.threads.net/v1.0/access_token' ), array( 'timeout' => 20 ) ) );
    }

    /** @return bool False when the token could not be encrypted (nothing was stored). */
    public static function store_token( string $field, string $token, int $expires_in = 0 ): bool {
        if ( ! Sosharu_Settings::set_secret( $field, $token ) ) return false;
        if ( $expires_in > 0 ) {
            update_option( 'sosharu_' . $field . '_expires_at', time() + $expires_in, false );
        }
        return true;
    }

    private static function encryption_error(): WP_Error {
        return new WP_Error( 'crypto', __( 'Encryption (AES-256-GCM) is not available on this server. Nothing was saved.', 'sosharumedia' ) );
    }

    /**
     * A Threads token entered by hand is usually short-lived: swap it for a 60-day token
     * right away when the app secret is known. Returns the token to store.
     */
    public static function threads_manual_token( string $token ): string {
        $secret = Sosharu_Settings::secret( 'threads_app_secret' );
        if ( $secret === '' ) return $token;
        $long = self::threads_long_lived( $token, $secret );
        if ( is_wp_error( $long ) ) return $token;
        update_option( 'sosharu_threads_token_expires_at', time() + (int) ( $long['expires_in'] ?? 5184000 ), false );
        return (string) $long['access_token'];
    }

    /** Facebook user token, renewed when it runs out within 7 days. */
    public static function facebook_token(): string {
        $token = Sosharu_Settings::secret( 'fb_token' );
        if ( $token === '' ) return '';
        $expires = (int) get_option( 'sosharu_fb_token_expires_at', 0 );
        if ( $expires > time() + 7 * DAY_IN_SECONDS ) return $token;

        $app_id = (string) Sosharu_Settings::get( 'fb_app_id' );
        $secret = Sosharu_Settings::secret( 'fb_app_secret' );
        if ( $app_id === '' || $secret === '' ) return $token;

        $long = self::fb_long_lived( $token, $app_id, $secret );
        if ( is_wp_error( $long ) ) return $token;
        self::store_token( 'fb_token', (string) $long['access_token'], (int) ( $long['expires_in'] ?? 5184000 ) );
        return (string) $long['access_token'];
    }

    /** Threads token, refreshed when it runs out within 7 days. */
    public static function threads_token(): string {
        $token = Sosharu_Settings::secret( 'threads_token' );
        if ( $token === '' ) return '';
        $expires = (int) get_option( 'sosharu_threads_token_expires_at', 0 );
        if ( $expires > time() + 7 * DAY_IN_SECONDS ) return $token;

        $fresh = self::json( wp_remote_get( add_query_arg( array_map( 'rawurlencode', array(
            'grant_type'   => 'th_refresh_token',
            'access_token' => $token,
        ) ), 'https://graph.threads.net/v1.0/refresh_access_token' ), array( 'timeout' => 15 ) ) );
        if ( is_wp_error( $fresh ) ) return $token;
        self::store_token( 'threads_token', (string) $fresh['access_token'], (int) ( $fresh['expires_in'] ?? 5184000 ) );
        return (string) $fresh['access_token'];
    }

    /** Instagram user token, extended with the Facebook app (or the Instagram app when no Facebook app is set). */
    public static function instagram_token(): string {
        $token  = Sosharu_Settings::secret( 'ig_token' );
        $app_id = (string) Sosharu_Settings::get( 'fb_app_id' );
        $secret = Sosharu_Settings::secret( 'fb_app_secret' );
        if ( $app_id === '' || $secret === '' ) {
            $app_id = (string) Sosharu_Settings::get( 'ig_app_id' );
            $secret = Sosharu_Settings::secret( 'ig_app_secret' );
        }
        if ( $token === '' || $app_id === '' || $secret === '' ) return $token;

        $long = self::fb_long_lived( $token, $app_id, $secret );
        if ( is_wp_error( $long ) || $long['access_token'] === $token ) return $token;
        self::store_token( 'ig_token', (string) $long['access_token'] );
        return (string) $long['access_token'];
    }

    /**
     * Checks (and renews) the Meta tokens of the enabled platforms.
     *
     * @return array<string,string> platform => ok|expired|off
     */
    public static function check_tokens(): array {
        $health = array();

        if ( Sosharu_Settings::enabled( 'fb' ) && Sosharu_Settings::has_secret( 'fb_token' ) ) {
            $res                = wp_remote_get( add_query_arg( 'access_token', rawurlencode( self::facebook_token() ), self::graph() . '/me' ), array( 'timeout' => 10 ) );
            $health['facebook'] = ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) ? 'ok' : 'expired';
        } else {
            $health['facebook'] = 'off';
        }

        if ( Sosharu_Settings::enabled( 'ig' ) && Sosharu_Settings::has_secret( 'ig_token' ) ) {
            $res                 = wp_remote_get( add_query_arg( 'access_token', rawurlencode( self::instagram_token() ), self::graph() . '/me/accounts' ), array( 'timeout' => 10 ) );
            $health['instagram'] = ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) ? 'ok' : 'expired';
        } else {
            $health['instagram'] = 'off';
        }

        if ( Sosharu_Settings::enabled( 'th' ) && Sosharu_Settings::has_secret( 'threads_token' ) ) {
            delete_option( 'sosharu_threads_token_expires_at' ); // force a refresh: extends the 60 days
            $res               = wp_remote_get( add_query_arg( 'access_token', rawurlencode( self::threads_token() ), 'https://graph.threads.net/v1.0/me' ), array( 'timeout' => 10 ) );
            $health['threads'] = ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) ? 'ok' : 'expired';
        } else {
            $health['threads'] = 'off';
        }

        $health['checked'] = (string) time();
        set_transient( self::HEALTH, $health, 12 * HOUR_IN_SECONDS );
        return $health;
    }

    /**
     * Facebook pages of the connected account (cached for ten minutes).
     *
     * @return array|WP_Error List of [id, name].
     */
    public static function facebook_pages( bool $refresh = false ) {
        $cached = get_transient( 'sosharu_fb_pages' );
        if ( ! $refresh && is_array( $cached ) ) return $cached;

        $token = Sosharu_Settings::secret( 'fb_token' );
        if ( $token === '' ) return array();

        $res = wp_remote_get( self::graph() . '/me/accounts?fields=id,name&access_token=' . rawurlencode( $token ), array( 'timeout' => 20 ) );
        if ( is_wp_error( $res ) ) return $res;
        $body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( isset( $body['error']['message'] ) ) return new WP_Error( 'fb', (string) $body['error']['message'] );

        $pages = array();
        foreach ( (array) ( $body['data'] ?? array() ) as $page ) {
            if ( ! empty( $page['id'] ) ) {
                $pages[] = array( 'id' => (string) $page['id'], 'name' => (string) ( $page['name'] ?? $page['id'] ) );
            }
        }
        set_transient( 'sosharu_fb_pages', $pages, 10 * MINUTE_IN_SECONDS );
        return $pages;
    }
}
