<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Encrypts API credentials before they are stored in the database.
 *
 * Format: "sosharu:enc:v1:" + base64( 12-byte IV . 16-byte tag . AES-256-GCM ciphertext ).
 * The key is derived from the salts in wp-config.php, so a copied database alone
 * does not reveal the credentials. Changing the salts makes stored values unreadable.
 *
 * The format and the key derivation are the same as in 1.0.x: existing values stay readable.
 */
class Sosharu_Crypto {

    const PREFIX = 'sosharu:enc:v1:';

    /** 256-bit raw key from all salts defined in wp-config.php. */
    private static function key(): string {
        $material = '';
        foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $constant ) {
            if ( defined( $constant ) ) {
                $material .= constant( $constant );
            }
        }
        if ( $material === '' ) {
            $material = site_url() . '|' . home_url();
        }
        return hash( 'sha256', $material, true );
    }

    public static function available(): bool {
        return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
    }

    public static function is_encrypted( $value ): bool {
        return is_string( $value ) && str_starts_with( $value, self::PREFIX );
    }

    /**
     * @return string Encrypted value, or the input when it is empty or already encrypted.
     */
    public static function encrypt( $plaintext ) {
        if ( ! is_string( $plaintext ) ) return $plaintext;
        $plaintext = trim( $plaintext );
        if ( $plaintext === '' || self::is_encrypted( $plaintext ) || ! self::available() ) return $plaintext;

        $iv     = random_bytes( 12 );
        $tag    = '';
        $cipher = openssl_encrypt( $plaintext, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
        if ( false === $cipher || $tag === '' ) return $plaintext;

        return self::PREFIX . base64_encode( $iv . $tag . $cipher );
    }

    /**
     * Plain values are returned unchanged. A value that cannot be decrypted (for example
     * after the salts were changed) is returned as ''.
     */
    public static function decrypt( $value ): string {
        if ( ! is_string( $value ) ) return '';

        // Some 1.0.x saves could wrap a value twice; unwrap at most three layers.
        for ( $i = 0; $i < 3 && self::is_encrypted( $value ); $i++ ) {
            $value = self::decrypt_once( $value );
        }
        return self::is_encrypted( $value ) ? '' : $value;
    }

    private static function decrypt_once( string $value ): string {
        $raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true );
        if ( false === $raw ) return '';

        // Current layout uses a 12-byte IV; early installs used 16 bytes.
        foreach ( array( 12, 16 ) as $iv_len ) {
            if ( strlen( $raw ) < $iv_len + 17 ) continue;
            $plain = openssl_decrypt( substr( $raw, $iv_len + 16 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, $iv_len ), substr( $raw, $iv_len, 16 ) );
            if ( is_string( $plain ) ) return $plain;
        }

        // Very early layout: JSON with base64 iv/tag/ct.
        $json = json_decode( $raw, true );
        if ( is_array( $json ) && isset( $json['iv'], $json['tag'], $json['ct'] ) ) {
            $iv    = base64_decode( (string) $json['iv'], true );
            $tag   = base64_decode( (string) $json['tag'], true );
            $ct    = base64_decode( (string) $json['ct'], true );
            $plain = ( $iv && $tag && $ct ) ? openssl_decrypt( $ct, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag ) : false;
            if ( is_string( $plain ) ) return $plain;
        }

        return '';
    }
}
