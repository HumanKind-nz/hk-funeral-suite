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
 * down from the newest release that is newer than the installed version.
 * A release is offered only if it has the plugin zip the release workflow
 * uploads (hk-funeral-suite-<tag>.zip) and the site meets that release's
 * own "Requires PHP" and "Requires at least" headers. A new major version
 * must name both; if they can't be read it is held back, and same-major
 * releases are still offered.
 *
 * Known limitations (deliberate, for now):
 * - Updates are only looked for in wp-admin requests: the updater is not
 *   loaded in cron or WP-CLI, so `wp plugin update` and background update
 *   checks don't see GitHub releases.
 * - On multisite each site keeps its own release cache (transients are
 *   per site), so a network asks GitHub once per site that is visited.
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

	/** @var array|null Release list cache for this request. */
	private ?array $releases_cache = null;

	/** @var int Requirement headers read in this request. */
	private int $header_fetches = 0;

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
	 * Caches. The 1.4.25 updater uses the same keys and the same schema, so
	 * a site moving between 1.4.25+ and 2.x reads the other's cache. A
	 * cache without the current schema number is ignored.
	 */

	/** Cache format version, shared with 1.4.25. */
	private const CACHE_SCHEMA = 1;

	/** Transient: the release list, with requirements read so far. */
	private const RELEASES_KEY = 'hk_fs_github_releases';

	/** Transient: set while GitHub is unavailable. */
	private const BACKOFF_KEY = 'hk_fs_github_backoff';

	/** Transient: the last update offered and verified. */
	private const OFFER_KEY = 'hk_fs_github_offer';

	/** Transient used by 2.0.0-rc.6 and earlier, and 1.4.24 and earlier. */
	private const LEGACY_CACHE_KEY = 'hk_funeral_github_response';

	/** Hours to cache the release list. */
	private const CACHE_DURATION = 4;

	/** Hours to back off after an error, and to cache the list while any requirement read failed. */
	private const ERROR_CACHE_DURATION = 1;

	/** Seconds a verified offer is kept while GitHub is unavailable (7 days). */
	private const OFFER_MAX_AGE = 604800;

	/** Releases to read from GitHub (newest first by date). */
	private const RELEASES_PER_PAGE = 20;

	/** Requirement headers to fetch per check. */
	private const MAX_HEADER_FETCHES = 4;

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
	 * The release list: cached, or read from GitHub.
	 *
	 * Each release is an array: tag, version, package, published_at, body,
	 * checked (requirements read attempted), known (read succeeded),
	 * requires_php, requires ('' when the release names none).
	 *
	 * @return array|null [schema, fetched_at, releases], or null while GitHub is unavailable.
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

		$request_uri = sprintf(
			'https://api.github.com/repos/%s/%s/releases?per_page=%d',
			self::GITHUB_USERNAME,
			self::GITHUB_REPO,
			self::RELEASES_PER_PAGE
		);

		$response = wp_remote_get( $request_uri, [
			'timeout' => 10,
			'headers' => [
				'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ),
				'Accept'     => 'application/vnd.github+json',
			],
		] );

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$list = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;

		if ( ! is_array( $list ) ) {
			$reason = is_wp_error( $response ) ? 'GitHub API error: ' . $response->get_error_message() : 'GitHub API returned HTTP ' . $code;
			self::debug_log( $reason );
			set_transient( self::BACKOFF_KEY, 1, self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS );
			return null;
		}

		$releases = [];
		foreach ( $list as $item ) {
			$release = $this->parse_release( $item );
			if ( null !== $release ) {
				$releases[] = $release;
			}
		}

		// GitHub lists releases by date, not version: newest version first.
		usort( $releases, fn( array $a, array $b ): int => version_compare( $b['version'], $a['version'] ) );

		$this->save_releases( [
			'schema'     => self::CACHE_SCHEMA,
			'fetched_at' => time(),
			'releases'   => $releases,
		] );
		delete_transient( self::LEGACY_CACHE_KEY );

		return $this->releases_cache;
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
			'checked'      => false,
			'known'        => false,
			'requires_php' => '',
			'requires'     => '',
		];
	}

	/**
	 * Store the release list. It expires 4 hours after it was read from
	 * GitHub, or 1 hour if any requirement read failed, so those are tried
	 * again sooner. Saving again (after reading requirements) doesn't
	 * extend that.
	 *
	 * @param array $cache Release list cache.
	 */
	private function save_releases( array $cache ): void {
		$hours = self::CACHE_DURATION;
		foreach ( $cache['releases'] as $release ) {
			if ( $release['checked'] && ! $release['known'] ) {
				$hours = self::ERROR_CACHE_DURATION;
				break;
			}
		}

		$ttl = max( 60, (int) $cache['fetched_at'] + $hours * HOUR_IN_SECONDS - time() );
		set_transient( self::RELEASES_KEY, $cache, $ttl );
		$this->releases_cache = $cache;
	}

	// -- Requirements ---------------------------------------------------------

	/**
	 * Fetch the main plugin file at a release tag and read its
	 * "Requires PHP" and "Requires at least" headers.
	 *
	 * @param string $tag Release tag as GitHub names it (e.g. "v3.0.0").
	 * @return array{requires_php: string, requires: string}|null Null if it could not be read.
	 */
	private function fetch_requirements( string $tag ): ?array {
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
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		// Only a real plugin header counts; an error page is not "no requirements".
		if ( 200 !== $code || false === strpos( $body, 'Plugin Name:' ) ) {
			self::debug_log( "Could not read the requirements of {$tag} (HTTP {$code})." );
			return null;
		}

		$header       = substr( $body, 0, self::HEADER_BYTES );
		$requires_php = $this->read_header_field( $header, 'Requires PHP' );
		$requires_wp  = $this->read_header_field( $header, 'Requires at least' );

		// A value that isn't a version number can't be compared: treat it as unreadable.
		foreach ( [ $requires_php, $requires_wp ] as $value ) {
			if ( '' !== $value && ! $this->is_version_number( $value ) ) {
				self::debug_log( "Unreadable requirement '{$value}' in {$tag}." );
				return null;
			}
		}

		return [
			'requires_php' => $requires_php,
			'requires'     => $requires_wp,
		];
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
	 * Whether a release can be offered on its requirements.
	 *
	 * A new major version needs both requirements named, valid and met.
	 * Within the installed major version, requirements that were read must
	 * be met; if they couldn't be read, the release is still offered.
	 *
	 * @param array  $release Release, with requirements read.
	 * @param string $current Installed version, normalised.
	 * @return bool
	 */
	private function release_is_compatible( array $release, string $current ): bool {
		if ( $this->major_version( $release['version'] ) > $this->major_version( $current ) ) {
			return $release['known']
				&& $this->is_version_number( $release['requires_php'] )
				&& $this->is_version_number( $release['requires'] )
				&& $this->site_meets( $release['requires_php'], $release['requires'] );
		}

		if ( $release['known'] ) {
			return $this->site_meets( $release['requires_php'], $release['requires'] );
		}

		return (bool) $release['checked'];
	}

	/**
	 * The newest release to offer: newer than the installed version and
	 * compatible, walking down from the newest. Reads requirements as it
	 * goes, at most MAX_HEADER_FETCHES per request (WordPress writes the
	 * update list twice in one check); a release not read yet is
	 * skipped this time and read on a later check.
	 *
	 * @param string $current Installed version, normalised.
	 * @return array|null Release, or null for no update.
	 */
	private function select_release( string $current ): ?array {
		$cache = $this->get_releases();
		if ( null === $cache ) {
			return null;
		}

		$dirty = false;
		$offer = null;

		foreach ( $cache['releases'] as $i => $release ) {
			if ( ! version_compare( $release['version'], $current, '>' ) ) {
				break; // Sorted newest first: the rest are older.
			}

			if ( ! $release['checked'] ) {
				if ( $this->header_fetches >= self::MAX_HEADER_FETCHES ) {
					continue;
				}
				++$this->header_fetches;
				$requirements            = $this->fetch_requirements( $release['tag'] );
				$release['checked']      = true;
				$release['known']        = null !== $requirements;
				$release['requires_php'] = $requirements['requires_php'] ?? '';
				$release['requires']     = $requirements['requires'] ?? '';
				$cache['releases'][ $i ] = $release;
				$dirty                   = true;
			}

			if ( $this->release_is_compatible( $release, $current ) ) {
				$offer = $release;
				break;
			}
		}

		if ( $dirty ) {
			$this->save_releases( $cache );
		}

		return $offer;
	}

	/**
	 * Requirement fields for the update transient and the plugin info
	 * response. Empty when the release names none or they are unknown.
	 *
	 * @param array $release Release.
	 * @return array<string, string>
	 */
	private function requirement_fields( array $release ): array {
		$fields = [];
		if ( '' !== $release['requires_php'] ) {
			$fields['requires_php'] = $release['requires_php'];
		}
		if ( '' !== $release['requires'] ) {
			$fields['requires'] = $release['requires'];
		}
		return $fields;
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

		// GitHub unavailable: keep an existing offer only if it is one we verified.
		if ( null === $this->get_releases() ) {
			return $this->revalidate_offer( $transient, $current );
		}

		$release = $this->select_release( $current );

		self::debug_log( sprintf(
			'Current %s, offered: %s',
			$current,
			$release ? sprintf( '%s (requires PHP %s, WP %s)', $release['version'], '' !== $release['requires_php'] ? $release['requires_php'] : '-', '' !== $release['requires'] ? $release['requires'] : '-' ) : 'none'
		) );

		if ( null === $release ) {
			delete_transient( self::OFFER_KEY );
			return $this->mark_up_to_date( $transient, $current );
		}

		$transient->response[ $this->basename ] = $this->offer_object( $release );
		unset( $transient->no_update[ $this->basename ] );

		set_transient(
			self::OFFER_KEY,
			[
				'schema'       => self::CACHE_SCHEMA,
				'version'      => $release['version'],
				'package'      => $release['package'],
				'known'        => $release['known'],
				'requires_php' => $release['requires_php'],
				'requires'     => $release['requires'],
				'verified_at'  => time(),
			],
			self::OFFER_MAX_AGE
		);

		return $transient;
	}

	/**
	 * The update entry for a release.
	 *
	 * @param array $release Release (version, package, requires_php, requires).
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
			$this->requirement_fields( $release )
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
	 * While GitHub is unavailable, offer only what this updater verified:
	 * the last offer it made, if that was in the last 7 days, is still newer
	 * than the installed version, and the site still meets its requirements.
	 * That offer is put back (WordPress rebuilds the update list on a full
	 * check, so it may be missing). Any other offer for this plugin is
	 * removed, so one that can't be shown to be compatible is never left.
	 *
	 * @param object $transient Update transient.
	 * @param string $current   Installed version.
	 * @return object
	 */
	private function revalidate_offer( $transient, string $current ) {
		$verified = get_transient( self::OFFER_KEY );

		$valid = is_array( $verified )
			&& self::CACHE_SCHEMA === ( $verified['schema'] ?? 0 )
			&& time() - (int) ( $verified['verified_at'] ?? 0 ) < self::OFFER_MAX_AGE
			&& ! empty( $verified['version'] )
			&& ! empty( $verified['package'] )
			&& version_compare( (string) $verified['version'], $current, '>' );

		$release = $valid ? [
			'version'      => (string) $verified['version'],
			'package'      => (string) $verified['package'],
			'checked'      => true,
			'known'        => ! empty( $verified['known'] ),
			'requires_php' => (string) ( $verified['requires_php'] ?? '' ),
			'requires'     => (string) ( $verified['requires'] ?? '' ),
		] : null;

		if ( null !== $release && $this->release_is_compatible( $release, $current ) ) {
			$transient->response[ $this->basename ] = $this->offer_object( $release );
			unset( $transient->no_update[ $this->basename ] );
			return $transient;
		}

		if ( isset( $transient->response[ $this->basename ] ) ) {
			return $this->mark_up_to_date( $transient, $current );
		}

		return $transient;
	}

	/**
	 * Provide plugin details for the "View details" modal in the admin.
	 *
	 * Describes the release on offer. When none is, it describes the
	 * installed version, so WordPress shows "Latest version installed"
	 * rather than an update button for a release this site can't run (the
	 * Plugins screen note says why).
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
		$cache   = $this->get_releases();
		if ( null === $cache || '' === $current ) {
			return $res;
		}

		$release = null;
		$offer   = get_transient( self::OFFER_KEY );
		foreach ( $cache['releases'] as $candidate ) {
			if ( is_array( $offer ) && ( $offer['version'] ?? null ) === $candidate['version'] ) {
				$release = $candidate;
				break;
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
			foreach ( $cache['releases'] as $candidate ) {
				if ( $candidate['version'] === $current ) {
					$release = $candidate;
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
		foreach ( $this->requirement_fields( $release ) as $key => $value ) {
			$info->$key = $value;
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
	 * Reads the cached release list only: no request to GitHub while the
	 * screen renders. Shown for the newest newer release whose requirements
	 * were read and that this site falls short of.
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
			if ( ! version_compare( $release['version'], $current, '>' ) || $this->release_is_compatible( $release, $current ) ) {
				break; // Older, or a newer one that is offered: nothing to explain.
			}
			if ( $release['known'] && ( '' !== $release['requires_php'] || '' !== $release['requires'] ) && ! $this->site_meets( $release['requires_php'], $release['requires'] ) ) {
				$blocked = $release;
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
			esc_html( sprintf(
				/* translators: 1: new plugin version, 2: required versions, 3: this site's versions, 4: installed plugin version */
				__( 'HumanKind Funeral Suite %1$s needs %2$s or later. This site has %3$s, so %1$s isn\'t offered here. Version %4$s keeps working, and %1$s will be offered once this site meets those requirements.', 'hk-funeral-suite' ),
				$blocked['version'],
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

		// Clear the caches so the next check fetches fresh data.
		delete_transient( self::RELEASES_KEY );
		delete_transient( self::OFFER_KEY );
		delete_transient( self::LEGACY_CACHE_KEY );

		return $result;
	}
}
