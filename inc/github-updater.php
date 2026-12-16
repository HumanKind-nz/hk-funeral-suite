<?php
/**
 * GitHub release auto-updater.
 *
 * Hooks into the WordPress update system so updates from GitHub releases
 * appear in Dashboard -> Updates with one-click install. Based on the
 * pattern from weave-cache-purge-helper, improved with better error
 * handling and plugin details modal support.
 *
 * Only offers a release this site can run: before offering it, reads that
 * release's own "Requires PHP" and "Requires at least" headers from the
 * main plugin file at its tag. If they can't be read, a new major version
 * is held back and same-major updates are still offered.
 *
 * Uses a class because the updater maintains state (transients, version
 * info, plugin data). This is the one exception to the functions-only rule.
 *
 * @package HKFuneralSuite
 */

declare( strict_types=1 );

namespace HKFuneralSuite\GitHubUpdater;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstrap — initialise updater on admin pages.
 */
function bootstrap(): void {
	add_action( 'plugins_loaded', function () {
		if ( is_admin() ) {
			HK_Funeral_GitHub_Updater::init( HK_FS_PLUGIN_FILE );
		}
	} );
}

/**
 * GitHub release updater for self-hosted plugins.
 */
class HK_Funeral_GitHub_Updater {

	/** @var string Main plugin file path. */
	private string $file;

	/** @var array|null Plugin header data — loaded lazily. */
	private ?array $plugin = null;

	/** @var string Plugin basename (e.g. "hk-funeral-suite/hk-funeral-suite.php"). */
	private string $basename;

	/** @var object|false|null Cached GitHub API response. */
	private $github_response = null;

	// -- Configuration --------------------------------------------------------

	/** GitHub organisation or username. */
	private const GITHUB_USERNAME = 'HumanKind-nz';

	/** GitHub repository name. */
	private const GITHUB_REPO = 'hk-funeral-suite';

	/** Plugin icon — small (128x128). Served from BunnyCDN. */
	public const ICON_SMALL = 'https://weave-hk-github.b-cdn.net/humankind/icon-128x128.png';

	/** Plugin icon — large (256x256). Served from BunnyCDN. */
	public const ICON_LARGE = 'https://weave-hk-github.b-cdn.net/humankind/icon-256x256.png';

	/** Transient key for caching the GitHub API response. */
	private const CACHE_KEY = 'hk_funeral_github_response';

	/** Hours to cache a successful API response. */
	private const CACHE_DURATION = 4;

	/** Hours to cache an error response (prevents constant retries). */
	private const ERROR_CACHE_DURATION = 1;

	/** Main plugin file in the repository, read at the release tag for its requirements. */
	private const MAIN_FILE = 'hk-funeral-suite.php';

	/** How much of the main plugin file holds its header (same as get_file_data()). */
	private const HEADER_BYTES = 8192;

	// -- Lifecycle ------------------------------------------------------------

	/**
	 * Private constructor — use init() instead.
	 *
	 * @param string $file Main plugin file path.
	 */
	private function __construct( string $file ) {
		$this->file     = $file;
		$this->basename = plugin_basename( $this->file );

		add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_update' ] );
		add_filter( 'plugins_api', [ $this, 'plugin_info' ], 20, 3 );
		add_filter( 'upgrader_post_install', [ $this, 'after_install' ], 10, 3 );

		// Quiet note on the Plugins screen when a newer release needs more than this site has.
		add_action( 'admin_notices', [ $this, 'requirements_notice' ] );
		add_action( 'network_admin_notices', [ $this, 'requirements_notice' ] );
	}

	/**
	 * Create (or return) the singleton instance.
	 *
	 * @param string $file Main plugin file path.
	 * @return self
	 */
	public static function init( string $file ): self {
		static $instance = null;

		if ( null === $instance ) {
			$instance = new self( $file );
		}

		return $instance;
	}

	// -- Helpers --------------------------------------------------------------

	/**
	 * Get plugin header data, loading it lazily.
	 *
	 * @return array Plugin data array.
	 */
	private function get_plugin_data(): array {
		if ( null === $this->plugin && function_exists( 'get_plugin_data' ) ) {
			$this->plugin = get_plugin_data( $this->file );
		}

		return $this->plugin ?? [];
	}

	/**
	 * Normalise a version string by stripping a leading "v".
	 *
	 * @param string $version Raw version string (e.g. "v1.2.3").
	 * @return string Normalised version (e.g. "1.2.3").
	 */
	private function normalize_version( string $version ): string {
		return ltrim( $version, 'v' );
	}

	/**
	 * The installed version, from the plugin constant so it is known even
	 * where get_plugin_data() is not loaded.
	 *
	 * @return string Normalised version, or '' if unknown.
	 */
	private function get_current_version(): string {
		if ( defined( 'HK_FS_VERSION' ) ) {
			return $this->normalize_version( (string) HK_FS_VERSION );
		}

		return $this->normalize_version( (string) ( $this->get_plugin_data()['Version'] ?? '' ) );
	}

	/**
	 * Major version number of a version string ("3.0.0" gives 3).
	 *
	 * @param string $version Normalised version.
	 * @return int
	 */
	private function major_version( string $version ): int {
		return (int) strtok( $version, '.' );
	}

	/**
	 * Fetch the latest release info from GitHub with transient caching.
	 *
	 * @return object|false Release object or false on failure.
	 */
	private function get_repository_info() {
		if ( null !== $this->github_response ) {
			return $this->github_response;
		}

		// Check the transient cache first.
		$cached = get_transient( self::CACHE_KEY );

		if ( false !== $cached ) {
			if ( is_array( $cached ) && isset( $cached['status'] ) && 'error' === $cached['status'] ) {
				return false;
			}

			if ( is_object( $cached ) ) {
				// A release cached by an earlier version has no requirements yet: read them now.
				if ( empty( $cached->hk_requirements_checked ) ) {
					$this->attach_requirements( $cached );
					set_transient( self::CACHE_KEY, $cached, $this->cache_duration( $cached ) );
				}

				$this->github_response = $cached;
				return $this->github_response;
			}
		}

		$request_uri = sprintf(
			'https://api.github.com/repos/%s/%s/releases/latest',
			self::GITHUB_USERNAME,
			self::GITHUB_REPO
		);

		$response = wp_remote_get( $request_uri, [
			'headers' => [
				'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
			],
		] );

		if ( is_wp_error( $response ) ) {
			self::debug_log( 'GitHub API error: ' . $response->get_error_message() );
			set_transient( self::CACHE_KEY, [ 'status' => 'error' ], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS );
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $code ) {
			self::debug_log( 'GitHub API returned HTTP ' . $code );
			set_transient( self::CACHE_KEY, [ 'status' => 'error' ], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ) );

		if ( ! isset( $body->tag_name, $body->assets ) || empty( $body->assets ) ) {
			self::debug_log( 'GitHub API response missing tag_name or assets.' );
			set_transient( self::CACHE_KEY, [ 'status' => 'error' ], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS );
			return false;
		}

		// Use the first release asset (the zip built by GitHub Actions).
		$body->zipball_url = $body->assets[0]->browser_download_url ?? '';

		if ( empty( $body->zipball_url ) ) {
			self::debug_log( 'No download URL found in release assets.' );
			set_transient( self::CACHE_KEY, [ 'status' => 'error' ], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS );
			return false;
		}

		// Read what the release needs before anything offers it.
		$this->attach_requirements( $body );

		// Cache it, for less time when the requirements could not be read.
		set_transient( self::CACHE_KEY, $body, $this->cache_duration( $body ) );
		$this->github_response = $body;

		return $this->github_response;
	}

	/**
	 * How long to cache a release: the usual 4 hours, or 1 hour when its
	 * requirements could not be read, so they are tried again sooner.
	 *
	 * @param object $release Release info.
	 * @return int Seconds.
	 */
	private function cache_duration( object $release ): int {
		$hours = empty( $release->hk_requirements_known ) ? self::ERROR_CACHE_DURATION : self::CACHE_DURATION;
		return $hours * HOUR_IN_SECONDS;
	}

	/**
	 * Read the release's requirements and store them on the release object.
	 *
	 * Sets hk_requirements_checked (always), hk_requirements_known (whether
	 * the header was read), hk_requires_php and hk_requires_wp ('' when the
	 * release names no requirement). The same fields as the 1.4.25 updater,
	 * which shares this transient.
	 *
	 * @param object $release Release info with tag_name.
	 */
	private function attach_requirements( object $release ): void {
		$requirements = $this->fetch_requirements( (string) ( $release->tag_name ?? '' ) );

		$release->hk_requirements_checked = true;
		$release->hk_requirements_known   = is_array( $requirements );
		$release->hk_requires_php         = is_array( $requirements ) ? $requirements['requires_php'] : '';
		$release->hk_requires_wp          = is_array( $requirements ) ? $requirements['requires'] : '';
	}

	/**
	 * Fetch the main plugin file at a release tag and read its
	 * "Requires PHP" and "Requires at least" headers.
	 *
	 * @param string $tag Release tag as GitHub names it (e.g. "v3.0.0").
	 * @return array{requires_php: string, requires: string}|false False if it could not be read.
	 */
	private function fetch_requirements( string $tag ) {
		if ( '' === $tag ) {
			return false;
		}

		$url = sprintf(
			'https://raw.githubusercontent.com/%s/%s/%s/%s',
			self::GITHUB_USERNAME,
			self::GITHUB_REPO,
			rawurlencode( $tag ),
			self::MAIN_FILE
		);

		$response = wp_remote_get( $url, [
			'timeout' => 10,
			'headers' => [
				'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
			],
		] );

		if ( is_wp_error( $response ) ) {
			self::debug_log( "Could not read the requirements of {$tag}: " . $response->get_error_message() );
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		// Only a real plugin header counts; an error page is not "no requirements".
		if ( 200 !== $code || false === strpos( $body, 'Plugin Name:' ) ) {
			self::debug_log( "Could not read the requirements of {$tag} (HTTP {$code})." );
			return false;
		}

		$header       = substr( $body, 0, self::HEADER_BYTES );
		$requires_php = $this->read_header_field( $header, 'Requires PHP' );
		$requires_wp  = $this->read_header_field( $header, 'Requires at least' );

		// A value that isn't a version number can't be compared: treat it as unreadable.
		foreach ( [ $requires_php, $requires_wp ] as $value ) {
			if ( '' !== $value && ! preg_match( '/^\d+(\.\d+)*$/', $value ) ) {
				self::debug_log( "Unreadable requirement '{$value}' in {$tag}." );
				return false;
			}
		}

		return [
			'requires_php' => $requires_php,
			'requires'     => $requires_wp,
		];
	}

	/**
	 * Read one header field from the top of a plugin file, the way
	 * get_file_data() does.
	 *
	 * @param string $header Start of the plugin file.
	 * @param string $field  Header name, e.g. "Requires PHP".
	 * @return string Value, or '' if the field is absent.
	 */
	private function read_header_field( string $header, string $field ): string {
		$pattern = '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi';
		if ( ! preg_match( $pattern, $header, $match ) ) {
			return '';
		}

		$value = function_exists( '_cleanup_header_comment' )
			? _cleanup_header_comment( $match[1] )
			: preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] );

		return trim( (string) $value );
	}

	/**
	 * Whether this site's PHP and WordPress meet a release's requirements.
	 *
	 * @param object $release Release info with requirements attached.
	 * @return bool
	 */
	private function site_meets_requirements( object $release ): bool {
		$requires_php = (string) ( $release->hk_requires_php ?? '' );
		$requires_wp  = (string) ( $release->hk_requires_wp ?? '' );

		return is_php_version_compatible( $requires_php ) && is_wp_version_compatible( $requires_wp );
	}

	/**
	 * Whether a newer release can be offered to this site.
	 *
	 * With its requirements read: only if the site meets them. Without
	 * them: only within the installed major version, so a new major that
	 * may need more is never offered blind.
	 *
	 * @param object $release Release info.
	 * @param string $current Installed version, normalised.
	 * @param string $latest  Release version, normalised.
	 * @return bool
	 */
	private function can_offer( object $release, string $current, string $latest ): bool {
		if ( ! empty( $release->hk_requirements_known ) ) {
			return $this->site_meets_requirements( $release );
		}

		return $this->major_version( $latest ) <= $this->major_version( $current );
	}

	/**
	 * The release's requirement fields for the update transient and the
	 * plugin info response. Empty when it names none or they are unknown.
	 *
	 * @param object $release Release info.
	 * @return array<string, string>
	 */
	private function requirement_fields( object $release ): array {
		$fields = [];
		if ( ! empty( $release->hk_requires_php ) ) {
			$fields['requires_php'] = (string) $release->hk_requires_php;
		}
		if ( ! empty( $release->hk_requires_wp ) ) {
			$fields['requires'] = (string) $release->hk_requires_wp;
		}
		return $fields;
	}

	/**
	 * Log a debug message when updater debugging is explicitly enabled.
	 *
	 * Gated on the dedicated WEAVE_UPDATER_DEBUG constant rather than WP_DEBUG so
	 * the updater stays silent on client sites (where WP_DEBUG is enabled and
	 * PHP-FPM forwards notices to the Nginx error log). Matches the
	 * hk-funeral-suite 1.4.19 / Weave Training 1.0.1 fix.
	 *
	 * @param string $message Message to log.
	 */
	private static function debug_log( string $message ): void {
		if ( defined( 'WEAVE_UPDATER_DEBUG' ) && WEAVE_UPDATER_DEBUG ) {
			error_log( '[HK Funeral Suite Updater] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	// -- WordPress update hooks -----------------------------------------------

	/**
	 * Check whether a newer version is available on GitHub.
	 *
	 * @param object $transient The update_plugins transient data.
	 * @return object Modified transient.
	 */
	public function check_update( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		$repo_info = $this->get_repository_info();
		if ( ! $repo_info ) {
			return $transient;
		}

		$plugin_data = $this->get_plugin_data();
		$current     = $this->get_current_version();
		if ( '' === $current ) {
			return $transient;
		}

		$latest    = $this->normalize_version( (string) $repo_info->tag_name );
		$is_newer  = version_compare( $latest, $current, '>' );
		$can_offer = $is_newer && $this->can_offer( $repo_info, $current, $latest );

		self::debug_log( sprintf(
			'Current %s, latest %s, requires PHP %s, requires WP %s, offered: %s',
			$current,
			$latest,
			! empty( $repo_info->hk_requirements_known ) ? $repo_info->hk_requires_php : 'unknown',
			! empty( $repo_info->hk_requirements_known ) ? $repo_info->hk_requires_wp : 'unknown',
			$can_offer ? 'yes' : 'no'
		) );

		$plugin_entry = [
			'slug'        => dirname( $this->basename ),
			'plugin'      => $this->basename,
			'new_version' => $latest,
			'url'         => $plugin_data['PluginURI'] ?? '',
			'tested'      => get_bloginfo( 'version' ),
			'package'     => $repo_info->zipball_url,
			'icons'       => [
				'1x' => self::ICON_SMALL,
				'2x' => self::ICON_LARGE,
			],
		];

		if ( $can_offer ) {
			$transient->response[ $this->basename ] = (object) array_merge( $plugin_entry, $this->requirement_fields( $repo_info ) );
			return $transient;
		}

		unset( $transient->response[ $this->basename ] );

		/*
		 * Always write our own no_update entry, never only when one is
		 * missing. WordPress core populates no_update for every plugin it
		 * checked, and a core entry for a plugin it does not host carries
		 * none of our metadata, so a guarded write meant the icons, url,
		 * requires and requires_php never reached the Plugins screen.
		 *
		 * A newer release this site can't run is not offered at all: the
		 * plugin is listed as up to date on its installed version, with the
		 * installed version's requirements.
		 */
		$plugin_entry['package'] = '';
		if ( $is_newer ) {
			$plugin_entry['new_version']  = $current;
			$plugin_entry['requires_php'] = $plugin_data['RequiresPHP'] ?? '8.1';
			$plugin_entry['requires']     = $plugin_data['RequiresWP'] ?? '6.6';
		} else {
			$plugin_entry = array_merge(
				$plugin_entry,
				[
					'requires_php' => $plugin_data['RequiresPHP'] ?? '8.1',
					'requires'     => $plugin_data['RequiresWP'] ?? '6.6',
				],
				$this->requirement_fields( $repo_info )
			);
		}
		$transient->no_update[ $this->basename ] = (object) $plugin_entry;

		return $transient;
	}

	/**
	 * Provide plugin details for the "View details" modal in the admin.
	 *
	 * @param object|false $res    Existing result.
	 * @param string       $action API action.
	 * @param object       $args   Request arguments.
	 * @return object|false Plugin info or pass-through.
	 */
	public function plugin_info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || $args->slug !== dirname( $this->basename ) ) {
			return $res;
		}

		$plugin_data = $this->get_plugin_data();
		$repo_info   = $this->get_repository_info();

		if ( ! $repo_info ) {
			return $res;
		}

		$info           = new \stdClass();
		$info->name     = $plugin_data['Name'] ?? 'HumanKind Funeral Suite';
		$info->slug     = dirname( $this->basename );
		$info->version  = $this->normalize_version( $repo_info->tag_name );
		$info->author   = $plugin_data['AuthorName'] ?? 'HumanKind';
		$info->homepage = $plugin_data['PluginURI'] ?? '';
		$info->tested   = get_bloginfo( 'version' );
		foreach ( $this->requirement_fields( $repo_info ) as $key => $value ) {
			$info->$key = $value;
		}
		$info->last_updated  = $repo_info->published_at ?? '';
		$info->download_link = $repo_info->zipball_url;

		$info->sections = [
			'description' => $plugin_data['Description'] ?? '',
			'changelog'   => $repo_info->body ?? '',
		];

		$info->icons = [
			'1x' => self::ICON_SMALL,
			'2x' => self::ICON_LARGE,
		];

		return $info;
	}

	/**
	 * On the Plugins screen, say quietly why a newer release isn't offered.
	 *
	 * Reads the cached release only: no request to GitHub while the screen
	 * renders. Shown only when the requirements were read and this site
	 * falls short of them.
	 */
	public function requirements_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, [ 'plugins', 'plugins-network' ], true ) ) {
			return;
		}

		$release = get_transient( self::CACHE_KEY );
		if ( ! is_object( $release ) || empty( $release->tag_name ) || empty( $release->hk_requirements_known ) ) {
			return;
		}

		$current = $this->get_current_version();
		$latest  = $this->normalize_version( (string) $release->tag_name );
		if ( '' === $current || ! version_compare( $latest, $current, '>' ) || $this->site_meets_requirements( $release ) ) {
			return;
		}

		$needs = [];
		$has   = [];
		if ( ! empty( $release->hk_requires_php ) ) {
			/* translators: %s: PHP version */
			$needs[] = sprintf( __( 'PHP %s', 'hk-funeral-suite' ), $release->hk_requires_php );
			/* translators: %s: PHP version */
			$has[] = sprintf( __( 'PHP %s', 'hk-funeral-suite' ), PHP_VERSION );
		}
		if ( ! empty( $release->hk_requires_wp ) ) {
			/* translators: %s: WordPress version */
			$needs[] = sprintf( __( 'WordPress %s', 'hk-funeral-suite' ), $release->hk_requires_wp );
			/* translators: %s: WordPress version */
			$has[] = sprintf( __( 'WordPress %s', 'hk-funeral-suite' ), get_bloginfo( 'version' ) );
		}

		$and = __( ' and ', 'hk-funeral-suite' );

		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html( sprintf(
				/* translators: 1: new plugin version, 2: required versions, 3: this site's versions, 4: installed plugin version */
				__( 'HumanKind Funeral Suite %1$s needs %2$s or later. This site has %3$s, so it stays on %4$s, which keeps working. The update will be offered once this site meets those requirements.', 'hk-funeral-suite' ),
				$latest,
				implode( $and, $needs ),
				implode( $and, $has ),
				$current
			) )
		);
	}

	/**
	 * After installing an update, move the files to the correct directory.
	 *
	 * GitHub release zips extract to a directory named {repo}-{version}.
	 * This renames it to match the existing plugin directory.
	 *
	 * @param bool|\WP_Error $response   Install response.
	 * @param array          $hook_extra Extra arguments.
	 * @param array          $result     Installation result data.
	 * @return array Modified result.
	 */
	public function after_install( $response, $hook_extra, $result ) {
		// Only act when *this* plugin is being updated.
		if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->basename ) {
			return $result;
		}

		global $wp_filesystem;

		$install_directory = plugin_dir_path( $this->file );
		$wp_filesystem->move( $result['destination'], $install_directory );
		$result['destination'] = $install_directory;

		// Clear cache so the next check fetches fresh data.
		delete_transient( self::CACHE_KEY );

		return $result;
	}
}
