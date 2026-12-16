<?php
/**
 * Hooks — Activation, Deactivation, Compatibility, Admin Tweaks
 *
 * Combines logic from class-capabilities, class-admin, class-post-mods,
 * class-hk-funeral-cpt-compatibility, and main plugin bootstrap hooks.
 *
 * @package HKFuneralSuite
 */

declare( strict_types=1 );

namespace HKFuneralSuite\Hooks;

defined( 'WPINC' ) || exit;

/**
 * Option holding the plugin version whose upgrade steps last ran here.
 */
const UPGRADE_OPTION = 'hk_fs_upgrade_version';

/**
 * Bootstrap — hook everything.
 */
function bootstrap(): void {
	// Activation / deactivation.
	register_activation_hook( HK_FS_PLUGIN_FILE, __NAMESPACE__ . '\\activate' );
	register_deactivation_hook( HK_FS_PLUGIN_FILE, __NAMESPACE__ . '\\deactivate' );

	// Capabilities — standard post caps; the 1.x roles are kept working.
	add_action( 'admin_init', __NAMESPACE__ . '\\maybe_migrate_capabilities' );
	add_filter( 'map_meta_cap', 'HKFuneralSuite\\LegacyRoles\\map_suite_meta_caps', 9, 4 );

	// One-time upgrade steps, once per plugin version.
	add_action( 'admin_init', __NAMESPACE__ . '\\maybe_run_upgrades' );

	// Rewrite rule flushing.
	add_action( 'admin_init', __NAMESPACE__ . '\\maybe_flush_rules' );
	add_action( 'update_option_hk_fs_enable_public_staff', __NAMESPACE__ . '\\schedule_flush', 10, 2 );
	add_action( 'update_option_hk_fs_enable_public_packages', __NAMESPACE__ . '\\schedule_flush', 10, 2 );

	// Admin bar tweaks — remove "View" link for non-public CPTs.
	add_action( 'admin_bar_menu', __NAMESPACE__ . '\\remove_admin_bar_view_link', 999 );

	// Admin footer text.
	add_filter( 'admin_footer_text', __NAMESPACE__ . '\\admin_footer_text' );

	// Theme/plugin compatibility.
	add_action( 'admin_init', __NAMESPACE__ . '\\load_compatibility_filters' );

	// Cache purging on suite post saves and REST meta updates. Both feed
	// one queue that is purged once, at shutdown.
	add_action( 'save_post', __NAMESPACE__ . '\\maybe_clear_cache_on_save', 10, 2 );
	add_action( 'updated_post_meta', __NAMESPACE__ . '\\maybe_clear_cache_on_rest_update', 10, 4 );

	// Plugin action links (Settings link on Plugins screen).
	add_filter( 'plugin_action_links_' . HK_FS_BASENAME, __NAMESPACE__ . '\\add_plugin_action_links' );
}

// ─── Activation / Deactivation ──────────────────────────────────────────────

/**
 * Plugin activation.
 */
function activate(): void {
	$defaults = [
		'staff'     => true,
		'caskets'   => true,
		'urns'      => true,
		'packages'  => false,
		'monuments' => false,
		'keepsakes' => false,
	];

	if ( ! get_option( 'hk_fs_enabled_cpts' ) ) {
		update_option( 'hk_fs_enabled_cpts', $defaults );
	}

	// Keep the 1.x funeral_staff / funeral_manager roles working.
	maybe_migrate_capabilities();

	maybe_run_upgrades();

	flush_rewrite_rules();
}

/**
 * Plugin deactivation.
 */
function deactivate(): void {
	flush_rewrite_rules();
}

// ─── Capabilities Migration ─────────────────────────────────────────────────

/**
 * Keep the 1.x funeral_staff / funeral_manager roles working under 2.x.
 *
 * Runs once per version of the routine (inc/legacy-roles.php). It only adds:
 * it tops the legacy roles up with any capability their 1.4.23 definition
 * had and they lack, and re-creates a missing legacy role that users still
 * hold or that the 2.0.0 cleanup removed. The roles are shared with other
 * plugins, so they are never removed and their users are never moved.
 */
function maybe_migrate_capabilities(): void {
	if ( \HKFuneralSuite\LegacyRoles\is_done() ) {
		return;
	}

	\HKFuneralSuite\LegacyRoles\run();
}

// ─── Upgrade Steps ──────────────────────────────────────────────────────────

/**
 * Run the upgrade steps this site hasn't had yet.
 *
 * The option records the plugin version the steps last ran at. Each step
 * is gated on the version that introduced it, so a site that skips a
 * release still gets that release's step, and every step runs once.
 */
function maybe_run_upgrades(): void {
	$done = (string) get_option( UPGRADE_OPTION, '0' );

	if ( version_compare( $done, HK_FS_VERSION, '>=' ) ) {
		return;
	}

	// A step that didn't finish leaves the recorded version alone, so it
	// runs again on the next admin page load.
	if ( version_compare( $done, '2.0.0-rc.7', '<' ) && ! remove_google_sheets_options() ) {
		return;
	}

	update_option( UPGRADE_OPTION, HK_FS_VERSION );
}

/**
 * 2.0.0-rc.7: the Google Sheets price sync is gone, so its per-type
 * switches are deleted. Left on, they only locked the price fields.
 *
 * Covers the singular names the settings screens saved and the plural
 * names 1.4.x also registered.
 *
 * @return bool Whether every option is gone afterwards (read back, since
 *              delete_option() also returns false for an option that was
 *              never there).
 */
function remove_google_sheets_options(): bool {
	$missing  = new \stdClass();
	$all_gone = true;

	foreach ( get_google_sheets_option_names() as $option ) {
		delete_option( $option );
		if ( get_option( $option, $missing ) !== $missing ) {
			$all_gone = false;
		}
	}

	return $all_gone;
}

/**
 * Every option name the Google Sheets price sync used.
 *
 * @return string[]
 */
function get_google_sheets_option_names(): array {
	$names = [];
	foreach ( [ 'package', 'casket', 'urn', 'monument', 'keepsake' ] as $type ) {
		$names[] = "hk_fs_{$type}_price_google_sheets";
		$names[] = "hk_fs_{$type}s_price_google_sheets";
	}
	return $names;
}

// ─── Rewrite Rules ──────────────────────────────────────────────────────────

/**
 * Flush rewrite rules if flagged.
 */
function maybe_flush_rules(): void {
	if ( get_option( 'hk_fs_flush_rewrite_rules' ) === 'yes' ) {
		flush_rewrite_rules();
		delete_option( 'hk_fs_flush_rewrite_rules' );
	}
}

/**
 * Schedule a rewrite rule flush on next load.
 *
 * @param mixed $old_value Old option value.
 * @param mixed $value     New option value.
 */
function schedule_flush( $old_value, $value ): void {
	if ( $old_value !== $value ) {
		update_option( 'hk_fs_flush_rewrite_rules', 'yes' );
	}
}

// ─── Admin Bar ──────────────────────────────────────────────────────────────

/**
 * Remove "View" link from admin bar for non-public CPTs.
 *
 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
 */
function remove_admin_bar_view_link( $wp_admin_bar ): void {
	if ( ! is_admin() || ! isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen detection, read only.
		return;
	}

	$post_id   = absint( $_GET['post'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen detection, read only.
	$post_type = get_post_type( $post_id );

	$cpt_settings = [
		'hk_fs_staff'    => 'hk_fs_enable_public_staff',
		'hk_fs_casket'   => 'hk_fs_enable_public_caskets',
		'hk_fs_urn'      => 'hk_fs_enable_public_urns',
		'hk_fs_package'  => 'hk_fs_enable_public_packages',
		'hk_fs_monument' => 'hk_fs_enable_public_monuments',
		'hk_fs_keepsake' => 'hk_fs_enable_public_keepsakes',
	];

	if ( ! isset( $cpt_settings[ $post_type ] ) ) {
		return;
	}

	if ( ! get_option( $cpt_settings[ $post_type ], false ) ) {
		$wp_admin_bar->remove_node( 'view' );
	}
}

// ─── Plugin Action Links ────────────────────────────────────────────────────

/**
 * Add a "Settings" link to the plugin's row on the Plugins screen.
 *
 * @param array $links Existing action links.
 * @return array Modified action links.
 */
function add_plugin_action_links( array $links ): array {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'options-general.php?page=hk-funeral-suite-settings' ) ),
		esc_html__( 'Settings', 'hk-funeral-suite' )
	);
	array_unshift( $links, $settings_link );
	return $links;
}

// ─── Admin Footer / Styles ──────────────────────────────────────────────────

/**
 * Custom admin footer text on our screens.
 *
 * @param string $footer_text Default footer text.
 * @return string
 */
function admin_footer_text( string $footer_text ): string {
	$screen = get_current_screen();
	if ( ! $screen ) {
		return $footer_text;
	}

	$cpt_slugs = \HKFuneralSuite\PostTypes\get_all_cpt_slugs();
	$is_our_screen = in_array( $screen->post_type, $cpt_slugs, true )
		|| ( isset( $_GET['page'] ) && sanitize_key( wp_unslash( $_GET['page'] ) ) === 'hk-funeral-suite-settings' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Admin screen detection, read only.

	if ( $is_our_screen ) {
		return sprintf(
			/* translators: %s: Plugin URL */
			__( 'Thank you for using <a href="%s" target="_blank">HK Funeral Suite</a>.', 'hk-funeral-suite' ),
			'https://github.com/HumanKind-nz/hk-funeral-suite/'
		);
	}

	return $footer_text;
}

// ─── Theme / Plugin Compatibility ───────────────────────────────────────────

/**
 * Load compatibility filters based on settings.
 */
function load_compatibility_filters(): void {
	$cpt_slugs = \HKFuneralSuite\PostTypes\get_all_cpt_slugs();

	// HappyFiles — auto-enable if installed.
	if ( class_exists( 'HappyFiles\\Pro' ) ) {
		if ( get_option( 'hk_fs_happyfiles_compatibility', null ) === null ) {
			update_option( 'hk_fs_happyfiles_compatibility', true );
		}
	}

	if ( get_option( 'hk_fs_happyfiles_compatibility', false ) ) {
		foreach ( $cpt_slugs as $slug ) {
			add_filter( "manage_{$slug}_posts_columns", function ( $columns ) {
				unset( $columns['hf_featured_image'], $columns['hf_featured_image hide'] );
				return $columns;
			}, 1000 );
		}
	}

	// SEOPress — auto-enable if installed.
	if ( function_exists( 'seopress_init' ) || class_exists( '\\SEOPRESS\\Core\\Kernel' ) ) {
		if ( get_option( 'hk_fs_seopress_metabox_compatibility', null ) === null ) {
			update_option( 'hk_fs_seopress_metabox_compatibility', true );
		}
	}

	if ( get_option( 'hk_fs_seopress_metabox_compatibility', false ) ) {
		$seopress_filters = [
			'seopress_metaboxe_term_seo',
			'seopress_metaboxe_content_analysis',
			'seopress_metaboxe_titles',
			'seopress_metaboxe_social',
			'seopress_metaboxe_advanced',
		];
		foreach ( $seopress_filters as $filter ) {
			add_filter( $filter, function ( $enabled ) use ( $cpt_slugs ) {
				return remove_cpt_from_seopress( $enabled, $cpt_slugs );
			} );
		}
	}

	// GeneratePress.
	if ( get_option( 'hk_fs_generatepress_compatibility', false ) && is_theme_active( 'generatepress' ) ) {
		add_action( 'add_meta_boxes', function () use ( $cpt_slugs ) {
			foreach ( $cpt_slugs as $slug ) {
				remove_meta_box( 'generate_layout_options_meta_box', $slug, 'normal' );
				remove_meta_box( 'generate_layout_options_meta_box', $slug, 'side' );
				remove_meta_box( '_generate_use_sections_metabox', $slug, 'side' );
			}
		}, 100 );
	}

	// Page Builder Framework.
	if ( get_option( 'hk_fs_wpbf_compatibility', false ) && is_theme_active( 'page-builder-framework' ) ) {
		add_action( 'add_meta_boxes', function () use ( $cpt_slugs ) {
			foreach ( $cpt_slugs as $slug ) {
				remove_meta_box( 'wpbf', $slug, 'side' );
				remove_meta_box( 'wpbf_header', $slug, 'side' );
				remove_meta_box( 'wpbf_sidebar', $slug, 'side' );
			}
		}, 100 );
	}
}

/**
 * Check if a theme is active.
 *
 * @param string $theme_slug Theme slug.
 * @return bool
 */
function is_theme_active( string $theme_slug ): bool {
	$theme = wp_get_theme();
	return $theme->get( 'Template' ) === $theme_slug || $theme->get_stylesheet() === $theme_slug;
}

/**
 * Remove our CPTs from SEOPress-enabled post types.
 *
 * @param array|mixed $enabled_post_types Post types where SEOPress is enabled.
 * @param string[]    $cpt_slugs          Our CPT slugs.
 * @return array
 */
function remove_cpt_from_seopress( $enabled_post_types, array $cpt_slugs ): array {
	if ( ! is_array( $enabled_post_types ) ) {
		$enabled_post_types = [];
	}

	if ( empty( $enabled_post_types ) ) {
		$all = get_post_types( [ 'public' => true ], 'names' );
		foreach ( $all as $pt ) {
			$enabled_post_types[ $pt ] = $pt;
		}
	}

	foreach ( $cpt_slugs as $slug ) {
		unset( $enabled_post_types[ $slug ] );
	}

	return $enabled_post_types;
}

// ─── Cache Purging ──────────────────────────────────────────────────────────

/**
 * Clear caches when a suite post is saved.
 *
 * Covers the editor, quick edit, REST and import saves, so title,
 * content, status and featured image changes reach the page cache (v1
 * purged here too). Revisions, autosaves and auto-drafts are skipped.
 * A catalogue sync saving many posts still purges once: every save adds
 * to the same queue.
 *
 * @param int|string $post_id Post ID.
 * @param mixed      $post    Post object.
 */
function maybe_clear_cache_on_save( $post_id, $post = null ): void {
	$post_id = (int) $post_id;
	if ( ! $post_id || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}

	if ( ! $post instanceof \WP_Post ) {
		$post = get_post( $post_id );
	}
	if ( ! $post || 'auto-draft' === $post->post_status ) {
		return;
	}

	if ( ! in_array( $post->post_type, \HKFuneralSuite\PostTypes\get_all_cpt_slugs(), true ) ) {
		return;
	}

	optimised_cache_purge( $post_id, 'save_post' );
}

/**
 * Clear caches when specific meta fields are updated via REST API.
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $post_id    Post ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Meta value.
 */
function maybe_clear_cache_on_rest_update( $meta_id, $post_id, $meta_key, $meta_value ): void {
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return;
	}

	// Only trigger on our meta keys.
	if ( strpos( $meta_key, '_hk_fs_' ) !== 0 ) {
		return;
	}

	$cpt_slugs = \HKFuneralSuite\PostTypes\get_all_cpt_slugs();
	if ( ! in_array( get_post_type( $post_id ), $cpt_slugs, true ) ) {
		return;
	}

	optimised_cache_purge( $post_id, 'REST API meta update' );
}

/**
 * Optimised cache purging — debounced, runs once at shutdown.
 *
 * Every call in a request (post saves, REST meta updates, a catalogue
 * sync touching dozens of products) adds to one queue. The shutdown
 * callback is a named function, so registering it again is a no-op and
 * the purge runs once per request.
 *
 * @param int|null $post_id Post ID.
 * @param string   $context Context for logging.
 */
function optimised_cache_purge( ?int $post_id = null, string $context = 'unknown' ): void {
	$queue = &purge_queue();

	$queue['requested']            = true;
	$queue['contexts'][ $context ] = true;
	if ( $post_id ) {
		$queue['posts'][ $post_id ] = true;
	}

	add_action( 'shutdown', __NAMESPACE__ . '\\run_cache_purge', 999 );
}

/**
 * The request's pending cache purge.
 *
 * @return array{requested: bool, posts: array<int, true>, contexts: array<string, true>}
 */
function &purge_queue(): array {
	static $queue = [
		'requested' => false,
		'posts'     => [],
		'contexts'  => [],
	];
	return $queue;
}

/**
 * Run the queued purge (shutdown callback), then empty the queue.
 *
 * Does nothing when nothing was queued, so calling it twice never
 * purges twice.
 */
function run_cache_purge(): void {
	$queue = &purge_queue();
	if ( ! $queue['requested'] ) {
		return;
	}

	$post_ids = array_keys( $queue['posts'] );
	$contexts = array_keys( $queue['contexts'] );

	$queue['requested'] = false;
	$queue['posts']     = [];
	$queue['contexts']  = [];

	// Beaver Builder per-post cache. delete_all_asset_cache() is the per-post
	// call; delete_asset_cache_for_post() does not exist and was a fatal on shutdown.
	if ( class_exists( 'FLBuilderModel' ) && method_exists( 'FLBuilderModel', 'delete_all_asset_cache' ) ) {
		foreach ( $post_ids as $pid ) {
			\FLBuilderModel::delete_all_asset_cache( $pid );
		}
	}

	// Weave Cache Purge Helper. Its function is wcph_direct_purge(); there is no wcph_purge().
	if ( function_exists( 'wcph_direct_purge' ) ) {
		wcph_direct_purge();
	}

	/**
	 * Fires after the plugin's once-per-request cache purge.
	 *
	 * @param int[]    $post_ids Posts whose caches were purged.
	 * @param string[] $contexts What asked for the purge (save_post, catalogue-sync, …).
	 */
	do_action( 'hk_fs_cache_purged', $post_ids, $contexts );
}
