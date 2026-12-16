<?php
/**
 * GitHub release auto-updater.
 *
 * Hooks into the WordPress update system so updates from GitHub releases
 * appear in Dashboard -> Updates with one-click install. Based on the
 * pattern from weave-cache-purge-helper, improved with better error
 * handling and plugin details modal support.
 *
 * Offers the newest GitHub release this site can run. It reads the list of
 * releases (not GitHub's "latest" release: 2.x releases are published
 * without being marked latest, so 1.4.24 and earlier, which only read
 * "latest", take 1.4.25 first), skips drafts and prereleases, and walks
 * down from the newest release that is newer than the installed version,
 * reading further pages of the list (up to 5 of 20) while nothing on the
 * pages read so far can be offered.
 *
 * A release is offered only if it has the plugin zip the release workflow
 * uploads (hk-funeral-suite-<tag>.zip) and the site meets its
 * requirements: the release's own "Requires PHP" and "Requires at least"
 * headers, and never less than the known floor of its major version (2.x:
 * PHP 8.1, WordPress 6.6). A new major version must have its headers read
 * and name both. Each tag's requirements are read once and kept, as tags
 * don't change.
 *
 * Two guards run on every request, not only in wp-admin, so background
 * and WP-CLI updates get them too: the downloaded package's own header is
 * checked against this site before anything is replaced (and its folder
 * renamed to hk-funeral-suite), and an offer in the update list that this
 * site no longer meets is dropped whenever the list is read.
 *
 * Known limitations (deliberate, for now):
 * - Updates are only looked for in wp-admin requests: the update check is
 *   not loaded in cron or WP-CLI, so `wp plugin update` and background
 *   update checks don't see GitHub releases (the install guards above do
 *   run there).
 * - On multisite each site keeps its own release cache and requirements
 *   (options and transients are per site), so a network asks GitHub once
 *   per site that is visited.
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
 * Bootstrap — install guards on every request, update checks in wp-admin.
 */
function bootstrap(): void {
	add_action( 'plugins_loaded', function () {
		$updater = HK_Funeral_GitHub_Updater::init( HK_FS_PLUGIN_FILE );
		if ( is_admin() ) {
			$updater->enable_update_checks();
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

	/** @var array|null Release list cache for this request. */
	private ?array $releases_cache = null;

	/** @var array|null Requirements per tag, for this request. */
	private ?array $requirements_cache = null;

	/** @var int Requirement headers read in this request. */
	private int $header_fetches = 0;

	/** @var bool Whether this plugin was active at the start of the request. */
	private bool $active = false;

	/** @var bool Whether this plugin was network-activated at the start of the request. */
	private bool $network_active = false;

	/** @var bool Whether the update checks are hooked. */
	private bool $checks_enabled = false;

	// -- Configuration --------------------------------------------------------

	/** GitHub organisation or username. */
	private const GITHUB_USERNAME = 'HumanKind-nz';

	/** GitHub repository name. */
	private const GITHUB_REPO = 'hk-funeral-suite';

	/** Plugin icon — small (128x128). Served from BunnyCDN. */
	public const ICON_SMALL = 'https://weave-hk-github.b-cdn.net/humankind/icon-128x128.png';

	/** Plugin icon — large (256x256). Served from BunnyCDN. */
	public const ICON_LARGE = 'https://weave-hk-github.b-cdn.net/humankind/icon-256x256.png';

	/*
	 * Storage. The 1.4.25 updater uses the same keys and the same schema,
	 * so a site moving between 1.4.25+ and 2.x reads the other's data.
	 * Anything without the current schema number is ignored.
	 */

	/** Storage format version, shared with 1.4.25. */
	private const CACHE_SCHEMA = 3;

	/** Transient: the release list (4 hours). */
	private const RELEASES_KEY = 'hk_fs_github_releases';

	/** Option: requirements per release tag, kept. */
	private const REQUIREMENTS_KEY = 'hk_fs_github_requirements';

	/** Transient: set while GitHub is unavailable. */
	private const BACKOFF_KEY = 'hk_fs_github_backoff';

	/** Transient: the last offer made. */
	private const OFFER_KEY = 'hk_fs_github_offer';

	/** Transient used by 2.0.0-rc.6 and earlier, and 1.4.24 and earlier. */
	private const LEGACY_CACHE_KEY = 'hk_funeral_github_response';

	/** Hours the release list is kept. */
	private const CACHE_DURATION = 4;

	/** Hours to back off after an error, and to keep a failed header read. */
	private const ERROR_CACHE_DURATION = 1;

	/** Seconds a verified offer is kept while a lookup can't finish (7 days). */
	private const OFFER_MAX_AGE = 604800;

	/** Requirements are kept for at most this many tags. */
	private const MAX_STORED_TAGS = 100;

	/** Releases per page of the list. */
	private const RELEASES_PER_PAGE = 20;

	/** Pages of the list read at most. */
	private const MAX_PAGES = 5;

	/** Requirement headers read per request. */
	private const MAX_HEADER_FETCHES = 4;

	/**
	 * The least each major version is known to need, applied even when a
	 * release's own header can't be read. A header can ask for more, never
	 * less. Meeting a floor is not verification: an offer is verified only
	 * when its own header was read.
	 */
	private const KNOWN_FLOORS = [
		2 => [
			'requires_php' => '8.1',
			'requires'     => '6.6',
		],
	];

	/** Main plugin file name, in the repository and in the package. */
	private const MAIN_FILE = 'hk-funeral-suite.php';

	/** How much of the main plugin file holds its header (same as get_file_data()). */
	private const HEADER_BYTES = 8192;

	// -- Lifecycle ------------------------------------------------------------

	/**
	 * Private constructor — use init() instead. Registers the install
	 * guards, which run on every request (wp-admin, cron and WP-CLI). The
	 * update checks themselves are added by enable_update_checks().
	 *
	 * @param string $file Main plugin file path.
	 */
	private function __construct( string $file ) {
		$this->file           = $file;
		$this->basename       = plugin_basename( $this->file );
		$this->network_active = $this->is_network_active();
		$this->active         = $this->is_active_now();

		add_filter( 'upgrader_source_selection', [ $this, 'source_selection' ], 10, 4 );
		add_filter( 'upgrader_post_install', [ $this, 'after_install' ], 10, 3 );
		add_filter( 'site_transient_update_plugins', [ $this, 'filter_update_list' ] );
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

	/**
	 * Look for updates on GitHub (wp-admin only, for now).
	 *
	 * @return self
	 */
	public function enable_update_checks(): self {
		if ( ! $this->checks_enabled ) {
			$this->checks_enabled = true;
			add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_update' ] );
			add_filter( 'plugins_api', [ $this, 'plugin_info' ], 20, 3 );

			// Quiet note on the Plugins screen when a newer release needs more than this site has.
			add_action( 'admin_notices', [ $this, 'requirements_notice' ] );
			add_action( 'network_admin_notices', [ $this, 'requirements_notice' ] );
		}
		return $this;
	}

	// -- Helpers --------------------------------------------------------------

	/**
	 * Whether this plugin is active, from the stored plugin lists (no need
	 * to load wp-admin's plugin functions on every request).
	 *
	 * @return bool
	 */
	private function is_active_now(): bool {
		return in_array( $this->basename, (array) get_option( 'active_plugins', [] ), true ) || $this->is_network_active();
	}

	/**
	 * Whether this plugin is network-activated.
	 *
	 * @return bool
	 */
	private function is_network_active(): bool {
		return is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', [] ) )[ $this->basename ] );
	}

	/**
	 * When an update of this plugin is stopped before anything is
	 * replaced: WordPress has already deactivated the plugin for a single
	 * (non-bulk) update, so put it back as it was at the start of the
	 * request. Silent, as WordPress deactivated it silently.
	 *
	 * @param \WP_Error $error Why the update was stopped.
	 * @return \WP_Error The same error.
	 */
	private function stop_update( \WP_Error $error ): \WP_Error {
		if ( $this->active && ! $this->is_active_now() ) {
			if ( ! function_exists( 'activate_plugin' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			activate_plugin( $this->basename, '', $this->network_active, true );
		}
		return $error;
	}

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
	 * Whether a value is a plain version number ("8.1", "6.6.2").
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private function is_version_number( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\d+(\.\d+)*$/', $value );
	}

	/**
	 * The higher of two version requirements ('' means none).
	 *
	 * @param string $a Version or ''.
	 * @param string $b Version or ''.
	 * @return string
	 */
	private function higher_requirement( string $a, string $b ): string {
		if ( '' === $a ) {
			return $b;
		}
		if ( '' === $b ) {
			return $a;
		}
		return version_compare( $a, $b, '>=' ) ? $a : $b;
	}

	/**
	 * The known floor of a version's major version.
	 *
	 * @param string $version Version.
	 * @return array{requires_php: string, requires: string} '' where there is none.
	 */
	private function floor_for( string $version ): array {
		return self::KNOWN_FLOORS[ $this->major_version( $version ) ] ?? [
			'requires_php' => '',
			'requires'     => '',
		];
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

	// -- Release list ---------------------------------------------------------

	/**
	 * The release list: cached, or the first page read from GitHub.
	 *
	 * Releases are arrays (tag, version, package, published_at, body),
	 * newest version first. 'pages' is how many pages have been read and
	 * 'complete' whether the list ended.
	 *
	 * @return array|null Cache array, or null while GitHub is unavailable.
	 */
	private function get_releases(): ?array {
		if ( null !== $this->releases_cache ) {
			return $this->releases_cache;
		}

		$cached = get_transient( self::RELEASES_KEY );
		if ( is_array( $cached ) && self::CACHE_SCHEMA === ( $cached['schema'] ?? 0 ) && isset( $cached['releases'] ) && is_array( $cached['releases'] ) ) {
			$this->releases_cache = $cached;
			return $this->releases_cache;
		}

		if ( false !== get_transient( self::BACKOFF_KEY ) ) {
			return null; // GitHub failed recently: don't ask again yet.
		}

		$page = $this->fetch_page( 1 );
		if ( null === $page ) {
			set_transient( self::BACKOFF_KEY, 1, self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS );
			return null;
		}

		$cache = $this->merge_releases(
			[
				'schema'     => self::CACHE_SCHEMA,
				'fetched_at' => time(),
				'pages'      => 1,
				'complete'   => $page['complete'],
				'releases'   => [],
			],
			$page['releases']
		);
		$this->save_releases( $cache );
		delete_transient( self::LEGACY_CACHE_KEY );

		return $this->releases_cache;
	}

	/**
	 * Read one page of the release list from GitHub.
	 *
	 * @param int $page Page number, from 1.
	 * @return array|null ['releases' => offerable releases, 'complete' => whether the list ended], or null on failure.
	 */
	private function fetch_page( int $page ): ?array {
		$request_uri = sprintf(
			'https://api.github.com/repos/%s/%s/releases?per_page=%d&page=%d',
			self::GITHUB_USERNAME,
			self::GITHUB_REPO,
			self::RELEASES_PER_PAGE,
			$page
		);

		$response = wp_remote_get(
			$request_uri,
			[
				'timeout' => 10,
				'headers' => [
					'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
					'Accept'     => 'application/vnd.github+json',
				],
			]
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$list = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;

		if ( ! is_array( $list ) ) {
			$reason = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . $code;
			self::debug_log( "GitHub API error (page {$page}): {$reason}" );
			return null;
		}

		$releases = [];
		foreach ( $list as $item ) {
			$release = $this->parse_release( $item );
			if ( null !== $release ) {
				$releases[] = $release;
			}
		}

		return [
			'releases' => $releases,
			'complete' => count( $list ) < self::RELEASES_PER_PAGE,
		];
	}

	/**
	 * Add releases to the list, once per tag, newest version first.
	 *
	 * @param array $cache    Release list cache.
	 * @param array $releases Releases to add.
	 * @return array
	 */
	private function merge_releases( array $cache, array $releases ): array {
		$by_tag = [];
		foreach ( array_merge( $cache['releases'], $releases ) as $release ) {
			$by_tag[ $release['tag'] ] = $release;
		}
		$merged = array_values( $by_tag );

		// GitHub lists releases by date, not version.
		usort( $merged, fn( array $a, array $b ): int => version_compare( $b['version'], $a['version'] ) );

		$cache['releases'] = $merged;
		return $cache;
	}

	/**
	 * One GitHub release as an offerable release, or null when it can't be
	 * offered: a draft, a prerelease, a tag that isn't a version, or no
	 * plugin zip named for its tag (never "the first asset").
	 *
	 * @param mixed $item Release from the GitHub API.
	 * @return array|null
	 */
	private function parse_release( $item ): ?array {
		if ( ! is_array( $item ) || ! empty( $item['draft'] ) || ! empty( $item['prerelease'] ) || empty( $item['tag_name'] ) ) {
			return null;
		}

		$tag     = (string) $item['tag_name'];
		$version = $this->normalize_version( $tag );
		if ( ! preg_match( '/^\d+\.\d+(\.\d+)*$/', $version ) ) {
			return null;
		}

		// The release workflow uploads hk-funeral-suite-<tag>.zip.
		$zip_name = 'hk-funeral-suite-' . $tag . '.zip';
		$package  = '';
		foreach ( (array) ( $item['assets'] ?? [] ) as $asset ) {
			if ( is_array( $asset ) && ( $asset['name'] ?? '' ) === $zip_name && ! empty( $asset['browser_download_url'] ) ) {
				$package = (string) $asset['browser_download_url'];
				break;
			}
		}
		if ( '' === $package ) {
			return null;
		}

		return [
			'tag'          => $tag,
			'version'      => $version,
			'package'      => $package,
			'published_at' => (string) ( $item['published_at'] ?? '' ),
			'body'         => (string) ( $item['body'] ?? '' ),
		];
	}

	/**
	 * Store the release list until 4 hours after its first page was read.
	 * Saving again (after reading more pages) doesn't extend that.
	 *
	 * @param array $cache Release list cache.
	 */
	private function save_releases( array $cache ): void {
		$ttl = max( 60, (int) $cache['fetched_at'] + self::CACHE_DURATION * HOUR_IN_SECONDS - time() );
		set_transient( self::RELEASES_KEY, $cache, $ttl );
		$this->releases_cache = $cache;
	}

	// -- Requirements ---------------------------------------------------------

	/**
	 * Requirements read so far, per tag. Kept in an option, not the
	 * 4-hour list cache: a tag's header never changes, so each is read
	 * once. A failed read is kept for an hour, then tried again.
	 *
	 * @return array Tag => ['known' => bool, 'requires_php', 'requires', 'checked_at' => int].
	 */
	private function get_requirement_store(): array {
		if ( null !== $this->requirements_cache ) {
			return $this->requirements_cache;
		}

		$stored = get_option( self::REQUIREMENTS_KEY );

		$this->requirements_cache = ( is_array( $stored ) && self::CACHE_SCHEMA === ( $stored['schema'] ?? 0 ) && is_array( $stored['tags'] ?? null ) )
			? $stored['tags']
			: [];

		return $this->requirements_cache;
	}

	/**
	 * Record what was read for a tag, keeping the most recent
	 * MAX_STORED_TAGS entries.
	 *
	 * @param string     $tag          Release tag.
	 * @param array|null $requirements Read requirements, or null if the read failed.
	 */
	private function store_requirements( string $tag, ?array $requirements ): void {
		$tags         = $this->get_requirement_store();
		$tags[ $tag ] = [
			'known'        => null !== $requirements,
			'requires_php' => $requirements['requires_php'] ?? '',
			'requires'     => $requirements['requires'] ?? '',
			'checked_at'   => time(),
		];

		if ( count( $tags ) > self::MAX_STORED_TAGS ) {
			uasort( $tags, fn( array $a, array $b ): int => $b['checked_at'] <=> $a['checked_at'] );
			$tags = array_slice( $tags, 0, self::MAX_STORED_TAGS, true );
		}

		$this->requirements_cache = $tags;
		update_option(
			self::REQUIREMENTS_KEY,
			[
				'schema' => self::CACHE_SCHEMA,
				'tags'   => $tags,
			],
			false
		);
	}

	/**
	 * What is known about a tag's requirements.
	 *
	 * 'state' is 'known' (header read), 'failed' (read failed within the
	 * hour), 'stale' (read failed over an hour ago: try again) or 'unread'.
	 * 'checked' is true for known and failed.
	 *
	 * @param string $tag Release tag.
	 * @return array ['state', 'checked', 'known', 'requires_php', 'requires'].
	 */
	private function requirements_for( string $tag ): array {
		$entry = $this->get_requirement_store()[ $tag ] ?? null;

		if ( ! is_array( $entry ) ) {
			return [
				'state'        => 'unread',
				'checked'      => false,
				'known'        => false,
				'requires_php' => '',
				'requires'     => '',
			];
		}

		if ( empty( $entry['known'] ) ) {
			$fresh = time() - (int) ( $entry['checked_at'] ?? 0 ) < self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS;
			return [
				'state'        => $fresh ? 'failed' : 'stale',
				'checked'      => $fresh,
				'known'        => false,
				'requires_php' => '',
				'requires'     => '',
			];
		}

		return [
			'state'        => 'known',
			'checked'      => true,
			'known'        => true,
			'requires_php' => (string) ( $entry['requires_php'] ?? '' ),
			'requires'     => (string) ( $entry['requires'] ?? '' ),
		];
	}

	/**
	 * Fetch the main plugin file at a release tag and read its
	 * "Requires PHP" and "Requires at least" headers.
	 *
	 * @param string $tag Release tag as GitHub names it (e.g. "v3.0.0").
	 * @return array|null ['requires_php', 'requires', 'version'], or null if it could not be read.
	 */
	private function fetch_requirements( string $tag ): ?array {
		$url = sprintf(
			'https://raw.githubusercontent.com/%s/%s/%s/%s',
			self::GITHUB_USERNAME,
			self::GITHUB_REPO,
			rawurlencode( $tag ),
			self::MAIN_FILE
		);

		$response = wp_remote_get(
			$url,
			[
				'timeout' => 10,
				'headers' => [
					'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			self::debug_log( "Could not read the requirements of {$tag}: " . $response->get_error_message() );
			return null;
		}

		$code         = (int) wp_remote_retrieve_response_code( $response );
		$requirements = 200 === $code ? $this->parse_requirements( (string) wp_remote_retrieve_body( $response ) ) : null;

		if ( null === $requirements ) {
			self::debug_log( "Could not read the requirements of {$tag} (HTTP {$code})." );
		}

		return $requirements;
	}

	/**
	 * Read "Requires PHP", "Requires at least" and "Version" from the top
	 * of a plugin file. Only a real plugin header counts (an error page is
	 * not "no requirements"), and a requirement that isn't a version number
	 * can't be compared, so either makes the header unreadable.
	 *
	 * @param string $contents Plugin file contents.
	 * @return array|null ['requires_php', 'requires', 'version'], or null if unreadable.
	 */
	private function parse_requirements( string $contents ): ?array {
		if ( false === strpos( $contents, 'Plugin Name:' ) ) {
			return null;
		}

		$header       = substr( $contents, 0, self::HEADER_BYTES );
		$requirements = [
			'requires_php' => $this->read_header_field( $header, 'Requires PHP' ),
			'requires'     => $this->read_header_field( $header, 'Requires at least' ),
			'version'      => $this->normalize_version( $this->read_header_field( $header, 'Version' ) ),
		];

		foreach ( [ 'requires_php', 'requires' ] as $key ) {
			if ( '' !== $requirements[ $key ] && ! $this->is_version_number( $requirements[ $key ] ) ) {
				return null;
			}
		}

		return $requirements;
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
	 * The requirements that apply to a release: its header's, raised to
	 * the known floor of its major version. Values are '' where neither
	 * names one.
	 *
	 * @param string $version      Release version.
	 * @param array  $requirements From requirements_for().
	 * @return array{requires_php: string, requires: string}
	 */
	private function effective_requirements( string $version, array $requirements ): array {
		$floor = $this->floor_for( $version );
		$known = ! empty( $requirements['known'] );

		return [
			'requires_php' => $this->higher_requirement( $known ? (string) $requirements['requires_php'] : '', $floor['requires_php'] ),
			'requires'     => $this->higher_requirement( $known ? (string) $requirements['requires'] : '', $floor['requires'] ),
		];
	}

	/**
	 * Whether this site's PHP and WordPress meet the given requirements.
	 *
	 * @param string $requires_php Required PHP version, '' for none.
	 * @param string $requires_wp  Required WordPress version, '' for none.
	 * @return bool
	 */
	private function site_meets( string $requires_php, string $requires_wp ): bool {
		return is_php_version_compatible( $requires_php ) && is_wp_version_compatible( $requires_wp );
	}

	/**
	 * Whether this site meets a version's known floor (true where there is
	 * none). Checked before spending a header read on a release.
	 *
	 * @param string $version Version.
	 * @return bool
	 */
	private function site_meets_floor( string $version ): bool {
		$floor = $this->floor_for( $version );
		return $this->site_meets( $floor['requires_php'], $floor['requires'] );
	}

	/**
	 * Whether a release can be offered on its requirements.
	 *
	 * Every release must meet its major version's known floor. A new major
	 * version also needs its header read, naming both requirements, and
	 * met. Within the installed major version, a read header must be met;
	 * if it couldn't be read, the floor (if any) decides.
	 *
	 * @param string $version      Release version.
	 * @param array  $requirements From requirements_for().
	 * @param string $current      Installed version, normalised.
	 * @return bool
	 */
	private function is_compatible( string $version, array $requirements, string $current ): bool {
		$effective = $this->effective_requirements( $version, $requirements );

		if ( $this->major_version( $version ) > $this->major_version( $current ) ) {
			return ! empty( $requirements['known'] )
				&& $this->is_version_number( $requirements['requires_php'] )
				&& $this->is_version_number( $requirements['requires'] )
				&& $this->site_meets( $effective['requires_php'], $effective['requires'] );
		}

		if ( empty( $requirements['checked'] ) ) {
			return false; // Not read yet: decide on a later check.
		}

		return $this->site_meets( $effective['requires_php'], $effective['requires'] );
	}

	/**
	 * The newest release to offer: newer than the installed version and
	 * compatible, walking down from the newest and reading more pages of
	 * the list while nothing can be offered.
	 *
	 * A release under its major version's known floor is skipped without
	 * reading its header. Unread headers are read first; headers whose
	 * read failed over an hour ago are tried again only after that. At
	 * most MAX_HEADER_FETCHES are read per request (WordPress writes the
	 * update list twice in one check).
	 *
	 * The lookup is incomplete when a release couldn't be decided (no
	 * header reads left) or a further page couldn't be read: the caller
	 * then keeps the verified offer rather than report "no update".
	 *
	 * @param string $current Installed version, normalised.
	 * @return array ['release' => release with 'requirements', or null; 'complete' => bool].
	 */
	private function select_release( string $current ): array {
		$cache = $this->get_releases();
		if ( null === $cache ) {
			return [
				'release'  => null,
				'complete' => false,
			];
		}

		while ( true ) {
			$undecided = false;
			$stale     = [];

			foreach ( $cache['releases'] as $release ) {
				if ( ! version_compare( $release['version'], $current, '>' ) ) {
					break; // Sorted newest first: the rest are older.
				}
				if ( ! $this->site_meets_floor( $release['version'] ) ) {
					continue; // Can't be offered here whatever its header says.
				}

				$requirements = $this->requirements_for( $release['tag'] );
				if ( 'stale' === $requirements['state'] ) {
					$stale[] = $release; // Retried after the unread ones.
					continue;
				}
				if ( 'unread' === $requirements['state'] ) {
					$requirements = $this->read_requirements( $release['tag'] );
					if ( null === $requirements ) {
						$undecided = true;
						continue;
					}
				}

				if ( $this->is_compatible( $release['version'], $requirements, $current ) ) {
					$release['requirements'] = $requirements;
					return [
						'release'  => $release,
						'complete' => true,
					];
				}
			}

			foreach ( $stale as $release ) {
				$requirements = $this->read_requirements( $release['tag'] );
				if ( null === $requirements ) {
					$undecided = true;
					continue;
				}
				if ( $this->is_compatible( $release['version'], $requirements, $current ) ) {
					$release['requirements'] = $requirements;
					return [
						'release'  => $release,
						'complete' => true,
					];
				}
			}

			if ( $undecided ) {
				return [
					'release'  => null,
					'complete' => false,
				];
			}
			if ( ! empty( $cache['complete'] ) || (int) $cache['pages'] >= self::MAX_PAGES ) {
				return [
					'release'  => null,
					'complete' => true,
				];
			}

			// Nothing to offer on the pages read so far: read the next page.
			$page = $this->fetch_page( (int) $cache['pages'] + 1 );
			if ( null === $page ) {
				return [
					'release'  => null,
					'complete' => false,
				]; // Try again on a later check.
			}

			$cache             = $this->merge_releases( $cache, $page['releases'] );
			$cache['pages']    = (int) $cache['pages'] + 1;
			$cache['complete'] = $page['complete'];
			$this->save_releases( $cache );
		}
	}

	/**
	 * Read and store a tag's requirements, if the per-request budget
	 * allows.
	 *
	 * @param string $tag Release tag.
	 * @return array|null From requirements_for(), or null if no reads are left.
	 */
	private function read_requirements( string $tag ): ?array {
		if ( $this->header_fetches >= self::MAX_HEADER_FETCHES ) {
			return null;
		}
		++$this->header_fetches;
		$read = $this->fetch_requirements( $tag );
		$this->store_requirements(
			$tag,
			null === $read ? null : [
				'requires_php' => $read['requires_php'],
				'requires'     => $read['requires'],
			]
		);
		return $this->requirements_for( $tag );
	}

	/**
	 * Requirement fields for the update transient: the effective
	 * requirements, where there are any.
	 *
	 * @param string $version      Release version.
	 * @param array  $requirements From requirements_for().
	 * @return array<string, string>
	 */
	private function requirement_fields( string $version, array $requirements ): array {
		return array_filter(
			$this->effective_requirements( $version, $requirements ),
			fn( string $value ): bool => '' !== $value
		);
	}

	/**
	 * The last offer, if it can be kept while a lookup can't finish: its
	 * header was read (verified), it is under 7 days old, newer than the
	 * installed version and compatible, and the release list (when there
	 * is one) doesn't contradict it: the same version must have the same
	 * package, and a list that was read to the end must still contain it.
	 *
	 * @param string     $current Installed version.
	 * @param array|null $cache   Release list, or null if unavailable.
	 * @return array|null ['tag', 'version', 'package', 'requirements'].
	 */
	private function get_retained_offer( string $current, ?array $cache ): ?array {
		$offer = get_transient( self::OFFER_KEY );

		if ( ! is_array( $offer )
			|| self::CACHE_SCHEMA !== ( $offer['schema'] ?? 0 )
			|| empty( $offer['known'] )
			|| time() - (int) ( $offer['offered_at'] ?? 0 ) >= self::OFFER_MAX_AGE
			|| empty( $offer['version'] ) || empty( $offer['package'] ) || empty( $offer['tag'] )
			|| ! version_compare( (string) $offer['version'], $current, '>' ) ) {
			return null;
		}

		$requirements = [
			'state'        => 'known',
			'checked'      => true,
			'known'        => true,
			'requires_php' => (string) ( $offer['requires_php'] ?? '' ),
			'requires'     => (string) ( $offer['requires'] ?? '' ),
		];
		if ( ! $this->is_compatible( (string) $offer['version'], $requirements, $current ) ) {
			return null;
		}

		if ( null !== $cache ) {
			$listed = false;
			foreach ( $cache['releases'] as $candidate ) {
				if ( (string) $offer['version'] === $candidate['version'] ) {
					if ( (string) $offer['package'] !== $candidate['package'] ) {
						return null;
					}
					$listed = true;
					break;
				}
			}
			if ( ! $listed && ! empty( $cache['complete'] ) ) {
				return null;
			}
		}

		return [
			'tag'          => (string) $offer['tag'],
			'version'      => (string) $offer['version'],
			'package'      => (string) $offer['package'],
			'requirements' => $requirements,
		];
	}

	// -- WordPress update hooks -----------------------------------------------

	/**
	 * Check whether a newer version is available on GitHub.
	 *
	 * @param object $transient The update_plugins transient data.
	 * @return object Modified transient.
	 */
	public function check_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$current = $this->get_current_version();
		if ( '' === $current ) {
			return $transient;
		}

		$lookup  = $this->select_release( $current );
		$release = $lookup['release'];

		self::debug_log(
			sprintf(
				'Current %s, offered: %s%s',
				$current,
				null !== $release ? $release['version'] . ' ' . wp_json_encode( $this->requirement_fields( $release['version'], $release['requirements'] ) ) : 'none',
				$lookup['complete'] ? '' : ' (lookup incomplete)'
			)
		);

		// GitHub unavailable or the lookup couldn't finish: offer only what was verified.
		if ( null === $release && ! $lookup['complete'] ) {
			return $this->revalidate_offer( $transient, $current, $this->releases_cache );
		}

		if ( null === $release ) {
			delete_transient( self::OFFER_KEY );
			return $this->mark_up_to_date( $transient, $current );
		}

		$transient->response[ $this->basename ] = $this->offer_object( $release );
		unset( $transient->no_update[ $this->basename ] );

		// Recorded for retention; kept through an incomplete lookup only if its header was read.
		set_transient(
			self::OFFER_KEY,
			[
				'schema'       => self::CACHE_SCHEMA,
				'tag'          => $release['tag'],
				'version'      => $release['version'],
				'package'      => $release['package'],
				'known'        => $release['requirements']['known'],
				'requires_php' => $release['requirements']['requires_php'],
				'requires'     => $release['requirements']['requires'],
				'offered_at'   => time(),
			],
			self::OFFER_MAX_AGE
		);

		return $transient;
	}

	/**
	 * The update entry for a release.
	 *
	 * @param array $release Release with 'requirements'.
	 * @return object
	 */
	private function offer_object( array $release ): object {
		return (object) array_merge(
			[
				'slug'        => dirname( $this->basename ),
				'plugin'      => $this->basename,
				'new_version' => $release['version'],
				'url'         => $this->get_plugin_data()['PluginURI'] ?? '',
				'tested'      => get_bloginfo( 'version' ),
				'package'     => $release['package'],
				'icons'       => [
					'1x' => self::ICON_SMALL,
					'2x' => self::ICON_LARGE,
				],
			],
			$this->requirement_fields( $release['version'], $release['requirements'] )
		);
	}

	/**
	 * No update: drop any offer and list the plugin as up to date on its
	 * installed version, with the installed version's requirements.
	 *
	 * Always writes our own no_update entry, never only when one is
	 * missing. WordPress core populates no_update for every plugin it
	 * checked, and a core entry for a plugin it does not host carries none
	 * of our metadata, so a guarded write meant the icons, url, requires
	 * and requires_php never reached the Plugins screen.
	 *
	 * @param object $transient Update transient.
	 * @param string $current   Installed version.
	 * @return object
	 */
	private function mark_up_to_date( $transient, string $current ) {
		$plugin_data = $this->get_plugin_data();

		unset( $transient->response[ $this->basename ] );

		$transient->no_update[ $this->basename ] = (object) [
			'slug'         => dirname( $this->basename ),
			'plugin'       => $this->basename,
			'new_version'  => $current,
			'url'          => $plugin_data['PluginURI'] ?? '',
			'tested'       => get_bloginfo( 'version' ),
			'requires_php' => $plugin_data['RequiresPHP'] ?? '8.1',
			'requires'     => $plugin_data['RequiresWP'] ?? '6.6',
			'package'      => '',
			'icons'        => [
				'1x' => self::ICON_SMALL,
				'2x' => self::ICON_LARGE,
			],
		];

		return $transient;
	}

	/**
	 * When GitHub is unavailable or the lookup couldn't finish, offer only
	 * the last verified offer, if it can be kept (see get_retained_offer()).
	 * It is put back, as WordPress rebuilds the update list on a full
	 * check. Any other offer for this plugin is removed; nothing else is
	 * reported, as "no update" isn't known.
	 *
	 * @param object     $transient Update transient.
	 * @param string     $current   Installed version.
	 * @param array|null $cache     Release list, or null if unavailable.
	 * @return object
	 */
	private function revalidate_offer( $transient, string $current, ?array $cache ) {
		$retained = $this->get_retained_offer( $current, $cache );

		if ( null !== $retained ) {
			$transient->response[ $this->basename ] = $this->offer_object( $retained );
			unset( $transient->no_update[ $this->basename ] );
			return $transient;
		}

		if ( isset( $transient->response[ $this->basename ] ) ) {
			return $this->mark_up_to_date( $transient, $current );
		}

		return $transient;
	}

	/**
	 * Whenever the update list is read: drop this plugin's offer if the
	 * site no longer meets the requirements it carries (raised to the
	 * known floor of its version), for example after PHP was downgraded.
	 * Runs on every request (cron and WP-CLI too) and makes no request to
	 * GitHub.
	 *
	 * @param mixed $transient update_plugins value.
	 * @return mixed
	 */
	public function filter_update_list( $transient ) {
		if ( ! is_object( $transient ) || ! isset( $transient->response[ $this->basename ] ) || ! is_object( $transient->response[ $this->basename ] ) ) {
			return $transient;
		}

		$offer        = $transient->response[ $this->basename ];
		$current      = $this->get_current_version();
		$version      = $this->normalize_version( (string) ( $offer->new_version ?? '' ) );
		$requires_php = (string) ( $offer->requires_php ?? '' );
		$requires_wp  = (string) ( $offer->requires ?? '' );

		$requirements = [
			'state'        => 'known',
			'checked'      => true,
			'known'        => '' !== $requires_php || '' !== $requires_wp,
			'requires_php' => $requires_php,
			'requires'     => $requires_wp,
		];

		if ( '' !== $current && '' !== $version && $this->is_compatible( $version, $requirements, $current ) ) {
			return $transient;
		}

		$transient           = clone $transient;
		$transient->response = (array) $transient->response;
		unset( $transient->response[ $this->basename ] );
		return $transient;
	}

	/**
	 * Provide plugin details for the "View details" modal in the admin.
	 *
	 * Shows the release this plugin's update list offers, after the same
	 * checks the list gets (including the read-time check above), so
	 * "View details" never offers more than the update list does. With no
	 * offer it describes the installed version with no download link, so
	 * WordPress shows "Latest version installed" rather than an update
	 * button (the Plugins screen note says why a newer release isn't
	 * offered).
	 *
	 * @param object|false $res    Existing result.
	 * @param string       $action API action.
	 * @param object       $args   Request arguments.
	 * @return object|false Plugin info or pass-through.
	 */
	public function plugin_info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || dirname( $this->basename ) !== $args->slug ) {
			return $res;
		}

		$current = $this->get_current_version();
		if ( '' === $current ) {
			return $res;
		}

		$updates = get_site_transient( 'update_plugins' );
		$offer   = is_object( $updates ) && isset( $updates->response[ $this->basename ] ) && is_object( $updates->response[ $this->basename ] )
			? $updates->response[ $this->basename ]
			: null;
		$cache   = $this->get_releases();
		$release = null;

		if ( null !== $offer && ! empty( $offer->package ) && version_compare( (string) $offer->new_version, $current, '>' ) ) {
			$release = [
				'version'      => (string) $offer->new_version,
				'package'      => (string) $offer->package,
				'published_at' => '',
				'body'         => '',
				'requires_php' => (string) ( $offer->requires_php ?? '' ),
				'requires'     => (string) ( $offer->requires ?? '' ),
			];
			foreach ( null !== $cache ? $cache['releases'] : [] as $candidate ) {
				if ( $release['version'] === $candidate['version'] ) {
					if ( $release['package'] !== $candidate['package'] ) {
						$release = null; // GitHub lists a different package for this version.
					} else {
						$release['published_at'] = $candidate['published_at'];
						$release['body']         = $candidate['body'];
					}
					break;
				}
			}
		}

		if ( null === $release ) {
			$release = [
				'version'      => $current,
				'package'      => '',
				'published_at' => '',
				'body'         => '',
				'requires_php' => '',
				'requires'     => '',
			];
			foreach ( null !== $cache ? $cache['releases'] : [] as $candidate ) {
				if ( $current === $candidate['version'] ) {
					$release['published_at'] = $candidate['published_at'];
					$release['body']         = $candidate['body'];
					break;
				}
			}
		}

		$plugin_data = $this->get_plugin_data();

		$info                = new \stdClass();
		$info->name          = $plugin_data['Name'] ?? 'HumanKind Funeral Suite';
		$info->slug          = dirname( $this->basename );
		$info->version       = $release['version'];
		$info->author        = $plugin_data['AuthorName'] ?? 'HumanKind';
		$info->homepage      = $plugin_data['PluginURI'] ?? '';
		$info->tested        = get_bloginfo( 'version' );
		$info->last_updated  = $release['published_at'];
		$info->download_link = $release['package'];
		if ( '' !== $release['requires_php'] ) {
			$info->requires_php = $release['requires_php'];
		}
		if ( '' !== $release['requires'] ) {
			$info->requires = $release['requires'];
		}

		$info->sections = [
			'description' => $plugin_data['Description'] ?? '',
			'changelog'   => $release['body'],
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
	 * Reads stored data only: no request to GitHub while the screen
	 * renders. Shown for the newest newer release whose requirements are
	 * known (its header, or its major version's floor) and that this site
	 * falls short of.
	 */
	public function requirements_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, [ 'plugins', 'plugins-network' ], true ) ) {
			return;
		}

		$cache   = get_transient( self::RELEASES_KEY );
		$current = $this->get_current_version();
		if ( ! is_array( $cache ) || self::CACHE_SCHEMA !== ( $cache['schema'] ?? 0 ) || empty( $cache['releases'] ) || '' === $current ) {
			return;
		}

		$blocked = null;
		foreach ( $cache['releases'] as $release ) {
			if ( ! version_compare( $release['version'], $current, '>' ) ) {
				break;
			}

			$requirements = $this->requirements_for( $release['tag'] );
			if ( $this->is_compatible( $release['version'], $requirements, $current ) ) {
				break; // A newer release is offered: nothing to explain.
			}

			$effective = $this->effective_requirements( $release['version'], $requirements );
			if ( ( '' !== $effective['requires_php'] || '' !== $effective['requires'] ) && ! $this->site_meets( $effective['requires_php'], $effective['requires'] ) ) {
				$blocked = $release + $effective;
				break;
			}
		}
		if ( null === $blocked ) {
			return;
		}

		$needs = [];
		$has   = [];
		if ( '' !== $blocked['requires_php'] ) {
			/* translators: %s: PHP version */
			$needs[] = sprintf( __( 'PHP %s', 'hk-funeral-suite' ), $blocked['requires_php'] );
			/* translators: %s: PHP version */
			$has[] = sprintf( __( 'PHP %s', 'hk-funeral-suite' ), PHP_VERSION );
		}
		if ( '' !== $blocked['requires'] ) {
			/* translators: %s: WordPress version */
			$needs[] = sprintf( __( 'WordPress %s', 'hk-funeral-suite' ), $blocked['requires'] );
			/* translators: %s: WordPress version */
			$has[] = sprintf( __( 'WordPress %s', 'hk-funeral-suite' ), get_bloginfo( 'version' ) );
		}

		$and = __( ' and ', 'hk-funeral-suite' );

		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: new plugin version, 2: required versions, 3: this site's versions, 4: installed plugin version */
					__( 'HumanKind Funeral Suite %1$s needs %2$s or later. This site has %3$s, so %1$s isn\'t offered here. Version %4$s keeps working, and %1$s will be offered once this site meets those requirements.', 'hk-funeral-suite' ),
					$blocked['version'],
					implode( $and, $needs ),
					implode( $and, $has ),
					$current
				)
			)
		);
	}

	// -- Install guards (every request) ---------------------------------------

	/**
	 * Before an update of this plugin replaces anything: check the
	 * downloaded package's own header against this site, and give its
	 * folder this plugin's folder name.
	 *
	 * Runs for this plugin's own update only. Reads "Requires PHP",
	 * "Requires at least" and "Version" from the package's main file,
	 * raises them to the known floor of that version (2.x: PHP 8.1,
	 * WordPress 6.6), and returns a WP_Error if the site falls short, so
	 * WordPress stops before deleting the installed copy. Then, if the
	 * package's folder has another name, renames it to hk-funeral-suite
	 * inside the upgrade folder, so the update replaces this plugin's own
	 * folder.
	 *
	 * @param string|\WP_Error $source        Unpacked package folder.
	 * @param string           $remote_source Upgrade working folder.
	 * @param object           $upgrader      Upgrader.
	 * @param array            $hook_extra    Extra arguments.
	 * @return string|\WP_Error Package folder, or why the update was stopped.
	 */
	public function source_selection( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( is_wp_error( $source ) || ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== $this->basename ) {
			return $source;
		}

		global $wp_filesystem;
		$folder     = dirname( $this->basename );
		$source_dir = untrailingslashit( (string) $source );
		$main_file  = $source_dir . '/' . self::MAIN_FILE;

		$contents = ( is_object( $wp_filesystem ) && $wp_filesystem->exists( $main_file ) ) ? (string) $wp_filesystem->get_contents( $main_file ) : '';
		$package  = '' !== $contents ? $this->parse_requirements( $contents ) : null;
		if ( null === $package || ! preg_match( '/^\d+\.\d+/', $package['version'] ) ) {
			return $this->stop_update(
				new \WP_Error(
					'hk_fs_update_package_invalid',
					__( 'This HumanKind Funeral Suite update was not installed: its plugin header could not be read. The installed version is still in place.', 'hk-funeral-suite' )
				)
			);
		}

		$effective = $this->effective_requirements( $package['version'], [ 'known' => true ] + $package );
		if ( ! $this->site_meets( $effective['requires_php'], $effective['requires'] ) ) {
			return $this->stop_update(
				new \WP_Error(
					'hk_fs_update_incompatible',
					sprintf(
						/* translators: 1: package version, 2: required PHP, 3: required WordPress, 4: site PHP, 5: site WordPress */
						__( 'HumanKind Funeral Suite %1$s was not installed: it needs PHP %2$s and WordPress %3$s or later, and this site has PHP %4$s and WordPress %5$s. The installed version is still in place.', 'hk-funeral-suite' ),
						$package['version'],
						'' !== $effective['requires_php'] ? $effective['requires_php'] : '-',
						'' !== $effective['requires'] ? $effective['requires'] : '-',
						PHP_VERSION,
						get_bloginfo( 'version' )
					)
				)
			);
		}

		if ( basename( $source_dir ) === $folder ) {
			return $source;
		}

		$target = trailingslashit( dirname( $source_dir ) ) . $folder;
		if ( $wp_filesystem->exists( $target ) || ! $wp_filesystem->move( $source_dir, $target, false ) ) {
			return $this->stop_update(
				new \WP_Error(
					'hk_fs_update_rename_failed',
					__( 'This HumanKind Funeral Suite update was not installed: its folder could not be renamed to hk-funeral-suite. The installed version is still in place.', 'hk-funeral-suite' )
				)
			);
		}

		return trailingslashit( $target );
	}

	/**
	 * After this plugin is updated: clear the update caches. The install
	 * status is passed through unchanged (a WP_Error stays an error); the
	 * files are already in the right folder (see source_selection()).
	 *
	 * @param bool|\WP_Error $response   Install response.
	 * @param array          $hook_extra Extra arguments.
	 * @param array          $result     Installation result data.
	 * @return bool|\WP_Error Install response, unchanged.
	 */
	public function after_install( $response, $hook_extra, $result ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter signature.
		if ( is_wp_error( $response ) || ! is_array( $hook_extra ) || ( $hook_extra['plugin'] ?? '' ) !== $this->basename ) {
			return $response;
		}

		// Clear the caches so the next check fetches fresh data.
		delete_transient( self::RELEASES_KEY );
		delete_transient( self::OFFER_KEY );
		delete_transient( self::LEGACY_CACHE_KEY );

		return $response;
	}
}
