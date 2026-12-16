<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Settings and the list of supported platforms.
 *
 * Every setting is a single option named "sosharu_{key}" (same names as in 1.0.x).
 * Credentials are stored encrypted (see Sosharu_Crypto) and read through secret().
 */
class Sosharu_Settings {

    /** Plain settings and their defaults. */
    const DEFAULTS = array(
        'debug_mode'         => '0',
        'auto_check_metabox' => '0',
        'cron_enabled'       => '0',
        'discord_intro'      => '',
    );

    /** Switches that can be saved instantly from the admin screen. */
    const TOGGLES = array( 'debug_mode', 'auto_check_metabox', 'cron_enabled' );

    public static function get( string $key, $fallback = null ) {
        $default = array_key_exists( $key, self::DEFAULTS ) ? self::DEFAULTS[ $key ] : ( $fallback ?? '' );
        $value   = get_option( 'sosharu_' . $key, $default );
        if ( Sosharu_Crypto::is_encrypted( $value ) ) {
            $value = Sosharu_Crypto::decrypt( $value ); // some 1.0.x versions encrypted plain fields too
        }
        return is_string( $value ) ? trim( $value ) : $value;
    }

    public static function set( string $key, $value ): void {
        update_option( 'sosharu_' . $key, $value, false );
    }

    /** Credential from the secrets file or the database (decrypted; '' if not set or unreadable). */
    public static function secret( string $key ): string {
        if ( Sosharu_Secrets::handles( $key ) ) {
            return Sosharu_Secrets::get( $key );
        }
        return trim( Sosharu_Crypto::decrypt( get_option( 'sosharu_' . $key, '' ) ) );
    }

    /**
     * Stores a credential encrypted (an empty value removes it). Credentials from the secrets file
     * are never stored. Fails closed: without working encryption nothing is written.
     *
     * @return bool False when the value could not be encrypted (nothing was stored).
     */
    public static function set_secret( string $key, string $value ): bool {
        if ( Sosharu_Secrets::handles( $key ) ) return true;
        $value = trim( $value );
        if ( $value === '' ) {
            update_option( 'sosharu_' . $key, '', false );
            return true;
        }
        $encrypted = Sosharu_Crypto::encrypt( $value );
        if ( null === $encrypted ) return false;
        update_option( 'sosharu_' . $key, $encrypted, false );
        return true;
    }

    /**
     * 1.0.x stored the Discord webhook and the Telegram bot token in plain text, and a failed
     * encryption could leave other credentials unencrypted. Encrypts such leftovers once
     * encryption works; until then the check runs again on the next admin request.
     */
    public static function encrypt_plain_leftovers(): void {
        if ( get_option( 'sosharu_plain_checked' ) === '1' || ! Sosharu_Crypto::available() ) return;
        foreach ( self::platforms() as $platform ) {
            foreach ( $platform['fields'] as $field => $def ) {
                if ( 'secret' !== $def['type'] || Sosharu_Secrets::handles( $field ) ) continue;
                $raw = get_option( 'sosharu_' . $field, '' );
                if ( is_string( $raw ) && '' !== trim( $raw ) && ! Sosharu_Crypto::is_encrypted( $raw ) ) {
                    $encrypted = Sosharu_Crypto::encrypt( $raw );
                    if ( null === $encrypted ) return; // try again later
                    update_option( 'sosharu_' . $field, $encrypted, false );
                }
            }
        }
        update_option( 'sosharu_plain_checked', '1', false );
    }

    /** Credentials that are stored in plain text in the database (should be none). */
    public static function plain_secrets(): array {
        $plain = array();
        foreach ( self::platforms() as $platform ) {
            foreach ( $platform['fields'] as $field => $def ) {
                if ( 'secret' !== $def['type'] || Sosharu_Secrets::handles( $field ) ) continue;
                $raw = get_option( 'sosharu_' . $field, '' );
                if ( is_string( $raw ) && '' !== trim( $raw ) && ! Sosharu_Crypto::is_encrypted( $raw ) ) {
                    $plain[] = $field;
                }
            }
        }
        return $plain;
    }

    public static function has_secret( string $key ): bool {
        return self::secret( $key ) !== '';
    }

    /** Cleans a pasted access token: surrounding quotes, "Bearer " and whitespace are removed. */
    public static function clean_token( string $token ): string {
        $token = trim( $token );
        if ( strlen( $token ) >= 2 && ( ( $token[0] === '"' && $token[-1] === '"' ) || ( $token[0] === "'" && $token[-1] === "'" ) ) ) {
            $token = trim( substr( $token, 1, -1 ) );
        }
        if ( stripos( $token, 'bearer ' ) === 0 ) {
            $token = trim( substr( $token, 7 ) );
        }
        return (string) preg_replace( '/\s+/', '', $token );
    }

    /**
     * Supported platforms, in the order their jobs are queued.
     *
     * key      = option suffix ("sosharu_enable_{key}") and per-post text suffix
     * job      = platform name stored in the queue
     * text     = "macro" (title, link and text) or "micro" (title and link)
     * buffer   = seconds between two jobs of the same platform
     * group    = admin tab
     * image    = the platform needs an image
     * required = fields that must be set before the platform can post
     */
    public static function platforms(): array {
        static $list = null;
        if ( null !== $list ) return $list;

        $list = array(
            'fb'        => array(
                'name'     => 'Facebook',
                'job'      => 'facebook',
                'text'     => 'macro',
                'buffer'   => 0,
                'group'    => 'meta',
                'color'    => '#1877F2',
                'image'    => false,
                'required' => array( 'fb_token' ),
                'fields'   => array(
                    'fb_app_id'     => array( 'label' => __( 'App ID', 'sosharumedia' ), 'type' => 'text' ),
                    'fb_app_secret' => array( 'label' => __( 'App secret', 'sosharumedia' ), 'type' => 'secret' ),
                    'fb_token'      => array( 'label' => __( 'User access token (manual, optional)', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'ig'        => array(
                'name'     => 'Instagram',
                'job'      => 'instagram',
                'text'     => 'macro',
                'buffer'   => 0,
                'group'    => 'meta',
                'color'    => '#E1306C',
                'image'    => true,
                'required' => array( 'ig_token' ),
                'fields'   => array(
                    'ig_app_id'     => array( 'label' => __( 'App ID', 'sosharumedia' ), 'type' => 'text' ),
                    'ig_app_secret' => array( 'label' => __( 'App secret', 'sosharumedia' ), 'type' => 'secret' ),
                    'ig_token'      => array( 'label' => __( 'User access token (manual, optional)', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'th'        => array(
                'name'     => 'Threads',
                'job'      => 'threads',
                'text'     => 'micro',
                'buffer'   => 0,
                'group'    => 'meta',
                'color'    => '#101010',
                'image'    => false,
                'required' => array( 'threads_token' ),
                'fields'   => array(
                    'threads_app_id'     => array( 'label' => __( 'App ID', 'sosharumedia' ), 'type' => 'text' ),
                    'threads_app_secret' => array( 'label' => __( 'App secret', 'sosharumedia' ), 'type' => 'secret' ),
                    'threads_token'      => array( 'label' => __( 'Access token (manual, optional)', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'bsky'      => array(
                'name'     => 'Bluesky',
                'job'      => 'bluesky',
                'text'     => 'micro',
                'buffer'   => 5,
                'group'    => 'micro',
                'color'    => '#0085ff',
                'image'    => false,
                'required' => array( 'bluesky_handle', 'bluesky_password' ),
                'fields'   => array(
                    'bluesky_handle'   => array( 'label' => __( 'Handle', 'sosharumedia' ), 'type' => 'text', 'placeholder' => 'name.bsky.social' ),
                    'bluesky_password' => array( 'label' => __( 'App password', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'masto'     => array(
                'name'     => 'Mastodon',
                'job'      => 'mastodon',
                'text'     => 'micro',
                'buffer'   => 5,
                'group'    => 'micro',
                'color'    => '#6364ff',
                'image'    => false,
                'required' => array( 'mastodon_url', 'mastodon_token' ),
                'fields'   => array(
                    'mastodon_url'   => array( 'label' => __( 'Instance URL', 'sosharumedia' ), 'type' => 'url', 'placeholder' => 'https://mastodon.social' ),
                    'mastodon_token' => array( 'label' => __( 'Access token', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'misskey'   => array(
                'name'     => 'Misskey',
                'job'      => 'misskey',
                'text'     => 'micro',
                'buffer'   => 5,
                'group'    => 'micro',
                'color'    => '#86b300',
                'image'    => false,
                'required' => array( 'misskey_url', 'misskey_token' ),
                'fields'   => array(
                    'misskey_url'   => array( 'label' => __( 'Instance URL', 'sosharumedia' ), 'type' => 'url', 'placeholder' => 'https://misskey.example' ),
                    'misskey_token' => array( 'label' => __( 'Access token', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'discord'   => array(
                'name'     => 'Discord',
                'job'      => 'discord',
                'text'     => 'macro',
                'buffer'   => 10,
                'group'    => 'community',
                'color'    => '#5865F2',
                'image'    => false,
                'required' => array( 'discord_webhook' ),
                'fields'   => array(
                    'discord_webhook' => array( 'label' => __( 'Webhook URL', 'sosharumedia' ), 'type' => 'secret' ),
                    'discord_intro'   => array( 'label' => __( 'Message above the embed', 'sosharumedia' ), 'type' => 'text', 'placeholder' => self::default_discord_intro() ),
                ),
            ),
            'telegram'  => array(
                'name'     => 'Telegram',
                'job'      => 'telegram',
                'text'     => 'macro',
                'buffer'   => 10,
                'group'    => 'community',
                'color'    => '#229ED9',
                'image'    => false,
                'required' => array( 'telegram_bot_token', 'telegram_chat_id' ),
                'fields'   => array(
                    'telegram_bot_token' => array( 'label' => __( 'Bot token', 'sosharumedia' ), 'type' => 'secret' ),
                    'telegram_chat_id'   => array( 'label' => __( 'Chat ID', 'sosharumedia' ), 'type' => 'text', 'placeholder' => '@channel' ),
                ),
            ),
            'twitter'   => array(
                'name'     => 'X (Twitter)',
                'job'      => 'twitter',
                'text'     => 'micro',
                'buffer'   => 10,
                'group'    => 'micro',
                'color'    => '#0f1419',
                'image'    => false,
                'required' => array( 'twitter_api_key', 'twitter_api_secret', 'twitter_access_token', 'twitter_access_secret' ),
                'fields'   => array(
                    'twitter_api_key'       => array( 'label' => __( 'API key', 'sosharumedia' ), 'type' => 'secret' ),
                    'twitter_api_secret'    => array( 'label' => __( 'API key secret', 'sosharumedia' ), 'type' => 'secret' ),
                    'twitter_access_token'  => array( 'label' => __( 'Access token', 'sosharumedia' ), 'type' => 'secret' ),
                    'twitter_access_secret' => array( 'label' => __( 'Access token secret', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'tiktok'    => array(
                'name'     => 'TikTok',
                'job'      => 'tiktok',
                'text'     => 'macro',
                'buffer'   => 20,
                'group'    => 'visual',
                'color'    => '#ff0050',
                'image'    => true,
                'required' => array( 'tiktok_access_token' ),
                'fields'   => array(
                    'tiktok_access_token' => array( 'label' => __( 'Access token', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
            'pinterest' => array(
                'name'     => 'Pinterest',
                'job'      => 'pinterest',
                'text'     => 'macro',
                'buffer'   => 20,
                'group'    => 'visual',
                'color'    => '#E60023',
                'image'    => true,
                'required' => array( 'pinterest_access_token', 'pinterest_board_id' ),
                'fields'   => array(
                    'pinterest_access_token' => array( 'label' => __( 'Access token', 'sosharumedia' ), 'type' => 'secret' ),
                    'pinterest_board_id'     => array( 'label' => __( 'Board ID', 'sosharumedia' ), 'type' => 'text' ),
                ),
            ),
            'reddit'    => array(
                'name'     => 'Reddit',
                'job'      => 'reddit',
                'text'     => 'micro',
                'buffer'   => 25,
                'group'    => 'community',
                'color'    => '#FF4500',
                'image'    => false,
                'required' => array( 'reddit_client_id', 'reddit_secret', 'reddit_user', 'reddit_pass', 'reddit_sub' ),
                'fields'   => array(
                    'reddit_client_id' => array( 'label' => __( 'Client ID', 'sosharumedia' ), 'type' => 'text' ),
                    'reddit_secret'    => array( 'label' => __( 'Client secret', 'sosharumedia' ), 'type' => 'secret' ),
                    'reddit_user'      => array( 'label' => __( 'Username', 'sosharumedia' ), 'type' => 'text' ),
                    'reddit_pass'      => array( 'label' => __( 'Password', 'sosharumedia' ), 'type' => 'secret' ),
                    'reddit_sub'       => array( 'label' => __( 'Subreddit or profile', 'sosharumedia' ), 'type' => 'text', 'placeholder' => 'r/name ' . __( 'or', 'sosharumedia' ) . ' u/name' ),
                ),
            ),
            'tumblr'    => array(
                'name'     => 'Tumblr',
                'job'      => 'tumblr',
                'text'     => 'macro',
                'buffer'   => 30,
                'group'    => 'micro',
                'color'    => '#36465D',
                'image'    => false,
                'required' => array( 'tumblr_blog', 'tumblr_token' ),
                'fields'   => array(
                    'tumblr_blog'  => array( 'label' => __( 'Blog name', 'sosharumedia' ), 'type' => 'text', 'placeholder' => 'name.tumblr.com' ),
                    'tumblr_token' => array( 'label' => __( 'OAuth 2 access token', 'sosharumedia' ), 'type' => 'secret' ),
                ),
            ),
        );

        return $list;
    }

    /** Platform key of a queue platform name ("facebook" -> "fb"). */
    public static function key_for_job( string $job ): string {
        foreach ( self::platforms() as $key => $platform ) {
            if ( $platform['job'] === $job ) return $key;
        }
        return '';
    }

    public static function platform_name( string $job ): string {
        $key = self::key_for_job( $job );
        return $key !== '' ? self::platforms()[ $key ]['name'] : ucfirst( $job );
    }

    public static function enabled( string $key ): bool {
        return get_option( 'sosharu_enable_' . $key ) === '1';
    }

    public static function set_enabled( string $key, bool $on ): void {
        update_option( 'sosharu_enable_' . $key, $on ? '1' : '0' );
    }

    /** All required fields of a platform are set. */
    public static function configured( string $key ): bool {
        $platform = self::platforms()[ $key ] ?? null;
        if ( ! $platform ) return false;
        foreach ( $platform['required'] as $field ) {
            $type  = $platform['fields'][ $field ]['type'] ?? 'text';
            $value = 'secret' === $type ? self::secret( $field ) : (string) self::get( $field );
            if ( $value === '' ) return false;
        }
        return true;
    }

    /** @return string[] Keys of the enabled platforms. */
    public static function enabled_platforms(): array {
        return array_values( array_filter( array_keys( self::platforms() ), array( __CLASS__, 'enabled' ) ) );
    }

    public static function default_discord_intro(): string {
        return __( '📢 **New post**', 'sosharumedia' );
    }

    /** Post types that get the share box. */
    public static function post_types(): array {
        $types = apply_filters( 'sosharu_post_types', array( 'post' ) );
        return array_values( array_filter( array_map( 'sanitize_key', (array) $types ) ) );
    }
}
