<?php
/**
 * 3.18.0: "No copy protection on this page" in the block editor and the classic editor.
 *
 * The switch is the page's ID in the "Exceptions" setting (excluded_ids): one list, seen the same in both places.
 * Only for users who may change ScrapeLock's settings. Bots stay blocked on the page.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

final class PNCP_Editor {

	/** The field of the REST API and of the classic form. */
	const FIELD = 'pncp_copy_off';

	const NONCE = 'pncp_copy_off_nonce';

	/**
	 * The hooks of wp-admin (the REST field: scrapelock.php, without loading the class on other requests).
	 */
	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'assets' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ), 10, 1 );
		add_action( 'save_post', array( __CLASS__, 'save_classic' ), 10, 2 );
	}

	/**
	 * May the current user use the switch? The same users as the settings.
	 *
	 * @return bool
	 */
	public static function allowed() {
		return PNCP_Lockdown::can( 'manage_options' );
	}

	/**
	 * The post types with a page of their own.
	 *
	 * @return string[]
	 */
	public static function types() {
		return array_values( array_diff( array_filter( get_post_types( array( 'public' => true ) ), 'is_post_type_viewable' ), array( 'attachment' ) ) );
	}

	/**
	 * Is copy protection off on this page?
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	public static function is_off( $id ) {
		return $id > 0 && in_array( (int) $id, PNCP_Options::excluded_ids( PNCP_Options::stored() ), true );
	}

	/**
	 * Stores the switch.
	 *
	 * @param int  $id  Post ID.
	 * @param bool $off Without copy protection.
	 * @return bool Whether it is now stored as asked (false while Lockdown keeps the settings).
	 */
	public static function set( $id, $off ) {
		$id = (int) $id;
		if ( $id < 1 ) {
			return false;
		}
		if ( self::is_off( $id ) === (bool) $off ) {
			return true;
		}
		wp_cache_delete( PNCP_OPTION, 'options' ); // Another tab may have saved the settings since this request began.
		wp_cache_delete( 'alloptions', 'options' );
		PNCP_Options::flush();
		$stored                 = PNCP_Options::stored();
		$ids                    = array_diff( PNCP_Options::excluded_ids( $stored ), array( $id ) );
		$ids                    = $off ? array_merge( $ids, array( $id ) ) : $ids;
		$stored['excluded_ids'] = implode( ', ', $ids );
		update_option( PNCP_OPTION, $stored );
		PNCP_Options::flush();
		return self::is_off( $id ) === (bool) $off;
	}

	/**
	 * The field of the block editor, only in the "edit" context and only for users who may change it.
	 */
	public static function register_field() {
		if ( ! self::allowed() ) {
			return;
		}
		foreach ( self::types() as $type ) {
			register_rest_field(
				$type,
				self::FIELD,
				array(
					'get_callback'    => static function ( $post ) {
						return self::is_off( isset( $post['id'] ) ? (int) $post['id'] : 0 );
					},
					'update_callback' => static function ( $value, $post ) {
						if ( ! self::allowed() || ! PNCP_Lockdown::can( 'edit_post', $post->ID ) ) {
							return new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'scrapelock' ), array( 'status' => rest_authorization_required_code() ) );
						}
						return self::set( $post->ID, (bool) $value ) ? true : new WP_Error( 'pncp_copy_off', self::refused(), array( 'status' => 409 ) );
					},
					'schema'          => array(
						'type'        => 'boolean',
						'description' => 'ScrapeLock: no copy protection on this page.',
						'context'     => array( 'edit' ),
					),
				)
			);
		}
	}

	/**
	 * Why the switch was not stored.
	 *
	 * @return string
	 */
	private static function refused() {
		return PNCP_Lockdown::is_locked()
			? __( 'ScrapeLock\'s settings are locked by Lockdown. Unlock first, then change this.', 'scrapelock' )
			: __( 'The copy protection of this page could not be saved.', 'scrapelock' );
	}

	/**
	 * What the switch does, in one place for both editors.
	 *
	 * @return array<string, string>
	 */
	private static function texts() {
		return array(
			'title' => 'ScrapeLock',
			'label' => __( 'No copy protection on this page', 'scrapelock' ),
			'help'  => PNCP_Lockdown::is_locked() ? self::refused() : __( 'Visitors can select, copy and print this page. Bots stay blocked.', 'scrapelock' ),
		);
	}

	/**
	 * The panel of the block editor (posts and pages, not the site editor or the widgets).
	 */
	public static function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, self::types(), true ) || ! self::allowed() ) {
			return;
		}
		wp_enqueue_script( 'pncp-editor', PNCP_URL . 'assets/js/editor.js', array( 'wp-components', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-plugins' ), PNCP_VERSION, true );
		wp_add_inline_script( 'pncp-editor', 'window.pncpEditor = ' . wp_json_encode( self::texts() + array( 'locked' => PNCP_Lockdown::is_locked() ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * The box of the classic editor.
	 *
	 * @param string $type Post type.
	 */
	public static function meta_box( $type ) {
		if ( in_array( $type, self::types(), true ) && self::allowed() ) {
			add_meta_box( 'pncp-copy-off', 'ScrapeLock', array( __CLASS__, 'render' ), $type, 'side', 'default', array( '__back_compat_meta_box' => true ) );
		}
	}

	/**
	 * Its content.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function render( $post ) {
		$texts = self::texts();
		wp_nonce_field( self::FIELD . $post->ID, self::NONCE, false );
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" aria-describedby="pncp-copy-off-help"%2$s%3$s> %4$s</label><p class="description" id="pncp-copy-off-help">%5$s</p>',
			esc_attr( self::FIELD ),
			checked( self::is_off( $post->ID ), true, false ),
			disabled( PNCP_Lockdown::is_locked(), true, false ),
			esc_html( $texts['label'] ),
			esc_html( $texts['help'] )
		);
	}

	/**
	 * The classic form was saved. Without the box in the form (quick edit, bulk edit, the block editor) nothing changes.
	 *
	 * @param int     $id   Post ID.
	 * @param WP_Post $post Post.
	 */
	public static function save_classic( $id, $post ) {
		if ( ! isset( $_POST[ self::NONCE ], $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $id || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || PNCP_Lockdown::is_locked() ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::FIELD . $id ) || ! in_array( $post->post_type, self::types(), true ) || ! self::allowed() || ! PNCP_Lockdown::can( 'edit_post', $id ) ) {
			return;
		}
		self::set( $id, ! empty( $_POST[ self::FIELD ] ) );
	}
}
