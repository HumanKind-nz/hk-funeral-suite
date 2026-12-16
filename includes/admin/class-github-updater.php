<?php
/**
 * GitHub Update Checker
 *
 * Offers the newest GitHub release this site can run. It reads the list of
 * releases (not GitHub's "latest" release, so a 2.x release can be
 * published without being marked latest), skips drafts and prereleases,
 * and walks down from the newest release that is newer than the installed
 * version. A release is offered only if it has the plugin zip the release
 * workflow uploads and the site meets that release's own "Requires PHP"
 * and "Requires at least" headers. A new major version must name both;
 * if they can't be read, it is held back and same-major releases are
 * still offered.
 *
 * @package    HK_Funeral_Suite
 * @subpackage Updates
 * @version    1.4.0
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
    private $header_fetches = 0; // requirement headers read in this request
    private $github_username = "HumanKind-nz";
    private $github_repo = "hk-funeral-suite";

    // Plugin icons
    private const ICON_SMALL = "https://weave-hk-github.b-cdn.net/humankind/icon-128x128.png";
    private const ICON_LARGE = "https://weave-hk-github.b-cdn.net/humankind/icon-256x256.png";

    /*
     * Caches. The 2.x updater uses the same keys and the same schema, so a
     * site moving between 1.4.25+ and 2.x reads the other's cache. A cache
     * without the current schema number is ignored.
     */
    private const CACHE_SCHEMA = 1;
    private const RELEASES_KEY = 'hk_fs_github_releases';   // the release list, with requirements read so far
    private const BACKOFF_KEY = 'hk_fs_github_backoff';     // set while GitHub is unavailable
    private const OFFER_KEY = 'hk_fs_github_offer';         // the last update offered and verified
    private const LEGACY_CACHE_KEY = 'hk_funeral_github_response'; // 1.4.24 and earlier, and 2.0.0-rc.6 and earlier
    private const CACHE_DURATION = 4; // Hours
    private const ERROR_CACHE_DURATION = 1; // Hour for error responses, and while any requirement read failed
    private const OFFER_MAX_AGE = 604800; // 7 days: how long a verified offer is kept while GitHub is unavailable

    // Releases to read from GitHub (newest first by date) and requirement headers to fetch per check
    private const RELEASES_PER_PAGE = 20;
    private const MAX_HEADER_FETCHES = 4;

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
        return (int) strtok($version, '.');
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
     * The release list: cached, or read from GitHub.
     *
     * Each release is an array: tag, version, package, published_at, body,
     * checked (requirements read attempted), known (read succeeded),
     * requires_php, requires ('' when the release names none).
     *
     * @return array|false ['schema', 'fetched_at', 'releases'] or false while GitHub is unavailable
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

        $request_uri = sprintf(
            "https://api.github.com/repos/%s/%s/releases?per_page=%d",
            $this->github_username,
            $this->github_repo,
            self::RELEASES_PER_PAGE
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
                ? "GitHub API request failed: " . $response->get_error_message()
                : "GitHub API request failed with response code: " . $code);
            set_transient(self::BACKOFF_KEY, 1, self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS);
            return false;
        }

        $releases = [];
        foreach ($list as $item) {
            $release = $this->parse_release($item);
            if ($release !== null) {
                $releases[] = $release;
            }
        }

        // GitHub lists releases by date, not version: newest version first
        usort($releases, function ($a, $b) {
            return version_compare($b['version'], $a['version']);
        });

        $cache = [
            'schema' => self::CACHE_SCHEMA,
            'fetched_at' => time(),
            'releases' => $releases,
        ];
        $this->save_releases($cache);
        delete_transient(self::LEGACY_CACHE_KEY);

        return $this->releases_cache;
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
            'checked' => false,
            'known' => false,
            'requires_php' => '',
            'requires' => '',
        ];
    }

    /**
     * Store the release list. It expires 4 hours after it was read from
     * GitHub, or 1 hour if any requirement read failed, so those are tried
     * again sooner. Saving again (after reading requirements) doesn't
     * extend that.
     *
     * @param array $cache Release list cache
     */
    private function save_releases($cache) {
        $hours = self::CACHE_DURATION;
        foreach ($cache['releases'] as $release) {
            if ($release['checked'] && !$release['known']) {
                $hours = self::ERROR_CACHE_DURATION;
                break;
            }
        }

        $ttl = max(60, (int) $cache['fetched_at'] + $hours * HOUR_IN_SECONDS - time());
        set_transient(self::RELEASES_KEY, $cache, $ttl);
        $this->releases_cache = $cache;
    }

    // -- Requirements ---------------------------------------------------------

    /**
     * Fetch the main plugin file at a release tag and read its
     * "Requires PHP" and "Requires at least" headers.
     *
     * @param string $tag Release tag, as GitHub names it (e.g. "v2.0.0")
     * @return array|false ['requires_php' => string, 'requires' => string], or false if it could not be read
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
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);

        // Only a real plugin header counts; an error page is not "no requirements"
        if ($code !== 200 || strpos($body, 'Plugin Name:') === false) {
            $this->log("could not read the requirements of {$tag} (HTTP {$code}).");
            return false;
        }

        $header = substr($body, 0, self::HEADER_BYTES);
        $requires_php = $this->read_header_field($header, 'Requires PHP');
        $requires_wp = $this->read_header_field($header, 'Requires at least');

        // A value that isn't a version number can't be compared: treat it as unreadable
        foreach ([$requires_php, $requires_wp] as $value) {
            if ($value !== '' && !$this->is_version_number($value)) {
                $this->log("unreadable requirement '{$value}' in {$tag}.");
                return false;
            }
        }

        return [
            'requires_php' => $requires_php,
            'requires' => $requires_wp,
        ];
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
     * A new major version needs both requirements named, valid and met.
     * Within the installed major version, requirements that were read must
     * be met; if they couldn't be read, the release is still offered.
     *
     * @param array  $release         Release, with requirements read
     * @param string $current_version Installed version, normalized
     * @return bool
     */
    private function release_is_compatible($release, $current_version) {
        if ($this->major_version($release['version']) > $this->major_version($current_version)) {
            return $release['known']
                && $this->is_version_number($release['requires_php'])
                && $this->is_version_number($release['requires'])
                && $this->site_meets($release['requires_php'], $release['requires']);
        }

        if ($release['known']) {
            return $this->site_meets($release['requires_php'], $release['requires']);
        }

        return $release['checked'];
    }

    /**
     * The newest release to offer: newer than the installed version and
     * compatible, walking down from the newest. Reads requirements as it
     * goes, at most MAX_HEADER_FETCHES per request (WordPress writes the
     * update list twice in one check); a release not read yet is
     * skipped this time and read on a later check.
     *
     * @param string $current_version Installed version, normalized
     * @return array|null Release, or null for no update
     */
    private function select_release($current_version) {
        $cache = $this->get_releases();
        if (!$cache) {
            return null;
        }

        $dirty = false;
        $offer = null;

        foreach ($cache['releases'] as $i => $release) {
            if (!version_compare($release['version'], $current_version, '>')) {
                break; // sorted newest first: the rest are older
            }

            if (!$release['checked']) {
                if ($this->header_fetches >= self::MAX_HEADER_FETCHES) {
                    continue;
                }
                $this->header_fetches++;
                $requirements = $this->fetch_requirements($release['tag']);
                $release['checked'] = true;
                $release['known'] = is_array($requirements);
                $release['requires_php'] = is_array($requirements) ? $requirements['requires_php'] : '';
                $release['requires'] = is_array($requirements) ? $requirements['requires'] : '';
                $cache['releases'][$i] = $release;
                $dirty = true;
            }

            if ($this->release_is_compatible($release, $current_version)) {
                $offer = $release;
                break;
            }
        }

        if ($dirty) {
            $this->save_releases($cache);
        }

        return $offer;
    }

    /**
     * Requirement fields for the update transient and the plugin info
     * response. Empty when the release names none or they are unknown.
     *
     * @param array $release Release
     * @return array
     */
    private function requirement_fields($release) {
        $fields = [];
        if (!empty($release['requires_php'])) {
            $fields['requires_php'] = $release['requires_php'];
        }
        if (!empty($release['requires'])) {
            $fields['requires'] = $release['requires'];
        }
        return $fields;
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

        // GitHub unavailable: keep an existing offer only if it is one we verified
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
                $release ? $release['version'] . ' (requires PHP ' . ($release['requires_php'] ?: '-') . ', WP ' . ($release['requires'] ?: '-') . ')' : 'none'
            ));
        }

        if ($release) {
            $transient->response[$this->basename] = $this->offer_object($release, $plugin_data);
            unset($transient->no_update[$this->basename]);

            set_transient(self::OFFER_KEY, [
                'schema' => self::CACHE_SCHEMA,
                'version' => $release['version'],
                'package' => $release['package'],
                'known' => $release['known'],
                'requires_php' => $release['requires_php'],
                'requires' => $release['requires'],
                'verified_at' => time(),
            ], self::OFFER_MAX_AGE);

            return $transient;
        }

        delete_transient(self::OFFER_KEY);
        return $this->mark_up_to_date($transient, $current_version, $plugin_data);
    }

    /**
     * The update entry for a release.
     *
     * @param array      $release     Release (version, package, requires_php, requires)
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
        ], $this->requirement_fields($release));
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
     * While GitHub is unavailable, offer only what this updater verified:
     * the last offer it made, if that was in the last 7 days, is still newer
     * than the installed version, and the site still meets its requirements.
     * That offer is put back (WordPress rebuilds the update list on a full
     * check, so it may be missing). Any other offer for this plugin is
     * removed, so one that can't be shown to be compatible is never left.
     *
     * @param object $transient       Update transient
     * @param string $current_version Installed version
     * @return object
     */
    private function revalidate_offer($transient, $current_version) {
        $verified = get_transient(self::OFFER_KEY);

        $valid = is_array($verified)
            && ($verified['schema'] ?? 0) === self::CACHE_SCHEMA
            && time() - (int) ($verified['verified_at'] ?? 0) < self::OFFER_MAX_AGE
            && !empty($verified['version'])
            && !empty($verified['package'])
            && version_compare((string) $verified['version'], $current_version, '>');

        $release = $valid ? [
            'version' => (string) $verified['version'],
            'package' => (string) $verified['package'],
            'checked' => true,
            'known' => !empty($verified['known']),
            'requires_php' => (string) ($verified['requires_php'] ?? ''),
            'requires' => (string) ($verified['requires'] ?? ''),
        ] : null;

        if ($release && $this->release_is_compatible($release, $current_version)) {
            $transient->response[$this->basename] = $this->offer_object($release, $this->get_plugin_data());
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
     * Describes the release on offer. When none is, it describes the
     * installed version, so WordPress shows "Latest version installed"
     * rather than an update button for a release this site can't run (the
     * Plugins screen note says why).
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
        $cache = $this->get_releases();
        if (!$cache || $current_version === '') {
            return $res;
        }

        $release = null;
        $offer = get_transient(self::OFFER_KEY);
        foreach ($cache['releases'] as $candidate) {
            if (is_array($offer) && $candidate['version'] === ($offer['version'] ?? null)) {
                $release = $candidate;
                break;
            }
        }
        if (!$release) {
            $release = [
                'version' => $current_version,
                'package' => '',
                'published_at' => '',
                'body' => '',
                'requires_php' => '',
                'requires' => '',
            ];
            foreach ($cache['releases'] as $candidate) {
                if ($candidate['version'] === $current_version) {
                    $release = $candidate;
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
        foreach ($this->requirement_fields($release) as $key => $value) {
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
     * Reads the cached release list only: no request to GitHub while the
     * screen renders. Shown for the newest newer release whose requirements
     * were read and that this site falls short of.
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
            if (!version_compare($release['version'], $current_version, '>') || $this->release_is_compatible($release, $current_version)) {
                break; // older, or a newer one that is offered: nothing to explain
            }
            if ($release['known'] && ($release['requires_php'] !== '' || $release['requires'] !== '') && !$this->site_meets($release['requires_php'], $release['requires'])) {
                $blocked = $release;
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
     * Handle plugin installation process
     *
     * @param bool|WP_Error $response Installation response
     * @param array $hook_extra Extra arguments
     * @param array $result Installation result data
     * @return array Modified result data
     */
    public function after_install($response, $hook_extra, $result) {
        global $wp_filesystem;

        $install_directory = plugin_dir_path($this->file);
        $wp_filesystem->move($result["destination"], $install_directory);
        $result["destination"] = $install_directory;

        if ($this->active) {
            activate_plugin($this->basename);
        }

        // Clear the caches to force a fresh check
        delete_transient(self::RELEASES_KEY);
        delete_transient(self::OFFER_KEY);
        delete_transient(self::LEGACY_CACHE_KEY);

        return $result;
    }
}
