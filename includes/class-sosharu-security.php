<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps secrets out of the queue log.
 */
class Sosharu_Security {

    /**
     * Removes tokens, passwords and other secrets from a text, strips tags and
     * control characters and caps the length.
     */
    public static function clean_log( $text, int $max_len = 4000 ): string {
        if ( is_array( $text ) || is_object( $text ) ) {
            $text = wp_json_encode( $text );
        }
        $text = wp_strip_all_tags( (string) $text, true );
        $text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );

        $keys = array( 'access_token', 'refresh_token', 'id_token', 'client_secret', 'app_secret', 'appsecret', 'password', 'pass', 'token', 'authorization', 'fb_exchange_token' );
        foreach ( $keys as $key ) {
            $quoted = preg_quote( $key, '/' );
            $text   = (string) preg_replace( '/(' . $quoted . '\s*["\']?\s*[:=]\s*["\'])([^"\']{6,})(["\'])/i', '$1***$3', $text );
            $text   = (string) preg_replace( '/(' . $quoted . '\s*[:=]\s*)([^\s,;&"\']{6,})/i', '$1***', $text );
        }

        // Bearer tokens, JWTs, Telegram bot tokens in URLs and other long opaque strings.
        $text = (string) preg_replace( '/\bBearer\s+[A-Za-z0-9\-\._~\+\/]+=*/i', 'Bearer ***', $text );
        $text = (string) preg_replace( '/\beyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\b/', '***', $text );
        $text = (string) preg_replace( '/\bbot\d+:[A-Za-z0-9_\-]{20,}/', 'bot***', $text );
        $text = (string) preg_replace_callback(
            '/\b[A-Za-z0-9_\-]{32,}\b/',
            static function ( $m ) {
                return substr( $m[0], 0, 4 ) . '…' . substr( $m[0], -3 );
            },
            $text
        );

        $text = trim( (string) preg_replace( '/[ \t]+/', ' ', $text ) );
        if ( mb_strlen( $text ) > $max_len ) {
            $text = mb_substr( $text, 0, $max_len - 1 ) . '…';
        }
        return $text;
    }
}
