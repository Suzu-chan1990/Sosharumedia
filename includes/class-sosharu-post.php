<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Everything the plugin reads from a post: video, link, image and the texts to share.
 */
class Sosharu_Post {

    /**
     * YouTube video ID of a post, or ''.
     *
     * Uses the theme function jpop_get_turbo_video() when it exists; otherwise the first
     * YouTube link in the post content. Filter: sosharu_youtube_id.
     */
    public static function youtube_id( int $post_id ): string {
        $id = '';
        if ( function_exists( 'jpop_get_turbo_video' ) ) {
            $turbo = jpop_get_turbo_video( $post_id );
            if ( is_array( $turbo ) && ! empty( $turbo['video_id'] ) ) {
                $id = (string) $turbo['video_id'];
            }
        } else {
            $content = (string) get_post_field( 'post_content', $post_id );
            if ( preg_match( '~(?:youtube\.com/(?:watch\?(?:[^"\'\s]*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $content, $m ) ) {
                $id = $m[1];
            }
        }
        $id = (string) apply_filters( 'sosharu_youtube_id', $id, $post_id );
        return preg_match( '/^[A-Za-z0-9_-]{11}$/', $id ) ? $id : '';
    }

    /** Source video URL of a post: YouTube or NicoNico (importer meta). '' if none. */
    public static function source_url( int $post_id ): string {
        $yt = self::youtube_id( $post_id );
        if ( $yt !== '' ) {
            return 'https://www.youtube.com/watch?v=' . $yt;
        }
        $nico = (string) get_post_meta( $post_id, '_niconico_video_id', true );
        if ( preg_match( '/^(sm|nm|so)\d+$/', $nico ) ) {
            return 'https://www.nicovideo.jp/watch/' . $nico;
        }
        return '';
    }

    /**
     * Hydro Shortlinks URL of a post (optional plugin), or ''.
     * The link stored in _cached_hydro_url wins; otherwise Hydro is asked for the link of the source video.
     */
    public static function hydro_link( int $post_id ): string {
        $cached = (string) get_post_meta( $post_id, '_cached_hydro_url', true );
        if ( $cached !== '' ) return $cached;

        $source = self::source_url( $post_id );
        if ( $source === '' || ! function_exists( 'hydro_create_or_get_shortlink' ) ) return '';

        $link = hydro_create_or_get_shortlink( $source );
        if ( ! $link || ! is_string( $link ) ) return '';
        update_post_meta( $post_id, '_cached_hydro_url', $link );
        return $link;
    }

    /** Link to share: the Hydro short link, otherwise the permalink. Filter: sosharu_post_link. */
    public static function link( int $post_id ): string {
        if ( $post_id <= 0 ) return '';
        $link = self::hydro_link( $post_id );
        if ( $link === '' ) {
            $link = (string) get_permalink( $post_id );
        }
        return (string) apply_filters( 'sosharu_post_link', $link, $post_id );
    }

    /**
     * Image URL to share: the YouTube thumbnail (maxres, else hq), otherwise the featured image.
     * Filter: sosharu_image_url.
     */
    public static function image_url( int $post_id ): string {
        if ( $post_id <= 0 ) return '';
        $url = '';
        $yt  = self::youtube_id( $post_id );
        if ( $yt !== '' ) {
            $url  = 'https://i.ytimg.com/vi/' . $yt . '/maxresdefault.jpg';
            $head = wp_remote_head( $url, array( 'timeout' => 5 ) );
            if ( is_wp_error( $head ) || 404 === (int) wp_remote_retrieve_response_code( $head ) ) {
                $url = 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg';
            }
        } else {
            $url = (string) get_the_post_thumbnail_url( $post_id, 'full' );
        }
        return (string) apply_filters( 'sosharu_image_url', $url, $post_id );
    }

    /** Plain post title without HTML entities. */
    public static function title( $post ): string {
        $post = get_post( $post );
        return $post ? html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
    }

    /**
     * The two default texts of a post.
     *  - macro: "Title - link", blank line, post text (max. 2100 characters in total)
     *  - micro: title, blank line, link
     *
     * @return array{macro:string,micro:string}
     */
    public static function texts( WP_Post $post, string $link ): array {
        $title   = self::title( $post );
        $content = html_entity_decode( wp_strip_all_tags( $post->post_content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $lines   = preg_split( "/\r\n|\n|\r/", trim( $content ) );

        // Drop the first line when it only repeats the title.
        if ( ! empty( $lines ) ) {
            similar_text( mb_substr( trim( $lines[0] ), 0, 100 ), mb_substr( $title, 0, 100 ), $similarity );
            if ( $similarity > 50 ) {
                array_shift( $lines );
            }
        }
        $body   = trim( implode( "\n", $lines ) );
        $header = $title . ' - ' . $link . "\n\n";
        $max    = 2100 - mb_strlen( $header );
        if ( mb_strlen( $body ) > $max ) {
            $body = mb_substr( $body, 0, $max - 3 ) . '...';
        }

        return apply_filters(
            'sosharu_texts',
            array(
                'macro' => $header . $body,
                'micro' => $title . "\n\n" . $link,
            ),
            $post,
            $link
        );
    }

    /** True when $text is only the "title, blank line, link" that the editor box used to prefill. */
    private static function is_old_prefill( WP_Post $post, string $text ): bool {
        if ( $text === '' ) return false;
        $text  = str_replace( "\r\n", "\n", trim( $text ) );
        $title = self::title( $post );
        foreach ( array_filter( array( (string) get_post_meta( $post->ID, '_cached_hydro_url', true ), (string) get_permalink( $post->ID ) ) ) as $link ) {
            if ( $text === $title . "\n\n" . $link ) return true;
        }
        return false;
    }

    /** Adds one job per enabled platform. Returns the number of new jobs. */
    public static function queue( WP_Post $post ): int {
        $link  = self::link( $post->ID );
        $texts = self::texts( $post, $link );
        $media = '';
        if ( self::youtube_id( $post->ID ) !== '' ) {
            $media = 'https://i.ytimg.com/vi/' . self::youtube_id( $post->ID ) . '/maxresdefault.jpg';
        } elseif ( has_post_thumbnail( $post ) ) {
            $media = (string) get_the_post_thumbnail_url( $post, 'full' );
        }

        $added = 0;
        foreach ( Sosharu_Settings::platforms() as $key => $platform ) {
            if ( ! Sosharu_Settings::enabled( $key ) ) continue;
            $override = (string) get_post_meta( $post->ID, '_sosharu_override_' . $key, true );
            if ( 'misskey' === $key && self::is_old_prefill( $post, $override ) ) {
                $override = ''; // 1.1.2 prefilled "title + link": not a text the user wrote
            }
            $text = $override !== '' ? $override : $texts[ $platform['text'] ];
            if ( Sosharu_Queue::add( $post->ID, $platform['job'], $text, $media, (int) $platform['buffer'] ) ) {
                $added++;
            }
        }
        return $added;
    }
}
