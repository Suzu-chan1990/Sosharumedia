<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * "Sōsharumedia" box in the post editor: share switch and optional texts per platform.
 */
class Sosharu_Metabox {

    const NONCE = 'sosharu_save_action';

    public static function init() {
        add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ) );
        add_action( 'save_post', array( __CLASS__, 'save_post' ), 10, 2 );
        // Scheduled posts are queued when WordPress publishes them.
        add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
    }

    public static function assets( $hook ) {
        if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) return;
        $screen = get_current_screen();
        if ( ! $screen || ! in_array( $screen->post_type, Sosharu_Settings::post_types(), true ) ) return;
        wp_enqueue_style( 'sosharu-metabox', SOSHARU_URL . 'css/metabox.css', array(), SOSHARU_VERSION );
    }

    public static function add_box() {
        add_meta_box( 'sosharu_share_box', 'Sōsharumedia', array( __CLASS__, 'render' ), Sosharu_Settings::post_types(), 'side', 'high' );
    }

    public static function render( WP_Post $post ) {
        wp_nonce_field( self::NONCE, 'sosharu_nonce' );

        $hydro  = (string) get_post_meta( $post->ID, '_cached_hydro_url', true );
        $link   = $hydro !== '' ? $hydro : (string) get_permalink( $post->ID );
        $stored = (string) get_post_meta( $post->ID, '_sosharu_share_active', true );
        $active = $stored !== '' ? in_array( $stored, array( '1', 'yes', 'true' ), true ) : Sosharu_Settings::get( 'auto_check_metabox' ) === '1';
        $title  = Sosharu_Post::title( $post );
        $count  = count( Sosharu_Settings::enabled_platforms() );
        ?>
        <div class="sosharu-box">
            <?php if ( $hydro !== '' ) : ?>
                <div class="sosharu-box-link">
                    <label for="sosharu-shortlink"><?php esc_html_e( 'Short link', 'sosharumedia' ); ?></label>
                    <input type="text" id="sosharu-shortlink" readonly value="<?php echo esc_attr( $hydro ); ?>">
                </div>
            <?php endif; ?>

            <label class="sosharu-box-toggle">
                <input type="checkbox" name="sosharu_share_active" value="yes" <?php checked( $active ); ?>>
                <span><?php esc_html_e( 'Share on social media', 'sosharumedia' ); ?></span>
            </label>
            <p class="sosharu-box-hint">
                <?php
                if ( $count > 0 ) {
                    /* translators: %d: number of active channels */
                    echo esc_html( sprintf( _n( 'Queued for %d active channel when the post is published.', 'Queued for %d active channels when the post is published.', $count, 'sosharumedia' ), $count ) );
                } else {
                    esc_html_e( 'No channel is active yet. Choose channels in the Sōsharumedia settings.', 'sosharumedia' );
                }
                ?>
            </p>

            <?php if ( $count > 0 ) : ?>
                <details class="sosharu-box-texts">
                    <summary><?php esc_html_e( 'Own text per platform (optional)', 'sosharumedia' ); ?></summary>
                    <p class="sosharu-box-hint"><?php esc_html_e( 'Leave empty to use the default text.', 'sosharumedia' ); ?></p>
                    <?php foreach ( Sosharu_Settings::platforms() as $key => $platform ) : ?>
                        <?php
                        if ( ! Sosharu_Settings::enabled( $key ) ) continue;
                        $value = (string) get_post_meta( $post->ID, '_sosharu_override_' . $key, true );
                        if ( $value === '' && in_array( $key, array( 'th', 'masto', 'misskey', 'twitter', 'bsky' ), true ) ) {
                            $value = $title . "\n\n" . $link;
                        }
                        ?>
                        <label for="sosharu-text-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $platform['name'] ); ?></label>
                        <textarea id="sosharu-text-<?php echo esc_attr( $key ); ?>" name="sosharu_override_<?php echo esc_attr( $key ); ?>" rows="3"><?php echo esc_textarea( $value ); ?></textarea>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function save_post( $post_id, $post ) {
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
        if ( wp_doing_ajax() || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) return;
        // Revisions carry the same form data and must never be queued.
        if ( wp_is_post_revision( $post_id ) || ! in_array( $post->post_type, Sosharu_Settings::post_types(), true ) ) return;
        if ( ! isset( $_POST['sosharu_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sosharu_nonce'] ) ), self::NONCE ) ) return;
        if ( ! current_user_can( 'edit_post', $post_id ) ) return;

        $active = isset( $_POST['sosharu_share_active'] ) ? '1' : '0';
        update_post_meta( $post_id, '_sosharu_share_active', $active );

        // Texts are also kept for drafts and scheduled posts.
        foreach ( array_keys( Sosharu_Settings::platforms() ) as $key ) {
            $field = 'sosharu_override_' . $key;
            if ( isset( $_POST[ $field ] ) ) {
                // update_post_meta() unslashes its value, so hand it a slashed one.
                update_post_meta( $post_id, '_sosharu_override_' . $key, wp_slash( sanitize_textarea_field( wp_unslash( $_POST[ $field ] ) ) ) );
            }
        }

        // Drafts, pending and scheduled posts are not shared yet (see on_transition()).
        if ( '1' !== $active || 'publish' !== $post->post_status ) return;

        Sosharu_Post::queue( $post );
    }

    /** A scheduled post goes live: queue it if sharing was ticked. */
    public static function on_transition( $new_status, $old_status, $post ) {
        if ( 'publish' !== $new_status || 'future' !== $old_status ) return;
        if ( ! in_array( $post->post_type, Sosharu_Settings::post_types(), true ) ) return;
        if ( '1' !== get_post_meta( $post->ID, '_sosharu_share_active', true ) ) return;
        Sosharu_Post::queue( $post );
    }
}
