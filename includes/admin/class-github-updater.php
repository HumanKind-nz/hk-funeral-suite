<?php
/**
 * GitHub Update Checker
 *
 * Offers the newest GitHub release this site can run. It reads the list of
 * releases (not GitHub's "latest" release, so a 2.x release can be
 * published without being marked latest), skips drafts and prereleases,
 * and walks down from the newest release that is newer than the installed
 * version, reading further pages of the list (up to 5 of 20) while nothing
 * on the pages read so far can be offered.
 *
 * A release is offered only if it has the plugin zip the release workflow
 * uploads and the site meets its requirements: the release's own
 * "Requires PHP" and "Requires at least" headers, and never less than the
 * known floor of its major version (2.x: PHP 8.1, WordPress 6.6). A new
 * major version must have its headers read and name both. Each tag's
 * requirements are read once and kept, as tags don't change.
 *
 * @package    HK_Funeral_Suite
 * @subpackage Updates
 * @version    1.5.0
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class HK_Funeral_GitHub_Updater {
    private $file;
    private $plugin;
    private $basename;
    private $active;
    private $releases_cache;
    private $requirements_cache;
    private $header_fetches = 0; // requirement headers read in this request
    private $github_username = "HumanKind-nz";
    private $github_repo = "hk-funeral-suite";

    // Plugin icons
    private const ICON_SMALL = "https://weave-hk-github.b-cdn.net/humankind/icon-128x128.png";
    private const ICON_LARGE = "https://weave-hk-github.b-cdn.net/humankind/icon-256x256.png";

    /*
     * Storage. The 2.x updater uses the same keys and the same schema, so a
     * site moving between 1.4.25+ and 2.x reads the other's data. Anything
     * without the current schema number is ignored.
     */
    private const CACHE_SCHEMA = 2;
    private const RELEASES_KEY = 'hk_fs_github_releases';         // transient: the release list (4 hours)
    private const REQUIREMENTS_KEY = 'hk_fs_github_requirements'; // option: requirements per tag, kept
    private const BACKOFF_KEY = 'hk_fs_github_backoff';           // transient: set while GitHub is unavailable
    private const OFFER_KEY = 'hk_fs_github_offer';               // transient: the last verified offer
    private const LEGACY_CACHE_KEY = 'hk_funeral_github_response'; // 1.4.24 and earlier, and 2.0.0-rc.6 and earlier
    private const CACHE_DURATION = 4; // Hours the release list is kept
    private const ERROR_CACHE_DURATION = 1; // Hours to back off after an error, and to keep a failed header read
    private const OFFER_MAX_AGE = 604800; // 7 days: how long a verified offer is kept while GitHub is unavailable
    private const MAX_STORED_TAGS = 100; // requirements kept for at most this many tags

    // Release list paging, and requirement headers read per request
    private const RELEASES_PER_PAGE = 20;
    private const MAX_PAGES = 5;
    private const MAX_HEADER_FETCHES = 4;

    /*
     * The least each major version is known to need, applied even when a
     * release's own header can't be read. A release's header can ask for
     * more, never less.
     */
    private const KNOWN_FLOORS = [
        2 => ['requires_php' => '8.1', 'requires' => '6.6'],
    ];

    // Main plugin file name in the repository, read at the release tag for its requirements
    private const MAIN_FILE = 'hk-funeral-suite.php';

    // How much of the main plugin file to read for its header (same as get_file_data())
    private const HEADER_BYTES = 8192;

    /**
     * Constructor
     *
     * @param string $file Main plugin file path
     */
    public function __construct($file) {
        $this->file = $file;
        $this->basename = plugin_basename($this->file);

        // is_plugin_active() lives in wp-admin/includes/plugin.php, which isn't loaded this early on every request
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $this->active = is_plugin_active($this->basename);

        // Hook into the update check system
        add_filter("pre_set_site_transient_update_plugins", [$this, "check_update"]);
        add_filter("plugins_api", [$this, "plugin_info"], 20, 3);
        add_filter("upgrader_post_install", [$this, "after_install"], 10, 3);

        // Quiet note on the Plugins screen when a newer release needs more than this site has
        add_action("admin_notices", [$this, "requirements_notice"]);
        add_action("network_admin_notices", [$this, "requirements_notice"]);
    }

    /**
     * Initialize the updater
     *
     * @param string $file Main plugin file path
     * @return HK_Funeral_GitHub_Updater
     */
    public static function init($file) {
        static $instance = null;

        // Ensure we only create one instance
        if ($instance === null) {
            $instance = new self($file);
        }

        return $instance;
    }

    /**
     * Get plugin data only when needed
     *
     * @return array Plugin data
     */
    private function get_plugin_data() {
        if (empty($this->plugin) && is_admin() && function_exists("get_plugin_data")) {
            $this->plugin = get_plugin_data($this->file);
        }

        return $this->plugin;
    }

    /**
     * The installed version, from the plugin constant so it is known even
     * where get_plugin_data() is not loaded.
     *
     * @return string Normalized version, or '' if unknown
     */
    private function get_current_version() {
        if (defined('HK_FS_VERSION')) {
            return $this->normalize_version(HK_FS_VERSION);
        }

        $plugin_data = $this->get_plugin_data();
        return $this->normalize_version($plugin_data['Version'] ?? '');
    }

    /**
     * Normalize a version string by removing 'v' prefix
     *
     * @param string $version Version string
     * @return string Normalized version
     */
    private function normalize_version($version) {
        return ltrim((string) $version, "v");
    }

    /**
     * Major version number of a version string ("2.0.0" gives 2).
     *
     * @param string $version Normalized version
     * @return int
     */
    private function major_version($version) {
        return (int) strtok((string) $version, '.');
    }

    /**
     * Whether a string is a plain version number ("8.1", "6.6.2").
     *
     * @param mixed $value Value
     * @return bool
     */
    private function is_version_number($value) {
        return is_string($value) && preg_match('/^\d+(\.\d+)*$/', $value) === 1;
    }

    /**
     * The higher of two version requirements ('' means none).
     *
     * @param string $a Version or ''
     * @param string $b Version or ''
     * @return string
     */
    private function higher_requirement($a, $b) {
        if ($a === '') {
            return $b;
        }
        if ($b === '') {
            return $a;
        }
        return version_compare($a, $b, '>=') ? $a : $b;
    }

    /**
     * Log a genuine failure (not routine version checks).
     *
     * @param string $message Message
     */
    private function log($message) {
        error_log("HK Funeral GitHub Updater - " . $message);
    }

    // -- Release list ---------------------------------------------------------

    /**
     * The release list: cached, or the first page read from GitHub.
     *
     * Releases are arrays (tag, version, package, published_at, body),
     * newest version first. 'pages' is how many pages have been read and
     * 'complete' whether the list ended.
     *
     * @return array|false Cache array, or false while GitHub is unavailable
     */
    private function get_releases() {
        if (is_array($this->releases_cache)) {
            return $this->releases_cache;
        }

        $cached = get_transient(self::RELEASES_KEY);
        if (is_array($cached) && ($cached['schema'] ?? 0) === self::CACHE_SCHEMA && isset($cached['releases']) && is_array($cached['releases'])) {
            $this->releases_cache = $cached;
            return $this->releases_cache;
        }

        if (false !== get_transient(self::BACKOFF_KEY)) {
            return false; // GitHub failed recently: don't ask again yet
        }

        $page = $this->fetch_page(1);
        if ($page === null) {
            set_transient(self::BACKOFF_KEY, 1, self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS);
            return false;
        }

        $cache = [
            'schema' => self::CACHE_SCHEMA,
            'fetched_at' => time(),
            'pages' => 1,
            'complete' => $page['complete'],
            'releases' => [],
        ];
        $cache = $this->merge_releases($cache, $page['releases']);
        $this->save_releases($cache);
        delete_transient(self::LEGACY_CACHE_KEY);

        return $this->releases_cache;
    }

    /**
     * Read one page of the release list from GitHub.
     *
     * @param int $page Page number, from 1
     * @return array|null ['releases' => offerable releases, 'complete' => whether the list ended], or null on failure
     */
    private function fetch_page($page) {
        $request_uri = sprintf(
            "https://api.github.com/repos/%s/%s/releases?per_page=%d&page=%d",
            $this->github_username,
            $this->github_repo,
            self::RELEASES_PER_PAGE,
            $page
        );

        $response = wp_remote_get($request_uri, [
            'timeout' => 10,
            'headers' => [
                'User-Agent' => 'WordPress/' . get_bloginfo('version'),
                'Accept' => 'application/vnd.github+json',
            ],
        ]);

        $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $list = $code === 200 ? json_decode(wp_remote_retrieve_body($response), true) : null;

        if (!is_array($list)) {
            $this->log(is_wp_error($response)
                ? "GitHub API request failed (page {$page}): " . $response->get_error_message()
                : "GitHub API request failed (page {$page}) with response code: " . $code);
            return null;
        }

        $releases = [];
        foreach ($list as $item) {
            $release = $this->parse_release($item);
            if ($release !== null) {
                $releases[] = $release;
            }
        }

        return [
            'releases' => $releases,
            'complete' => count($list) < self::RELEASES_PER_PAGE,
        ];
    }

    /**
     * Add releases to the list, once per tag, newest version first.
     *
     * @param array $cache    Release list cache
     * @param array $releases Releases to add
     * @return array
     */
    private function merge_releases($cache, $releases) {
        $by_tag = [];
        foreach (array_merge($cache['releases'], $releases) as $release) {
            $by_tag[$release['tag']] = $release;
        }
        $merged = array_values($by_tag);

        // GitHub lists releases by date, not version
        usort($merged, function ($a, $b) {
            return version_compare($b['version'], $a['version']);
        });

        $cache['releases'] = $merged;
        return $cache;
    }

    /**
     * One GitHub release as an offerable release, or null when it can't be
     * offered: a draft, a prerelease, a tag that isn't a version, or no
     * plugin zip named for its tag (never "the first asset").
     *
     * @param mixed $item Release from the GitHub API
     * @return array|null
     */
    private function parse_release($item) {
        if (!is_array($item) || !empty($item['draft']) || !empty($item['prerelease']) || empty($item['tag_name'])) {
            return null;
        }

        $tag = (string) $item['tag_name'];
        $version = $this->normalize_version($tag);
        if (!preg_match('/^\d+\.\d+(\.\d+)*$/', $version)) {
            return null;
        }

        // The release workflow uploads hk-funeral-suite-<tag>.zip
        $zip_name = 'hk-funeral-suite-' . $tag . '.zip';
        $package = '';
        foreach ((array) ($item['assets'] ?? []) as $asset) {
            if (is_array($asset) && ($asset['name'] ?? '') === $zip_name && !empty($asset['browser_download_url'])) {
                $package = (string) $asset['browser_download_url'];
                break;
            }
        }
        if ($package === '') {
            return null;
        }

        return [
            'tag' => $tag,
            'version' => $version,
            'package' => $package,
            'published_at' => (string) ($item['published_at'] ?? ''),
            'body' => (string) ($item['body'] ?? ''),
        ];
    }

    /**
     * Store the release list until 4 hours after its first page was read.
     * Saving again (after reading more pages) doesn't extend that.
     *
     * @param array $cache Release list cache
     */
    private function save_releases($cache) {
        $ttl = max(60, (int) $cache['fetched_at'] + self::CACHE_DURATION * HOUR_IN_SECONDS - time());
        set_transient(self::RELEASES_KEY, $cache, $ttl);
        $this->releases_cache = $cache;
    }

    // -- Requirements ---------------------------------------------------------

    /**
     * Requirements read so far, per tag. Kept in an option, not the
     * 4-hour list cache: a tag's header never changes, so each is read
     * once. A failed read is kept for an hour, then tried again.
     *
     * @return array Tag => ['known' => bool, 'requires_php', 'requires', 'checked_at' => int]
     */
    private function get_requirement_store() {
        if (is_array($this->requirements_cache)) {
            return $this->requirements_cache;
        }

        $stored = get_option(self::REQUIREMENTS_KEY);
        $this->requirements_cache = (is_array($stored) && ($stored['schema'] ?? 0) === self::CACHE_SCHEMA && is_array($stored['tags'] ?? null))
            ? $stored['tags']
            : [];

        return $this->requirements_cache;
    }

    /**
     * Record what was read for a tag, keeping the most recent
     * MAX_STORED_TAGS entries.
     *
     * @param string     $tag          Release tag
     * @param array|null $requirements Read requirements, or null if the read failed
     */
    private function store_requirements($tag, $requirements) {
        $tags = $this->get_requirement_store();
        $tags[$tag] = [
            'known' => is_array($requirements),
            'requires_php' => is_array($requirements) ? $requirements['requires_php'] : '',
            'requires' => is_array($requirements) ? $requirements['requires'] : '',
            'checked_at' => time(),
        ];

        if (count($tags) > self::MAX_STORED_TAGS) {
            uasort($tags, function ($a, $b) {
                return $b['checked_at'] <=> $a['checked_at'];
            });
            $tags = array_slice($tags, 0, self::MAX_STORED_TAGS, true);
        }

        $this->requirements_cache = $tags;
        update_option(self::REQUIREMENTS_KEY, ['schema' => self::CACHE_SCHEMA, 'tags' => $tags], false);
    }

    /**
     * What is known about a tag's requirements.
     *
     * @param string $tag Release tag
     * @return array ['checked' => read attempted and still current, 'known' => read succeeded, 'requires_php', 'requires']
     */
    private function requirements_for($tag) {
        $tags = $this->get_requirement_store();
        $entry = $tags[$tag] ?? null;

        if (!is_array($entry)) {
            return ['checked' => false, 'known' => false, 'requires_php' => '', 'requires' => ''];
        }

        if (empty($entry['known'])) {
            $fresh = time() - (int) ($entry['checked_at'] ?? 0) < self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS;
            return ['checked' => $fresh, 'known' => false, 'requires_php' => '', 'requires' => ''];
        }

        return [
            'checked' => true,
            'known' => true,
            'requires_php' => (string) ($entry['requires_php'] ?? ''),
            'requires' => (string) ($entry['requires'] ?? ''),
        ];
    }

    /**
     * Fetch the main plugin file at a release tag and read its
     * "Requires PHP" and "Requires at least" headers.
     *
     * @param string $tag Release tag, as GitHub names it (e.g. "v2.0.0")
     * @return array|null ['requires_php' => string, 'requires' => string], or null if it could not be read
     */
    private function fetch_requirements($tag) {
        $url = sprintf(
            "https://raw.githubusercontent.com/%s/%s/%s/%s",
            $this->github_username,
            $this->github_repo,
            rawurlencode($tag),
            self::MAIN_FILE
        );

        $response = wp_remote_get($url, [
            'timeout' => 10,
            'headers' => [
                'User-Agent' => 'WordPress/' . get_bloginfo('version'),
            ],
        ]);

        if (is_wp_error($response)) {
            $this->log("could not read the requirements of {$tag}: " . $response->get_error_message());
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);

        // Only a real plugin header counts; an error page is not "no requirements"
        if ($code !== 200 || strpos($body, 'Plugin Name:') === false) {
            $this->log("could not read the requirements of {$tag} (HTTP {$code}).");
            return null;
        }

        $header = substr($body, 0, self::HEADER_BYTES);
        $requires_php = $this->read_header_field($header, 'Requires PHP');
        $requires_wp = $this->read_header_field($header, 'Requires at least');

        // A value that isn't a version number can't be compared: treat it as unreadable
        foreach ([$requires_php, $requires_wp] as $value) {
            if ($value !== '' && !$this->is_version_number($value)) {
                $this->log("unreadable requirement '{$value}' in {$tag}.");
                return null;
            }
        }

        return [
            'requires_php' => $requires_php,
            'requires' => $requires_wp,
        ];
    }

    /**
     * Read one header field from the top of a plugin file, the way
     * get_file_data() does.
     *
     * @param string $header Start of the plugin file
     * @param string $field  Header name, e.g. "Requires PHP"
     * @return string Value, or '' if the field is absent
     */
    private function read_header_field($header, $field) {
        $pattern = '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote($field, '/') . ':(.*)$/mi';
        if (!preg_match($pattern, $header, $match)) {
            return '';
        }

        $value = $match[1];
        if (function_exists('_cleanup_header_comment')) {
            $value = _cleanup_header_comment($value);
        } else {
            $value = preg_replace('/\s*(?:\*\/|\?>).*/', '', $value);
        }

        return trim((string) $value);
    }

    /**
     * The requirements that apply to a release: its header's, raised to
     * the known floor of its major version. Values are '' where neither
     * names one.
     *
     * @param string $version      Release version
     * @param array  $requirements From requirements_for()
     * @return array ['requires_php', 'requires']
     */
    private function effective_requirements($version, $requirements) {
        $floor = self::KNOWN_FLOORS[$this->major_version($version)] ?? ['requires_php' => '', 'requires' => ''];
        $known = !empty($requirements['known']);

        return [
            'requires_php' => $this->higher_requirement($known ? (string) $requirements['requires_php'] : '', $floor['requires_php']),
            'requires' => $this->higher_requirement($known ? (string) $requirements['requires'] : '', $floor['requires']),
        ];
    }

    /**
     * Whether this site's PHP and WordPress meet the given requirements.
     *
     * @param string $requires_php Required PHP version, '' for none
     * @param string $requires_wp  Required WordPress version, '' for none
     * @return bool
     */
    private function site_meets($requires_php, $requires_wp) {
        $php_ok = function_exists('is_php_version_compatible')
            ? is_php_version_compatible($requires_php)
            : ($requires_php === '' || version_compare(PHP_VERSION, $requires_php, '>='));

        $wp_ok = function_exists('is_wp_version_compatible')
            ? is_wp_version_compatible($requires_wp)
            : ($requires_wp === '' || version_compare(get_bloginfo('version'), $requires_wp, '>='));

        return $php_ok && $wp_ok;
    }

    /**
     * Whether a release can be offered on its requirements.
     *
     * Every release must meet its major version's known floor. A new major
     * version also needs its header read, naming both requirements, and
     * met. Within the installed major version, a read header must be met;
     * if it couldn't be read, the floor (if any) decides.
     *
     * @param string $version         Release version
     * @param array  $requirements    From requirements_for()
     * @param string $current_version Installed version, normalized
     * @return bool
     */
    private function is_compatible($version, $requirements, $current_version) {
        $effective = $this->effective_requirements($version, $requirements);

        if ($this->major_version($version) > $this->major_version($current_version)) {
            return !empty($requirements['known'])
                && $this->is_version_number($requirements['requires_php'])
                && $this->is_version_number($requirements['requires'])
                && $this->site_meets($effective['requires_php'], $effective['requires']);
        }

        if (empty($requirements['checked'])) {
            return false; // not read yet: decide on a later check
        }

        return $this->site_meets($effective['requires_php'], $effective['requires']);
    }

    /**
     * Whether a compatible release's requirements were verified: its header
     * was read, or its major version has a known floor (which it met). Only
     * a verified offer is kept while GitHub is unavailable.
     *
     * @param string $version      Release version
     * @param array  $requirements From requirements_for()
     * @return bool
     */
    private function is_verified($version, $requirements) {
        return !empty($requirements['known']) || isset(self::KNOWN_FLOORS[$this->major_version($version)]);
    }

    /**
     * The newest release to offer: newer than the installed version and
     * compatible, walking down from the newest and reading more pages of
     * the list while nothing can be offered. Reads requirements as it goes,
     * at most MAX_HEADER_FETCHES per request (WordPress writes the update
     * list twice in one check); a release not read yet is skipped this
     * time and read on a later check.
     *
     * @param string $current_version Installed version, normalized
     * @return array|null Release with 'requirements', or null for no update
     */
    private function select_release($current_version) {
        $cache = $this->get_releases();
        if (!$cache) {
            return null;
        }

        while (true) {
            $skipped = false;

            foreach ($cache['releases'] as $release) {
                if (!version_compare($release['version'], $current_version, '>')) {
                    break; // sorted newest first: the rest are older
                }

                $requirements = $this->requirements_for($release['tag']);
                if (!$requirements['checked']) {
                    if ($this->header_fetches >= self::MAX_HEADER_FETCHES) {
                        $skipped = true;
                        continue;
                    }
                    $this->header_fetches++;
                    $this->store_requirements($release['tag'], $this->fetch_requirements($release['tag']));
                    $requirements = $this->requirements_for($release['tag']);
                }

                if ($this->is_compatible($release['version'], $requirements, $current_version)) {
                    $release['requirements'] = $requirements;
                    return $release;
                }
            }

            // Nothing to offer on the pages read so far: read the next page, if there is one
            if ($skipped || !empty($cache['complete']) || (int) $cache['pages'] >= self::MAX_PAGES) {
                return null;
            }

            $page = $this->fetch_page((int) $cache['pages'] + 1);
            if ($page === null) {
                return null; // try again on a later check
            }

            $cache = $this->merge_releases($cache, $page['releases']);
            $cache['pages'] = (int) $cache['pages'] + 1;
            $cache['complete'] = $page['complete'];
            $this->save_releases($cache);
        }
    }

    /**
     * Requirement fields for the update transient and the plugin info
     * response: the effective requirements, where there are any.
     *
     * @param string $version      Release version
     * @param array  $requirements From requirements_for()
     * @return array
     */
    private function requirement_fields($version, $requirements) {
        $effective = $this->effective_requirements($version, $requirements);
        return array_filter($effective, function ($value) {
            return $value !== '';
        });
    }

    /**
     * The last verified offer, if it is still good: current schema, under
     * 7 days old, newer than the installed version, and compatible.
     *
     * @param string $current_version Installed version
     * @return array|null ['version', 'package', 'requirements']
     */
    private function get_verified_offer($current_version) {
        $offer = get_transient(self::OFFER_KEY);

        if (!is_array($offer)
            || ($offer['schema'] ?? 0) !== self::CACHE_SCHEMA
            || time() - (int) ($offer['verified_at'] ?? 0) >= self::OFFER_MAX_AGE
            || empty($offer['version']) || empty($offer['package']) || empty($offer['tag'])
            || !version_compare((string) $offer['version'], $current_version, '>')) {
            return null;
        }

        $requirements = [
            'checked' => true,
            'known' => !empty($offer['known']),
            'requires_php' => (string) ($offer['requires_php'] ?? ''),
            'requires' => (string) ($offer['requires'] ?? ''),
        ];

        if (!$this->is_verified((string) $offer['version'], $requirements)
            || !$this->is_compatible((string) $offer['version'], $requirements, $current_version)) {
            return null;
        }

        return [
            'tag' => (string) $offer['tag'],
            'version' => (string) $offer['version'],
            'package' => (string) $offer['package'],
            'requirements' => $requirements,
        ];
    }

    // -- WordPress update hooks -----------------------------------------------

    /**
     * Check for plugin updates
     *
     * @param object $transient Update transient
     * @return object Updated transient
     */
    public function check_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }

        $current_version = $this->get_current_version();
        if ($current_version === '') {
            return $transient;
        }

        // GitHub unavailable: offer only what was verified
        if (!$this->get_releases()) {
            return $this->revalidate_offer($transient, $current_version);
        }

        // Load plugin data only when needed (URL only; the version comes from HK_FS_VERSION)
        $plugin_data = $this->get_plugin_data();
        $release = $this->select_release($current_version);

        // Debug log to help troubleshoot (opt-in via WEAVE_UPDATER_DEBUG to avoid flooding the error log)
        if (defined('WEAVE_UPDATER_DEBUG') && WEAVE_UPDATER_DEBUG) {
            error_log(sprintf(
                "HK Funeral GitHub Updater - Current version: %s, Offered: %s",
                $current_version,
                $release ? $release['version'] . ' ' . wp_json_encode($this->requirement_fields($release['version'], $release['requirements'])) : 'none'
            ));
        }

        if (!$release) {
            delete_transient(self::OFFER_KEY);
            return $this->mark_up_to_date($transient, $current_version, $plugin_data);
        }

        $transient->response[$this->basename] = $this->offer_object($release, $plugin_data);
        unset($transient->no_update[$this->basename]);

        // Kept for outage recovery only when its requirements were verified
        if ($this->is_verified($release['version'], $release['requirements'])) {
            set_transient(self::OFFER_KEY, [
                'schema' => self::CACHE_SCHEMA,
                'tag' => $release['tag'],
                'version' => $release['version'],
                'package' => $release['package'],
                'known' => $release['requirements']['known'],
                'requires_php' => $release['requirements']['requires_php'],
                'requires' => $release['requirements']['requires'],
                'verified_at' => time(),
            ], self::OFFER_MAX_AGE);
        } else {
            delete_transient(self::OFFER_KEY);
        }

        return $transient;
    }

    /**
     * The update entry for a release.
     *
     * @param array      $release     Release with 'requirements'
     * @param array|null $plugin_data Plugin header data
     * @return object
     */
    private function offer_object($release, $plugin_data) {
        return (object) array_merge([
            "url" => $plugin_data["PluginURI"] ?? "",
            "slug" => dirname($this->basename),
            "plugin" => $this->basename,
            "package" => $release['package'],
            "new_version" => $release['version'],
            "tested" => get_bloginfo("version"),
            "icons" => [
                "1x" => self::ICON_SMALL,
                "2x" => self::ICON_LARGE,
            ],
        ], $this->requirement_fields($release['version'], $release['requirements']));
    }

    /**
     * No update: drop any offer and list the plugin as up to date on its
     * installed version, with no package to install.
     *
     * @param object $transient       Update transient
     * @param string $current_version Installed version
     * @param array|null $plugin_data Plugin header data
     * @return object
     */
    private function mark_up_to_date($transient, $current_version, $plugin_data) {
        unset($transient->response[$this->basename]);

        $transient->no_update[$this->basename] = (object) [
            "slug" => dirname($this->basename),
            "plugin" => $this->basename,
            "new_version" => $current_version,
            "url" => $plugin_data["PluginURI"] ?? "",
            "package" => "",
            "icons" => [
                "1x" => self::ICON_SMALL,
                "2x" => self::ICON_LARGE,
            ],
        ];

        return $transient;
    }

    /**
     * While GitHub is unavailable, offer only the last verified offer, if
     * it is still good (see get_verified_offer()). It is put back, as
     * WordPress rebuilds the update list on a full check. Any other offer
     * for this plugin is removed, so one that can't be shown to be
     * compatible is never left in place.
     *
     * @param object $transient       Update transient
     * @param string $current_version Installed version
     * @return object
     */
    private function revalidate_offer($transient, $current_version) {
        $verified = $this->get_verified_offer($current_version);

        if ($verified) {
            $transient->response[$this->basename] = $this->offer_object($verified, $this->get_plugin_data());
            unset($transient->no_update[$this->basename]);
            return $transient;
        }

        if (isset($transient->response[$this->basename])) {
            return $this->mark_up_to_date($transient, $current_version, $this->get_plugin_data());
        }

        return $transient;
    }

    /**
     * Provide plugin information in the update UI
     *
     * Describes the verified offer when it passes the same checks as the
     * update list (age, version, compatibility, and, when GitHub can be
     * reached, the package it lists for that version). Otherwise it describes the installed
     * version with no download link, so WordPress shows "Latest version
     * installed" rather than an update button (the Plugins screen note
     * says why a newer release isn't offered).
     *
     * @param object|false $res Result object or false
     * @param string $action Action name
     * @param object $args Request arguments
     * @return object Plugin info object
     */
    public function plugin_info($res, $action, $args) {
        if ($action !== "plugin_information" || !isset($args->slug) || $args->slug !== dirname($this->basename)) {
            return $res;
        }

        $current_version = $this->get_current_version();
        if ($current_version === '') {
            return $res;
        }

        $cache = $this->get_releases();
        $offer = $this->get_verified_offer($current_version);

        $release = null;
        if ($offer && !$cache) {
            // GitHub unavailable: the update list keeps the verified offer, so show it
            $release = $offer + ['published_at' => '', 'body' => ''];
        } elseif ($offer) {
            foreach ($cache['releases'] as $candidate) {
                if ($candidate['version'] === $offer['version'] && $candidate['package'] === $offer['package']) {
                    $release = $candidate;
                    $release['requirements'] = $offer['requirements'];
                    break;
                }
            }
        }

        if (!$release) {
            $release = [
                'version' => $current_version,
                'package' => '',
                'published_at' => '',
                'body' => '',
                'requirements' => ['checked' => false, 'known' => false, 'requires_php' => '', 'requires' => ''],
            ];
            foreach (($cache ? $cache['releases'] : []) as $candidate) {
                if ($candidate['version'] === $current_version) {
                    $release['published_at'] = $candidate['published_at'];
                    $release['body'] = $candidate['body'];
                    break;
                }
            }
        }

        // Load plugin data only when needed
        $plugin_data = $this->get_plugin_data();

        $info = new \stdClass();

        $info->name = $plugin_data["Name"] ?? "";
        $info->slug = dirname($this->basename);
        $info->version = $release['version'];
        $info->author = $plugin_data["Author"] ?? "";
        $info->author_profile = $plugin_data["AuthorURI"] ?? "";
        $info->tested = get_bloginfo("version");
        foreach ($this->requirement_fields($release['version'], $release['requirements']) as $key => $value) {
            $info->$key = $value;
        }
        $info->last_updated = $release['published_at'];
        $info->sections = [
            "description" => $plugin_data["Description"] ?? "",
            "changelog" => $release['body'],
        ];
        $info->icons = [
            "1x" => self::ICON_SMALL,
            "2x" => self::ICON_LARGE,
        ];
        $info->download_link = $release['package'];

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
    public function requirements_notice() {
        if (!function_exists('get_current_screen') || !current_user_can('update_plugins')) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || !in_array($screen->id, ['plugins', 'plugins-network'], true)) {
            return;
        }

        $cache = get_transient(self::RELEASES_KEY);
        $current_version = $this->get_current_version();
        if (!is_array($cache) || ($cache['schema'] ?? 0) !== self::CACHE_SCHEMA || empty($cache['releases']) || $current_version === '') {
            return;
        }

        $blocked = null;
        foreach ($cache['releases'] as $release) {
            if (!version_compare($release['version'], $current_version, '>')) {
                break;
            }

            $requirements = $this->requirements_for($release['tag']);
            if ($this->is_compatible($release['version'], $requirements, $current_version)) {
                break; // a newer release is offered: nothing to explain
            }

            $effective = $this->effective_requirements($release['version'], $requirements);
            if (($effective['requires_php'] !== '' || $effective['requires'] !== '') && !$this->site_meets($effective['requires_php'], $effective['requires'])) {
                $blocked = $release + $effective;
                break;
            }
        }
        if (!$blocked) {
            return;
        }

        $needs = [];
        $has = [];
        if ($blocked['requires_php'] !== '') {
            /* translators: %s: PHP version */
            $needs[] = sprintf(__('PHP %s', 'hk-funeral-cpt'), $blocked['requires_php']);
            /* translators: %s: PHP version */
            $has[] = sprintf(__('PHP %s', 'hk-funeral-cpt'), PHP_VERSION);
        }
        if ($blocked['requires'] !== '') {
            /* translators: %s: WordPress version */
            $needs[] = sprintf(__('WordPress %s', 'hk-funeral-cpt'), $blocked['requires']);
            /* translators: %s: WordPress version */
            $has[] = sprintf(__('WordPress %s', 'hk-funeral-cpt'), get_bloginfo('version'));
        }

        $and = __(' and ', 'hk-funeral-cpt');

        printf(
            '<div class="notice notice-info is-dismissible"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: new plugin version, 2: required versions, 3: this site's versions, 4: installed plugin version */
                __('HumanKind Funeral Suite %1$s needs %2$s or later. This site has %3$s, so %1$s isn\'t offered here. Version %4$s keeps working, and %1$s will be offered once this site meets those requirements.', 'hk-funeral-cpt'),
                $blocked['version'],
                implode($and, $needs),
                implode($and, $has),
                $current_version
            ))
        );
    }

    /**
     * After this plugin is updated, make sure the new files are in the
     * plugin's own folder.
     *
     * Acts only when the update is this plugin's: hook_extra names it, or
     * a plugin was installed into a folder with this plugin's folder name.
     * "In place" is decided by folder name, never by comparing full paths
     * (a symlinked wp-content spells the same folder two ways). Release
     * zips hold a hk-funeral-suite/ folder, so the files are normally in
     * place already and nothing is moved. When they aren't, the new folder
     * is renamed beside itself, in the filesystem's own paths, and never
     * over an existing folder. Returns the incoming status unchanged (a
     * WP_Error stays an error); a move that fails becomes a WP_Error.
     * 
     * @param bool|WP_Error $response Installation response
     * @param array $hook_extra Extra arguments
     * @param array $result Installation result data
     * @return bool|WP_Error Installation response
     */
    public function after_install($response, $hook_extra, $result) {
        if (is_wp_error($response) || !is_array($result)) {
            return $response;
        }

        $hook_extra = is_array($hook_extra) ? $hook_extra : [];
        $folder = dirname($this->basename);
        $installed_folder = (string) ($result['destination_name'] ?? '');
        if ($installed_folder === '' && !empty($result['destination'])) {
            $installed_folder = basename(untrailingslashit((string) $result['destination']));
        }

        $is_ours = ($hook_extra['plugin'] ?? '') === $this->basename
            || (($hook_extra['type'] ?? '') === 'plugin' && $installed_folder === $folder);
        if (!$is_ours) {
            return $response;
        }

        if ($installed_folder !== '' && $installed_folder !== $folder) {
            global $wp_filesystem;
            $source = untrailingslashit((string) ($result['remote_destination'] ?? ''));
            $target = $source !== '' ? trailingslashit(dirname($source)) . $folder : '';

            if ($target === '' || !is_object($wp_filesystem) || $wp_filesystem->exists($target) || !$wp_filesystem->move($source, $target, false)) {
                return new WP_Error(
                    'hk_fs_update_move_failed',
                    __('The HumanKind Funeral Suite update could not be moved into the plugin folder.', 'hk-funeral-cpt')
                );
            }
        }

        if ($this->active) {
            activate_plugin($this->basename);
        }

        // Clear the caches to force a fresh check
        delete_transient(self::RELEASES_KEY);
        delete_transient(self::OFFER_KEY);
        delete_transient(self::LEGACY_CACHE_KEY);

        return $response;
    }
}
