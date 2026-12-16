<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Optional secrets file outside the database.
 *
 * When wp-config.php defines SOSHARU_SECRETS_FILE, all fixed credentials (app secrets,
 * passwords, API keys, webhook, bot token) are read only from that JSON file and are
 * removed from the database. The Meta access tokens (Facebook, Instagram, Threads) are
 * renewed by the plugin and therefore stay in the database; if the file contains an
 * "encryption_key", they are encrypted with that key instead of the wp-config.php salts.
 *
 * The plugin never writes this file.
 */
class Sosharu_Secrets {

    const CONSTANT = 'SOSHARU_SECRETS_FILE';
    const MAX_SIZE = 65536;

    /** Tokens that the plugin renews itself: they stay in the database. */
    const ROTATING = array( 'fb_token', 'ig_token', 'threads_token' );

    private static $data  = null;
    private static $error = '';

    public static function active(): bool {
        return defined( self::CONSTANT ) && is_string( constant( self::CONSTANT ) ) && '' !== trim( constant( self::CONSTANT ) );
    }

    public static function path(): string {
        return self::active() ? trim( (string) constant( self::CONSTANT ) ) : '';
    }

    /** Fixed credentials that are read from the file when it is active. */
    public static function fields(): array {
        $fields = array();
        foreach ( Sosharu_Settings::platforms() as $platform ) {
            foreach ( $platform['fields'] as $field => $def ) {
                if ( 'secret' === $def['type'] && ! in_array( $field, self::ROTATING, true ) ) {
                    $fields[] = $field;
                }
            }
        }
        return $fields;
    }

    /** True when this credential comes from the file (file active and field is a fixed credential). */
    public static function handles( string $field ): bool {
        return self::active() && in_array( $field, self::fields(), true );
    }

    /** @return array Decoded file, or an empty array when it is missing or invalid (see error()). */
    private static function data(): array {
        if ( null !== self::$data ) return self::$data;
        self::$data = array();
        if ( ! self::active() ) return self::$data;

        $path = self::path();
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            self::$error = __( 'The secrets file does not exist or cannot be read by the web server user.', 'sosharumedia' );
            return self::$data;
        }
        $size = (int) filesize( $path );
        if ( $size > self::MAX_SIZE ) {
            self::$error = __( 'The secrets file is larger than 64 KB.', 'sosharumedia' );
            return self::$data;
        }
        $json = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file outside the web root
        if ( ! is_array( $json ) ) {
            self::$error = __( 'The secrets file is not valid JSON.', 'sosharumedia' );
            return self::$data;
        }
        foreach ( $json as $key => $value ) {
            if ( is_string( $key ) && ( is_string( $value ) || is_numeric( $value ) ) ) {
                self::$data[ $key ] = trim( (string) $value );
            }
        }
        return self::$data;
    }

    public static function error(): string {
        self::data();
        return self::$error;
    }

    public static function get( string $field ): string {
        return self::data()[ $field ] ?? '';
    }

    /** 32-byte key from "encryption_key" (base64), or '' when there is none or it is invalid. */
    public static function key(): string {
        $raw = self::get( 'encryption_key' );
        if ( '' === $raw ) return '';
        $key = base64_decode( $raw, true );
        return ( is_string( $key ) && 32 === strlen( $key ) ) ? $key : '';
    }

    /**
     * State of the file for the admin screen and WP-CLI.
     *
     * @return array{active:bool,path:string,error:string,key:string,inside_wp:bool,world_readable:bool,missing:array,set:array}
     */
    public static function status(): array {
        $status = array(
            'active'         => self::active(),
            'path'           => self::path(),
            'error'          => '',
            'key'            => 'none',
            'inside_wp'      => false,
            'world_readable' => false,
            'missing'        => array(),
            'set'            => array(),
        );
        if ( ! $status['active'] ) return $status;

        $status['error'] = self::error();
        $real            = realpath( $status['path'] );
        $root            = realpath( ABSPATH );
        if ( $real && $root ) {
            $status['inside_wp'] = str_starts_with( $real, rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR );
        }
        if ( $real && is_file( $real ) ) {
            $status['world_readable'] = (bool) ( fileperms( $real ) & 0004 );
        }
        if ( '' === $status['error'] ) {
            $raw           = self::get( 'encryption_key' );
            $status['key'] = '' === $raw ? 'none' : ( '' === self::key() ? 'invalid' : 'ok' );
            foreach ( self::fields() as $field ) {
                if ( '' === self::get( $field ) ) {
                    $status['missing'][] = $field;
                } else {
                    $status['set'][] = $field;
                }
            }
        }
        return $status;
    }

    /**
     * Template for the file: every field (empty or, with $current, filled from the database)
     * and a freshly generated encryption key.
     */
    public static function template( bool $current = false ): string {
        $data = array( 'encryption_key' => base64_encode( random_bytes( 32 ) ) );
        foreach ( self::fields() as $field ) {
            $data[ $field ] = $current ? trim( Sosharu_Crypto::decrypt( get_option( 'sosharu_' . $field, '' ) ) ) : '';
        }
        return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /** Fingerprint of the current setup: changes when the file is switched on/off, its key or its fields change. */
    private static function fingerprint(): string {
        if ( ! self::active() || '' !== self::error() ) return 'off';
        return hash( 'sha256', self::key() . '|' . implode( ',', self::status()['set'] ) );
    }

    /**
     * Runs once after the setup changed:
     *  - fixed credentials that the file provides are deleted from the database,
     *  - the Meta tokens are encrypted again with the current key.
     */
    public static function sync(): void {
        $fp = self::fingerprint();
        if ( get_option( 'sosharu_secrets_fp' ) === $fp ) return;

        if ( 'off' !== $fp ) {
            foreach ( self::fields() as $field ) {
                if ( '' !== self::get( $field ) ) {
                    delete_option( 'sosharu_' . $field );
                }
            }
        }
        foreach ( self::ROTATING as $field ) {
            $plain = Sosharu_Crypto::decrypt( get_option( 'sosharu_' . $field, '' ) );
            if ( '' !== $plain ) {
                $encrypted = Sosharu_Crypto::encrypt( $plain );
                if ( null === $encrypted ) return; // keep the old value, try again on the next request
                update_option( 'sosharu_' . $field, $encrypted, false );
            }
        }
        update_option( 'sosharu_secrets_fp', $fp, false );
    }

    /** Fixed credentials that are still in the database although the file is active (missing in the file). */
    public static function leftovers(): array {
        if ( ! self::active() ) return array();
        $left = array();
        foreach ( self::fields() as $field ) {
            if ( '' === self::get( $field ) && '' !== (string) get_option( 'sosharu_' . $field, '' ) ) {
                $left[] = $field;
            }
        }
        return $left;
    }
}
