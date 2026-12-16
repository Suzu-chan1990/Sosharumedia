<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Sends one queue job to its platform.
 *
 * Every method returns true or a WP_Error; only a 2xx answer without an error body counts as sent.
 */
class Sosharu_Publisher {

    /**
     * @param object $job Row of the queue table (post_id, platform, final_text).
     * @return true|WP_Error
     */
    public function publish( $job ) {
        $job             = (object) $job;
        $job->post_id    = (int) ( $job->post_id ?? 0 );
        $job->final_text = (string) ( $job->final_text ?? '' );

        // Jobs queued before the short link existed carry the permalink: swap it at send time.
        if ( $job->post_id > 0 ) {
            $target    = Sosharu_Post::link( $job->post_id );
            $permalink = (string) get_permalink( $job->post_id );
            if ( $permalink !== '' && $target !== '' && $target !== $permalink ) {
                $job->final_text = str_replace( $permalink, $target, $job->final_text );
            }
        }

        $result = match ( (string) ( $job->platform ?? '' ) ) {
            'facebook'  => $this->facebook( $job ),
            'instagram' => $this->instagram( $job ),
            'threads'   => $this->threads( $job ),
            'bluesky'   => $this->bluesky( $job ),
            'mastodon'  => $this->mastodon( $job ),
            'misskey'   => $this->misskey( $job ),
            'discord'   => $this->discord( $job ),
            'telegram'  => $this->telegram( $job ),
            'twitter'   => $this->twitter( $job ),
            'tiktok'    => $this->tiktok( $job ),
            'pinterest' => $this->pinterest( $job ),
            'reddit'    => $this->reddit( $job ),
            'tumblr'    => $this->tumblr( $job ),
            default     => new WP_Error( 'unknown_platform', __( 'Unknown platform.', 'sosharumedia' ) ),
        };

        /**
         * Fires after a job was sent or failed.
         *
         * @param true|WP_Error $result
         * @param object        $job
         */
        do_action( 'sosharu_published', $result, $job );
        return $result;
    }

    // =================================================================
    // Helpers
    // =================================================================

    private function missing( string $platform ): WP_Error {
        /* translators: %s: platform name */
        return new WP_Error( 'missing_creds', sprintf( __( '%s: credentials are missing.', 'sosharumedia' ), $platform ) );
    }

    private function no_image( string $platform ): WP_Error {
        /* translators: %s: platform name */
        return new WP_Error( 'no_image', sprintf( __( '%s needs an image (YouTube thumbnail or featured image).', 'sosharumedia' ), $platform ) );
    }

    /**
     * Turns an HTTP answer into true or a WP_Error with the platform's error message.
     *
     * @return true|WP_Error
     */
    private function check( $response, string $platform ) {
        if ( is_wp_error( $response ) ) return $response;
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = (string) wp_remote_retrieve_body( $response );
        $json = json_decode( $body, true );

        if ( $code >= 200 && $code < 300 && ! ( is_array( $json ) && ! empty( $json['error'] ) ) ) return true;

        $msg = $body;
        if ( is_array( $json ) ) {
            $msg = $json['error']['message'] ?? $json['error_description'] ?? $json['message'] ?? $json['description'] ?? $json['detail'] ?? $json['error'] ?? $body;
            if ( ! is_string( $msg ) ) $msg = (string) wp_json_encode( $msg );
        }
        return new WP_Error( $platform . '_http', sprintf( '%s HTTP %d: %s', $platform, $code, mb_substr( wp_strip_all_tags( (string) $msg ), 0, 300 ) ) );
    }

    /** @return array{0:string,1:string}|null Image bytes and MIME type. */
    private function fetch_image( string $url ): ?array {
        if ( $url === '' ) return null;
        $res = wp_remote_get( $url, array( 'timeout' => 15, 'limit_response_size' => 8 * MB_IN_BYTES ) );
        if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) return null;
        $data = (string) wp_remote_retrieve_body( $res );
        $mime = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $res, 'content-type' ) )[0] ) );
        if ( $data === '' ) return null;
        if ( ! str_starts_with( $mime, 'image/' ) ) $mime = 'image/jpeg';
        return array( $data, $mime );
    }

    private function json_post( string $url, array $payload, array $headers = array(), int $timeout = 20 ) {
        return wp_remote_post( $url, array(
            'timeout' => $timeout,
            'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
            'body'    => wp_json_encode( $payload ),
        ) );
    }

    // =================================================================
    // Meta
    // =================================================================

    private function facebook( object $job ) {
        $token = Sosharu_OAuth::facebook_token();
        if ( $token === '' ) return $this->missing( 'Facebook' );

        $res = wp_remote_get( Sosharu_OAuth::graph() . '/me/accounts?fields=id,name,access_token&access_token=' . rawurlencode( $token ), array( 'timeout' => 30 ) );
        if ( is_wp_error( $res ) ) return $res;
        $pages = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( empty( $pages['data'] ) ) return new WP_Error( 'no_page', __( 'Facebook: no page found for this account.', 'sosharumedia' ) );

        $wanted = (string) Sosharu_Settings::get( 'fb_page_id' );
        $page   = $pages['data'][0];
        foreach ( $pages['data'] as $candidate ) {
            if ( $wanted !== '' && ( $candidate['id'] ?? '' ) === $wanted ) {
                $page = $candidate;
                break;
            }
        }

        $image = Sosharu_Post::image_url( $job->post_id );
        if ( $image !== '' ) {
            // Upload the picture itself instead of a link preview.
            $endpoint = Sosharu_OAuth::graph() . '/' . rawurlencode( (string) $page['id'] ) . '/photos';
            $args     = array( 'message' => $job->final_text, 'url' => $image, 'access_token' => $page['access_token'] );
        } else {
            $endpoint = Sosharu_OAuth::graph() . '/' . rawurlencode( (string) $page['id'] ) . '/feed';
            $args     = array( 'message' => $job->final_text, 'access_token' => $page['access_token'] );
            $link     = Sosharu_Post::link( $job->post_id );
            if ( $link !== '' ) $args['link'] = $link;
        }

        return $this->check( wp_remote_post( $endpoint, array( 'body' => $args, 'timeout' => 30 ) ), 'Facebook' );
    }

    private function instagram( object $job ) {
        $token = Sosharu_Settings::secret( 'ig_token' );
        if ( $token === '' ) return $this->missing( 'Instagram' );

        $res   = wp_remote_get( Sosharu_OAuth::graph() . '/me/accounts?fields=instagram_business_account,access_token&access_token=' . rawurlencode( $token ), array( 'timeout' => 30 ) );
        $pages = is_wp_error( $res ) ? array() : json_decode( (string) wp_remote_retrieve_body( $res ), true );

        $ig_id      = '';
        $page_token = '';
        foreach ( (array) ( $pages['data'] ?? array() ) as $page ) {
            if ( ! empty( $page['instagram_business_account']['id'] ) ) {
                $ig_id      = (string) $page['instagram_business_account']['id'];
                $page_token = (string) $page['access_token'];
                break;
            }
        }
        if ( $ig_id === '' ) return new WP_Error( 'no_ig', __( 'Instagram: no business account is linked to a Facebook page.', 'sosharumedia' ) );

        $image = Sosharu_Post::image_url( $job->post_id );
        if ( $image === '' ) return $this->no_image( 'Instagram' );

        $res = wp_remote_post( Sosharu_OAuth::graph() . '/' . rawurlencode( $ig_id ) . '/media', array(
            'timeout' => 30,
            'body'    => array( 'image_url' => $image, 'caption' => $job->final_text, 'access_token' => $page_token ),
        ) );
        $ok = $this->check( $res, 'Instagram' );
        if ( is_wp_error( $ok ) ) return $ok;
        $container = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( empty( $container['id'] ) ) return new WP_Error( 'ig_container', __( 'Instagram: the media container was not created.', 'sosharumedia' ) );

        // The container needs a few seconds before it can be published.
        for ( $try = 0; $try < 8; $try++ ) {
            sleep( 5 );
            $res = wp_remote_post( Sosharu_OAuth::graph() . '/' . rawurlencode( $ig_id ) . '/media_publish', array(
                'timeout' => 30,
                'body'    => array( 'creation_id' => $container['id'], 'access_token' => $page_token ),
            ) );
            if ( is_wp_error( $res ) ) return $res;
            $body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
            if ( ! empty( $body['id'] ) ) return true;
            if ( in_array( (int) ( $body['error']['code'] ?? 0 ), array( 24, 9007, 9009 ), true ) ) continue;
            return $this->check( $res, 'Instagram' );
        }
        return new WP_Error( 'ig_timeout', __( 'Instagram: the media was not ready in time.', 'sosharumedia' ) );
    }

    private function threads( object $job ) {
        $token = Sosharu_OAuth::threads_token();
        if ( $token === '' ) return $this->missing( 'Threads' );

        $res = wp_remote_get( 'https://graph.threads.net/v1.0/me?access_token=' . rawurlencode( $token ), array( 'timeout' => 30 ) );
        if ( is_wp_error( $res ) ) return $res;
        $me = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( empty( $me['id'] ) ) return $this->check( $res, 'Threads' );
        $user = rawurlencode( (string) $me['id'] );

        $image = Sosharu_Post::image_url( $job->post_id );
        $args  = $image !== ''
            ? array( 'text' => $job->final_text, 'media_type' => 'IMAGE', 'image_url' => $image, 'access_token' => $token )
            : array( 'text' => $job->final_text, 'media_type' => 'TEXT', 'access_token' => $token );

        $res = wp_remote_post( "https://graph.threads.net/v1.0/{$user}/threads", array( 'body' => $args, 'timeout' => 30 ) );
        $ok  = $this->check( $res, 'Threads' );
        if ( is_wp_error( $ok ) ) return $ok;
        $container = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( empty( $container['id'] ) ) return new WP_Error( 'threads_container', __( 'Threads: the post container was not created.', 'sosharumedia' ) );

        for ( $try = 0; $try < 8; $try++ ) {
            sleep( 4 );
            $res = wp_remote_post( "https://graph.threads.net/v1.0/{$user}/threads_publish", array(
                'timeout' => 30,
                'body'    => array( 'creation_id' => $container['id'], 'access_token' => $token ),
            ) );
            if ( is_wp_error( $res ) ) return $res;
            $body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
            if ( ! empty( $body['id'] ) ) return true;
            if ( 24 === (int) ( $body['error']['code'] ?? 0 ) ) continue;
            return $this->check( $res, 'Threads' );
        }
        return new WP_Error( 'threads_timeout', __( 'Threads: the post was not ready in time.', 'sosharumedia' ) );
    }

    // =================================================================
    // Microblogging
    // =================================================================

    private function bluesky( object $job ) {
        $handle   = (string) Sosharu_Settings::get( 'bluesky_handle' );
        $password = Sosharu_Settings::secret( 'bluesky_password' );
        if ( $handle === '' || $password === '' ) return $this->missing( 'Bluesky' );

        $res = $this->json_post( 'https://bsky.social/xrpc/com.atproto.server.createSession', array( 'identifier' => $handle, 'password' => $password ) );
        $ok  = $this->check( $res, 'Bluesky' );
        if ( is_wp_error( $ok ) ) return $ok;
        $session = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( empty( $session['accessJwt'] ) || empty( $session['did'] ) ) return new WP_Error( 'bsky_auth', __( 'Bluesky: login failed.', 'sosharumedia' ) );
        $auth = array( 'Authorization' => 'Bearer ' . $session['accessJwt'] );

        // The link goes into the card, not into the text.
        $card_uri = Sosharu_Post::link( $job->post_id );
        $text     = trim( $card_uri !== '' ? str_replace( $card_uri, '', $job->final_text ) : $job->final_text );
        $text     = mb_substr( $text, 0, 300 );

        // Links that remain in the text become clickable (byte offsets, as the protocol wants).
        $facets = array();
        if ( preg_match_all( '~https?://[^\s<>"]+~', $text, $matches, PREG_OFFSET_CAPTURE ) ) {
            foreach ( $matches[0] as $match ) {
                $facets[] = array(
                    'index'    => array( 'byteStart' => $match[1], 'byteEnd' => $match[1] + strlen( $match[0] ) ),
                    'features' => array( array( '$type' => 'app.bsky.richtext.facet#link', 'uri' => $match[0] ) ),
                );
            }
        }

        $record = array( '$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => gmdate( 'Y-m-d\TH:i:s\Z' ) );
        if ( $facets ) $record['facets'] = $facets;

        if ( $card_uri !== '' ) {
            $external = array( 'uri' => $card_uri, 'title' => mb_substr( trim( strtok( $text, "\n" ) ?: $card_uri ), 0, 300 ), 'description' => '' );
            $image    = $this->fetch_image( Sosharu_Post::image_url( $job->post_id ) );
            if ( $image && strlen( $image[0] ) <= 1000000 ) {
                $upload = wp_remote_post( 'https://bsky.social/xrpc/com.atproto.repo.uploadBlob', array(
                    'timeout' => 30,
                    'headers' => array_merge( $auth, array( 'Content-Type' => $image[1] ) ),
                    'body'    => $image[0],
                ) );
                $blob = is_wp_error( $upload ) ? null : json_decode( (string) wp_remote_retrieve_body( $upload ), true );
                if ( ! empty( $blob['blob'] ) ) $external['thumb'] = $blob['blob'];
            }
            $record['embed'] = array( '$type' => 'app.bsky.embed.external', 'external' => $external );
        }

        return $this->check(
            $this->json_post( 'https://bsky.social/xrpc/com.atproto.repo.createRecord', array( 'repo' => $session['did'], 'collection' => 'app.bsky.feed.post', 'record' => $record ), $auth ),
            'Bluesky'
        );
    }

    private function mastodon( object $job ) {
        $url   = untrailingslashit( (string) Sosharu_Settings::get( 'mastodon_url' ) );
        $token = Sosharu_Settings::secret( 'mastodon_token' );
        if ( $url === '' || $token === '' ) return $this->missing( 'Mastodon' );
        $auth = array( 'Authorization' => 'Bearer ' . $token );

        $status = array( 'status' => $job->final_text );

        $image = $this->fetch_image( Sosharu_Post::image_url( $job->post_id ) );
        if ( $image ) {
            $boundary = 'sosharu' . wp_generate_password( 20, false, false );
            $ext      = 'image/png' === $image[1] ? 'png' : ( 'image/webp' === $image[1] ? 'webp' : 'jpg' );
            $body     = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"file\"; filename=\"image.{$ext}\"\r\n"
                . "Content-Type: {$image[1]}\r\n\r\n"
                . $image[0] . "\r\n"
                . "--{$boundary}--\r\n";
            $upload = wp_remote_post( $url . '/api/v2/media', array(
                'timeout' => 30,
                'headers' => array_merge( $auth, array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ) ),
                'body'    => $body,
            ) );
            $code = is_wp_error( $upload ) ? 0 : (int) wp_remote_retrieve_response_code( $upload );
            if ( $code >= 200 && $code < 300 ) {
                $media = json_decode( (string) wp_remote_retrieve_body( $upload ), true );
                if ( ! empty( $media['id'] ) ) $status['media_ids'] = array( (string) $media['id'] );
            }
        }

        return $this->check( $this->json_post( $url . '/api/v1/statuses', $status, $auth ), 'Mastodon' );
    }

    private function misskey( object $job ) {
        $url   = untrailingslashit( (string) Sosharu_Settings::get( 'misskey_url' ) );
        $token = Sosharu_Settings::secret( 'misskey_token' );
        if ( $url === '' || $token === '' ) return $this->missing( 'Misskey' );

        // Misskey takes the token as "i" in the body (works on all versions).
        $note = array( 'i' => $token, 'text' => mb_substr( $job->final_text, 0, 3000 ), 'visibility' => 'public' );

        $image = $this->fetch_image( Sosharu_Post::image_url( $job->post_id ) );
        if ( $image ) {
            $boundary = 'sosharu' . wp_generate_password( 20, false, false );
            $ext      = 'image/png' === $image[1] ? 'png' : ( 'image/webp' === $image[1] ? 'webp' : 'jpg' );
            $body     = "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"i\"\r\n\r\n"
                . $token . "\r\n"
                . "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"file\"; filename=\"image.{$ext}\"\r\n"
                . "Content-Type: {$image[1]}\r\n\r\n"
                . $image[0] . "\r\n"
                . "--{$boundary}--\r\n";
            $upload = wp_remote_post( $url . '/api/drive/files/create', array(
                'timeout' => 30,
                'headers' => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
                'body'    => $body,
            ) );
            $code = is_wp_error( $upload ) ? 0 : (int) wp_remote_retrieve_response_code( $upload );
            if ( $code >= 200 && $code < 300 ) {
                $file = json_decode( (string) wp_remote_retrieve_body( $upload ), true );
                if ( ! empty( $file['id'] ) ) $note['fileIds'] = array( (string) $file['id'] );
            }
        }

        return $this->check( $this->json_post( $url . '/api/notes/create', $note ), 'Misskey' );
    }

    private function oauth1_header( string $url, string $method, string $key, string $key_secret, string $token, string $token_secret ): string {
        $oauth = array(
            'oauth_consumer_key'     => $key,
            'oauth_nonce'            => wp_generate_password( 32, false, false ),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp'        => (string) time(),
            'oauth_token'            => $token,
            'oauth_version'          => '1.0',
        );
        $params = $oauth;
        uksort( $params, 'strcmp' );
        $pairs = array();
        foreach ( $params as $k => $v ) {
            $pairs[] = rawurlencode( $k ) . '=' . rawurlencode( $v );
        }
        $base                     = strtoupper( $method ) . '&' . rawurlencode( $url ) . '&' . rawurlencode( implode( '&', $pairs ) );
        $oauth['oauth_signature'] = base64_encode( hash_hmac( 'sha1', $base, rawurlencode( $key_secret ) . '&' . rawurlencode( $token_secret ), true ) );

        $parts = array();
        foreach ( $oauth as $k => $v ) {
            $parts[] = $k . '="' . rawurlencode( $v ) . '"';
        }
        return 'OAuth ' . implode( ', ', $parts );
    }

    private function twitter( object $job ) {
        $key          = Sosharu_Settings::secret( 'twitter_api_key' );
        $key_secret   = Sosharu_Settings::secret( 'twitter_api_secret' );
        $token        = Sosharu_Settings::secret( 'twitter_access_token' );
        $token_secret = Sosharu_Settings::secret( 'twitter_access_secret' );
        if ( $key === '' || $key_secret === '' || $token === '' || $token_secret === '' ) return $this->missing( 'X' );

        $url = 'https://api.twitter.com/2/tweets';
        return $this->check(
            $this->json_post( $url, array( 'text' => mb_substr( $job->final_text, 0, 280 ) ), array( 'Authorization' => $this->oauth1_header( $url, 'POST', $key, $key_secret, $token, $token_secret ) ), 15 ),
            'X'
        );
    }

    private function tumblr( object $job ) {
        $blog  = trim( str_replace( array( 'https://', 'http://' ), '', (string) Sosharu_Settings::get( 'tumblr_blog' ) ), '/ ' );
        $token = Sosharu_Settings::secret( 'tumblr_token' );
        if ( $blog === '' || $token === '' ) return $this->missing( 'Tumblr' );

        $link    = Sosharu_Post::link( $job->post_id );
        $text    = trim( $link !== '' ? str_replace( $link, '', $job->final_text ) : $job->final_text );
        $content = array( array( 'type' => 'text', 'text' => $text ) );
        $content[] = array( 'type' => 'link', 'url' => $link !== '' ? $link : home_url( '/' ) );

        return $this->check(
            $this->json_post( 'https://api.tumblr.com/v2/blog/' . rawurlencode( $blog ) . '/posts', array( 'content' => $content ), array( 'Authorization' => 'Bearer ' . $token ) ),
            'Tumblr'
        );
    }

    // =================================================================
    // Visual
    // =================================================================

    private function tiktok( object $job ) {
        $token = Sosharu_Settings::secret( 'tiktok_access_token' );
        if ( $token === '' ) return $this->missing( 'TikTok' );
        $image = Sosharu_Post::image_url( $job->post_id );
        if ( $image === '' ) return $this->no_image( 'TikTok' );

        $res = $this->json_post( 'https://open.tiktokapis.com/v2/post/publish/content/init/', array(
            'post_info'   => array( 'title' => mb_substr( $job->final_text, 0, 150 ), 'privacy_level' => 'PUBLIC_TO_EVERYONE', 'disable_comment' => false ),
            'source_info' => array( 'source' => 'PULL_FROM_URL', 'photo_cover_index' => 0, 'photo_images' => array( $image ) ),
            'post_mode'   => 'DIRECT_POST',
            'media_type'  => 'PHOTO',
        ), array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json; charset=UTF-8' ), 15 );

        if ( is_wp_error( $res ) ) return $res;
        // TikTok answers HTTP 200 with error.code != "ok" on failures.
        $body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( isset( $body['error']['code'] ) && 'ok' !== $body['error']['code'] ) {
            return new WP_Error( 'tiktok_api', 'TikTok: ' . ( $body['error']['message'] ?? $body['error']['code'] ) );
        }
        $code = (int) wp_remote_retrieve_response_code( $res );
        return ( $code >= 200 && $code < 300 ) ? true : $this->check( $res, 'TikTok' );
    }

    private function pinterest( object $job ) {
        $token = Sosharu_Settings::secret( 'pinterest_access_token' );
        $board = (string) Sosharu_Settings::get( 'pinterest_board_id' );
        if ( $token === '' || $board === '' ) return $this->missing( 'Pinterest' );
        $image = Sosharu_Post::image_url( $job->post_id );
        if ( $image === '' ) return $this->no_image( 'Pinterest' );

        $pin  = array(
            'board_id'     => $board,
            'title'        => mb_substr( trim( (string) strtok( $job->final_text, "\n" ) ), 0, 100 ),
            'description'  => mb_substr( $job->final_text, 0, 500 ),
            'media_source' => array( 'source_type' => 'image_url', 'url' => $image ),
        );
        $link = Sosharu_Post::link( $job->post_id );
        if ( $link !== '' ) $pin['link'] = $link;

        return $this->check( $this->json_post( 'https://api.pinterest.com/v5/pins', $pin, array( 'Authorization' => 'Bearer ' . $token ), 15 ), 'Pinterest' );
    }

    // =================================================================
    // Community
    // =================================================================

    private function reddit( object $job ) {
        $client = (string) Sosharu_Settings::get( 'reddit_client_id' );
        $secret = Sosharu_Settings::secret( 'reddit_secret' );
        $user   = (string) Sosharu_Settings::get( 'reddit_user' );
        $pass   = Sosharu_Settings::secret( 'reddit_pass' );
        $sub    = trim( (string) Sosharu_Settings::get( 'reddit_sub' ), '/ ' );
        if ( $client === '' || $secret === '' || $user === '' || $pass === '' || $sub === '' ) return $this->missing( 'Reddit' );

        $agent = 'wordpress:sosharumedia:' . SOSHARU_VERSION . ' (by /u/' . $user . ')';
        $auth  = wp_remote_post( 'https://www.reddit.com/api/v1/access_token', array(
            'timeout' => 20,
            'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $client . ':' . $secret ), 'User-Agent' => $agent ),
            'body'    => array( 'grant_type' => 'password', 'username' => $user, 'password' => $pass ),
        ) );
        $ok = $this->check( $auth, 'Reddit' );
        if ( is_wp_error( $ok ) ) return $ok;
        $token = json_decode( (string) wp_remote_retrieve_body( $auth ), true )['access_token'] ?? '';
        if ( $token === '' ) return new WP_Error( 'reddit_auth', __( 'Reddit: login failed.', 'sosharumedia' ) );

        // "r/name" -> "name", "u/name" -> "u_name" (profile posts).
        $sr   = preg_replace( '~^/?r/~i', '', $sub );
        $sr   = preg_replace( '~^/?u(?:ser)?/~i', 'u_', $sr );
        $link = Sosharu_Post::link( $job->post_id );
        $res  = wp_remote_post( 'https://oauth.reddit.com/api/submit', array(
            'timeout' => 20,
            'headers' => array( 'Authorization' => 'Bearer ' . $token, 'User-Agent' => $agent ),
            'body'    => array(
                'api_type' => 'json',
                'kind'     => 'link',
                'sr'       => $sr,
                'title'    => mb_substr( trim( (string) strtok( $job->final_text, "\n" ) ), 0, 300 ),
                'url'      => $link !== '' ? $link : home_url( '/' ),
            ),
        ) );
        $ok = $this->check( $res, 'Reddit' );
        if ( is_wp_error( $ok ) ) return $ok;
        $errors = json_decode( (string) wp_remote_retrieve_body( $res ), true )['json']['errors'] ?? array();
        return empty( $errors ) ? true : new WP_Error( 'reddit_api', 'Reddit: ' . wp_json_encode( $errors ) );
    }

    private function discord( object $job ) {
        $webhook = Sosharu_Settings::secret( 'discord_webhook' );
        if ( $webhook === '' ) return $this->missing( 'Discord' );

        $intro = (string) Sosharu_Settings::get( 'discord_intro' );
        $embed = array(
            'title'       => $job->post_id > 0 ? mb_substr( Sosharu_Post::title( $job->post_id ), 0, 256 ) : get_bloginfo( 'name' ),
            'description' => mb_substr( $job->final_text, 0, 2048 ),
            'color'       => 0x5865F2,
        );
        $link = Sosharu_Post::link( $job->post_id );
        if ( $link !== '' ) $embed['url'] = $link;

        return $this->check(
            $this->json_post( $webhook, array( 'content' => $intro !== '' ? $intro : Sosharu_Settings::default_discord_intro(), 'embeds' => array( $embed ) ), array(), 10 ),
            'Discord'
        );
    }

    private function telegram( object $job ) {
        $bot  = Sosharu_Settings::secret( 'telegram_bot_token' );
        $chat = (string) Sosharu_Settings::get( 'telegram_chat_id' );
        if ( $bot === '' || $chat === '' ) return $this->missing( 'Telegram' );

        return $this->check(
            $this->json_post( 'https://api.telegram.org/bot' . $bot . '/sendMessage', array(
                'chat_id'              => $chat,
                'text'                 => mb_substr( $job->final_text, 0, 4096 ),
                'link_preview_options' => array( 'is_disabled' => false ),
            ), array(), 10 ),
            'Telegram'
        );
    }
}
