<?php
/**
 * Plugin Name: Simple Custom Post Order
 * Plugin URI: https://wordpress.org/plugins/simple-custom-post-order/
 * Description: Order posts, pages, custom post types, and taxonomies with a simple drag and drop interface.
 * Version: 2.9.3
 * Author: Colorlib
 * Author URI: https://colorlib.com/
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPLv3 or later
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: simple-custom-post-order
 * Domain Path: /languages
 *
 * Copyright 2013-2017 Sameer Humagain im@hsameer.com.np
 * Copyright 2017-2026 Colorlib support@colorlib.com
 *
 * SVN commit with ownership change: https://plugins.trac.wordpress.org/changeset/1590135/simple-custom-post-order
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SCPORDER_URL', plugins_url( '', __FILE__ ) );
define( 'SCPORDER_DIR', plugin_dir_path( __FILE__ ) );
define( 'SCPORDER_VERSION', '2.9.3' );

$scporder = new SCPO_Engine();

class SCPO_Engine {

	function __construct() {
		if ( 2 !== (int) get_option( 'scporder_install' ) ) {
			$this->scporder_install();
		}

		add_action( 'init', array( $this, 'load_dependencies' ) );

		add_action( 'admin_menu', array( $this, 'admin_menu' ) );

		add_action( 'admin_init', array( $this, 'refresh' ) );

		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'load_script_css' ) );

		add_action( 'wp_ajax_update-menu-order', array( $this, 'update_menu_order' ) );
		add_action( 'wp_ajax_update-menu-order-tags', array( $this, 'update_menu_order_tags' ) );
		add_action( 'wp_ajax_scpo_refresh_nonce', array( $this, 'refresh_nonce' ) );

		add_action( 'pre_get_posts', array( $this, 'scporder_pre_get_posts' ) );

		// The where/sort filters receive the post being navigated from (5th / 2nd
		// argument), which is not always the global $post.
		add_filter( 'get_previous_post_where', array( $this, 'scporder_previous_post_where' ), 10, 5 );
		add_filter( 'get_previous_post_sort', array( $this, 'scporder_previous_post_sort' ), 10, 2 );
		add_filter( 'get_next_post_where', array( $this, 'scporder_next_post_where' ), 10, 5 );
		add_filter( 'get_next_post_sort', array( $this, 'scporder_next_post_sort' ), 10, 2 );

		add_filter( 'post_row_actions', [ $this, 'add_order_snapshot' ], 10, 2 );
		add_filter( 'page_row_actions', [ $this, 'add_order_snapshot' ], 10, 2 );
		add_filter( 'tag_row_actions', [ $this, 'add_order_snapshot' ], 10, 2 );
		add_filter( 'debug_information', [ $this, 'order_debug_information' ] );

		add_filter( 'get_terms_orderby', array( $this, 'scporder_get_terms_orderby' ), 10, 3 );
		add_filter( 'terms_clauses', [ $this, 'scporder_terms_clauses' ], 100, 3 );
		// `wp_get_object_terms` passes $args as the 4th arg, `get_terms` as the 3rd,
		// so each hook gets its own thin wrapper that hands $args to the sorter.
		add_filter( 'wp_get_object_terms', array( $this, 'scporder_get_object_terms' ), 10, 4 );
		add_filter( 'get_terms', array( $this, 'scporder_get_terms' ), 10, 3 );
		// get_the_terms() serves the per-post `{$taxonomy}_relationships` cache,
		// which clean_term_cache() does not clear, so under a persistent object
		// cache it kept returning terms in their pre-drag order.
		add_filter( 'get_the_terms', array( $this, 'scporder_get_the_terms' ), 10, 1 );

		add_action( 'admin_notices', array( $this, 'scporder_notice_not_checked' ) );
		add_action( 'wp_ajax_scporder_dismiss_notices', array( $this, 'dismiss_notices' ) );

		add_filter( 'scpo_post_types_args', array( $this, 'scpo_filter_post_types' ), 10, 2 );

		// After every init-time register_post_type(), so custom types are covered.
		add_action( 'wp_loaded', array( $this, 'add_order_support' ) );

		// Seed the order of newly enabled types once the option is written, rather
		// than from inside the sanitize callback (see seed_newly_enabled()).
		add_action( 'add_option_scporder_options', array( $this, 'seed_on_add_option' ), 10, 2 );
		add_action( 'update_option_scporder_options', array( $this, 'seed_newly_enabled' ), 10, 2 );
		add_action( 'created_term', array( $this, 'normalize_new_term' ), 10, 3 );

		add_action( 'wp_ajax_scpo_reset_order', array( $this, 'scpo_ajax_reset_order' ) );

		// 2.8.0: new-item placement (#45) + optional numeric Order column (#76/#89).
		add_action( 'save_post', array( $this, 'scporder_place_new_post' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'setup_order_column' ) );
		add_action( 'wp_ajax_scpo_set_position', array( $this, 'scpo_ajax_set_position' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_settings_link' ) );
	}

	public function load_dependencies(): void {
		// include_once: the file instantiates SCPO_Review_Notice at the bottom, so a
		// second include would redeclare the class and fatal.
		include_once SCPORDER_DIR . 'class-simple-review.php';
	}

	/**
	 * Filter post types based on options.
	 *
	 * @param array       $args    Post type query args.
	 * @param array|false $options Plugin options or false if not set.
	 * @return array
	 */
	public function scpo_filter_post_types( array $args, $options ): array {
		if ( is_array( $options ) && isset( $options['show_advanced_view'] ) && '1' === $options['show_advanced_view'] ) {
			unset( $args['show_in_menu'] );
		}

		return $args;
	}

	/**
	 * No longer hooked: plugins hosted on wordpress.org have their translations
	 * loaded automatically (since WP 4.6). Kept so external callers don't fatal.
	 *
	 * @deprecated 2.8.9
	 * @return void
	 */
	public function load_scpo_textdomain(): void {
	}

	public function dismiss_notices(): void {
		if ( ! check_ajax_referer( 'scporder_dismiss_notice', 'scporder_nonce', false ) ) {
			wp_die( 'nok', '', 403 );
		}

		// The notice is site-wide, so only someone who can act on it (open the
		// settings page) may dismiss it for everybody.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'nok', '', 403 );
		}

		update_option( 'scporder_notice', '1' );

		wp_die( 'ok' );
	}

	public function scporder_notice_not_checked(): void {
		// Only shown to users who can reach the settings page it points to.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// "Nothing is enabled yet" — a site that sorts only taxonomies is set up.
		if ( ! empty( $this->get_scporder_options_objects() ) || ! empty( $this->get_scporder_options_tags() ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( null === $screen || 'settings_page_scporder-settings' === $screen->id ) {
			return;
		}

		$dismessed = get_option( 'scporder_notice', false );

		if ( $dismessed ) {
			return;
		}

		?>
		<div class="notice scpo-notice" id="scpo-notice">
			<img src="<?php echo esc_url( plugins_url( 'assets/logo.jpg', __FILE__ ) ); ?>" width="80" alt="">

			<h2><?php esc_html_e( 'Simple Custom Post Order', 'simple-custom-post-order' ); ?></h2>

			<p><?php esc_html_e( 'Thank you for installing our awesome plugin, in order to enable it you need to go to the settings page and select which custom post or taxonomy you want to order.', 'simple-custom-post-order' ); ?></p>

			<p><a href="<?php echo esc_url( admin_url( 'options-general.php?page=scporder-settings' ) ); ?>" class="button button-primary button-hero"><?php esc_html_e( 'Get started !', 'simple-custom-post-order' ); ?></a></p>
			<button type="button" class="notice-dismiss"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'simple-custom-post-order' ); ?></span></button>
		</div>

		<style>
			.scpo-notice {
				background: #e9eff3;
				border: 10px solid #fff;
				color: #608299;
				padding: 30px;
				text-align: center;
				position: relative;
			}
		</style>
		<script>
			( function () {
				var notice = document.getElementById( 'scpo-notice' );
				if ( ! notice ) {
					return;
				}
				// Vanilla and root-relative on purpose: no dependency on jQuery being
				// loaded in time, and the request stays same-origin behind proxies,
				// non-standard ports and http/https mismatches.
				notice.addEventListener( 'click', function ( evt ) {
					if ( ! evt.target.closest( '.notice-dismiss' ) ) {
						return;
					}
					evt.preventDefault();
					notice.style.display = 'none';
					if ( ! window.fetch ) {
						return;
					}
					window.fetch( <?php echo wp_json_encode( $this->get_ajax_url() ); ?>, {
						method: 'POST',
						credentials: 'same-origin',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
						body: 'action=scporder_dismiss_notices&scporder_nonce=' + encodeURIComponent( <?php echo wp_json_encode( wp_create_nonce( 'scporder_dismiss_notice' ) ); ?> )
					} ).catch( function () {} );
				} );
			} )();
		</script>
		<?php
	}

	/**
	 * Add the `term_order` column to the terms table.
	 *
	 * `scporder_install` is only recorded once the column is confirmed to exist.
	 * It used to be set unconditionally, so a host that refused the ALTER (no
	 * ALTER privilege, read-only replica) was marked installed without the
	 * column, and every term query then failed with "Unknown column
	 * t.term_order" once a taxonomy was enabled. A failed attempt is retried at
	 * most once a day instead of on every request.
	 *
	 * @return void
	 */
	public function scporder_install(): void {
		global $wpdb;

		if ( get_transient( 'scporder_install_failed' ) ) {
			return;
		}

		$previously_installed = (bool) get_option( 'scporder_install' );

		if ( ! $this->term_order_column_exists() ) {
			$wpdb->query( "ALTER TABLE $wpdb->terms ADD `term_order` INT( 4 ) NULL DEFAULT '0'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange

			if ( ! $this->term_order_column_exists() ) {
				// Also clears a flag an older version set without the column, so
				// term queries stop referencing it (term_ordering_available()).
				delete_option( 'scporder_install' );
				set_transient( 'scporder_install_failed', 1, DAY_IN_SECONDS );
				return;
			}
		} elseif ( ! $previously_installed && false === get_option( 'scporder_term_order_owner', false ) ) {
			// A fresh install found the column already there — another ordering
			// plugin (or an older install of this one that lost its options)
			// created it. Remember that so uninstall does not drop a column
			// something else may rely on. Upgraded installs created it themselves
			// and keep the pre-2.8.9 behaviour of dropping it.
			update_option( 'scporder_term_order_owner', 'foreign', false );
		}

		// 2 = column verified. Installs from before 2.8.9 carry 1, which was set
		// even when the ALTER failed; the constructor re-runs this once for them.
		update_option( 'scporder_install', 2 );
	}

	/**
	 * Whether wp_terms has the `term_order` column.
	 *
	 * @return bool
	 */
	private function term_order_column_exists(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $wpdb->terms LIKE %s", 'term_order' ) );
	}

	/**
	 * Whether term ordering can safely be applied to queries. False while the
	 * column is missing (install failed), so term queries keep working unsorted
	 * instead of failing in SQL.
	 *
	 * @return bool
	 */
	private function term_ordering_available(): bool {
		return (bool) get_option( 'scporder_install' );
	}

	public function admin_menu(): void {
		add_options_page(
			__( 'Simple Custom Post Order', 'simple-custom-post-order' ),
			__( 'SCPOrder', 'simple-custom-post-order' ),
			'manage_options',
			'scporder-settings',
			[ $this, 'admin_page' ]
		);
	}

	public function admin_page(): void {
		require SCPORDER_DIR . 'settings.php';
	}

	/**
	 * Add Settings link to plugin action links on Plugins page.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array Modified plugin action links.
	 */
	public function add_settings_link( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'options-general.php?page=scporder-settings' ) ),
			esc_html__( 'Settings', 'simple-custom-post-order' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Check if sortable scripts should be loaded on current page.
	 *
	 * @return bool
	 */
	public function _check_load_script_css(): bool {
		return null !== $this->current_sortable_screen();
	}

	/**
	 * The enabled post type or taxonomy whose list is being viewed — but only
	 * when that list is displayed in its manual order.
	 *
	 * A drag save hands the visible rows' existing order values back out in the
	 * order the rows are *displayed*. On a list sorted by anything else, a
	 * single drag therefore rewrote the whole page into that other order. That
	 * used to happen on:
	 *  - Drafts / Pending, which core sorts by last-modified date;
	 *  - an admin search, which is ordered by relevance;
	 *  - `?order=desc` without an orderby, which shows the order reversed.
	 * Those views now get neither the sorter nor the refresh() pass.
	 *
	 * Also limited to the real list screens (edit.php / edit-tags.php): a URL
	 * test used to match term.php?taxonomy=… and plugin pages registered under
	 * edit.php?post_type=…&page=…, where neither is needed.
	 *
	 * @return array{0:string,1:string}|null [ 'post', $post_type ] or [ 'term', $taxonomy ].
	 */
	private function current_sortable_screen(): ?array {
		global $pagenow;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.
		$get = static function ( string $key ): string {
			return ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) ? trim( wp_unslash( $_GET[ $key ] ) ) : '';
		};

		if ( isset( $_GET['page'] ) || isset( $_GET['orderby'] ) ) {
			return null;
		}
		// phpcs:enable

		$order = strtolower( $get( 'order' ) );
		if ( '' !== $order && 'asc' !== $order ) {
			return null;
		}

		if ( '' !== $get( 's' ) ) {
			return null;
		}

		if ( 'edit.php' === $pagenow ) {
			$type = '' !== $get( 'post_type' ) ? sanitize_key( $get( 'post_type' ) ) : 'post';
			if ( ! in_array( $type, $this->get_scporder_options_objects(), true ) ) {
				return null;
			}
			if ( in_array( $get( 'post_status' ), [ 'draft', 'pending' ], true ) ) {
				return null;
			}
			return [ 'post', $type ];
		}

		if ( 'edit-tags.php' === $pagenow ) {
			// Not sanitize_key(): taxonomy names are not lowercased on registration.
			$taxonomy = $get( 'taxonomy' );
			if ( '' === $taxonomy || ! in_array( $taxonomy, $this->get_scporder_options_tags(), true ) ) {
				return null;
			}
			return [ 'term', $taxonomy ];
		}

		return null;
	}

	/**
	 * Load sortable scripts and styles.
	 *
	 * @return void
	 */
	public function load_script_css(): void {
		if ( ! $this->_check_load_script_css() ) {
			return;
		}

		// Don't load the sorter for users who aren't allowed to reorder — avoids a
		// drag that would just fail on save (#95).
		if ( ! $this->scporder_user_can_reorder() ) {
			return;
		}

		/**
		 * Which drag-and-drop engine to load. The user's choice in
		 * Settings → SCPOrder ("Drag & Drop Engine") provides the default; the
		 * `scpo_use_sortablejs` filter overrides it, so developers can force one
		 * engine per-site / per-network regardless of the stored setting.
		 *
		 * SortableJS (default): native touch, smoother animation, no jQuery UI,
		 * visible save feedback, keyboard + screen-reader support. The classic
		 * jQuery UI path remains as an opt-out fallback.
		 *
		 * @param bool $use_sortablejs Default derived from the saved engine option.
		 */
		$options        = get_option( 'scporder_options', [] );
		$engine_default = ! ( isset( $options['engine'] ) && 'classic' === $options['engine'] );
		$use_sortablejs = (bool) apply_filters( 'scpo_use_sortablejs', $engine_default );

		// Serve minified assets; fall back to readable source under SCRIPT_DEBUG.
		$suffix = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';

		if ( $use_sortablejs ) {
			wp_enqueue_script( 'scpo-sortablejs', SCPORDER_URL . '/assets/vendor/Sortable.min.js', [], '1.15.7', true );
			wp_enqueue_script( 'scporderjs', SCPORDER_URL . "/assets/scporder-sortablejs{$suffix}.js", [ 'scpo-sortablejs' ], SCPORDER_VERSION, true );
			wp_enqueue_style( 'scpo-admin', SCPORDER_URL . "/assets/scporder{$suffix}.css", [], SCPORDER_VERSION );
		} else {
			wp_enqueue_script( 'jquery' );
			wp_enqueue_script( 'jquery-ui-sortable' );
			wp_enqueue_script( 'scporderjs', SCPORDER_URL . "/assets/scporder{$suffix}.js", [ 'jquery' ], SCPORDER_VERSION, true );
			add_action( 'admin_print_styles', [ $this, 'print_scpo_style' ] );
		}

		// One sorter per list. WooCommerce has its own for product categories and
		// attributes; a drag started on its ☰ handle ran both, ours saved the
		// pre-move order and the list snapped back on reload.
		add_action( 'admin_enqueue_scripts', [ $this, 'dequeue_competing_sorters' ], 100 );

		// Localized for both paths (the jQuery version simply ignores i18n).
		wp_localize_script( 'scporderjs', 'scporder_vars', [
			'ajax_url' => $this->get_ajax_url(),
			'nonce'    => wp_create_nonce( 'scporder_nonce_action' ),
			'showHandle' => ( ! isset( $options['show_handle'] ) || '0' !== $options['show_handle'] ) ? '1' : '',
			// Only hierarchical lists have a parent to change.
			'allowReparent' => ( $this->reparent_enabled() && $this->screen_is_hierarchical() ) ? '1' : '',
			'i18n'     => [
				'saving'       => __( 'Saving order…', 'simple-custom-post-order' ),
				'saved'        => __( 'Order saved', 'simple-custom-post-order' ),
				'error'        => __( 'Couldn’t save — please try again', 'simple-custom-post-order' ),
				/* translators: %1$s: item title. */
				'reorderLabel' => __( 'Reorder: %1$s', 'simple-custom-post-order' ),
				/* translators: 1: item title, 2: current row number, 3: total rows. */
				'grabbed'      => __( 'Grabbed %1$s. Row %2$d of %3$d. Use the arrow keys to move, Space to drop, Escape to cancel.', 'simple-custom-post-order' ),
				/* translators: 1: item title, 2: current row number, 3: total rows. */
				'moved'        => __( '%1$s. Row %2$d of %3$d.', 'simple-custom-post-order' ),
				/* translators: 1: item title, 2: final row number, 3: total rows. */
				'dropped'      => __( '%1$s dropped. Row %2$d of %3$d.', 'simple-custom-post-order' ),
				/* translators: 1: item title, 2: restored row number, 3: total rows. */
				'cancelled'    => __( 'Reorder cancelled. %1$s returned to row %2$d of %3$d.', 'simple-custom-post-order' ),
				'instructions' => __( 'Press Space or Enter to grab. Use the arrow keys, Home and End to move, Space or Enter to drop, Escape to cancel.', 'simple-custom-post-order' ),
				/* translators: %1$s: item title. */
				'atTop'        => __( '%1$s can’t move up any further.', 'simple-custom-post-order' ),
				/* translators: %1$s: item title. */
				'atBottom'     => __( '%1$s can’t move down any further.', 'simple-custom-post-order' ),
				'retry'        => __( 'Retry', 'simple-custom-post-order' ),
				'parentFailed' => __( 'Couldn’t change the parent — reload to see the saved hierarchy', 'simple-custom-post-order' ),
				'instructionsNest' => __( 'Use the Left and Right arrow keys to nest or un-nest the item.', 'simple-custom-post-order' ),
				/* translators: 1: item title, 2: title of its new parent. */
				'movedUnder'   => __( '%1$s is now a child of %2$s.', 'simple-custom-post-order' ),
				/* translators: %1$s: item title. */
				'movedTop'     => __( '%1$s is now at the top level.', 'simple-custom-post-order' ),
				/* translators: %1$s: item title. */
				'cantNest'     => __( '%1$s has no item above it to nest under.', 'simple-custom-post-order' ),
				/* translators: %1$s: item title. */
				'cantUnnest'   => __( '%1$s is already at the top level.', 'simple-custom-post-order' ),
				'dismiss'      => __( 'Dismiss', 'simple-custom-post-order' ),
				'reload'       => __( 'Reload list', 'simple-custom-post-order' ),
				'notInOrder'   => __( 'Drag and drop is turned off here: this list is not shown in its custom order, so your theme or another plugin is sorting it. Saving would replace the custom order with that order. Remove the code that sorts this admin list (for example a pre_get_posts or get_terms filter) to reorder again.', 'simple-custom-post-order' ),
			],
		] );
	}

	/**
	 * Root-relative admin-ajax URL for the reorder request.
	 *
	 * An absolute admin_url() is built from the `siteurl` option, which is not
	 * guaranteed to match the origin the admin is actually being viewed from
	 * (non-standard ports, reverse proxies / load balancers, http↔https
	 * mismatches, IP-vs-domain access, staging mirrors). When it doesn't match,
	 * the browser treats the save as cross-origin: the auth cookie is withheld
	 * and the response is blocked, so the reorder silently never persists.
	 *
	 * A root-relative path ("/wp-admin/admin-ajax.php") is always resolved by
	 * the browser against the current page's origin, so the request is
	 * guaranteed same-origin on every install layout (including subdirectory
	 * and multisite, whose admin path is preserved here). Falls back to the
	 * absolute URL only if the path can't be parsed.
	 *
	 * @return string
	 */
	private function get_ajax_url(): string {
		$url   = admin_url( 'admin-ajax.php' );
		$path  = wp_parse_url( $url, PHP_URL_PATH );
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		if ( ! is_string( $path ) || '' === $path ) {
			return $url;
		}

		return $query ? $path . '?' . $query : $path;
	}

	/**
	 * Re-normalize menu_order / term_order into a gapless 1..N sequence for
	 * enabled types, preserving the saved relative order.
	 *
	 * Only runs on the admin list screens where that order is actually
	 * read/displayed — the same screens the sorter loads on (`_check_load_script_css()`).
	 * It used to run unconditionally on every `admin_init`, so on large sites it
	 * added a COUNT-per-type plus (when the order wasn't already gapless) a full
	 * table renumber to *every* admin page — plugins.php, Dashboard, Tools,
	 * Settings — producing thousands of queries and multi-second TTFB on screens
	 * that never show the order (reported on wordpress.org). Nothing needs the
	 * numbering to be gapless to be correct: drag saves preserve the existing set
	 * of values, the numeric Order column and new-item placement compute from the
	 * live rows, and every read (`pre_get_posts`, adjacent-post nav, term sorting)
	 * uses `ORDER BY … / … <>` which sorts correctly with gaps. So the tidy-up is
	 * only needed right before the ordered list is rendered.
	 *
	 * @return void
	 */
	public function refresh(): void {

		if ( scporder_doing_ajax() ) {
			return;
		}

		// Only the type or taxonomy being listed. Every other enabled one is
		// normalised when its own list is opened, so probing them all here was
		// wasted queries on each list-screen load.
		$screen = $this->current_sortable_screen();
		if ( null === $screen ) {
			return;
		}

		if ( 'post' === $screen[0] ) {
			$this->normalize_post_type( $screen[1] );
		} elseif ( $this->term_ordering_available() ) {
			$this->normalize_taxonomy( $screen[1] );
		}
	}

	/**
	 * Renumber one post type's menu_order into a gapless 1..N sequence,
	 * preserving the saved relative order. No-op when it already is one.
	 *
	 * Rows are read in order and written back rather than renumbered with a
	 * MySQL user variable (@row_number) in one UPDATE: that "rank inside a
	 * derived table" trick has undefined evaluation order on MariaDB / MySQL 8
	 * and could scramble the saved order (PR #147 / issue #119).
	 *
	 * @param string $post_type Post type.
	 * @return void
	 */
	private function normalize_post_type( string $post_type ): void {
		global $wpdb;

		// A tree can be gapless yet not in tree order, which the COUNT/MIN/MAX
		// probe cannot see, so hierarchical types always go through the renumber —
		// it only writes rows whose number actually changes.
		if ( is_post_type_hierarchical( $post_type ) ) {
			$this->renumber_post_type( $post_type );
			return;
		}

		$statuses     = $this->order_post_statuses();
		$placeholders = $this->order_post_statuses_placeholders();

		$probe = $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a generated %s list; the statuses are bound here.
			$wpdb->prepare(
				"SELECT COUNT(*) AS cnt, COUNT(DISTINCT menu_order) AS distinct_cnt, MAX(menu_order) AS max, MIN(menu_order) AS min
				FROM $wpdb->posts
				WHERE post_type = %s AND post_status IN ($placeholders)",
				array_merge( [ $post_type ], $statuses )
			)
		);

		if ( $this->is_already_sequential( $probe ) ) {
			return;
		}

		$this->renumber_post_type( $post_type );
	}

	/**
	 * Rewrite a post type's menu_order as 1..N in its current order, ties broken
	 * by post_order_by(). Shared by refresh() and the seeding of newly enabled
	 * types — the two must agree, or a tied pair settles one way after a
	 * settings save and the other way after the list is opened.
	 *
	 * @param string $post_type Post type.
	 * @return void
	 */
	private function renumber_post_type( string $post_type ): void {
		global $wpdb;

		$statuses     = $this->order_post_statuses();
		$placeholders = $this->order_post_statuses_placeholders();
		$order_by     = $this->post_order_by( $post_type );

		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- generated %s list plus a hard-coded ORDER BY literal; values bound here.
			$wpdb->prepare(
				"SELECT ID, menu_order, post_parent FROM $wpdb->posts
				WHERE post_type = %s AND post_status IN ($placeholders)
				ORDER BY $order_by",
				array_merge( [ $post_type ], $statuses )
			),
			ARRAY_N
		);

		$ordered_ids = is_post_type_hierarchical( $post_type )
			? $this->tree_order( $rows )
			: array_column( $rows, 0 );

		$this->renumber_rows( $wpdb->posts, 'ID', 'menu_order', $ordered_ids, '', array_column( $rows, 1, 0 ) );
	}

	/**
	 * Flatten a hierarchical type into the order its admin list shows it:
	 * depth-first, each parent followed by its subtree, siblings in their
	 * existing order.
	 *
	 * Numbering a tree in one global sequence instead (the pre-2.8.9 behaviour)
	 * interleaved the children of different parents, so the rows on one page of
	 * a paginated page list did not hold a contiguous run of numbers. A drag
	 * save re-deals the page's own numbers, and therefore pushed untouched pages
	 * at the page boundary onto the next list page — on any save, even one that
	 * moved nothing. In the list table's own order every list page of the "All"
	 * view is a contiguous run (the ancestors WordPress repeats at the top of a
	 * page precede it), so a save only ever reorders the rows on screen.
	 * Sibling order, which is all the tree displays, is unchanged.
	 *
	 * Hierarchical taxonomies use it too (WP_Terms_List_Table::_rows() renders
	 * the same order; it hides orphans, so their place does not matter there).
	 *
	 * @param array $rows Rows of [ id, order, parent ], siblings already in order.
	 * @return int[]
	 */
	private function tree_order( array $rows ): array {
		$children = [];
		foreach ( $rows as $row ) {
			$children[ (int) $row[2] ][] = (int) $row[0];
		}

		$ordered = [];
		$seen    = [];
		$walk    = function ( array $roots ) use ( &$ordered, &$seen, $children ) {
			$stack = array_reverse( $roots );
			while ( $stack ) {
				$id = array_pop( $stack );
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$ordered[]   = $id;
				foreach ( array_reverse( $children[ $id ] ?? [] ) as $child ) {
					$stack[] = $child;
				}
			}
		};

		$walk( $children[0] ?? [] );

		// Everything not reached from a top-level page — orphans whose parent is
		// not in the set (trashed, or a status that isn't ordered), and their own
		// descendants — is listed the way WP_Posts_List_Table::_display_rows_hierarchical()
		// lists it: after every top-level tree, flat, one group per parent in the
		// order the groups first appear.
		$in_tree = $seen;
		foreach ( $children as $parent => $kids ) {
			if ( 0 === $parent || isset( $in_tree[ $parent ] ) ) {
				continue;
			}
			foreach ( $kids as $id ) {
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$ordered[]   = $id;
				}
			}
		}

		// Anything unreachable (a parent loop in corrupt data) keeps its place at the end.
		foreach ( $rows as $row ) {
			if ( ! isset( $seen[ (int) $row[0] ] ) ) {
				$ordered[] = (int) $row[0];
			}
		}

		return $ordered;
	}

	/**
	 * Taxonomy counterpart of normalize_post_type().
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return int[]|WP_Error IDs written, or the failed write.
	 */
	private function normalize_taxonomy( string $taxonomy ) {
		global $wpdb;

		// As for hierarchical post types: gapless is not enough, the drag
		// conflict check needs term_order to follow the tree on screen.
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			return $this->renumber_taxonomy( $taxonomy );
		}

		$probe = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS cnt, COUNT(DISTINCT term_order) AS distinct_cnt, MAX(term_order) AS max, MIN(term_order) AS min
				FROM $wpdb->terms AS terms
				INNER JOIN $wpdb->term_taxonomy AS term_taxonomy ON ( terms.term_id = term_taxonomy.term_id )
				WHERE term_taxonomy.taxonomy = %s",
				$taxonomy
			)
		);

		if ( $this->is_already_sequential( $probe ) ) {
			return [];
		}

		return $this->renumber_taxonomy( $taxonomy );
	}

	/**
	 * Taxonomy counterpart of renumber_post_type(). Ties are broken by name, the
	 * order core lists terms in, then term_id. Hierarchical taxonomies are
	 * numbered in tree order.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return int[]|WP_Error IDs written, or the failed write.
	 */
	private function renumber_taxonomy( string $taxonomy ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT terms.term_id, terms.term_order, term_taxonomy.parent
				FROM $wpdb->terms AS terms
				INNER JOIN $wpdb->term_taxonomy AS term_taxonomy ON ( terms.term_id = term_taxonomy.term_id )
				WHERE term_taxonomy.taxonomy = %s
				ORDER BY terms.term_order ASC, terms.name ASC, terms.term_id ASC",
				$taxonomy
			),
			ARRAY_N
		);

		$ordered_ids = is_taxonomy_hierarchical( $taxonomy )
			? $this->tree_order( $rows )
			: array_column( $rows, 0 );

		return $this->renumber_rows( $wpdb->terms, 'term_id', 'term_order', $ordered_ids, $taxonomy, array_column( $rows, 1, 0 ) );
	}

	/**
	 * After a quick-add on edit-tags.php, which shows the new row under its parent
	 * without a reload, keep a sorted hierarchical taxonomy in tree order: at
	 * term_order 0 the next drag is refused. Other inserts wait for refresh();
	 * renumbering on each would make imports quadratic.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function normalize_new_term( $term_id, $tt_id, $taxonomy ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- wp_ajax_add_tag() checked its nonce before inserting.
		$action = ( isset( $_POST['action'] ) && is_string( $_POST['action'] ) ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( ! wp_doing_ajax() || 'add-tag' !== $action || ! is_string( $taxonomy ) || ! is_taxonomy_hierarchical( $taxonomy )
			|| ! $this->term_ordering_available() || ! in_array( $taxonomy, $this->get_scporder_options_tags(), true ) ) {
			return;
		}

		$result = $this->normalize_taxonomy( $taxonomy );
		// A concurrent insert renumbered first: read again rather than leave this term at 0.
		if ( is_wp_error( $result ) && 'scpo_order_conflict' === $result->get_error_code() ) {
			$this->normalize_taxonomy( $taxonomy );
		}
	}

	/**
	 * ORDER BY clause giving a post type's rows in their manual order, with ties
	 * broken the way WordPress itself showed them before the type was sorted:
	 * hierarchical types by title (core's `menu_order title` for page lists and
	 * wp_list_pages()), everything else newest first (the default list order).
	 *
	 * Ties used to be broken by ID alone. On a site whose pages share a Page
	 * Attributes order value, enabling Pages therefore reshuffled those pages
	 * from alphabetical into creation order — a visible change to an order the
	 * user never touched.
	 *
	 * @param string $post_type Post type.
	 * @return string One of two hard-coded literals.
	 */
	private function post_order_by( string $post_type ): string {
		return is_post_type_hierarchical( $post_type )
			? 'menu_order ASC, post_title ASC, ID ASC'
			: 'menu_order ASC, post_date DESC, ID DESC';
	}

	/**
	 * Whether an order column is already a gapless 1..N sequence, judged from the
	 * COUNT/DISTINCT/MAX/MIN probe its callers run before deciding to renumber.
	 *
	 * All three of `MAX === COUNT`, `MIN === 1` and `COUNT(DISTINCT) === COUNT`
	 * have to hold.
	 *
	 * History of this check, because each miss left real rows unrepaired:
	 *  - MAX alone: a set like {-1, 2, 3, 4, 5} (COUNT 5, MAX 5) read as clean.
	 *    Reachable once top placement started writing below the current minimum,
	 *    and left a negative number showing in the Order column. Fixed in 2.8.5
	 *    by also requiring MIN === 1.
	 *  - MAX + MIN: a set with a duplicate and a compensating gap, e.g.
	 *    {1, 2, 2, 4, 5}, still passes — COUNT 5, MAX 5, MIN 1. Duplicates arise
	 *    from imports, direct SQL, and (until 2.8.7) any row in a post status
	 *    this plugin's renumber query did not select. They were never repaired,
	 *    and because the drag handler reassigns the *existing* set of values
	 *    positionally, two rows sharing a number made dragging them a literal
	 *    no-op — the reorder saved successfully and changed nothing (reported by
	 *    @literayz). Fixed in 2.8.7 by requiring the values to be distinct.
	 *
	 * Ordering itself is never affected by gaps — reads sort on the raw value —
	 * but duplicates genuinely are: two rows with the same number sort
	 * unpredictably against each other.
	 *
	 * @param object|null $probe Row exposing cnt / distinct_cnt / max / min.
	 * @return bool True when there is nothing to renumber.
	 */
	private function is_already_sequential( $probe ): bool {
		if ( ! is_object( $probe ) ) {
			return true;
		}

		$count = (int) $probe->cnt;

		if ( 0 === $count ) {
			return true;
		}

		// COUNT(DISTINCT col) skips NULLs, so an all-NULL term_order column
		// (the column is `INT NULL DEFAULT 0`) reports 0 here and is renumbered.
		if ( isset( $probe->distinct_cnt ) && (int) $probe->distinct_cnt !== $count ) {
			return false;
		}

		return $count === (int) $probe->max && 1 === (int) $probe->min;
	}

	/**
	 * Post statuses whose rows take part in ordering.
	 *
	 * These are exactly the statuses WordPress shows in a list table's "All"
	 * view, so the set of rows this plugin renumbers matches the set of rows the
	 * user can actually see and drag.
	 *
	 * Until 2.8.7 the five built-in statuses were hard-coded. Any row in a
	 * custom status registered by another plugin (editorial workflows, "archived",
	 * WooCommerce-style statuses) was therefore excluded from both the
	 * COUNT/MAX/MIN probe and the renumber, yet still rendered in the list — so
	 * it kept whatever `menu_order` it had (usually 0) while its neighbours were
	 * renumbered from 1, producing permanent duplicates that no amount of
	 * dragging could resolve. `show_in_admin_all_list` resolves to the same five
	 * statuses on a stock site, so this is purely additive.
	 *
	 * @return string[]
	 */
	private function order_post_statuses(): array {
		$statuses = get_post_stati( [ 'show_in_admin_all_list' => true ] );

		if ( empty( $statuses ) ) {
			return [ 'publish', 'pending', 'draft', 'private', 'future' ];
		}

		return array_values( $statuses );
	}

	/**
	 * `%s` placeholder list for order_post_statuses(), for use inside an IN ().
	 *
	 * The statuses themselves are still bound through $wpdb->prepare() by the
	 * caller — only the placeholder string is interpolated.
	 *
	 * @return string
	 */
	private function order_post_statuses_placeholders(): string {
		return implode( ', ', array_fill( 0, count( $this->order_post_statuses() ), '%s' ) );
	}

	/**
	 * Write a gapless 1..N sequence into an order column for the given rows, in
	 * the fewest queries possible.
	 *
	 * Replaces the previous one-UPDATE-per-row loop, which issued N write queries
	 * per dirty type and — combined with refresh() running on every admin page —
	 * produced the thousands-of-queries / multi-second TTFB reported on large
	 * sites. Rows are renumbered with a single `CASE` statement, chunked so the
	 * generated SQL stays well under `max_allowed_packet` on any host. Every ID
	 * and position is bound through `$wpdb->prepare()`; only the internal table /
	 * column identifiers (all `$wpdb->*` constants, never user input) are
	 * interpolated.
	 *
	 * @param string $table        Table name ( $wpdb->posts or $wpdb->terms ).
	 * @param string $id_column    Primary-key column ( 'ID' or 'term_id' ).
	 * @param string $order_column Order column to rewrite ( 'menu_order' or 'term_order' ).
	 * @param array  $ordered_ids  Row IDs already in the desired order.
	 * @param string $taxonomy     Taxonomy the IDs belong to, when renumbering terms.
	 *                             Required for correct cache invalidation (see
	 *                             invalidate_order_cache()); ignored for posts.
	 * @param array  $current      Optional map of ID => current order value. Rows
	 *                             already holding their new value are then neither
	 *                             written nor invalidated.
	 * @return int[]|WP_Error IDs written, or a database failure.
	 */
	private function renumber_rows( string $table, string $id_column, string $order_column, array $ordered_ids, string $taxonomy = '', array $current = [] ) {
		$values   = [];
		$position = 1;
		foreach ( $ordered_ids as $id ) {
			$values[ (int) $id ] = $position++;
		}

		return $this->write_order_values( $table, $id_column, $order_column, $values, $taxonomy, $current );
	}

	/**
	 * Open a private transaction, or a savepoint inside a caller's transaction.
	 * Never START TRANSACTION blindly: that implicitly commits an existing one.
	 * SAVEPOINT outside a transaction is accepted but discarded by MySQL; the
	 * immediate rollback probe distinguishes that case without changing data.
	 *
	 * @return array|WP_Error Transaction ownership and a private savepoint name.
	 */
	private function begin_order_transaction( string $table, string $engine ) {
		global $wpdb;
		if ( in_array( $engine, [ 'memory', 'heap', 'csv', 'archive', 'mrg_myisam', 'merge', 'blackhole', 'federated', 'spider', 'connect', 'mroonga', 'sequence', 'oqgraph', 'sphinx' ], true ) ) {
			return new WP_Error( 'scpo_transaction_unavailable', sprintf(
				/* translators: 1: database table name, 2: storage engine name. */
				__( 'Cannot safely reorder: the %1$s table uses %2$s. Ask your host or database administrator to back up the database and convert this table to InnoDB.', 'simple-custom-post-order' ),
				$table, $engine
			) );
		}

		static $sequence = 0;
		$name = 'scpo_order_' . ++$sequence;
		$suppressed = $wpdb->suppress_errors( true );
		$created = $wpdb->query( "SAVEPOINT $name" );
		$nested = false !== $created && false !== $wpdb->query( "ROLLBACK TO SAVEPOINT $name" );
		$wpdb->suppress_errors( $suppressed );
		if ( ! $nested && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return new WP_Error( 'scpo_transaction_failed', __( 'Could not start a safe order update. Please try again.', 'simple-custom-post-order' ) );
		}
		return [ 'owned' => ! $nested, 'name' => $name ];
	}

	/**
	 * Lowercase storage engine of a table, or '' when it cannot be determined.
	 *
	 * The fallback supports hosts with restricted information_schema access.
	 * MyISAM, Aria, and unknown metadata use a single guarded UPDATE instead
	 * of assuming transaction support; known transactional engines keep their
	 * existing transaction/savepoint path.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	private function table_engine( string $table ): string {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$engine = $wpdb->get_var( $wpdb->prepare(
			'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$table
		) );
		if ( ! is_string( $engine ) || '' === $engine ) {
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
			$engine = is_array( $status ) && isset( $status['Engine'] ) ? $status['Engine'] : '';
		}
		$wpdb->suppress_errors( $suppressed );
		return strtolower( (string) $engine );
	}

	/** Close only the transaction/savepoint owned by this operation. */
	private function finish_order_transaction( array $transaction, bool $commit ): bool {
		global $wpdb;
		if ( $transaction['owned'] ) {
			return false !== ( $commit ? $wpdb->query( 'COMMIT' ) : $wpdb->query( 'ROLLBACK' ) );
		}
		// begin_order_transaction() builds the name: 'scpo_order_' plus a counter, never input.
		$name = $transaction['name'];
		if ( ! $commit && false === $wpdb->query( "ROLLBACK TO SAVEPOINT $name" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- internal savepoint name, see above.
			return false;
		}
		return false !== $wpdb->query( "RELEASE SAVEPOINT $name" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- internal savepoint name, see above.
	}

	/** A conflict is recoverable by reloading, never by overwriting another save. */
	private function order_conflict(): WP_Error {
		return new WP_Error( 'scpo_order_conflict', __( 'The order changed in another window or request. Reload the list before reordering.', 'simple-custom-post-order' ) );
	}

	/**
	 * Write explicit order values for a set of rows, batched into chunked
	 * `CASE` UPDATEs, then invalidate the object cache for the rows written.
	 *
	 * @param string $table        Table name ( $wpdb->posts or $wpdb->terms ).
	 * @param string $id_column    Primary-key column ( 'ID' or 'term_id' ).
	 * @param string $order_column Order column ( 'menu_order' or 'term_order' ).
	 * @param array  $values       Map of ID => new order value.
	 * @param string $taxonomy     Taxonomy, when writing terms (see invalidate_order_cache()).
	 * @param array  $current      Optional map of ID => current value; unchanged rows are skipped.
	 * @return int[]|WP_Error IDs written, or a failed/unconfirmed update.
	 */
	private function write_order_values( string $table, string $id_column, string $order_column, array $values, string $taxonomy = '', array $current = [] ) {
		global $wpdb;

		$changed = [];
		foreach ( $values as $id => $value ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			if ( array_key_exists( $id, $current ) && null !== $current[ $id ] && (int) $current[ $id ] === (int) $value ) {
				continue;
			}
			$changed[ $id ] = (int) $value;
		}

		if ( empty( $changed ) ) {
			return [];
		}

		$engine = $this->table_engine( $table );
		// Unknown metadata must not assume that multi-batch writes can roll back.
		if ( in_array( $engine, [ 'myisam', 'aria', '' ], true ) ) {
			return $this->write_guarded_order_values( $table, $id_column, $order_column, $changed, $taxonomy, $current );
		}

		$transaction = $this->begin_order_transaction( $table, $engine );
		if ( is_wp_error( $transaction ) ) {
			return $transaction;
		}

		// Lock and compare the snapshot used to calculate this move. Include
		// unchanged rows: their positions also influenced the requested order.
		ksort( $current, SORT_NUMERIC );
		foreach ( array_chunk( $current, 1000, true ) as $expected ) {
			$in = implode( ', ', array_fill( 0, count( $expected ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT $id_column, $order_column FROM $table WHERE $id_column IN ($in) ORDER BY $id_column FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table/column names are the posts or terms identifiers passed by this class; $in is a generated %d list and every value is bound.
				array_keys( $expected )
			), ARRAY_N );
			$read_failed = $wpdb->last_error || ! is_array( $rows );
			$actual = $read_failed ? [] : array_column( $rows, 1, 0 );
			$matches = count( $actual ) === count( $expected );
			foreach ( $expected as $id => $value ) {
				if ( ! array_key_exists( $id, $actual ) || ( null === $actual[ $id ] ) !== ( null === $value ) || (int) $actual[ $id ] !== (int) $value ) {
					$matches = false;
				}
			}
			if ( $read_failed || ! $matches ) {
				$this->finish_order_transaction( $transaction, false );
				$this->invalidate_order_cache( $table, array_keys( $current ), $taxonomy );
				return $read_failed
					? new WP_Error( 'scpo_order_read_failed', __( 'Could not read the current order. Please try again.', 'simple-custom-post-order' ) )
					: $this->order_conflict();
			}
		}

		$ids = [];
		foreach ( array_chunk( $changed, 1000, true ) as $chunk ) {
			$cases = '';
			$args  = [];
			$in    = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			foreach ( $chunk as $id => $value ) {
				$cases .= ' WHEN %d THEN %d';
				$args[] = $id;
				$args[] = $value;
			}
			// Identifiers are internal ( $wpdb->posts/terms, fixed column names );
			// all values are bound via prepare(). The WHERE limits the update to the
			// listed IDs, so every row matches a WHEN — ELSE just guards against ever
			// writing NULL.
			$sql = "UPDATE $table SET $order_column = CASE $id_column{$cases} ELSE $order_column END WHERE $id_column IN ($in)";
			$result = $wpdb->query( $wpdb->prepare( $sql, array_merge( $args, array_keys( $chunk ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $result ) {
				// Roll back every batch, without committing a caller's transaction.
				$this->finish_order_transaction( $transaction, false );
				$this->invalidate_order_cache( $table, array_merge( $ids, array_keys( $chunk ) ), $taxonomy );
				return new WP_Error(
					'scpo_order_write_failed',
					__( 'Could not save the complete order. Reload the list to check its current order before trying again.', 'simple-custom-post-order' )
				);
			}
			foreach ( array_keys( $chunk ) as $id ) {
				$ids[] = $id;
			}
		}

		if ( ! $this->finish_order_transaction( $transaction, true ) ) {
			$this->finish_order_transaction( $transaction, false );
			$this->invalidate_order_cache( $table, $ids, $taxonomy );
			return new WP_Error( 'scpo_commit_failed', __( 'Could not confirm the order was saved. Reload the list before trying again.', 'simple-custom-post-order' ) );
		}

		$this->invalidate_order_cache( $table, $ids, $taxonomy );

		return $ids;
	}

	/**
	 * Compatibility writer for MyISAM/Aria and unavailable engine metadata.
	 *
	 * Check the entire calculation snapshot and write in ONE SQL statement.
	 * The aggregate and LIMIT force materialization despite derived-table merging,
	 * avoiding target-table/derived-merge errors. FOR UPDATE requests current
	 * reads if the unknown engine turns out to be InnoDB. MyISAM/Aria use their
	 * statement table locks. No LOCK TABLES privilege or implicit commit is used.
	 *
	 * Nontransactional engines still cannot undo a killed/partially failed
	 * statement or recover atomically from a server crash. Never claim rollback,
	 * never split this write into batches, and invalidate every attempted row
	 * when the outcome is uncertain. SQL values stay in the signed INT range of
	 * WordPress's order columns so strict/non-strict SQL modes cannot truncate.
	 *
	 * @return int[]|WP_Error IDs written, or a conflict/unconfirmed save.
	 */
	private function write_guarded_order_values( string $table, string $id_column, string $order_column, array $changed, string $taxonomy, array $current ) {
		global $wpdb;

		foreach ( $changed as $value ) {
			if ( $value < -2147483648 || $value > 2147483647 ) {
				return new WP_Error( 'scpo_order_out_of_range', __( 'The requested order is outside the supported range. Reload the list before trying again.', 'simple-custom-post-order' ) );
			}
		}

		// Direct callers may omit a snapshot; capture any missing target rows.
		$missing = array_diff_key( $changed, $current );
		if ( $missing ) {
			$in = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT $id_column, $order_column FROM $table WHERE $id_column IN ($in)", array_keys( $missing ) ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- same identifiers and generated %d list as above.
			if ( $wpdb->last_error || ! is_array( $rows ) ) {
				return new WP_Error( 'scpo_order_read_failed', __( 'Could not read the current order. Please try again.', 'simple-custom-post-order' ) );
			}
			$found = array_column( $rows, 1, 0 );
			if ( count( $found ) !== count( $missing ) ) { return $this->order_conflict(); }
			$current += $found;
		}

		ksort( $current, SORT_NUMERIC );
		$checks = '';
		$args = [];
		foreach ( $current as $id => $value ) {
			$checks .= " WHEN %d THEN ($order_column " . ( null === $value ? 'IS NULL)' : '<=> %d)' );
			$args[] = $id;
			if ( null !== $value ) { $args[] = (int) $value; }
		}
		$snapshot_in = implode( ', ', array_fill( 0, count( $current ), '%d' ) );
		$args = array_merge( $args, array_keys( $current ) );
		$cases = '';
		foreach ( $changed as $id => $value ) {
			$cases .= ' WHEN %d THEN %d';
			$args[] = $id;
			$args[] = $value;
		}
		$target_in = implode( ', ', array_fill( 0, count( $changed ), '%d' ) );
		$args[] = count( $current );
		$args[] = count( $current );
		$args = array_merge( $args, array_keys( $changed ) );
		$sql = $wpdb->prepare(
			"UPDATE $table AS scpo_target
			CROSS JOIN (
				SELECT COUNT(*) AS scpo_count, SUM(CASE $id_column{$checks} ELSE 0 END) AS scpo_match
				FROM (SELECT $id_column, $order_column FROM $table WHERE $id_column IN ($snapshot_in)
					ORDER BY $id_column LIMIT 18446744073709551615 FOR UPDATE) AS scpo_snapshot
			) AS scpo_guard
			SET scpo_target.$order_column = CASE scpo_target.$id_column{$cases} ELSE scpo_target.$order_column END
			WHERE scpo_guard.scpo_count = %d AND scpo_guard.scpo_match = %d AND scpo_target.$id_column IN ($target_in)",
			$args
		);

		$suppressed = $wpdb->suppress_errors( true );
		$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
		$wpdb->suppress_errors( $suppressed );
		$packet = $packet > 0 ? $packet : 1048576;
		if ( strlen( $sql ) + 1024 > $packet ) {
			return new WP_Error( 'scpo_order_too_large', __( 'This order is too large to save in one safe database request. Reduce the number of items shown and try again, or contact your site administrator.', 'simple-custom-post-order' ) );
		}

		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above; identifiers are internal.
		$this->invalidate_order_cache( $table, false === $result || 0 === $result ? array_keys( $current ) : array_keys( $changed ), $taxonomy );
		if ( false === $result ) {
			return new WP_Error( 'scpo_order_write_failed', __( 'Could not save the complete order. Reload the list to check its current order before trying again.', 'simple-custom-post-order' ) );
		}
		if ( 0 === $result ) { return $this->order_conflict(); }
		return array_keys( $changed );
	}

	/**
	 * Drop the object-cache entries for rows whose order column was written with
	 * a raw query.
	 *
	 * Raw `$wpdb` writes never pass through clean_post_cache()/clean_term_cache(),
	 * so with a persistent object cache (Redis, Memcached) the affected rows keep
	 * serving their pre-write `menu_order`/`term_order`. Symptoms: stale or
	 * duplicated values in the numeric Order column, and — because taxcmp()
	 * re-sorts terms in PHP on the *cached* `$term->term_order` — genuinely wrong
	 * term order on the front end too. Reported in PR #154.
	 *
	 * Strategy depends on how many rows changed. Small writes (the overwhelmingly
	 * common case) go through clean_post_cache()/clean_term_cache() row by row,
	 * so third-party code hooked on those actions still hears about them. Past
	 * the threshold that gets expensive — clean_post_cache() loads each post
	 * first, one query per row — so a bulk renumber instead deletes the rows'
	 * cache entries in one wp_cache_delete_multiple() call and bumps the group's
	 * `last_changed` once, which is everything a changed order value can have
	 * left stale (the row object and the query caches keyed on last_changed).
	 *
	 * Until 2.8.9 the bulk path was wp_cache_flush_group(), which discarded
	 * every cached post or term on the site; renumbering a large type after
	 * each new item was published made that a routine event.
	 *
	 * @param string $table    Table that was written ( $wpdb->posts or $wpdb->terms ).
	 * @param array  $ids      IDs whose order column changed.
	 * @param string $taxonomy Taxonomy the IDs belong to, when invalidating terms.
	 *                         clean_term_cache() treats a bare ID list as
	 *                         term_taxonomy_ids when no taxonomy is passed, which
	 *                         busts the wrong rows wherever term_id and
	 *                         term_taxonomy_id have diverged.
	 * @return void
	 */
	private function invalidate_order_cache( string $table, array $ids, string $taxonomy = '' ): void {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return;
		}

		$is_posts = ( $wpdb->posts === $table );
		if ( ! $is_posts && $wpdb->terms !== $table ) {
			return;
		}

		/**
		 * Row count above which rows are invalidated in bulk instead of through
		 * clean_post_cache()/clean_term_cache() one at a time. (The name predates
		 * 2.8.9, when the bulk path was a whole-group flush.)
		 *
		 * @param int    $threshold Number of rows. Default 500.
		 * @param string $table     Table being invalidated.
		 */
		$threshold = (int) apply_filters( 'scpo_cache_flush_group_threshold', 500, $table );

		if ( count( $ids ) > $threshold ) {
			if ( $is_posts ) {
				wp_cache_delete_multiple( $ids, 'posts' );
				wp_cache_set_posts_last_changed();
			} else {
				wp_cache_delete_multiple( $ids, 'terms' );
				if ( function_exists( 'wp_cache_set_terms_last_changed' ) ) {
					wp_cache_set_terms_last_changed();
				} else {
					wp_cache_set( 'last_changed', microtime(), 'terms' ); // WP < 6.3.
				}
			}
			return;
		}

		if ( $is_posts ) {
			foreach ( $ids as $id ) {
				clean_post_cache( $id );
			}
			return;
		}

		if ( '' !== $taxonomy ) {
			clean_term_cache( $ids, $taxonomy );
			return;
		}

		// No taxonomy supplied — resolve it per term rather than letting
		// clean_term_cache() reinterpret the IDs as term_taxonomy_ids.
		$by_taxonomy = [];
		foreach ( $ids as $id ) {
			$term = get_term( $id );
			if ( $term instanceof WP_Term ) {
				$by_taxonomy[ $term->taxonomy ][] = $id;
			}
		}
		foreach ( $by_taxonomy as $term_taxonomy => $term_ids ) {
			clean_term_cache( $term_ids, $term_taxonomy );
		}
	}

	/**
	 * Save post order after a drag (AJAX).
	 *
	 * @return void
	 */
	public function update_menu_order(): void {
		$this->save_dragged_order( 'post' );
	}

	/**
	 * Save term order after a drag (AJAX).
	 *
	 * @return void
	 */
	public function update_menu_order_tags(): void {
		$this->save_dragged_order( 'term' );
	}

	/**
	 * Keep the value rendered with each row, including AJAX-added/replaced rows.
	 * Appending to an existing action avoids adding a visible action separator.
	 * No extra database reads: these are the objects used to render the list.
	 */
	public function add_order_snapshot( array $actions, $object ): array {
		$is_post = $object instanceof WP_Post;
		if ( $is_post ) {
			if ( ! in_array( $object->post_type, $this->get_scporder_options_objects(), true ) ) { return $actions; }
			$value = $object->menu_order;
		} else {
			if ( ! $object instanceof WP_Term || ! in_array( $object->taxonomy, $this->get_scporder_options_tags(), true ) || ! property_exists( $object, 'term_order' ) ) { return $actions; }
			$value = $object->term_order;
		}
		$value = null === $value ? 'null' : (string) (int) $value;
		$key = $actions ? array_keys( $actions )[0] : 'scpo_snapshot';
		$actions[ $key ] = ( $actions[ $key ] ?? '' ) . '<span class="scpo-order-snapshot" data-value="' . esc_attr( $value ) . '" hidden></span>';
		return $actions;
	}

	/** Read-only support diagnostics, available in Tools > Site Health > Info. */
	public function order_debug_information( array $info ): array {
		global $wpdb;
		$fields = [
			'version' => [ 'label' => __( 'Plugin version', 'simple-custom-post-order' ), 'value' => SCPORDER_VERSION ],
			'posts' => [ 'label' => __( 'Posts table storage engine', 'simple-custom-post-order' ), 'value' => $wpdb->posts . ': ' . ( $this->table_engine( $wpdb->posts ) ?: __( 'Unknown (metadata unavailable)', 'simple-custom-post-order' ) ) ],
			'terms' => [ 'label' => __( 'Terms table storage engine', 'simple-custom-post-order' ), 'value' => $wpdb->terms . ': ' . ( $this->table_engine( $wpdb->terms ) ?: __( 'Unknown (metadata unavailable)', 'simple-custom-post-order' ) ) ],
			'object-cache' => [ 'label' => __( 'External object cache', 'simple-custom-post-order' ), 'value' => wp_using_ext_object_cache() ? __( 'Yes', 'simple-custom-post-order' ) : __( 'No', 'simple-custom-post-order' ) ],
			'db-dropin' => [ 'label' => __( 'Database drop-in (db.php)', 'simple-custom-post-order' ), 'value' => file_exists( WP_CONTENT_DIR . '/db.php' ) ? __( 'Yes', 'simple-custom-post-order' ) : __( 'No', 'simple-custom-post-order' ) ],
		];
		$info['simple-custom-post-order'] = [ 'label' => 'Simple Custom Post Order', 'fields' => $fields ];
		return $info;
	}

	/**
	 * Shared drag-save handler for posts and terms.
	 *
	 * Reordering reuses the *existing* set of order values of the submitted rows
	 * and reassigns them positionally, which keeps rows on other pages of a
	 * paginated list untouched.
	 *
	 * @param string $kind 'post' or 'term'.
	 * @return void
	 */
	private function save_dragged_order( string $kind ): void {
		global $wpdb;

		check_ajax_referer( 'scporder_nonce_action', 'nonce' );

		if ( ! $this->scporder_user_can_reorder() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed strictly into positive integers by parse_order_ids().
		$order = ( isset( $_POST['order'] ) && is_string( $_POST['order'] ) ) ? wp_unslash( $_POST['order'] ) : '';
		$ids   = $this->parse_order_ids( $order );

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid data.', 'simple-custom-post-order' ) ] );
		}

		$is_posts = ( 'post' === $kind );

		// Object-level authorization (defense against forged IDs / IDOR).
		// scporder_user_can_reorder() only gates *access* to this endpoint; it
		// does not prove the caller may edit the specific rows they submitted.
		// Every ID must belong to an enabled sortable type the current user can
		// actually edit (posts) or manage (terms), or the whole batch is refused.
		if ( ! $this->user_can_reorder_rows( $ids, $is_posts ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
		}

		if ( $is_posts ) {
			$table     = $wpdb->posts;
			$id_column = 'ID';
			$column    = 'menu_order';
		} else {
			$table     = $wpdb->terms;
			$id_column = 'term_id';
			$column    = 'term_order';
		}

		// Current values, in one query.
		$in      = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$current = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal identifiers and a generated %d list; IDs bound here.
			$wpdb->prepare( "SELECT $id_column, $column FROM $table WHERE $id_column IN ($in)", $ids ),
			ARRAY_N
		);
		if ( $wpdb->last_error || ! is_array( $current ) ) {
			wp_send_json_error( [ 'message' => __( 'Could not read the current order. Please try again.', 'simple-custom-post-order' ) ], 500 );
		}
		if ( count( $current ) !== count( $ids ) ) {
			wp_send_json_error( [ 'message' => __( 'The list has changed. Reload it before reordering.', 'simple-custom-post-order' ) ], 409 );
		}
		$current = array_column( $current, 1, 0 );

		$values = array_map( 'intval', array_values( $current ) );
		sort( $values );

		// Re-dealing the existing set only works while the values are distinct:
		// if two of the dragged rows share a number, sorting and re-dealing the
		// same multiset writes back exactly what each row already had, so the
		// save succeeded and the order never moved — the "menu order is not
		// updating when I drag and drop" report (@literayz). Force the reused set
		// to strictly increase so every position gets its own value. refresh()
		// normalises the whole type back to a gapless 1..N the next time the list
		// screen renders, so any number pushed past a neighbour outside this page
		// is short-lived.
		$previous = null;
		foreach ( $values as $i => $value ) {
			if ( null !== $previous && $value <= $previous ) {
				$value        = $previous + 1;
				$values[ $i ] = $value;
			}
			$previous = $value;
		}

		$new = [];
		foreach ( $ids as $position => $id ) {
			if ( isset( $values[ $position ] ) ) {
				$new[ $id ] = $values[ $position ];
			}
		}

		if ( isset( $_POST['original_values'] ) ) {
			$expected = is_string( $_POST['original_values'] ) ? json_decode( wp_unslash( $_POST['original_values'] ), true ) : null;
			if ( ! is_array( $expected ) || count( $expected ) !== count( $current ) ) {
				wp_send_json_error( [ 'message' => __( 'The list has changed. Reload it before reordering.', 'simple-custom-post-order' ), 'reload' => true ], 409 );
			}
			$replay = true;
			foreach ( $current as $id => $value ) {
				if ( ! array_key_exists( $id, $expected ) || ( null !== $expected[ $id ] && ! is_int( $expected[ $id ] ) ) ) {
					wp_send_json_error( [ 'message' => __( 'Invalid data.', 'simple-custom-post-order' ), 'reload' => true ], 400 );
				}
				if ( null === $value || (int) $value !== $new[ $id ] ) { $replay = false; }
			}
			if ( ! $this->order_snapshot_matches( $expected, $current ) && ! $replay ) {
				wp_send_json_error( [ 'message' => $this->order_conflict()->get_error_message(), 'reload' => true, 'code' => 'scpo_order_conflict', 'stage' => 'browser_snapshot' ], 409 );
			}
		} else {
			if ( isset( $_POST['original_order'] ) ) {
				$original = is_string( $_POST['original_order'] ) ? $this->parse_order_ids( wp_unslash( $_POST['original_order'] ) ) : [];
				$original_set = $original;
				$requested_set = $ids;
				sort( $original_set );
				sort( $requested_set );
				if ( $original_set !== $requested_set ) {
					wp_send_json_error( [ 'message' => __( 'The list has changed. Reload it before reordering.', 'simple-custom-post-order' ), 'reload' => true ], 409 );
				}
				$is_current_order = static function ( array $sequence ) use ( $current ): bool {
					$previous = null;
					foreach ( $sequence as $id ) {
						$value = (int) $current[ $id ];
						if ( null !== $previous && $value < $previous ) { return false; }
						$previous = $value;
					}
					return true;
				};
				if ( ! $is_current_order( $original ) && ! $is_current_order( $ids ) ) {
					wp_send_json_error( [ 'message' => $this->order_conflict()->get_error_message(), 'reload' => true ], 409 );
				}
			}
		}

		// Optional parent changes ("drag sideways to nest"). Applied only after
		// every stale-order check above has passed, so a refused save never leaves
		// a parent changed without its order. Applied before the guarded write
		// below, so a save hook that touches menu_order can't undo the order
		// written afterwards; if one did, the guard reports a conflict instead.
		$moves = $this->parse_parent_moves( $ids );
		if ( ! empty( $moves ) ) {
			$parent_result = $is_posts ? $this->apply_post_parent_moves( $moves ) : $this->apply_term_parent_moves( $moves );
			if ( is_wp_error( $parent_result ) ) {
				wp_send_json_error(
					[
						'message' => $parent_result->get_error_message(),
						'reload'  => true,
						'code'    => 'parent',
					]
				);
			}
		}

		// One batched write for the rows whose value actually changed, with the
		// object-cache invalidation that raw writes need (see
		// invalidate_order_cache(); for terms it resolves each term's taxonomy).
		$result = $this->write_order_values( $table, $id_column, $column, $new, '', $current );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message(), 'reload' => true, 'code' => $result->get_error_code(), 'stage' => 'database_write' ], 'scpo_order_conflict' === $result->get_error_code() ? 409 : 500 );
		}

		if ( $is_posts ) {
			do_action( 'scp_update_menu_order' );
		} else {
			do_action( 'scp_update_menu_order_tags' );
		}

		wp_send_json_success( [ 'message' => __( 'Order updated.', 'simple-custom-post-order' ), 'order_values' => $new ] );
	}

	/**
	 * Compare the saved relative order, independent of the displayed row order.
	 * Renumbering after an insert may change every value without changing the
	 * order. Equal original values impose no order within that group, allowing
	 * quick-add normalization to give tied rows distinct positions.
	 */
	private function order_snapshot_matches( array $expected, array $current ): bool {
		asort( $expected, SORT_NUMERIC );
		$previous = null;
		$previous_max = null;
		$group_max = null;
		foreach ( $expected as $id => $value ) {
			$value = (int) $value;
			$order = (int) $current[ $id ];
			if ( null !== $previous && $value !== $previous ) {
				$previous_max = $group_max;
				$group_max = null;
			}
			if ( null !== $previous_max && $order < $previous_max ) { return false; }
			$group_max = null === $group_max ? $order : max( $group_max, $order );
			$previous = $value;
		}
		return true;
	}

	/**
	 * Read the `parents[<id>]=<new parent id>` pairs a drag may carry.
	 *
	 * Only rows that are part of the submitted order can be re-parented, and
	 * the whole request is refused when the feature is switched off.
	 *
	 * @param int[] $ids Row IDs of the submitted order.
	 * @return array<int,int> Map of row ID => new parent ID (0 = top level).
	 */
	private function parse_parent_moves( array $ids ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in save_dragged_order().
		if ( ! isset( $_POST['parents'] ) || ! is_array( $_POST['parents'] ) ) {
			return [];
		}

		if ( ! $this->reparent_enabled() ) {
			wp_send_json_error(
				[
					'message' => __( 'Changing the parent by dragging is turned off.', 'simple-custom-post-order' ),
					'code'    => 'parent',
				],
				403
			);
		}

		$moves = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by the caller; every key and value is validated as a positive integer below.
		foreach ( wp_unslash( $_POST['parents'] ) as $id => $parent ) {
			if ( ! is_scalar( $parent ) || ! ctype_digit( (string) $id ) || ! ctype_digit( (string) $parent ) ) {
				continue;
			}
			$id     = (int) $id;
			$parent = (int) $parent;
			if ( $id <= 0 ) {
				continue;
			}
			if ( ! in_array( $id, $ids, true ) ) {
				wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
			}
			$moves[ $id ] = $parent;
		}

		return $moves;
	}

	/**
	 * Change the parent of posts, through wp_update_post() so slugs, permalinks,
	 * caches and every save hook behave exactly as they do in Quick Edit.
	 *
	 * Everything is validated before the first write. Moves are then applied
	 * until none is left; one that would momentarily form a loop (A under B while
	 * B is still under A) is retried after the others have landed.
	 *
	 * The caller has checked that the user may reorder every row; moving one to
	 * another parent additionally needs edit_post, checked here.
	 *
	 * @param array<int,int> $moves Map of post ID => new parent ID.
	 * @return true|WP_Error
	 */
	private function apply_post_parent_moves( array $moves ) {
		$pending = [];

		foreach ( $moves as $id => $parent ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || ! is_post_type_hierarchical( $post->post_type ) ) {
				return new WP_Error( 'scpo_parent', __( 'This item cannot have a parent.', 'simple-custom-post-order' ) );
			}
			if ( (int) $post->post_parent === $parent ) {
				continue;
			}
			// The row check also passes posts a "Who can reorder" role may only
			// reorder; a new parent changes the URL, which is an edit.
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'scpo_parent', __( 'Permission denied.', 'simple-custom-post-order' ) );
			}
			if ( $parent > 0 ) {
				$new_parent = get_post( $parent );
				if (
					! $new_parent instanceof WP_Post
					|| $new_parent->post_type !== $post->post_type
					|| in_array( $new_parent->post_status, [ 'trash', 'auto-draft' ], true )
					|| ! current_user_can( 'read_post', $parent )
				) {
					return new WP_Error( 'scpo_parent', __( 'That item cannot be used as a parent.', 'simple-custom-post-order' ) );
				}
			}
			$pending[ $id ] = $parent;
		}

		while ( ! empty( $pending ) ) {
			$progress = false;

			foreach ( $pending as $id => $parent ) {
				// wp_insert_post() would silently drop a looping parent to 0.
				if ( $parent > 0 && ! wp_check_post_hierarchy_for_loops( $parent, $id ) ) {
					continue;
				}

				$updated = wp_update_post(
					[
						'ID'          => $id,
						'post_parent' => $parent,
					],
					true
				);
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
				if ( ! $updated || (int) get_post_field( 'post_parent', $id ) !== $parent ) {
					return new WP_Error( 'scpo_parent', __( 'The parent could not be changed.', 'simple-custom-post-order' ) );
				}

				unset( $pending[ $id ] );
				$progress = true;
			}

			if ( ! $progress ) {
				return new WP_Error( 'scpo_parent', __( 'An item cannot be placed inside itself.', 'simple-custom-post-order' ) );
			}
		}

		return true;
	}

	/**
	 * Term counterpart of apply_post_parent_moves(), through wp_update_term()
	 *
	 * @param array<int,int> $moves Map of term ID => new parent term ID.
	 * @return true|WP_Error
	 */
	private function apply_term_parent_moves( array $moves ) {
		$pending = [];

		foreach ( $moves as $id => $parent ) {
			$term = get_term( $id );
			if ( ! $term instanceof WP_Term || ! is_taxonomy_hierarchical( $term->taxonomy ) ) {
				return new WP_Error( 'scpo_parent', __( 'This item cannot have a parent.', 'simple-custom-post-order' ) );
			}
			if ( (int) $term->parent === $parent ) {
				continue;
			}
			if ( ! current_user_can( 'edit_term', $id ) ) {
				return new WP_Error( 'scpo_parent', __( 'Permission denied.', 'simple-custom-post-order' ) );
			}
			if ( $parent > 0 && ! get_term( $parent, $term->taxonomy ) instanceof WP_Term ) {
				return new WP_Error( 'scpo_parent', __( 'That item cannot be used as a parent.', 'simple-custom-post-order' ) );
			}
			$pending[ $id ] = [ $term->taxonomy, $parent ];
		}

		while ( ! empty( $pending ) ) {
			$progress = false;

			foreach ( $pending as $id => $move ) {
				list( $taxonomy, $parent ) = $move;

				if ( $parent > 0 && ! wp_check_term_hierarchy_for_loops( $parent, $id, $taxonomy ) ) {
					continue;
				}

				$updated = wp_update_term( $id, $taxonomy, [ 'parent' => $parent ] );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}

				unset( $pending[ $id ] );
				$progress = true;
			}

			if ( ! $progress ) {
				return new WP_Error( 'scpo_parent', __( 'An item cannot be placed inside itself.', 'simple-custom-post-order' ) );
			}
		}

		return true;
	}

	/**
	 * Parse the sorter's `key[]=id&key[]=id…` payload into row IDs, in order.
	 *
	 * Parsed by hand rather than with parse_str(), which stops at
	 * `max_input_vars` (1000 by default) — a long page tree or a host with a
	 * lower limit silently saved a truncated list and printed a PHP warning into
	 * the JSON response. Non-numeric values (e.g. the `bulk[]=edit` the legacy
	 * engine serialised from an open Bulk Edit row) are skipped instead of
	 * failing the batch, and repeated IDs (an open Quick Edit row duplicates its
	 * post's ID) keep their first position only.
	 *
	 * @param string $order Serialized order.
	 * @return int[]
	 */
	private function parse_order_ids( string $order ): array {
		$ids = [];

		foreach ( explode( '&', $order ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			if ( 2 !== count( $parts ) || '[]' !== substr( rawurldecode( $parts[0] ), -2 ) ) {
				continue;
			}

			$value = rawurldecode( $parts[1] );
			if ( '' === $value || ! ctype_digit( $value ) ) {
				continue;
			}

			$id = (int) $value;
			if ( $id > 0 && ! isset( $ids[ $id ] ) ) {
				$ids[ $id ] = $id;
			}
		}

		return array_values( $ids );
	}

	/**
	 * Issue a fresh reorder nonce.
	 *
	 * A nonce embedded at page load expires (12–24h by default, often far less
	 * when a security plugin shortens nonce_life). When that happens a reorder
	 * save is rejected with "-1" and the client calls this endpoint to obtain a
	 * fresh nonce and transparently retry — so a long-open edit screen still
	 * saves without the user reloading.
	 *
	 * This handler intentionally does NOT verify a nonce (the stale nonce is the
	 * very reason it's called). It is safe because it is an authenticated action
	 * (wp_ajax_, not nopriv) gated on the same scporder_user_can_reorder() check
	 * as the reorder endpoints, and admin-ajax only sends CORS headers to the
	 * site's own allowed origins (send_origin_headers()), so the issued nonce
	 * cannot be read by a foreign origin. This mirrors how core's Heartbeat API
	 * refreshes nonces.
	 *
	 * @return void
	 */
	public function refresh_nonce(): void {
		if ( ! $this->scporder_user_can_reorder() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
		}

		wp_send_json_success( [ 'nonce' => wp_create_nonce( 'scporder_nonce_action' ) ] );
	}


	/**
	 * Register plugin settings using WordPress Settings API.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'scporder_settings',
			'scporder_options',
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_options' ],
				'default'           => [
					'objects'            => [],
					'tags'               => [],
					'show_advanced_view' => '',
					'engine'             => 'sortable',
					'show_handle'        => '1',
					'allow_reparent'     => '0',
					'new_post_position'  => 'top',
					'allowed_roles'      => [],
					'order_column'       => '',
				],
			]
		);

		// Post Types Section
		add_settings_section(
			'scporder_post_types_section',
			__( 'Sortable Post Types', 'simple-custom-post-order' ),
			[ $this, 'render_post_types_section' ],
			'scporder-settings'
		);

		add_settings_field(
			'scporder_objects',
			__( 'Enable sorting for:', 'simple-custom-post-order' ),
			[ $this, 'render_post_types_field' ],
			'scporder-settings',
			'scporder_post_types_section'
		);

		// Taxonomies Section
		add_settings_section(
			'scporder_taxonomies_section',
			__( 'Sortable Taxonomies', 'simple-custom-post-order' ),
			[ $this, 'render_taxonomies_section' ],
			'scporder-settings'
		);

		add_settings_field(
			'scporder_tags',
			__( 'Enable sorting for:', 'simple-custom-post-order' ),
			[ $this, 'render_taxonomies_field' ],
			'scporder-settings',
			'scporder_taxonomies_section'
		);

		// Drag & Drop Engine Section
		add_settings_section(
			'scporder_engine_section',
			__( 'Drag & Drop Engine', 'simple-custom-post-order' ),
			[ $this, 'render_engine_section' ],
			'scporder-settings'
		);

		add_settings_field(
			'scporder_engine',
			__( 'Sorting engine', 'simple-custom-post-order' ),
			[ $this, 'render_engine_field' ],
			'scporder-settings',
			'scporder_engine_section'
		);

		add_settings_field(
			'scporder_show_handle',
			__( 'Drag handle', 'simple-custom-post-order' ),
			[ $this, 'render_handle_field' ],
			'scporder-settings',
			'scporder_engine_section'
		);

		// Advanced Section
		add_settings_section(
			'scporder_advanced_section',
			__( 'Advanced Options', 'simple-custom-post-order' ),
			[ $this, 'render_advanced_section' ],
			'scporder-settings'
		);

		add_settings_field(
			'scporder_advanced_view',
			__( 'Advanced View', 'simple-custom-post-order' ),
			[ $this, 'render_advanced_view_field' ],
			'scporder-settings',
			'scporder_advanced_section'
		);

		add_settings_field(
			'scporder_new_post_position',
			__( 'New items', 'simple-custom-post-order' ),
			[ $this, 'render_new_post_position_field' ],
			'scporder-settings',
			'scporder_advanced_section'
		);

		add_settings_field(
			'scporder_allow_reparent',
			__( 'Parent / child', 'simple-custom-post-order' ),
			[ $this, 'render_reparent_field' ],
			'scporder-settings',
			'scporder_advanced_section'
		);

		add_settings_field(
			'scporder_order_column',
			__( 'Order column', 'simple-custom-post-order' ),
			[ $this, 'render_order_column_field' ],
			'scporder-settings',
			'scporder_advanced_section'
		);

		add_settings_field(
			'scporder_allowed_roles',
			__( 'Who can reorder', 'simple-custom-post-order' ),
			[ $this, 'render_allowed_roles_field' ],
			'scporder-settings',
			'scporder_advanced_section'
		);
	}

	/**
	 * Sanitize and validate options before saving.
	 *
	 * Deliberately free of side effects. It used to seed the order of every
	 * enabled type from in here, but a sanitize callback runs on *every*
	 * update_option() call — including the Reset Order handler's and any
	 * wp-cli/REST write — and twice when the option is first added, so e.g.
	 * resetting one post type renumbered all the others. Seeding now happens
	 * once the value is stored, and only for newly enabled types
	 * (seed_newly_enabled()).
	 *
	 * @param mixed $input The input array to sanitize.
	 * @return array Sanitized options.
	 */
	public function sanitize_options( $input ): array {
		$input = is_array( $input ) ? $input : [];

		$sanitized = [
			'objects'            => [],
			'tags'               => [],
			'show_advanced_view' => '',
			'engine'             => 'sortable',
			'show_handle'        => '1',
			'allow_reparent'     => '0',
			'new_post_position'  => 'top',
			'allowed_roles'      => [],
			'order_column'       => '',
		];

		// Only names that are actually registered, matched exactly. sanitize_key()
		// used to lowercase them, which silently dropped any taxonomy registered
		// with capitals ("Genre" was stored as "genre" and never matched again).
		if ( isset( $input['objects'] ) && is_array( $input['objects'] ) ) {
			$sanitized['objects'] = array_values( array_unique( array_intersect( array_filter( $input['objects'], 'is_string' ), array_keys( get_post_types() ) ) ) );
		}

		if ( isset( $input['tags'] ) && is_array( $input['tags'] ) ) {
			$sanitized['tags'] = array_values( array_unique( array_intersect( array_filter( $input['tags'], 'is_string' ), array_keys( get_taxonomies() ) ) ) );
		}

		// Sanitize advanced view option
		if ( ! empty( $input['show_advanced_view'] ) ) {
			$sanitized['show_advanced_view'] = '1';
		}

		// Sanitize drag-and-drop engine choice (anything but 'classic' is the default).
		$sanitized['engine'] = ( isset( $input['engine'] ) && 'classic' === $input['engine'] ) ? 'classic' : 'sortable';

		// Show-drag-handle toggle, which defaults to on. From the settings form an
		// unchecked box is simply absent, so absent means "hide" there. Any other
		// writer (Reset Order, wp-cli, an install whose options predate 2.7.0)
		// just didn't pass the key, and that must not switch the handle off.
		if ( ! empty( $input['_scpo_form'] ) ) {
			$sanitized['show_handle'] = ! empty( $input['show_handle'] ) ? '1' : '0';
		} else {
			$sanitized['show_handle'] = ( isset( $input['show_handle'] ) && '0' === (string) $input['show_handle'] ) ? '0' : '1';
		}

		// Change-parent-by-dragging toggle, which defaults to off: a stray
		// sideways wobble while dragging would otherwise move a page under
		// another and change its URL. From the settings form an unchecked box is
		// absent; any other writer that omits the key keeps the stored choice.
		if ( ! empty( $input['_scpo_form'] ) ) {
			$sanitized['allow_reparent'] = ! empty( $input['allow_reparent'] ) ? '1' : '0';
		} elseif ( isset( $input['allow_reparent'] ) ) {
			$sanitized['allow_reparent'] = '1' === (string) $input['allow_reparent'] ? '1' : '0';
		} else {
			$stored                      = get_option( 'scporder_options', [] );
			$sanitized['allow_reparent'] = ( is_array( $stored ) && isset( $stored['allow_reparent'] ) && '1' === $stored['allow_reparent'] ) ? '1' : '0';
		}

		// Where newly created items are placed in the order.
		$sanitized['new_post_position'] = ( isset( $input['new_post_position'] ) && 'bottom' === $input['new_post_position'] ) ? 'bottom' : 'top';

		// Optional numeric "Order" column (off by default).
		$sanitized['order_column'] = ! empty( $input['order_column'] ) ? '1' : '0';

		$sanitized['allowed_roles'] = $this->sanitize_allowed_roles( $input );

		return $sanitized;
	}

	/**
	 * Roles allowed to reorder. An empty list means "no restriction", so a
	 * selection must never become empty just because nothing in it validated.
	 *
	 * Slugs are matched exactly, like post types and taxonomies. sanitize_key()
	 * used to lowercase them, so ticking only a role such as "Shop_Editor" was
	 * stored as [] and let everyone who can edit posts reorder. When none of the
	 * submitted roles is registered (its plugin is switched off while Reset Order
	 * re-saves the option, say), the stored restriction stays in place.
	 *
	 * @param array $input Submitted option values.
	 * @return string[]
	 */
	private function sanitize_allowed_roles( array $input ): array {
		if ( empty( $input['allowed_roles'] ) || ! is_array( $input['allowed_roles'] ) ) {
			return [];
		}

		$submitted = array_filter( $input['allowed_roles'], 'is_string' );
		$roles     = array_values( array_unique( array_intersect( $submitted, array_keys( wp_roles()->get_names() ) ) ) );
		if ( $roles ) {
			return $roles;
		}

		if ( ! empty( $input['_scpo_form'] ) && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				'scporder_options',
				'scpo_unknown_roles',
				__( 'The roles selected under "Who can reorder" no longer exist, so that setting was not changed. Your other settings were saved.', 'simple-custom-post-order' )
			);
		}

		return $this->get_allowed_roles();
	}

	/**
	 * `add_option_scporder_options` callback — the first save enables types.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Stored value.
	 * @return void
	 */
	public function seed_on_add_option( $option, $value ): void {
		$this->seed_newly_enabled( [], $value );
	}

	/**
	 * Give newly enabled post types and taxonomies an initial order.
	 *
	 * Runs once the option is stored, for the types that were not enabled
	 * before, so re-saving the settings (or any other write of the option)
	 * never renumbers a type that is already being sorted.
	 *
	 * Seeding must not destroy an order the site already has. Ordering on
	 * title/date alone used to alphabetise every page the moment Pages was
	 * ticked, discarding WordPress's own Page Attributes → Order values and
	 * whatever a previously removed sorting plugin left behind (reported by
	 * @martinsauter, diagnosed by @jamieburchell). The existing order value is
	 * therefore always the primary key; title/date only break ties, exactly as
	 * WordPress listed tied rows before the type was sorted (post_order_by()).
	 * On an untouched site every row shares one value, so that reduces to
	 * alphabetical pages and newest-first everything else.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $value     New option value.
	 * @return void
	 */
	public function seed_newly_enabled( $old_value, $value ): void {
		$old_value = is_array( $old_value ) ? $old_value : [];
		$value     = is_array( $value ) ? $value : [];

		$old_objects = ( isset( $old_value['objects'] ) && is_array( $old_value['objects'] ) ) ? $old_value['objects'] : [];
		$old_tags    = ( isset( $old_value['tags'] ) && is_array( $old_value['tags'] ) ) ? $old_value['tags'] : [];
		$objects     = ( isset( $value['objects'] ) && is_array( $value['objects'] ) ) ? $value['objects'] : [];
		$tags        = ( isset( $value['tags'] ) && is_array( $value['tags'] ) ) ? $value['tags'] : [];

		foreach ( array_diff( $objects, $old_objects ) as $post_type ) {
			$this->normalize_post_type( (string) $post_type );
		}

		if ( ! $this->term_ordering_available() ) {
			return;
		}

		foreach ( array_diff( $tags, $old_tags ) as $taxonomy ) {
			$this->normalize_taxonomy( (string) $taxonomy );
		}
	}

	/**
	 * Render post types section description.
	 *
	 * @return void
	 */
	public function render_post_types_section(): void {
		echo '<p>' . esc_html__( 'Select which post types should have drag-and-drop sorting enabled.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render post types checkboxes.
	 *
	 * @return void
	 */
	public function render_post_types_field(): void {
		$options        = get_option( 'scporder_options', [] );
		$saved_objects  = isset( $options['objects'] ) && is_array( $options['objects'] ) ? $options['objects'] : [];
		$post_types_args = apply_filters(
			'scpo_post_types_args',
			[
				'show_ui'      => true,
				'show_in_menu' => true,
			],
			$options
		);
		$post_types = get_post_types( $post_types_args, 'objects' );

		// Tells sanitize_options() this save came from the form, where an
		// unchecked checkbox is absent rather than false.
		echo '<input type="hidden" name="scporder_options[_scpo_form]" value="1" />';
		echo '<fieldset>';
		echo '<legend class="screen-reader-text"><span>' . esc_html__( 'Post Types', 'simple-custom-post-order' ) . '</span></legend>';

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type->name ) {
				continue;
			}

			$checked = in_array( $post_type->name, $saved_objects, true );
			printf(
				'<label><input type="checkbox" name="scporder_options[objects][]" value="%s" %s /> %s</label><br />',
				esc_attr( $post_type->name ),
				checked( $checked, true, false ),
				esc_html( $post_type->label )
			);
		}

		echo '</fieldset>';
	}

	/**
	 * Render taxonomies section description.
	 *
	 * @return void
	 */
	public function render_taxonomies_section(): void {
		echo '<p>' . esc_html__( 'Select which taxonomies should have drag-and-drop sorting enabled.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render taxonomies checkboxes.
	 *
	 * @return void
	 */
	public function render_taxonomies_field(): void {
		$options    = get_option( 'scporder_options', [] );
		$saved_tags = isset( $options['tags'] ) && is_array( $options['tags'] ) ? $options['tags'] : [];
		$taxonomies = get_taxonomies( [ 'show_ui' => true ], 'objects' );

		echo '<fieldset>';
		echo '<legend class="screen-reader-text"><span>' . esc_html__( 'Taxonomies', 'simple-custom-post-order' ) . '</span></legend>';

		foreach ( $taxonomies as $taxonomy ) {
			if ( 'post_format' === $taxonomy->name ) {
				continue;
			}

			$checked = in_array( $taxonomy->name, $saved_tags, true );
			printf(
				'<label><input type="checkbox" name="scporder_options[tags][]" value="%s" %s /> %s</label><br />',
				esc_attr( $taxonomy->name ),
				checked( $checked, true, false ),
				esc_html( $taxonomy->label )
			);
		}

		echo '</fieldset>';
	}

	/**
	 * Render drag-and-drop engine section description.
	 *
	 * @return void
	 */
	public function render_engine_section(): void {
		echo '<p>' . esc_html__( 'Choose how drag-and-drop reordering behaves. Saving works identically either way — only the interface differs.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render the drag-and-drop engine choice (Modern vs Classic).
	 *
	 * The stored choice is the default; a `scpo_use_sortablejs` filter added by
	 * a theme/plugin overrides it at runtime, which we surface to the admin.
	 *
	 * @return void
	 */
	public function render_engine_field(): void {
		$options = get_option( 'scporder_options', [] );
		$engine  = ( isset( $options['engine'] ) && 'classic' === $options['engine'] ) ? 'classic' : 'sortable';
		$forced  = has_filter( 'scpo_use_sortablejs' );

		echo '<fieldset>';
		echo '<legend class="screen-reader-text"><span>' . esc_html__( 'Sorting engine', 'simple-custom-post-order' ) . '</span></legend>';

		printf(
			'<label><input type="radio" name="scporder_options[engine]" value="sortable" %s /> %s</label><br />',
			checked( 'sortable', $engine, false ),
			esc_html__( 'Modern — smooth animation, touch & keyboard support, save feedback (recommended)', 'simple-custom-post-order' )
		);
		printf(
			'<label><input type="radio" name="scporder_options[engine]" value="classic" %s /> %s</label>',
			checked( 'classic', $engine, false ),
			esc_html__( 'Classic — legacy jQuery UI (use only if the modern engine causes a problem)', 'simple-custom-post-order' )
		);

		if ( $forced ) {
			echo '<p class="description">' . esc_html__( 'A theme or plugin is currently overriding this choice via the scpo_use_sortablejs filter, so the option above may not reflect what loads.', 'simple-custom-post-order' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Developers can override this per-site with the scpo_use_sortablejs filter.', 'simple-custom-post-order' ) . '</p>';
		}

		echo '</fieldset>';
	}

	/**
	 * Render the "show drag handle" toggle, with a live preview of the grip icon.
	 *
	 * This only controls the *visible* (mouse-hover) grip. Rows stay draggable
	 * from anywhere, and keyboard users can always reveal the handle by tabbing
	 * to a row — so turning this off never affects accessibility. Applies to the
	 * Modern (SortableJS) engine.
	 *
	 * @return void
	 */
	public function render_handle_field(): void {
		$options = get_option( 'scporder_options', [] );
		$show    = ! isset( $options['show_handle'] ) || '0' !== $options['show_handle'];

		// Static, trusted markup (no user input) — the same grip the script injects.
		$grip = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false" style="vertical-align:middle;fill:#787c82">'
			. '<circle cx="5" cy="3" r="1.5"/><circle cx="11" cy="3" r="1.5"/>'
			. '<circle cx="5" cy="8" r="1.5"/><circle cx="11" cy="8" r="1.5"/>'
			. '<circle cx="5" cy="13" r="1.5"/><circle cx="11" cy="13" r="1.5"/></svg>';

		echo '<fieldset><label>';
		printf(
			'<input type="checkbox" name="scporder_options[show_handle]" value="1" %s /> ',
			checked( $show, true, false )
		);
		echo $grip . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static, trusted SVG icon.
		echo esc_html__( 'Show this drag handle when hovering a row', 'simple-custom-post-order' );
		echo '</label>';
		echo '<p class="description">'
			. esc_html__( 'Rows stay draggable from anywhere — this just adds the grip icon as a hover cue. Keyboard users can always reveal the handle by tabbing to a row, so turning this off does not affect accessibility. Applies to the Modern engine.', 'simple-custom-post-order' )
			. '</p></fieldset>';
	}

	/**
	 * Render advanced section description.
	 *
	 * @return void
	 */
	public function render_advanced_section(): void {
		echo '<p>' . esc_html__( 'Configure advanced plugin options.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render advanced view checkbox.
	 *
	 * @return void
	 */
	public function render_advanced_view_field(): void {
		$options      = get_option( 'scporder_options', [] );
		$checked      = isset( $options['show_advanced_view'] ) && '1' === $options['show_advanced_view'];

		printf(
			'<label><input type="checkbox" name="scporder_options[show_advanced_view]" value="1" %s /> %s</label>',
			checked( $checked, true, false ),
			esc_html__( 'Show all registered post types (including hidden ones)', 'simple-custom-post-order' )
		);
		echo '<p class="description">' . esc_html__( 'Enable this to see post types that are normally hidden from the admin menu. For advanced users only.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render the "change the parent by dragging" toggle.
	 *
	 * @return void
	 */
	public function render_reparent_field(): void {
		$options = get_option( 'scporder_options', [] );
		$on      = isset( $options['allow_reparent'] ) && '1' === $options['allow_reparent'];

		printf(
			'<label><input type="checkbox" name="scporder_options[allow_reparent]" value="1" %s /> %s</label>',
			checked( $on, true, false ),
			esc_html__( 'Let me change an item’s parent by dragging it sideways', 'simple-custom-post-order' )
		);
		echo '<p class="description">' . esc_html__( 'On hierarchical post types (such as Pages) and taxonomies (such as Categories), drag a row to the right to nest it under the item above, or to the left to move it back out — the dashes in front of the title show where it will land. With the keyboard, grab a row and press the Right or Left arrow key. Moving a published page under another page changes its address (URL), and WordPress does not redirect the old address, so update any links to it. Off by default. Applies to the Modern engine. Developers can override with the scpo_allow_reparent filter.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render the "new items placement" choice (#45).
	 *
	 * @return void
	 */
	public function render_new_post_position_field(): void {
		$pos = $this->get_new_post_position();
		echo '<fieldset>';
		echo '<legend class="screen-reader-text"><span>' . esc_html__( 'New items', 'simple-custom-post-order' ) . '</span></legend>';
		printf(
			'<label><input type="radio" name="scporder_options[new_post_position]" value="bottom" %s /> %s</label><br />',
			checked( 'bottom', $pos, false ),
			esc_html__( 'Add to the bottom of the order', 'simple-custom-post-order' )
		);
		printf(
			'<label><input type="radio" name="scporder_options[new_post_position]" value="top" %s /> %s</label>',
			checked( 'top', $pos, false ),
			esc_html__( 'Add to the top of the order (default)', 'simple-custom-post-order' )
		);
		echo '<p class="description">' . esc_html__( 'Where a newly created item lands in the manual order of an enabled post type.', 'simple-custom-post-order' ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Render the optional "Order" column toggle (#76 / #89).
	 *
	 * @return void
	 */
	public function render_order_column_field(): void {
		$on = $this->is_order_column_enabled();
		printf(
			'<label><input type="checkbox" name="scporder_options[order_column]" value="1" %s /> %s</label>',
			checked( $on, true, false ),
			esc_html__( 'Show an editable “Order” number column on enabled post-type lists', 'simple-custom-post-order' )
		);
		echo '<p class="description">' . esc_html__( 'Adds a column where you can type an exact position — handy for jumping an item across paginated lists. Hide it any time via Screen Options. Off by default.', 'simple-custom-post-order' ) . '</p>';
	}

	/**
	 * Render the "who can reorder" role checkboxes (#95).
	 *
	 * @return void
	 */
	public function render_allowed_roles_field(): void {
		$selected = $this->get_allowed_roles();
		$roles    = function_exists( 'get_editable_roles' ) ? get_editable_roles() : [];
		echo '<fieldset>';
		echo '<legend class="screen-reader-text"><span>' . esc_html__( 'Who can reorder', 'simple-custom-post-order' ) . '</span></legend>';
		foreach ( $roles as $key => $role ) {
			printf(
				'<label><input type="checkbox" name="scporder_options[allowed_roles][]" value="%s" %s /> %s</label><br />',
				esc_attr( $key ),
				checked( in_array( $key, $selected, true ), true, false ),
				esc_html( translate_user_role( $role['name'] ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Restrict drag-and-drop reordering to these roles. A role ticked here can reorder every item in the lists it can open, including posts it cannot edit, such as other people\'s or (for Contributors) published ones. Leave all unchecked to let anyone who can edit posts reorder the items they can edit (default). This does not restrict the Order field in the editor and Quick Edit: anyone who can edit an item can change its position there. Developers can override with the scpo_capability filter.', 'simple-custom-post-order' ) . '</p>';
		echo '</fieldset>';
	}

	/* ---- 2.8.0 option helpers ---------------------------------------- */

	public function get_new_post_position(): string {
		$o = get_option( 'scporder_options', [] );
		return ( isset( $o['new_post_position'] ) && 'bottom' === $o['new_post_position'] ) ? 'bottom' : 'top';
	}

	public function is_order_column_enabled(): bool {
		$o = get_option( 'scporder_options', [] );
		return isset( $o['order_column'] ) && '1' === $o['order_column'];
	}

	public function get_allowed_roles(): array {
		$o = get_option( 'scporder_options', [] );
		return ( isset( $o['allowed_roles'] ) && is_array( $o['allowed_roles'] ) ) ? $o['allowed_roles'] : [];
	}

	/**
	 * Whether dragging may change an item's parent (setting + filter).
	 *
	 * @return bool
	 */
	public function reparent_enabled(): bool {
		$o  = get_option( 'scporder_options', [] );
		$on = isset( $o['allow_reparent'] ) && '1' === $o['allow_reparent'];

		/**
		 * Filters whether drag-and-drop may change an item's parent.
		 *
		 * @param bool $on Default derived from the saved setting.
		 */
		return (bool) apply_filters( 'scpo_allow_reparent', $on );
	}

	/**
	 * Whether the list screen being viewed is a hierarchical one (a page-like
	 * post type or a category-like taxonomy) — the only place a parent exists.
	 *
	 * @return bool
	 */
	private function screen_is_hierarchical(): bool {
		$screen = $this->current_sortable_screen();
		if ( null === $screen ) {
			return false;
		}
		return 'post' === $screen[0] ? is_post_type_hierarchical( $screen[1] ) : is_taxonomy_hierarchical( $screen[1] );
	}

	public function get_reorder_capability(): string {
		return (string) apply_filters( 'scpo_capability', 'edit_posts' );
	}

	/**
	 * Whether the current user may reorder: must hold the (filterable) capability
	 * and, if specific roles are configured, hold one of them (#95).
	 *
	 * @return bool
	 */
	public function scporder_user_can_reorder(): bool {
		if ( ! current_user_can( $this->get_reorder_capability() ) ) {
			return false;
		}
		$roles = $this->get_allowed_roles();
		if ( empty( $roles ) ) {
			return true;
		}
		// A network super admin usually holds no role on a subsite, so a role
		// list would otherwise lock them out of every site that sets one.
		if ( is_multisite() && is_super_admin() ) {
			return true;
		}
		return $this->user_has_granted_role();
	}

	/**
	 * Whether the current user holds a role ticked in "Who can reorder".
	 *
	 * False when no role is ticked: the default grants reordering to everyone
	 * with the reorder capability, which is not an explicit grant.
	 *
	 * @return bool
	 */
	private function user_has_granted_role(): bool {
		$roles = $this->get_allowed_roles();
		if ( empty( $roles ) ) {
			return false;
		}
		return (bool) array_intersect( $roles, (array) wp_get_current_user()->roles );
	}

	/**
	 * Object-level authorization for the post reorder AJAX handlers.
	 *
	 * scporder_user_can_reorder() gates *access* to the endpoints; this is the
	 * per-object counterpart that stops a user holding the broad reorder
	 * capability from forging arbitrary IDs (an IDOR). The post must exist,
	 * belong to an enabled sortable post type, and be editable by the current
	 * user under that type's own capabilities — so e.g. someone who can edit
	 * posts but not pages cannot reorder pages.
	 *
	 * A role ticked in "Who can reorder" is itself the permission to change the
	 * order (not the content) of any row in a list that role can open (see
	 * user_may_reorder_listed_post()). Without that, a Contributor or Author
	 * ticked there was refused every drag on the All view, because the dragged
	 * page always holds posts they cannot edit — published ones, or other
	 * people's. Changing a parent still requires edit_post on the moved row
	 * (apply_post_parent_moves()), since that changes the item's URL.
	 *
	 * @param int        $post_id Post ID.
	 * @param array|null $objects Enabled post types; fetched when null.
	 * @return bool
	 */
	private function scporder_user_can_edit_post( int $post_id, ?array $objects = null ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( null === $objects ) {
			$objects = $this->get_scporder_options_objects();
		}
		if ( ! in_array( $post->post_type, $objects, true ) ) {
			return false;
		}
		return current_user_can( 'edit_post', $post_id ) || $this->user_may_reorder_listed_post( $post );
	}

	/**
	 * Whether a role ticked in "Who can reorder" lets the current user reorder a
	 * post they cannot edit: they must be able to open the type's list screen,
	 * and the post must be a row that screen shows them — an orderable status,
	 * and for a private status (others' private posts) read access to it,
	 * exactly as WP_Query filters private rows on the "All" view.
	 *
	 * @param WP_Post $post Post of an enabled type.
	 * @return bool
	 */
	private function user_may_reorder_listed_post( WP_Post $post ): bool {
		if ( ! $this->user_has_granted_role() ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! current_user_can( $type->cap->edit_posts ) ) {
			return false;
		}
		if ( ! in_array( $post->post_status, $this->order_post_statuses(), true ) ) {
			return false;
		}
		$status = get_post_status_object( $post->post_status );
		if ( $status && $status->private ) {
			return current_user_can( 'read_post', $post->ID );
		}
		return true;
	}

	/**
	 * Object-level authorization for the term reorder AJAX handler.
	 *
	 * The term counterpart of scporder_user_can_edit_post(): the term must
	 * exist, belong to an enabled sortable taxonomy, and the user must hold that
	 * taxonomy's manage_terms capability — the same capability WordPress requires
	 * to reach the term-list screen where reordering happens.
	 *
	 * @param int        $term_id Term ID.
	 * @param array|null $tags    Enabled taxonomies; fetched when null.
	 * @return bool
	 */
	private function scporder_user_can_edit_term( int $term_id, ?array $tags = null ): bool {
		if ( $term_id <= 0 ) {
			return false;
		}
		$term = get_term( $term_id );
		if ( ! $term instanceof WP_Term ) {
			return false;
		}
		if ( null === $tags ) {
			$tags = $this->get_scporder_options_tags();
		}
		if ( ! in_array( $term->taxonomy, $tags, true ) ) {
			return false;
		}
		$taxonomy = get_taxonomy( $term->taxonomy );
		if ( ! $taxonomy ) {
			return false;
		}
		return current_user_can( $taxonomy->cap->manage_terms );
	}

	/**
	 * Whether the current user may reorder every one of the submitted rows.
	 *
	 * The number of IDs in a request is not limited (a page tree can be long), so
	 * rows are loaded and checked 100 at a time, stopping at the first refusal.
	 * Loading them all up front let anyone who can reorder make the server fetch
	 * as many full rows as a request body can name, only to be refused.
	 *
	 * @param int[] $ids      Post or term IDs.
	 * @param bool  $is_posts True for posts, false for terms.
	 * @return bool
	 */
	private function user_can_reorder_rows( array $ids, bool $is_posts ): bool {
		$enabled = $is_posts ? $this->get_scporder_options_objects() : $this->get_scporder_options_tags();

		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			if ( $is_posts ) {
				_prime_post_caches( $chunk, false, false );
			} else {
				_prime_term_caches( $chunk, false );
			}
			foreach ( $chunk as $id ) {
				$allowed = $is_posts ? $this->scporder_user_can_edit_post( $id, $enabled ) : $this->scporder_user_can_edit_term( $id, $enabled );
				if ( ! $allowed ) {
					return false;
				}
			}
		}
		return true;
	}

	/* ---- #45: placement of newly created items ----------------------- */

	/**
	 * Place a newly created item at the top or bottom of its post type's order.
	 * Runs only once — while the item still has the default menu_order of 0.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 * @return void
	 */
	public function scporder_place_new_post( $post_id, $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( in_array( $post->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, $this->get_scporder_options_objects(), true ) ) {
			return;
		}
		if ( 0 !== (int) $post->menu_order ) {
			return; // already placed / ordered
		}

		global $wpdb;

		// Both branches move exactly one row: the new post is placed just outside
		// the current range rather than shifting every sibling to make room.
		//
		// 'top' used to run `menu_order = menu_order + 1` across the whole post
		// type, which cost an O(N) write on every publish and — being a raw query —
		// left all N shifted rows stale in a persistent object cache (PR #154).
		// Writing MIN - 1 gets the same placement from a single-row update, so the
		// clean_post_cache() below is complete on its own. Gaps and negatives are
		// fine: every read sorts on the raw value, and refresh() normalises the
		// type back to 1..N the next time its list screen is rendered.
		$to_top = ( 'top' === $this->get_new_post_position() );

		// $aggregate is one of two hard-coded literals, never user input; every
		// value in the statement is still bound through prepare().
		$aggregate    = $to_top ? 'MIN' : 'MAX';
		$statuses     = $this->order_post_statuses();
		$placeholders = $this->order_post_statuses_placeholders();
		$sql          = "SELECT $aggregate(menu_order) FROM $wpdb->posts
			WHERE post_type = %s AND ID <> %d AND post_status IN ($placeholders)";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built above from a hard-coded aggregate and a generated %s list; it is prepared right here.
		$boundary = $wpdb->get_var( $wpdb->prepare( $sql, array_merge( [ $post->post_type, $post_id ], $statuses ) ) );

		if ( null === $boundary ) {
			$menu_order = 1; // No siblings yet — first item of the type starts the sequence.
		} else {
			$menu_order = $to_top ? (int) $boundary - 1 : (int) $boundary + 1;
		}

		// menu_order 0 is this handler's "not yet placed" sentinel (see the guard
		// above), so never write it — a post landing on 0 would be re-placed on
		// every subsequent save. Stepping past it keeps the post at the top.
		if ( 0 === $menu_order ) {
			$menu_order = $to_top ? -1 : 1;
		}

		$wpdb->update( $wpdb->posts, [ 'menu_order' => $menu_order ], [ 'ID' => $post_id ] );
		clean_post_cache( $post_id );
	}

	/* ---- #76 / #89: optional numeric "Order" column ------------------ */

	/**
	 * Register the Order column + assets on enabled list screens, gated by the
	 * setting and the reorder capability.
	 *
	 * @return void
	 */
	public function setup_order_column(): void {
		if ( ! $this->is_order_column_enabled() || ! $this->scporder_user_can_reorder() ) {
			return;
		}
		foreach ( $this->get_scporder_options_objects() as $type ) {
			$type = sanitize_key( $type );
			// The numeric column does a flat renumber, which would fight the page
			// tree on hierarchical types. Proper hierarchical ordering is #58 (2.9.0).
			if ( is_post_type_hierarchical( $type ) ) {
				continue;
			}
			add_filter( "manage_edit-{$type}_columns", [ $this, 'add_order_column' ] );
			add_action( "manage_{$type}_posts_custom_column", [ $this, 'render_order_column' ], 10, 2 );
		}
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_order_column_assets' ] );
	}

	public function add_order_column( array $columns ): array {
		$columns['scpo_order'] = __( 'Order', 'simple-custom-post-order' );
		return $columns;
	}

	public function render_order_column( string $column, int $post_id ): void {
		if ( 'scpo_order' !== $column ) {
			return;
		}

		$order = (int) get_post_field( 'menu_order', $post_id );

		// `scpo_set_position` checks this specific row (2.8.3), but the column
		// itself is registered off the broad reorder capability. Where the two
		// disagree — most often a CPT registered with a custom `capability_type`
		// and no `map_meta_cap`, so even administrators fail the meta-cap check —
		// an editable input would render and then reject every save. Show the
		// number read-only instead of a control that cannot work.
		if ( ! $this->scporder_user_can_edit_post( $post_id ) ) {
			printf(
				'<span class="scpo-order-static" title="%s">%d</span>',
				esc_attr__( 'You do not have permission to reorder this item.', 'simple-custom-post-order' ),
				(int) $order
			);
			return;
		}

		printf(
			'<input type="number" class="scpo-order-input small-text" value="%d" min="1" step="1" data-id="%d" aria-label="%s" />',
			(int) $order,
			(int) $post_id,
			esc_attr__( 'Set position', 'simple-custom-post-order' )
		);
	}

	public function enqueue_order_column_assets( $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		$type = ( isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
		// Hierarchical types get no column (setup_order_column()), so no script.
		if ( ! in_array( $type, $this->get_scporder_options_objects(), true ) || is_post_type_hierarchical( $type ) ) {
			return;
		}
		$suffix = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) ? '' : '.min';
		wp_enqueue_script( 'scpo-order-column', SCPORDER_URL . "/assets/scporder-order-column{$suffix}.js", [], SCPORDER_VERSION, true );
		wp_localize_script( 'scpo-order-column', 'scpoOrderCol', [
			'ajax_url' => $this->get_ajax_url(),
			'nonce'    => wp_create_nonce( 'scporder_nonce_action' ),
			// `error` is the last-resort fallback. The script prefers the server's
			// own message, and uses the two specific strings below where it can tell
			// the failure apart — one generic alert for every cause made these
			// reports impossible to diagnose from the user's description.
			'error'    => __( 'Couldn’t update the order — please try again.', 'simple-custom-post-order' ),
			'expired'  => __( 'Your session expired and the order wasn’t saved. Please reload the page and try again.', 'simple-custom-post-order' ),
			'network'  => __( 'Couldn’t reach the server, so the order wasn’t saved. Check your connection and try again.', 'simple-custom-post-order' ),
		] );
		add_action( 'admin_print_styles', [ $this, 'print_order_column_style' ] );
	}

	public function print_order_column_style(): void {
		echo '<style>.column-scpo_order{width:70px}.scpo-order-input{width:58px}.scpo-order-input.is-saving{opacity:.5;pointer-events:none}.scpo-order-static{color:#646970;cursor:help}</style>';
	}

	/**
	 * Move a post to an absolute position in its post type's order. Independent
	 * of list pagination — the position is absolute across the whole type.
	 *
	 * @return void
	 */
	public function scpo_ajax_set_position(): void {
		check_ajax_referer( 'scporder_nonce_action', 'nonce' );

		if ( ! $this->scporder_user_can_reorder() ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
		}

		$post_id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$position = isset( $_POST['position'] ) ? absint( $_POST['position'] ) : 0;
		$post     = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || ! in_array( $post->post_type, $this->get_scporder_options_objects(), true ) || is_post_type_hierarchical( $post->post_type ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid item.', 'simple-custom-post-order' ) ] );
		}

		// Object-level authorization: holding the reorder capability is not enough,
		// the user must be able to edit this specific post, or reorder it through a
		// "Who can reorder" role (defense against IDOR).
		if ( ! $this->scporder_user_can_edit_post( $post_id ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
		}

		if ( $position < 1 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid position.', 'simple-custom-post-order' ) ] );
		}

		global $wpdb;
		$statuses     = $this->order_post_statuses();
		$placeholders = $this->order_post_statuses_placeholders();
		$order_by     = $this->post_order_by( $post->post_type );
		$rows         = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- generated %s list plus a hard-coded ORDER BY literal; values bound here.
			$wpdb->prepare(
				"SELECT ID, menu_order FROM $wpdb->posts
				WHERE post_type = %s AND post_status IN ($placeholders)
				ORDER BY $order_by",
				array_merge( [ $post->post_type ], $statuses )
			),
			ARRAY_N
		);
		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			wp_send_json_error( [ 'message' => __( 'Could not read the current order. Please try again.', 'simple-custom-post-order' ) ], 500 );
		}
		$ids = array_map( 'intval', array_column( $rows, 0 ) );
		if ( ! in_array( $post_id, $ids, true ) ) {
			wp_send_json_error( [ 'message' => __( 'The list has changed. Reload it before reordering.', 'simple-custom-post-order' ) ], 409 );
		}

		if ( isset( $_POST['original_position'] ) ) {
			$original = $_POST['original_position'];
			$current_values = array_column( $rows, 1, 0 );
			if ( ! is_string( $original ) || ! preg_match( '/^-?[0-9]+$/D', $original ) ) {
				wp_send_json_error( [ 'message' => __( 'Invalid position.', 'simple-custom-post-order' ) ], 400 );
			}
			if ( (int) $original !== (int) $current_values[ $post_id ] && array_search( $post_id, $ids, true ) + 1 !== min( $position, count( $ids ) ) ) {
				wp_send_json_error( [ 'message' => $this->order_conflict()->get_error_message(), 'reload' => true ], 409 );
			}
		}

		// Pull the post out, then splice it in at the requested 1-based position.
		$ids    = array_values( array_diff( $ids, [ $post_id ] ) );
		$target = min( $position, count( $ids ) + 1 ) - 1;
		array_splice( $ids, $target, 0, [ $post_id ] );

		// Batched, and only the rows whose number actually changes — this used to
		// be one UPDATE plus one clean_post_cache() per row of the whole type, so
		// a single typed position on a 20,000-product store cost 40,000 queries
		// and could time out half-way through, leaving duplicates. Ties are broken
		// the same way as refresh() and seeding.
		$result = $this->renumber_rows( $wpdb->posts, 'ID', 'menu_order', $ids, '', array_column( $rows, 1, 0 ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message(), 'reload' => true ], 'scpo_order_conflict' === $result->get_error_code() ? 409 : 500 );
		}

		do_action( 'scp_update_menu_order' );
		wp_send_json_success( [ 'message' => __( 'Order updated.', 'simple-custom-post-order' ) ] );
	}

	/**
	 * Whether previous/next adjacent-post links should be reversed relative to
	 * the manual order.
	 *
	 * "Previous/next" under manual ordering is inherently ambiguous. The default
	 * (false, the #146 behaviour since 2.7.2) treats "previous" as the item
	 * *before* the current one in the arranged order and "next" as the item
	 * *after* — the natural reading for sequential content (chapters, lessons,
	 * steps). Sites/themes built around WordPress's native chronological
	 * convention expect the opposite (the pre-2.7.2 direction); flip them back
	 * with this filter without touching the theme's template tags. (#146)
	 *
	 * @return bool
	 */
	private function scporder_adjacent_reversed(): bool {
		return (bool) apply_filters( 'scpo_reverse_adjacent_posts', false );
	}

	/**
	 * Rewrite the adjacent-post WHERE so previous/next walk menu_order.
	 *
	 * Modern WP builds a compound clause with a date/ID tiebreaker, e.g.
	 *   (p.post_date < 'X' OR (p.post_date = 'X' AND p.ID < N))
	 * We strip that tiebreaker, then swap the remaining date comparison for the
	 * menu_order equivalent — with its own ID tiebreaker. Without one, the
	 * strict `<`/`>` on menu_order skipped every post sharing the current
	 * post's number (a copy made by a duplicate-post plugin, two items created
	 * at the same moment) until the list screen next renumbered the type.
	 * "Previous" = the item immediately before this one in the manual order (#146).
	 *
	 * @param mixed        $where          WHERE clause.
	 * @param bool         $in_same_term   Unused.
	 * @param array|string $excluded_terms Unused.
	 * @param string       $taxonomy       Unused.
	 * @param WP_Post|null $post           Post navigated from (WP 4.4+).
	 * @return string
	 */
	public function scporder_previous_post_where( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = '', $post = null ): string {
		return $this->adjacent_where( $where, $post, true );
	}

	/**
	 * @param mixed        $order_by ORDER BY clause.
	 * @param WP_Post|null $post     Post navigated from (WP 4.4+).
	 * @return string
	 */
	public function scporder_previous_post_sort( $order_by, $post = null ): string {
		return $this->adjacent_sort( $order_by, $post, true );
	}

	/**
	 * "Next" = the item immediately after this one in the manual order (#146).
	 *
	 * @param mixed        $where          WHERE clause.
	 * @param bool         $in_same_term   Unused.
	 * @param array|string $excluded_terms Unused.
	 * @param string       $taxonomy       Unused.
	 * @param WP_Post|null $post           Post navigated from (WP 4.4+).
	 * @return string
	 */
	public function scporder_next_post_where( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = '', $post = null ): string {
		return $this->adjacent_where( $where, $post, false );
	}

	/**
	 * @param mixed        $order_by ORDER BY clause.
	 * @param WP_Post|null $post     Post navigated from (WP 4.4+).
	 * @return string
	 */
	public function scporder_next_post_sort( $order_by, $post = null ): string {
		return $this->adjacent_sort( $order_by, $post, false );
	}

	/**
	 * The post adjacent-post navigation starts from, when its type is sorted by
	 * this plugin. Prefers the post core passes to the filter over the global.
	 *
	 * @param mixed $post Post passed to the filter, if any.
	 * @return WP_Post|null
	 */
	private function adjacent_sortable_post( $post ): ?WP_Post {
		if ( ! $post instanceof WP_Post ) {
			$post = get_post();
		}
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, $this->get_scporder_options_objects(), true ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Whether the requested link points *before* the current post in the manual
	 * order: "previous" does, "next" doesn't — unless the scpo_reverse_adjacent_posts
	 * filter swaps them.
	 *
	 * @param bool $previous Whether this is the previous-post query.
	 * @return bool
	 */
	private function adjacent_points_before( bool $previous ): bool {
		return $previous !== $this->scporder_adjacent_reversed();
	}

	/**
	 * @param mixed $where    WHERE clause from core.
	 * @param mixed $post     Post passed to the filter, if any.
	 * @param bool  $previous Whether this is the previous-post query.
	 * @return string
	 */
	private function adjacent_where( $where, $post, bool $previous ): string {
		$where = (string) $where;
		$post  = $this->adjacent_sortable_post( $post );
		if ( null === $post ) {
			return $where;
		}

		$operator  = $this->adjacent_points_before( $previous ) ? '<' : '>';
		$condition = sprintf(
			'(p.menu_order %1$s %2$d OR (p.menu_order = %2$d AND p.ID %1$s %3$d))',
			$operator,
			(int) $post->menu_order,
			(int) $post->ID
		);

		$where = preg_replace( "/\s+OR\s+\(\s*p\.post_date = '[^']*'\s+AND\s+p\.ID [<>] \d+\s*\)/i", '', $where );
		return (string) preg_replace( "/p\.post_date [<>] '[^']*'/i", $condition, (string) $where, 1 );
	}

	/**
	 * @param mixed $order_by ORDER BY clause from core.
	 * @param mixed $post     Post passed to the filter, if any.
	 * @param bool  $previous Whether this is the previous-post query.
	 * @return string
	 */
	private function adjacent_sort( $order_by, $post, bool $previous ): string {
		if ( null === $this->adjacent_sortable_post( $post ) ) {
			return (string) $order_by;
		}

		$direction = $this->adjacent_points_before( $previous ) ? 'DESC' : 'ASC';
		return "ORDER BY p.menu_order $direction, p.ID $direction LIMIT 1";
	}

	/**
	 * Apply the manual order to post queries for enabled post types.
	 *
	 * @param WP_Query $wp_query Query being set up.
	 * @return void
	 */
	public function scporder_pre_get_posts( $wp_query ): void {
		// Explicit opt-out for this query, including get_posts()' injected defaults.
		if ( ! $wp_query instanceof WP_Query || $wp_query->get( 'scpo_ignore_custom_order' ) ) {
			return;
		}

		$objects = $this->get_scporder_options_objects();

		if ( empty( $objects ) ) {
			return;
		}

		$is_admin = is_admin() && ! wp_doing_ajax();

		/*
		 * Skip our ordering during a genuine search.
		 *
		 * Outside the admin the query's own is_search() is the signal. (It used
		 * to be the global is_search(), which describes the *main* query: every
		 * secondary query on a search results page lost the manual order, a
		 * search run by a live-search plugin was forced out of relevance order,
		 * and queries running before the main one triggered a "called
		 * incorrectly" notice.) In the admin is_search() is not reliable:
		 * WordPress marks a query as a search whenever the `s` var is merely
		 * *present*, and the Posts list screen's filter form — the "All dates"
		 * and category dropdowns — always submits an empty `s=` alongside the
		 * (empty) search box. So in the admin, bail only on a *non-empty* search
		 * term. (#153)
		 */
		if ( ( $is_admin && '' !== (string) $wp_query->get( 's' ) ) || ( ! $is_admin && $wp_query->is_search() ) ) {
			return;
		}

		if ( $is_admin ) {
			if ( isset( $wp_query->query['post_type'] ) && ! isset( $_GET['orderby'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( is_string( $wp_query->query['post_type'] ) && in_array( $wp_query->query['post_type'], $objects, true ) ) {
					if ( ! $wp_query->get( 'orderby' ) ) {
						$wp_query->set( 'orderby', 'menu_order' );
					}
					// Core sorts the Drafts and Pending list views by last-modified
					// date and expects its default direction (most recent first);
					// forcing ASC there turned that upside down. Every other admin
					// query keeps the long-standing ASC default.
					$core_modified_view = $wp_query->is_main_query() && 'modified' === $wp_query->get( 'orderby' );
					if ( ! $wp_query->get( 'order' ) && ! $core_modified_view ) {
						$wp_query->set( 'order', 'ASC' );
					}
				}
			}
			return;
		}

		$active = false;

		if ( isset( $wp_query->query['post_type'] ) ) {
			if ( ! is_array( $wp_query->query['post_type'] ) ) {
				if ( in_array( $wp_query->query['post_type'], $objects, true ) ) {
					$active = true;
				}
			}
		} elseif ( in_array( 'post', $objects, true ) ) {
			$active = true;
		}

		if ( ! $active ) {
			return;
		}

		if ( isset( $wp_query->query['suppress_filters'] ) ) {
			// get_posts() always passes suppress_filters, and always passes its
			// own defaults — orderby=date, order=DESC — so neither an unordered
			// call nor a missing `order` can be told apart from an explicit one.
			// The default date sort gets the manual order, and the default DESC
			// is flipped to ASC, as it always has been: get_posts( orderby=title )
			// without an order has meant A→Z on these sites for years.
			//
			// The exception is an explicit sort on a date column. DESC is what
			// "latest first" means there, and flipping it made
			// wp_get_recent_posts() (orderby=post_date, order=DESC) return the
			// *oldest* posts.
			$orderby = $wp_query->get( 'orderby' );
			if ( 'date' === $orderby ) {
				$wp_query->set( 'orderby', 'menu_order' );
				$orderby = 'menu_order';
			}
			$is_date_sort = is_string( $orderby ) && in_array( strtolower( $orderby ), [ 'post_date', 'modified', 'post_modified' ], true );
			if ( ! $is_date_sort && 'DESC' === strtoupper( (string) $wp_query->get( 'order' ) ) ) {
				$wp_query->set( 'order', 'ASC' );
			}
		} else {
			if ( ! $wp_query->get( 'orderby' ) ) {
				$wp_query->set( 'orderby', 'menu_order' );
			}
			if ( ! $wp_query->get( 'order' ) ) {
				$wp_query->set( 'order', 'ASC' );
			}
		}
	}

	/**
	 * Whether a term query's orderby is one the manual order replaces.
	 *
	 * The defaults (`name` for get_terms()/wp_get_object_terms(), `id` for
	 * wp_dropdown_categories()) and the other plain-field sorts have always
	 * been replaced, and still are. Orderings that carry meaning of their own
	 * are now respected: `count` (tag clouds and the editor's "most used"
	 * tags showed arbitrary terms, since only the first N by manual order were
	 * ever fetched), `include` (PR #67), `slug__in` / `name__in`, `parent`,
	 * `term_taxonomy_id`, meta sorts and `none` — except WooCommerce's
	 * menu-order meta sort, which is a request for the manual order.
	 *
	 * @param array $args Term query args.
	 * @return bool
	 */
	private function is_replaceable_term_orderby( array $args ): bool {
		// WooCommerce turns a "menu order" term query (the default for product
		// categories and attributes) into `meta_value_num` on its own `order` meta
		// in pre_get_terms, flagging it with force_menu_order_sort. That query
		// asked for the manual order, so on a taxonomy sorted here it gets ours —
		// as it always did before 2.8.9.
		if ( $this->is_woocommerce_order_request( $args ) ) {
			return true;
		}
		if ( ! isset( $args['orderby'] ) ) {
			return true;
		}
		if ( ! is_string( $args['orderby'] ) ) {
			return false;
		}
		return in_array( strtolower( trim( $args['orderby'] ) ), [ '', 'name', 'id', 'term_id', 'slug', 'term_group', 'description', 'term_order', 'menu_order' ], true );
	}

	/**
	 * Whether a term query asks for WooCommerce's manual order.
	 *
	 * Either WooCommerce rewrote a "menu order" query and flagged it with
	 * force_menu_order_sort, or the caller asked for WooCommerce's `order` term
	 * meta directly on one of its sortable taxonomies — the legacy Product
	 * Categories widget does that for "Category order". Since 2.8.12 that meta
	 * is no longer updated (WooCommerce's sorter is unloaded on our lists), so
	 * such a query must get our order or it shows a stale one.
	 *
	 * @param array $args Term query args.
	 * @return bool
	 */
	private function is_woocommerce_order_request( array $args ): bool {
		if ( ! empty( $args['force_menu_order_sort'] ) ) {
			return true;
		}
		if ( ! isset( $args['meta_key'], $args['orderby'] ) || 'order' !== $args['meta_key'] || ! is_string( $args['orderby'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( trim( $args['orderby'] ) ), [ 'meta_value_num', 'meta_value' ], true ) ) {
			return false;
		}
		$taxonomies = array_filter( (array) ( $args['taxonomy'] ?? [] ) );
		if ( ! $taxonomies ) {
			return false;
		}
		$sortable = (array) apply_filters( 'woocommerce_sortable_taxonomies', [ 'product_cat' ] );
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! is_string( $taxonomy ) || ( ! in_array( $taxonomy, $sortable, true ) && 0 !== strpos( $taxonomy, 'pa_' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the admin user clicked a list-table column to sort by it, which
	 * always wins over the manual order.
	 *
	 * @return bool
	 */
	private function is_admin_column_sort(): bool {
		return is_admin() && ! wp_doing_ajax() && isset( $_GET['orderby'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Put term_order first in the SQL of term queries for enabled taxonomies.
	 *
	 * This used to be skipped for every admin page, relying on the PHP re-sort
	 * below instead. That re-sort only sees the rows SQL already returned, so
	 * on a paginated tag list page 1 held the first 20 tags *alphabetically*,
	 * shuffled into manual order — the wrong 20 terms, which is what the user
	 * then dragged. Only an explicit column sort is exempt now.
	 *
	 * @param mixed $orderby    ORDER BY clause (without the keyword).
	 * @param mixed $args       Term query args.
	 * @param mixed $taxonomies Unused.
	 * @return string
	 */
	public function scporder_get_terms_orderby( $orderby, $args = array(), $taxonomies = null ): string {
		$orderby = (string) $orderby;
		$args    = is_array( $args ) ? $args : array();

		if ( $this->is_admin_column_sort() || ! $this->is_replaceable_term_orderby( $args ) || ! $this->term_ordering_available() ) {
			return $orderby;
		}

		$tags = $this->get_scporder_options_tags();

		if ( empty( $tags ) || ! isset( $args['taxonomy'] ) ) {
			return $orderby;
		}

		// Apply our ordering if ANY queried taxonomy is sortable — not just the
		// first one — and keep the caller's orderby as a fallback tiebreaker (PR #104).
		$taxonomies = array_map( 'strval', (array) $args['taxonomy'] );
		if ( empty( array_intersect( $taxonomies, $tags ) ) ) {
			return $orderby;
		}

		return '' !== $orderby ? 't.term_order, ' . $orderby : 't.term_order';
	}

	/**
	 * Core parses meta ordering after get_terms_orderby, replacing its result.
	 * Restore our primary sort after WooCommerce's terms_clauses callback (99).
	 * This also covers ID-only and limited queries, which PHP cannot re-sort.
	 */
	public function scporder_terms_clauses( array $clauses, array $taxonomies, array $args ): array {
		if ( ! $this->is_woocommerce_order_request( $args ) || empty( $clauses['orderby'] ) ) { return $clauses; }
		$orderby = preg_replace( '/^ORDER BY\s+/i', '', $clauses['orderby'] );
		if ( preg_match( '/(?:^|,)\s*t\.term_order\b/i', $orderby ) ) { return $clauses; }
		$sorted = $this->scporder_get_terms_orderby( $orderby, $args, $taxonomies );
		if ( $sorted !== $orderby ) { $clauses['orderby'] = 'ORDER BY ' . $sorted; }
		return $clauses;
	}

	/**
	 * Filter callback for `wp_get_object_terms` (passes $args as the 4th argument).
	 *
	 * @param mixed $terms       Terms (array of objects, IDs, etc.).
	 * @param mixed $object_ids  Unused.
	 * @param mixed $taxonomies  Unused.
	 * @param array $args        Query args.
	 * @return mixed
	 */
	public function scporder_get_object_terms( $terms, $object_ids = null, $taxonomies = null, $args = array() ) {
		return $this->sort_terms_by_order( $terms, is_array( $args ) ? $args : array() );
	}

	/**
	 * Filter callback for `get_terms` (passes $args as the 3rd argument).
	 *
	 * @param mixed $terms      Terms.
	 * @param mixed $taxonomies Unused.
	 * @param array $args       Query args.
	 * @return mixed
	 */
	public function scporder_get_terms( $terms, $taxonomies = null, $args = array() ) {
		return $this->sort_terms_by_order( $terms, is_array( $args ) ? $args : array() );
	}

	/**
	 * Filter callback for `get_the_terms`, whose per-post relationship cache is
	 * not cleared by a term reorder.
	 *
	 * @param mixed $terms Terms, false or WP_Error.
	 * @return mixed
	 */
	public function scporder_get_the_terms( $terms ) {
		return $this->sort_terms_by_order( $terms, array() );
	}

	/**
	 * Re-sort returned terms by term_order, unless the caller asked for a specific
	 * order. Shared by the term filter callbacks above.
	 *
	 * @param mixed $terms Terms as returned by core.
	 * @param array $args  Query args.
	 * @return mixed
	 */
	private function sort_terms_by_order( $terms, array $args ) {
		if ( ! is_array( $terms ) || count( $terms ) < 2 ) {
			return $terms;
		}

		if ( $this->is_admin_column_sort() || ! $this->is_replaceable_term_orderby( $args ) || ! $this->term_ordering_available() ) {
			return $terms;
		}

		$tags = $this->get_scporder_options_tags();

		foreach ( $terms as $term ) {
			if ( ! is_object( $term ) || ! isset( $term->taxonomy ) || ! in_array( $term->taxonomy, $tags, true ) ) {
				return $terms;
			}
		}

		// Stable on every PHP version (usort() only became stable in PHP 8.0):
		// terms sharing a term_order keep the order SQL returned them in.
		$decorated = [];
		foreach ( array_values( $terms ) as $i => $term ) {
			$decorated[] = [ $i, $term ];
		}
		usort(
			$decorated,
			function ( $a, $b ) {
				return $this->taxcmp( $a[1], $b[1] ) ?: $a[0] <=> $b[0];
			}
		);

		return array_column( $decorated, 1 );
	}


	public function taxcmp( object $a, object $b ): int {
		return (int) ( $a->term_order ?? 0 ) <=> (int) ( $b->term_order ?? 0 );
	}

	public function get_scporder_options_objects(): array {
		$scporder_options = get_option( 'scporder_options', [] );
		return isset( $scporder_options['objects'] ) && is_array( $scporder_options['objects'] )
			? $scporder_options['objects']
			: [];
	}

	public function get_scporder_options_tags(): array {
		$scporder_options = get_option( 'scporder_options', [] );
		return isset( $scporder_options['tags'] ) && is_array( $scporder_options['tags'] )
			? $scporder_options['tags']
			: [];
	}


	/**
	 * Reset Order (AJAX): set menu_order back to 0 for the chosen post types and
	 * stop sorting them. Taxonomies cannot be reset here.
	 *
	 * @return void
	 */
	public function scpo_ajax_reset_order(): void {
		global $wpdb;

		check_ajax_referer( 'scpo-reset-order', 'scpo_security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'simple-custom-post-order' ) ], 403 );
		}

		$items = ( isset( $_POST['items'] ) && is_array( $_POST['items'] ) )
			? array_map( 'sanitize_key', array_filter( wp_unslash( $_POST['items'] ), 'is_string' ) )
			: [];

		// Only the post types the Reset form offers — this used to accept any
		// string, e.g. nav_menu_item.
		$items = array_values( array_intersect( $items, $this->resettable_post_types() ) );

		if ( empty( $items ) ) {
			wp_send_json_error( [ 'message' => __( 'No items selected.', 'simple-custom-post-order' ) ] );
		}

		$placeholders = implode( ', ', array_fill( 0, count( $items ), '%s' ) );

		// The rows being changed, so their cache entries can be dropped: a raw
		// UPDATE bypasses clean_post_cache(), which under a persistent object
		// cache left the old numbers in place after a reset.
		$ids = $wpdb->get_col(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- generated %s list, values bound here.
			$wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type IN ($placeholders) AND menu_order <> 0", $items )
		);

		if ( $wpdb->last_error || ! is_array( $ids ) ) {
			wp_send_json_error( [ 'message' => __( 'Failed to reset items.', 'simple-custom-post-order' ) ], 500 );
		}

		$result = $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- generated %s list, values bound here.
			$wpdb->prepare( "UPDATE $wpdb->posts SET `menu_order` = 0 WHERE `post_type` IN ($placeholders)", $items )
		);

		$this->invalidate_order_cache( $wpdb->posts, $ids );
		if ( false === $result ) {
			wp_send_json_error( [ 'message' => __( 'Failed to reset items.', 'simple-custom-post-order' ) ], 500 );
		}

		$scpo_options = get_option( 'scporder_options' );

		if ( is_array( $scpo_options ) && isset( $scpo_options['objects'] ) && is_array( $scpo_options['objects'] ) ) {
			$old_options = $scpo_options;
			$scpo_options['objects'] = array_values( array_diff( $scpo_options['objects'], $items ) );
			if ( $scpo_options !== $old_options && ! update_option( 'scporder_options', $scpo_options ) ) {
				wp_send_json_error( [ 'message' => __( 'Order values were reset, but sorting could not be disabled. Please try resetting again.', 'simple-custom-post-order' ) ], 500 );
			}
		}

		wp_send_json_success( [ 'message' => __( 'Items have been reset.', 'simple-custom-post-order' ) ] );
	}

	/**
	 * Post types offered by the Reset Order form (and accepted by its handler).
	 *
	 * @return string[]
	 */
	public function resettable_post_types(): array {
		$args = apply_filters(
			'scpo_post_types_args',
			[
				'show_ui'      => true,
				'show_in_menu' => true,
			],
			get_option( 'scporder_options', [] )
		);

		return array_values( array_diff( get_post_types( $args ), [ 'attachment' ] ) );
	}

	/**
	 * Remove WooCommerce's term sorter (product_cat, pa_*) where ours is loaded.
	 * Its handle column is hidden by WooCommerce's CSS until that script shows it.
	 */
	public function dequeue_competing_sorters(): void {
		wp_dequeue_script( 'woocommerce_term_ordering' );
	}

	/**
	 * Give enabled post types `page-attributes` support. The Query Loop block
	 * always sends an explicit orderby (date by default), which pre_get_posts
	 * respects, and offers "Ascending by order" only for types with this support
	 * — so a custom post type sorted here had no way to show its manual order.
	 * It also adds the Order field to the editor and Quick Edit.
	 */
	public function add_order_support(): void {
		/**
		 * Whether to add `page-attributes` support to enabled post types.
		 *
		 * @param bool $add Default true.
		 */
		if ( ! apply_filters( 'scpo_add_order_support', true ) ) {
			return;
		}
		foreach ( $this->get_scporder_options_objects() as $post_type ) {
			if ( post_type_exists( $post_type ) && ! post_type_supports( $post_type, 'page-attributes' ) ) {
				add_post_type_support( $post_type, 'page-attributes' );
			}
		}
	}

	/**
	 * Print inline admin style.
	 *
	 * @since 2.5.4
	 */
	public function print_scpo_style(): void {
		?>
		<style>
			.ui-sortable tr:hover {
				cursor : move;
			}

			.ui-sortable tr.alternate {
				background-color : #F9F9F9;
			}

			.ui-sortable tr.ui-sortable-helper {
				background-color : #F9F9F9;
				border-top       : 1px solid #DFDFDF;
			}
		</style>
		<?php
	}

}


function scporder_doing_ajax(): bool {
	if ( function_exists( 'wp_doing_ajax' ) ) {
		return wp_doing_ajax();
	}

	if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
		return true;
	}

	return false;
}

/**
 * SCP Order Uninstall hook.
 */
register_uninstall_hook( __FILE__, 'scporder_uninstall' );

function scporder_uninstall(): void {
	if ( is_multisite() ) {
		// Every site of every network, restoring after each switch so the switch
		// stack does not grow with the number of sites.
		foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			scporder_uninstall_db();
			restore_current_blog();
		}
	} else {
		scporder_uninstall_db();
	}
}

function scporder_uninstall_db(): void {
	global $wpdb;

	// Leave the column alone if it was already there when this plugin was
	// installed — another ordering plugin created it and may still rely on it.
	if ( 'foreign' !== get_option( 'scporder_term_order_owner' ) ) {
		$result = $wpdb->query( "DESCRIBE $wpdb->terms `term_order`" );
		if ( $result ) {
			$wpdb->query( "ALTER TABLE $wpdb->terms DROP `term_order`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}

	// Every option this plugin ever writes, including the one owned by the
	// bundled review notice. Before 2.8.7 only `scporder_install` was
	// removed, so `scporder_notice`, `scporder_options` and `simple-rate-time`
	// survived an uninstall and were silently restored on a later reinstall
	// (reported by @jamieburchell).
	foreach ( array( 'scporder_install', 'scporder_notice', 'scporder_options', 'simple-rate-time', 'scporder_term_order_owner' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'scporder_install_failed' );
}
