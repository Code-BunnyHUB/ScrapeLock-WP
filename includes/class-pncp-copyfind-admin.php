<?php
/**
 * 3.14.0: the "Find copies" page (Tools → Find copies): the fingerprints with their search links, the findings,
 * "Check a copy" (the invisible trace and the fingerprints in a pasted text or page), the DMCA notice and its
 * settings. Administrators only (manage_options); every change goes through admin-post.php with a nonce.
 *
 * @package ScrapeLock
 */

defined( 'ABSPATH' ) || exit;

/**
 * The admin page of PNCP_Copyfind.
 */
final class PNCP_Copyfind_Admin {

	/**
	 * Page slug.
	 */
	const PAGE = 'scrapelock-copies';

	/**
	 * Nonce action of the changes (admin-post) and of the forms read on the page itself.
	 */
	const ACTION = 'pncp_copyfind';
	const CHECK  = 'pncp_copyfind_check';
	const LOOKUP = 'pncp_copyfind_rdap';

	/**
	 * Posts per page of the list.
	 */
	const PER_PAGE = 20;

	/**
	 * Registers the hooks (wp-admin only).
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Tools → Find copies.
	 */
	public static function menu() {
		add_management_page(
			__( 'Find copies of my posts', 'scrapelock' ),
			__( 'Find copies', 'scrapelock' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * The page's address.
	 *
	 * @param array<string, string|int> $args Query arguments.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * A line with a link to the page (the Log tab, under "Find whose copy this is").
	 */
	public static function link() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<p class="description"><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Find where your posts were copied, and prepare DMCA notices', 'scrapelock' ) . '</a></p>';
	}

	/* ---------- Changes (admin-post) ---------- */

	/**
	 * admin-post.php?action=pncp_copyfind: settings, findings, CSV, "Search now".
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'scrapelock' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$do     = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$id     = isset( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0;
		$notice = '';
		switch ( $do ) {
			case 'settings':
				if ( PNCP_Lockdown::is_locked() ) {
					$notice = 'locked'; // 3.14.0 review fix: Lockdown keeps the settings and the API key.
					break;
				}
				$raw = isset( $_POST['pncp_cf'] ) && is_array( $_POST['pncp_cf'] ) ? map_deep( wp_unslash( $_POST['pncp_cf'] ), 'sanitize_textarea_field' ) : array();
				PNCP_Copyfind::save_settings( PNCP_Copyfind::sanitize( $raw ) );
				if ( ! empty( $_POST['pncp_cf_key_remove'] ) ) {
					PNCP_Copyfind::set_api_key( '' );
				} elseif ( isset( $_POST['pncp_cf_key'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_POST['pncp_cf_key'] ) ) ) ) {
					PNCP_Copyfind::set_api_key( sanitize_text_field( wp_unslash( $_POST['pncp_cf_key'] ) ) );
				}
				PNCP_Copyfind::sync_cron();
				$notice = 'saved';
				break;
			case 'add':
				$url      = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
				$original = isset( $_POST['original'] ) ? esc_url_raw( wp_unslash( $_POST['original'] ) ) : '';
				$post_id  = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
				$phrase   = isset( $_POST['phrase'] ) ? sanitize_text_field( wp_unslash( $_POST['phrase'] ) ) : '';
				if ( ! $post_id && '' !== $original ) {
					$post_id = url_to_postid( $original );
				}
				$notice = PNCP_Copyfind::add_finding( $url, $post_id, $phrase, '', isset( $_POST['source'] ) && 'check' === $_POST['source'] ? 'check' : 'manual' ) ? 'added' : 'not_added';
				break;
			case 'status':
				$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
				$notice = PNCP_Copyfind::set_status( $id, $status ) ? 'status' : '';
				break;
			case 'delete':
				$notice = PNCP_Copyfind::delete_finding( $id ) ? 'deleted' : '';
				break;
			case 'scan':
				$result = PNCP_Copyfind::scan();
				set_transient( 'pncp_cf_scan_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
				$notice = 'scan';
				break;
			case 'csv':
				self::csv();
				exit;
		}
		$back = isset( $_REQUEST['back'] ) && 'notice' === $_REQUEST['back'] && $id ? array(
			'view' => 'notice',
			'id'   => $id,
		) : array();
		wp_safe_redirect( self::url( array_merge( $back, '' !== $notice ? array( 'done' => $notice ) : array() ) ) );
		exit;
	}

	/**
	 * Streams the findings as CSV.
	 */
	private static function csv() {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="scrapelock-copies-' . gmdate( 'Y-m-d' ) . '.csv"' );
			header( 'X-Content-Type-Options: nosniff' );
		}
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming to the response.
		if ( ! $out ) {
			return;
		}
		foreach ( PNCP_Copyfind::csv_lines() as $line ) {
			fputcsv( $out, $line, ',', '"', '\\' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming to the response.
	}

	/**
	 * A link that runs an admin-post change.
	 *
	 * @param array<string, string|int> $args Arguments (do, id, …).
	 * @return string
	 */
	private static function action_url( $args ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => self::ACTION ), $args ), admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/* ---------- The page ---------- */

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		PNCP_Copyfind::mark_used();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Views and messages only; the changes check their nonce.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$done = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap pncp-copyfind">';
		echo '<h1>' . esc_html__( 'Find copies of my posts', 'scrapelock' ) . '</h1>';
		self::messages( $done );
		if ( 'notice' === $view && PNCP_Copyfind::finding( $id ) ) {
			self::render_notice( (array) PNCP_Copyfind::finding( $id ) );
		} else {
			self::render_main();
		}
		echo '</div>';
	}

	/**
	 * The message after a change.
	 *
	 * @param string $done What was done.
	 */
	private static function messages( $done ) {
		$texts = array(
			'saved'     => __( 'Settings saved.', 'scrapelock' ),
			'added'     => __( 'Added to the copies found.', 'scrapelock' ),
			'not_added' => __( 'Not added: not a web address, or an address of this site or of the allow list.', 'scrapelock' ),
			'status'    => __( 'Status changed.', 'scrapelock' ),
			'deleted'   => __( 'Deleted.', 'scrapelock' ),
			'locked'    => __( 'The site is locked: the settings cannot be changed until it is unlocked.', 'scrapelock' ), // 3.14.0 review fix.
		);
		if ( isset( $texts[ $done ] ) ) {
			echo '<div class="notice notice-' . ( in_array( $done, array( 'not_added', 'locked' ), true ) ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( $texts[ $done ] ) . '</p></div>';
		}
		if ( 'scan' === $done ) {
			$result = get_transient( 'pncp_cf_scan_' . get_current_user_id() );
			if ( is_array( $result ) ) {
				delete_transient( 'pncp_cf_scan_' . get_current_user_id() );
				$text = sprintf(
					/* translators: 1: queries made, 2: new or seen-again pages */
					__( 'Search done: %1$d queries, %2$d pages found.', 'scrapelock' ),
					(int) $result['queries'],
					(int) $result['found']
				);
				echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( trim( $text . ' ' . (string) $result['message'] ) ) . '</p></div>';
			}
		}
	}

	/**
	 * The main view.
	 */
	private static function render_main() {
		$s = PNCP_Copyfind::settings();
		?>
		<p><?php esc_html_e( 'Each published post gets a fingerprint: a few distinctive sentences of its own text (never quotes, code or boilerplate), updated when the post is saved. Click a search engine next to a phrase: the exact-phrase search opens in your browser, without this site. A page that shows up with your sentence is likely a copy: add it below, then prepare a DMCA notice.', 'scrapelock' ); ?></p>
		<?php
		self::render_posts( $s );
		self::render_findings();
		self::render_check();
		self::render_settings( $s );
	}

	/**
	 * The posts with their phrases and search links.
	 *
	 * @param array<string, mixed> $s Settings.
	 */
	private static function render_posts( $s ) {
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination.
		echo '<h2>' . esc_html__( 'Check for copies', 'scrapelock' ) . '</h2>';
		if ( ! $s['post_types'] ) {
			echo '<p>' . esc_html__( 'No post type is chosen in the settings below.', 'scrapelock' ) . '</p>';
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => (array) $s['post_types'],
				'post_status'    => 'publish',
				'has_password'   => false, // 3.14.3: no search links with the text of a protected post.
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $paged,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		if ( ! $query->posts ) {
			echo '<p>' . esc_html__( 'No published posts.', 'scrapelock' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead><tr><th style="width:25%"><?php esc_html_e( 'Post', 'scrapelock' ); ?></th><th><?php esc_html_e( 'Distinctive phrases and searches', 'scrapelock' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $query->posts as $post ) : ?>
				<?php
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				$phrases = PNCP_Copyfind::phrases( $post->ID );
				?>
				<tr>
					<td><a href="<?php echo esc_url( (string) get_permalink( $post ) ); ?>"><?php echo esc_html( wp_strip_all_tags( get_the_title( $post ) ) ); ?></a></td>
					<td>
						<?php if ( ! $phrases ) : ?>
							<span class="description"><?php esc_html_e( 'No sentence long and distinctive enough.', 'scrapelock' ); ?></span>
						<?php endif; ?>
						<?php foreach ( $phrases as $phrase ) : ?>
							<p>“<?php echo esc_html( $phrase ); ?>”<br>
							<?php foreach ( PNCP_Copyfind::search_links( $phrase ) as $engine => $link ) : ?>
								<a class="button button-small" target="_blank" rel="noopener noreferrer" data-engine="<?php echo esc_attr( $engine ); ?>" href="<?php echo esc_url( $link['url'] ); ?>"><?php echo esc_html( $link['label'] ); ?></a>
							<?php endforeach; ?>
							</p>
						<?php endforeach; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) $query->max_num_pages;
		if ( $pages > 1 ) {
			echo '<p class="pncp-copyfind-pages">';
			for ( $i = 1; $i <= $pages && $i <= 50; $i++ ) {
				if ( $i === $paged ) {
					echo '<strong>' . esc_html( (string) $i ) . '</strong> ';
				} else {
					echo '<a href="' . esc_url( self::url( array( 'paged' => $i ) ) ) . '">' . esc_html( (string) $i ) . '</a> ';
				}
			}
			echo '</p>';
		}
	}

	/**
	 * The findings with their status, the manual add form and the CSV export.
	 */
	private static function render_findings() {
		$statuses = PNCP_Copyfind::statuses();
		$filter   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A filter of the view.
		$filter   = isset( $statuses[ $filter ] ) ? $filter : '';
		$rows     = PNCP_Copyfind::findings( $filter );
		$format   = get_option( 'date_format' );
		echo '<h2 id="pncp-copies">' . esc_html__( 'Copies found', 'scrapelock' ) . '</h2>';
		echo '<p>';
		echo '<a href="' . esc_url( self::url() . '#pncp-copies' ) . '">' . esc_html__( 'All', 'scrapelock' ) . '</a>';
		foreach ( $statuses as $key => $label ) {
			echo ' | <a href="' . esc_url( self::url( array( 'status' => $key ) ) . '#pncp-copies' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo ' | <a href="' . esc_url( self::action_url( array( 'do' => 'csv' ) ) ) . '">' . esc_html__( 'Export CSV', 'scrapelock' ) . '</a>';
		echo '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None yet.', 'scrapelock' ) . '</p>';
		} else {
			?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Copy', 'scrapelock' ); ?></th><th><?php esc_html_e( 'Original', 'scrapelock' ); ?></th><th><?php esc_html_e( 'First seen', 'scrapelock' ); ?></th><th><?php esc_html_e( 'Status', 'scrapelock' ); ?></th><th><?php esc_html_e( 'Actions', 'scrapelock' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( (string) $row['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( '' !== (string) $row['title'] ? (string) $row['title'] : (string) $row['host'] ); ?></a><br><code><?php echo esc_html( (string) $row['url'] ); ?></code>
						<?php if ( '' !== (string) $row['phrase'] ) : ?>
							<br><span class="description">“<?php echo esc_html( (string) $row['phrase'] ); ?>”</span>
						<?php endif; ?>
						</td>
						<td><?php echo $row['post_id'] ? '<a href="' . esc_url( (string) get_permalink( (int) $row['post_id'] ) ) . '">' . esc_html( wp_strip_all_tags( get_the_title( (int) $row['post_id'] ) ) ) . '</a>' : '–'; ?></td>
						<td><?php echo esc_html( wp_date( $format, (int) $row['first_seen'] ) ); ?></td>
						<td><?php echo esc_html( isset( $statuses[ $row['status'] ] ) ? $statuses[ $row['status'] ] : (string) $row['status'] ); ?></td>
						<td>
							<a class="button button-small button-primary" href="
							<?php
							echo esc_url(
								self::url(
									array(
										'view' => 'notice',
										'id'   => (int) $row['id'],
									)
								)
							);
							?>
																				"><?php esc_html_e( 'DMCA notice', 'scrapelock' ); ?></a>
							<?php foreach ( $statuses as $key => $label ) : ?>
								<?php if ( $key !== $row['status'] ) : ?>
									<a class="button button-small" href="
									<?php
									echo esc_url(
										self::action_url(
											array(
												'do'     => 'status',
												'id'     => (int) $row['id'],
												'status' => $key,
											)
										)
									);
									?>
																			"><?php echo esc_html( $label ); ?></a>
								<?php endif; ?>
							<?php endforeach; ?>
							<a class="button button-small button-link-delete" href="
							<?php
							echo esc_url(
								self::action_url(
									array(
										'do' => 'delete',
										'id' => (int) $row['id'],
									)
								)
							);
							?>
																					"><?php esc_html_e( 'Delete', 'scrapelock' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		}
		?>
		<h3><?php esc_html_e( 'Add a copy you found', 'scrapelock' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="do" value="add">
			<p><label for="pncp-cf-url"><?php esc_html_e( 'Address of the copy', 'scrapelock' ); ?></label><br>
			<input type="url" id="pncp-cf-url" name="url" class="regular-text" required placeholder="https://"></p>
			<p><label for="pncp-cf-original"><?php esc_html_e( 'Address of your original (optional)', 'scrapelock' ); ?></label><br>
			<input type="url" id="pncp-cf-original" name="original" class="regular-text" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>"></p>
			<p><button type="submit" class="button"><?php esc_html_e( 'Add', 'scrapelock' ); ?></button></p>
		</form>
		<?php
	}

	/**
	 * "Check a copy": a pasted text or the address of a page (fetched on this click only) is searched for the
	 * invisible trace of an account (PNCP_Trace) and for the fingerprints of the posts. Nothing is stored.
	 */
	private static function render_check() {
		$posted = isset( $_POST['_pncp_cf_check'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_pncp_cf_check'] ) ), self::CHECK );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only searched for the invisible characters and the phrases (sanitizing would remove the characters); never stored or printed.
		$text  = $posted && isset( $_POST['pncp_cf_text'] ) ? (string) wp_unslash( $_POST['pncp_cf_text'] ) : '';
		$url   = $posted && isset( $_POST['pncp_cf_check_url'] ) ? esc_url_raw( wp_unslash( $_POST['pncp_cf_check_url'] ), array( 'http', 'https' ) ) : '';
		$error = '';
		if ( $posted && '' !== $url ) {
			$page = PNCP_Copyfind::fetch( $url );
			if ( is_wp_error( $page ) ) {
				$error = $page->get_error_message();
			} else {
				$text .= "\n" . $page;
			}
		}
		$result = $posted && '' !== trim( $text ) ? PNCP_Copyfind::check_text( $text ) : null;
		?>
		<h2 id="pncp-check"><?php esc_html_e( 'Check a copy', 'scrapelock' ); ?></h2>
		<p><?php esc_html_e( 'Paste text copied from another site, or give the address of the page (it is fetched once, on this click). ScrapeLock looks for the invisible trace of the signed-in account that copied it (when “Hide an invisible trace of the account in the text” was on) and for the fingerprints of your posts.', 'scrapelock' ); ?></p>
		<form method="post" action="<?php echo esc_url( self::url() . '#pncp-check' ); ?>">
			<?php wp_nonce_field( self::CHECK, '_pncp_cf_check' ); ?>
			<p><label for="pncp-cf-check-url"><?php esc_html_e( 'Address of the page', 'scrapelock' ); ?></label><br>
			<input type="url" id="pncp-cf-check-url" name="pncp_cf_check_url" class="regular-text" value="<?php echo esc_attr( $url ); ?>" placeholder="https://"></p>
			<p><label for="pncp-cf-text"><?php esc_html_e( 'or the copied text', 'scrapelock' ); ?></label><br>
			<textarea id="pncp-cf-text" name="pncp_cf_text" rows="4" class="large-text"></textarea></p>
			<p><button type="submit" class="button"><?php esc_html_e( 'Check', 'scrapelock' ); ?></button></p>
		</form>
		<?php
		if ( '' !== $error ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $error ) . '</p></div>';
		}
		if ( null === $result ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Invisible trace', 'scrapelock' ) . '</h3>';
		if ( ! $result['traces'] ) {
			echo '<p>' . esc_html__( 'No trace: copied by a visitor who was not signed in, before the trace was on, retyped, or the invisible characters were removed on the way.', 'scrapelock' ) . '</p>';
		} else {
			echo '<ul>';
			foreach ( $result['traces'] as $row ) {
				$user = $row['valid'] ? get_userdata( (int) $row['user_id'] ) : false;
				if ( ! $row['valid'] ) {
					$who = __( 'Not a trace of this site (or the keys in wp-config.php changed since)', 'scrapelock' );
				} elseif ( $user ) {
					$who = $user->user_login . ' (#' . (int) $user->ID . ')';
				} else {
					/* translators: %d: user ID */
					$who = sprintf( __( 'Account #%d (deleted since)', 'scrapelock' ), (int) $row['user_id'] );
				}
				/* translators: 1: account, 2: day, 3: times found */
				echo '<li>' . esc_html( sprintf( __( '%1$s, %2$s (found %3$d times)', 'scrapelock' ), $who, $row['valid'] ? (string) $row['date'] : '–', (int) $row['count'] ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<h3>' . esc_html__( 'Your posts in it', 'scrapelock' ) . '</h3>';
		if ( ! $result['posts'] ) {
			echo '<p>' . esc_html__( 'No fingerprint of your posts was found in it.', 'scrapelock' ) . '</p>';
			return;
		}
		echo '<ul>';
		foreach ( $result['posts'] as $post_id => $phrase ) {
			echo '<li><a href="' . esc_url( (string) get_permalink( (int) $post_id ) ) . '">' . esc_html( wp_strip_all_tags( get_the_title( (int) $post_id ) ) ) . '</a> – “' . esc_html( $phrase ) . '”';
			if ( '' !== $url ) {
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
					<?php wp_nonce_field( self::ACTION ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<input type="hidden" name="do" value="add">
					<input type="hidden" name="source" value="check">
					<input type="hidden" name="url" value="<?php echo esc_attr( $url ); ?>">
					<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) (int) $post_id ); ?>">
					<input type="hidden" name="phrase" value="<?php echo esc_attr( $phrase ); ?>">
					<button type="submit" class="button button-small"><?php esc_html_e( 'Add to the copies found', 'scrapelock' ); ?></button>
				</form>
				<?php
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * The settings.
	 *
	 * @param array<string, mixed> $s Settings.
	 */
	private static function render_settings( $s ) {
		$state = PNCP_Copyfind::state();
		$key   = PNCP_Copyfind::masked_key();
		?>
		<h2 id="pncp-cf-settings"><?php esc_html_e( 'Settings', 'scrapelock' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="do" value="settings">
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Post types', 'scrapelock' ); ?></th><td>
					<?php foreach ( PNCP_Copyfind::available_post_types() as $name => $label ) : ?>
						<label><input type="checkbox" name="pncp_cf[post_types][]" value="<?php echo esc_attr( $name ); ?>"<?php checked( in_array( $name, (array) $s['post_types'], true ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
					<?php endforeach; ?>
				</td></tr>
				<tr><th scope="row"><label for="pncp-cf-allow"><?php esc_html_e( 'Allowed copies', 'scrapelock' ); ?></label></th><td>
					<textarea id="pncp-cf-allow" name="pncp_cf[allow]" rows="3" class="large-text code"><?php echo esc_textarea( (string) $s['allow'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Domains that may republish your posts (syndication partners, your other sites), one per line; their subdomains too. Your own site is always left out.', 'scrapelock' ); ?></p>
				</td></tr>
				<tr><th scope="row"><?php esc_html_e( 'For the DMCA notice', 'scrapelock' ); ?></th><td>
					<p><label for="pncp-cf-name"><?php esc_html_e( 'Your full name (or the company)', 'scrapelock' ); ?></label><br><input type="text" id="pncp-cf-name" name="pncp_cf[owner_name]" class="regular-text" value="<?php echo esc_attr( (string) $s['owner_name'] ); ?>"></p>
					<p><label for="pncp-cf-email"><?php esc_html_e( 'Email', 'scrapelock' ); ?></label><br><input type="email" id="pncp-cf-email" name="pncp_cf[owner_email]" class="regular-text" value="<?php echo esc_attr( (string) $s['owner_email'] ); ?>"></p>
					<p><label for="pncp-cf-address"><?php esc_html_e( 'Postal address', 'scrapelock' ); ?></label><br><textarea id="pncp-cf-address" name="pncp_cf[owner_address]" rows="3" class="regular-text"><?php echo esc_textarea( (string) $s['owner_address'] ); ?></textarea></p>
					<p><label for="pncp-cf-phone"><?php esc_html_e( 'Phone', 'scrapelock' ); ?></label><br><input type="text" id="pncp-cf-phone" name="pncp_cf[owner_phone]" class="regular-text" value="<?php echo esc_attr( (string) $s['owner_phone'] ); ?>"></p>
					<p class="description"><?php esc_html_e( 'Only used in the text of the notices you prepare here; never sent anywhere by ScrapeLock.', 'scrapelock' ); ?></p>
				</td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Automatic weekly search', 'scrapelock' ); ?></th><td>
					<?php if ( PNCP_Copyfind::api_ended() ) : // 3.14.4: the stored choices stay as they are; only the key can be removed. ?>
						<p><?php echo esc_html( PNCP_Copyfind::ended_text() ); ?></p>
						<?php if ( ! empty( $s['auto'] ) ) : ?>
							<input type="hidden" name="pncp_cf[auto]" value="1">
						<?php endif; ?>
						<input type="hidden" name="pncp_cf[cx]" value="<?php echo esc_attr( (string) $s['cx'] ); ?>">
						<input type="hidden" name="pncp_cf[per_run]" value="<?php echo esc_attr( (string) (int) $s['per_run'] ); ?>">
						<?php if ( '' !== $key ) : ?>
							<p><label><input type="checkbox" name="pncp_cf_key_remove" value="1"> <?php esc_html_e( 'Remove the key', 'scrapelock' ); ?></label></p>
						<?php endif; ?>
					<?php else : ?>
					<label><input type="checkbox" name="pncp_cf[auto]" value="1"<?php checked( ! empty( $s['auto'] ) ); ?>> <?php esc_html_e( 'Search the fingerprints once a week with my own Google Programmable Search key', 'scrapelock' ); ?></label>
					<p class="description"><?php esc_html_e( 'Off by default. The phrases of your posts are sent to Google (googleapis.com) with your key; the pages found are listed above. Google has closed its Custom Search JSON API to new customers and announced its end on 1 January 2027; Bing’s search API ended in August 2025. With no working key, use the search links above.', 'scrapelock' ); ?></p>
					<p><label for="pncp-cf-key"><?php esc_html_e( 'API key', 'scrapelock' ); ?></label><br>
					<input type="password" id="pncp-cf-key" name="pncp_cf_key" class="regular-text" autocomplete="off" value="" placeholder="<?php echo esc_attr( '' !== $key ? $key : '' ); ?>">
						<?php if ( '' !== $key ) : ?>
						<label><input type="checkbox" name="pncp_cf_key_remove" value="1"> <?php esc_html_e( 'Remove the key', 'scrapelock' ); ?></label>
					<?php endif; ?>
					</p>
					<p><label for="pncp-cf-cx"><?php esc_html_e( 'Search engine ID (cx)', 'scrapelock' ); ?></label><br><input type="text" id="pncp-cf-cx" name="pncp_cf[cx]" class="regular-text" value="<?php echo esc_attr( (string) $s['cx'] ); ?>"></p>
					<p><label for="pncp-cf-per-run"><?php esc_html_e( 'Queries per week', 'scrapelock' ); ?></label><br><input type="number" id="pncp-cf-per-run" name="pncp_cf[per_run]" min="1" max="<?php echo esc_attr( (string) PNCP_Copyfind::MAX_PER_RUN ); ?>" value="<?php echo esc_attr( (string) (int) $s['per_run'] ); ?>" class="small-text"></p>
					<?php endif; ?>
					<?php if ( (int) $state['last_run'] ) : ?>
						<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: date and time, 2: message */
								__( 'Last search: %1$s. %2$s', 'scrapelock' ),
								wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['last_run'] ),
								(string) $state['last_msg']
							)
						);
						?>
						</p>
					<?php endif; ?>
				</td></tr>
			</table>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'scrapelock' ); ?></button>
			<?php if ( PNCP_Copyfind::auto_ready( $s ) ) : ?>
				<a class="button" href="<?php echo esc_url( self::action_url( array( 'do' => 'scan' ) ) ); ?>"><?php esc_html_e( 'Search now', 'scrapelock' ); ?></a>
			<?php endif; ?>
			</p>
		</form>
		<?php
	}

	/**
	 * The DMCA notice of a finding, and where to send it.
	 *
	 * @param array<string, mixed> $row Finding.
	 */
	private static function render_notice( $row ) {
		$s      = PNCP_Copyfind::settings();
		$lookup = null;
		if ( isset( $_POST['_pncp_cf_rdap'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_pncp_cf_rdap'] ) ), self::LOOKUP ) ) {
			$lookup = PNCP_Copyfind::rdap_lookup( (string) $row['url'] );
		}
		$id = (int) $row['id'];
		?>
		<p><a href="<?php echo esc_url( self::url() . '#pncp-copies' ); ?>">&larr; <?php esc_html_e( 'Back to the copies found', 'scrapelock' ); ?></a></p>
		<h2><?php esc_html_e( 'DMCA notice', 'scrapelock' ); ?></h2>
		<p><?php esc_html_e( 'Read it, change what is needed, copy it and send it yourself (by email or the host’s form). ScrapeLock sends nothing. This is not legal advice.', 'scrapelock' ); ?></p>
		<?php if ( '' === (string) $s['owner_name'] || '' === (string) $s['owner_address'] ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Your name and postal address are missing: add them under Settings on the main view, a notice needs them.', 'scrapelock' ); ?></p></div>
		<?php endif; ?>
		<p><label class="screen-reader-text" for="pncp-cf-notice"><?php esc_html_e( 'Notice', 'scrapelock' ); ?></label>
		<textarea id="pncp-cf-notice" rows="26" class="large-text code" readonly onclick="this.select()"><?php echo esc_textarea( PNCP_Copyfind::notice( $row, $s ) ); ?></textarea></p>
		<p>
			<a class="button" href="
			<?php
			echo esc_url(
				self::action_url(
					array(
						'do'     => 'status',
						'id'     => $id,
						'status' => 'sent',
						'back'   => 'notice',
					)
				)
			);
			?>
									"><?php esc_html_e( 'Mark the notice as sent', 'scrapelock' ); ?></a>
			<a class="button" href="
			<?php
			echo esc_url(
				self::action_url(
					array(
						'do'     => 'status',
						'id'     => $id,
						'status' => 'removed',
						'back'   => 'notice',
					)
				)
			);
			?>
									"><?php esc_html_e( 'Mark as removed', 'scrapelock' ); ?></a>
		</p>
		<h3><?php esc_html_e( 'Where to send it', 'scrapelock' ); ?></h3>
		<ul class="ul-disc">
			<li><?php esc_html_e( 'The hosting company of the site (its abuse address) and the registrar of the domain: look them up below.', 'scrapelock' ); ?></li>
			<li><?php esc_html_e( 'The site itself: its contact page or the copyright agent it names.', 'scrapelock' ); ?></li>
			<li><a href="<?php echo esc_url( PNCP_Copyfind::GOOGLE_DMCA_FORM ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google’s form to remove the copy from its search results', 'scrapelock' ); ?></a></li>
		</ul>
		<form method="post" action="
		<?php
		echo esc_url(
			self::url(
				array(
					'view' => 'notice',
					'id'   => $id,
				)
			)
		);
		?>
									">
			<?php wp_nonce_field( self::LOOKUP, '_pncp_cf_rdap' ); ?>
			<p><button type="submit" class="button"><?php esc_html_e( 'Look up the abuse contacts', 'scrapelock' ); ?></button>
			<span class="description"><?php esc_html_e( 'Asks rdap.org (and the registry it points to) about the domain and the address of the copy, on this click only.', 'scrapelock' ); ?></span></p>
		</form>
		<?php
		if ( null === $lookup ) {
			return;
		}
		$rows = array(
			__( 'Domain', 'scrapelock' )            => (string) $lookup['domain'],
			__( 'Registrar', 'scrapelock' )         => (string) $lookup['registrar'],
			__( 'Abuse contact of the registrar', 'scrapelock' ) => implode( ', ', (array) $lookup['domain_abuse'] ),
			__( 'Server address', 'scrapelock' )    => (string) $lookup['ip'],
			__( 'Network (hosting)', 'scrapelock' ) => (string) $lookup['network'],
			__( 'Abuse contact of the hosting', 'scrapelock' ) => implode( ', ', (array) $lookup['host_abuse'] ),
		);
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( '' !== $value ? $value : '–' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		foreach ( (array) $lookup['errors'] as $error ) {
			echo '<p class="description">' . esc_html( (string) $error ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'A site behind a CDN (Cloudflare and the like) shows the CDN as its hosting: the CDN forwards abuse reports to the real host.', 'scrapelock' ) . '</p>';
	}
}
