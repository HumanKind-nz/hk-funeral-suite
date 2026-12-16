<?php
/**
 * GitHub Update Checker
 *
 * Offers the latest GitHub release as a plugin update, but only when this
 * site can run it. Before offering a release it reads that release's own
 * "Requires PHP" and "Requires at least" headers, so a site on PHP 7.4 is
 * never handed 2.x (PHP 8.1, WordPress 6.6).
 *
 * @package    HK_Funeral_Suite
 * @subpackage Updates
 * @version    1.3.0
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
    private $github_response;
    private $github_username = "HumanKind-nz";
    private $github_repo = "hk-funeral-suite";

    // Plugin icons
    private const ICON_SMALL = "https://weave-hk-github.b-cdn.net/humankind/icon-128x128.png";
    private const ICON_LARGE = "https://weave-hk-github.b-cdn.net/humankind/icon-256x256.png";

    // Cache keys and durations
    private const CACHE_KEY = 'hk_funeral_github_response';
    private const CACHE_DURATION = 4; // Hours
    private const ERROR_CACHE_DURATION = 1; // Hour for error responses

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
     * Get repository information from GitHub with caching
     *
     * The cached release also carries the requirements read from the main
     * plugin file at that release's tag (see attach_requirements()).
     *
     * @return object|false Repository info or false on failure
     */
    private function get_repository_info() {
        if (!is_null($this->github_response)) {
            return $this->github_response;
        }

        // Check for a cached response
        $cached = get_transient(self::CACHE_KEY);
        if (false !== $cached) {
            // Check if this is an error response (we store errors as an array with status key)
            if (is_array($cached) && isset($cached['status']) && $cached['status'] === 'error') {
                return false; // Return false but don't make a new request
            }

            if (is_object($cached)) {
                // A release cached by 1.4.24 or earlier has no requirements yet: read them now
                if (empty($cached->hk_requirements_checked)) {
                    $this->attach_requirements($cached);
                    set_transient(self::CACHE_KEY, $cached, $this->cache_duration($cached));
                }

                $this->github_response = $cached;
                return $this->github_response;
            }
        }

        $request_uri = sprintf(
            "https://api.github.com/repos/%s/%s/releases/latest",
            $this->github_username,
            $this->github_repo
        );

        $args = [
            'headers' => [
                'User-Agent' => 'WordPress/' . get_bloginfo('version'),
            ]
        ];

        $response = wp_remote_get($request_uri, $args);

        if (is_wp_error($response)) {
            error_log("GitHub API request failed: " . $response->get_error_message());
            // Cache error response to prevent constant retries
            set_transient(self::CACHE_KEY, ['status' => 'error'], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS);
            return false;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        if ($response_code !== 200) {
            error_log("GitHub API request failed with response code: " . $response_code);
            // Cache error response to prevent constant retries
            set_transient(self::CACHE_KEY, ['status' => 'error'], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS);
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response));

        if (!isset($body->tag_name, $body->assets) || empty($body->assets)) {
            error_log("GitHub API response missing required fields or assets.");
            // Cache error response to prevent constant retries
            set_transient(self::CACHE_KEY, ['status' => 'error'], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS);
            return false;
        }

        // Fetch the actual zip file URL
        $body->zipball_url = $body->assets[0]->browser_download_url ?? '';

        if (empty($body->zipball_url)) {
            error_log("No valid download URL found for the latest release.");
            // Cache error response to prevent constant retries
            set_transient(self::CACHE_KEY, ['status' => 'error'], self::ERROR_CACHE_DURATION * HOUR_IN_SECONDS);
            return false;
        }

        // Read what the release needs before anything offers it
        $this->attach_requirements($body);

        // Cache the successful response (for less time if the requirements could not be read)
        set_transient(self::CACHE_KEY, $body, $this->cache_duration($body));
        $this->github_response = $body;
        return $this->github_response;
    }

    /**
     * How long to cache a release: the usual 4 hours, or 1 hour when its
     * requirements could not be read, so they are tried again sooner.
     *
     * @param object $release Release info
     * @return int Seconds
     */
    private function cache_duration($release) {
        $hours = empty($release->hk_requirements_known) ? self::ERROR_CACHE_DURATION : self::CACHE_DURATION;
        return $hours * HOUR_IN_SECONDS;
    }

    /**
     * Read the release's requirements and store them on the release object.
     *
     * Sets hk_requirements_checked (always), hk_requirements_known (whether
     * the header was read), hk_requires_php and hk_requires_wp ('' when the
     * release names no requirement).
     *
     * @param object $release Release info with tag_name
     */
    private function attach_requirements($release) {
        $requirements = $this->fetch_requirements($release->tag_name ?? '');

        $release->hk_requirements_checked = true;
        $release->hk_requirements_known = is_array($requirements);
        $release->hk_requires_php = is_array($requirements) ? $requirements['requires_php'] : '';
        $release->hk_requires_wp = is_array($requirements) ? $requirements['requires'] : '';
    }

    /**
     * Fetch the main plugin file at a release tag and read its
     * "Requires PHP" and "Requires at least" headers.
     *
     * @param string $tag Release tag, as GitHub names it (e.g. "v2.0.0")
     * @return array|false ['requires_php' => string, 'requires' => string], or false if it could not be read
     */
    private function fetch_requirements($tag) {
        if ($tag === '') {
            return false;
        }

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
            error_log("HK Funeral GitHub Updater - could not read the requirements of {$tag}: " . $response->get_error_message());
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);

        // Only a real plugin header counts; an error page is not "no requirements"
        if ($code !== 200 || strpos($body, 'Plugin Name:') === false) {
            error_log("HK Funeral GitHub Updater - could not read the requirements of {$tag} (HTTP {$code}).");
            return false;
        }

        $header = substr($body, 0, self::HEADER_BYTES);
        $requires_php = $this->read_header_field($header, 'Requires PHP');
        $requires_wp = $this->read_header_field($header, 'Requires at least');

        // A value that isn't a version number can't be compared: treat it as unreadable
        foreach ([$requires_php, $requires_wp] as $value) {
            if ($value !== '' && !preg_match('/^\d+(\.\d+)*$/', $value)) {
                error_log("HK Funeral GitHub Updater - unreadable requirement '{$value}' in {$tag}.");
                return false;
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
     * Whether this site's PHP and WordPress meet a release's requirements.
     *
     * @param object $release Release info with requirements attached
     * @return bool
     */
    private function site_meets_requirements($release) {
        $requires_php = $release->hk_requires_php ?? '';
        $requires_wp = $release->hk_requires_wp ?? '';

        $php_ok = function_exists('is_php_version_compatible')
            ? is_php_version_compatible($requires_php)
            : ($requires_php === '' || version_compare(PHP_VERSION, $requires_php, '>='));

        $wp_ok = function_exists('is_wp_version_compatible')
            ? is_wp_version_compatible($requires_wp)
            : ($requires_wp === '' || version_compare(get_bloginfo('version'), $requires_wp, '>='));

        return $php_ok && $wp_ok;
    }

    /**
     * Whether a newer release can be offered to this site.
     *
     * With its requirements read: only if the site meets them. Without
     * them: only within the installed major version, so a new major that
     * may need more (2.x needs PHP 8.1) is never offered blind.
     *
     * @param object $release         Release info
     * @param string $current_version Installed version, normalized
     * @param string $latest_version  Release version, normalized
     * @return bool
     */
    private function can_offer($release, $current_version, $latest_version) {
        if (!empty($release->hk_requirements_known)) {
            return $this->site_meets_requirements($release);
        }

        return $this->major_version($latest_version) <= $this->major_version($current_version);
    }

    /**
     * Requirement fields for the update transient and the plugin info
     * response. Empty when the release names none or they are unknown.
     *
     * @param object $release Release info
     * @return array
     */
    private function requirement_fields($release) {
        $fields = [];
        if (!empty($release->hk_requires_php)) {
            $fields['requires_php'] = $release->hk_requires_php;
        }
        if (!empty($release->hk_requires_wp)) {
            $fields['requires'] = $release->hk_requires_wp;
        }
        return $fields;
    }

    /**
     * Check for plugin updates
     *
     * @param object $transient Update transient
     * @return object Updated transient
     */
    public function check_update($transient) {
        if (empty($transient->checked)) {
            return $transient;
        }

        $repository_info = $this->get_repository_info();
        if (!$repository_info) {
            return $transient;
        }

        // Load plugin data only when needed (URL only; the version comes from HK_FS_VERSION)
        $plugin_data = $this->get_plugin_data();

        $current_version_normalized = $this->get_current_version();
        if ($current_version_normalized === '') {
            return $transient;
        }

        $latest_version = $this->normalize_version($repository_info->tag_name);
        $is_newer = version_compare($latest_version, $current_version_normalized, ">");
        $can_offer = $is_newer && $this->can_offer($repository_info, $current_version_normalized, $latest_version);

        // Debug log to help troubleshoot (opt-in via WEAVE_UPDATER_DEBUG to avoid flooding the error log)
        if (defined('WEAVE_UPDATER_DEBUG') && WEAVE_UPDATER_DEBUG) {
            error_log(sprintf(
                "HK Funeral GitHub Updater - Current version: %s, Latest version: %s, Requires PHP: %s, Requires WP: %s, Offered: %s",
                $current_version_normalized,
                $latest_version,
                !empty($repository_info->hk_requirements_known) ? $repository_info->hk_requires_php : 'unknown',
                !empty($repository_info->hk_requirements_known) ? $repository_info->hk_requires_wp : 'unknown',
                $can_offer ? 'yes' : 'no'
            ));
        }

        if ($can_offer) {
            $plugin = array_merge([
                "url" => $plugin_data["PluginURI"] ?? "",
                "slug" => dirname($this->basename),
                "plugin" => $this->basename,
                "package" => $repository_info->zipball_url,
                "new_version" => $latest_version,
                "tested" => get_bloginfo("version"),
                "icons" => [
                    "1x" => self::ICON_SMALL,
                    "2x" => self::ICON_LARGE,
                ],
            ], $this->requirement_fields($repository_info));

            $transient->response[$this->basename] = (object) $plugin;
        } elseif ($is_newer) {
            // A newer release this site can't run: not offered at all. Clear any
            // entry an earlier check left behind and list the plugin as up to date
            // on its installed version, with no package to install.
            if (isset($transient->response[$this->basename])) {
                unset($transient->response[$this->basename]);
            }

            $transient->no_update[$this->basename] = (object) [
                "slug" => dirname($this->basename),
                "plugin" => $this->basename,
                "new_version" => $current_version_normalized,
                "url" => $plugin_data["PluginURI"] ?? "",
                "package" => "",
                "icons" => [
                    "1x" => self::ICON_SMALL,
                    "2x" => self::ICON_LARGE,
                ],
            ];
        } else {
            // Make sure we're not in the response array if the version is the same or older
            if (isset($transient->response[$this->basename])) {
                unset($transient->response[$this->basename]);
            }

            // Add to the no_update list to show as "up to date"
            if (!isset($transient->no_update[$this->basename])) {
                $plugin = array_merge([
                    "slug" => dirname($this->basename),
                    "plugin" => $this->basename,
                    "new_version" => $latest_version,
                    "url" => $plugin_data["PluginURI"] ?? "",
                    "package" => "",
                    "icons" => [
                        "1x" => self::ICON_SMALL,
                        "2x" => self::ICON_LARGE,
                    ],
                ], $this->requirement_fields($repository_info));
                $transient->no_update[$this->basename] = (object) $plugin;
            }
        }

        return $transient;
    }

    /**
     * Provide plugin information in the update UI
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

        // Load plugin data only when needed
        $plugin_data = $this->get_plugin_data();

        $repository_info = $this->get_repository_info();
        if (!$repository_info) {
            return $res;
        }

        $info = new \stdClass();

        $info->name = $plugin_data["Name"] ?? "";
        $info->slug = dirname($this->basename);
        $info->version = $this->normalize_version($repository_info->tag_name);
        $info->author = $plugin_data["Author"] ?? "";
        $info->author_profile = $plugin_data["AuthorURI"] ?? "";
        $info->tested = get_bloginfo("version");
        foreach ($this->requirement_fields($repository_info) as $key => $value) {
            $info->$key = $value;
        }
        $info->last_updated = $repository_info->published_at ?? "";
        $info->sections = [
            "description" => $plugin_data["Description"] ?? "",
            "changelog" => $repository_info->body ?? "",
        ];
        $info->icons = [
            "1x" => self::ICON_SMALL,
            "2x" => self::ICON_LARGE,
        ];
        $info->download_link = $repository_info->zipball_url;

        return $info;
    }

    /**
     * On the Plugins screen, say quietly why a newer release isn't offered.
     *
     * Reads the cached release only: no request to GitHub while the screen
     * renders. Shown only when the requirements were read and this site
     * falls short of them.
     */
    public function requirements_notice() {
        if (!function_exists('get_current_screen') || !current_user_can('update_plugins')) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || !in_array($screen->id, ['plugins', 'plugins-network'], true)) {
            return;
        }

        $release = get_transient(self::CACHE_KEY);
        if (!is_object($release) || empty($release->tag_name) || empty($release->hk_requirements_known)) {
            return;
        }

        $current_version = $this->get_current_version();
        $latest_version = $this->normalize_version($release->tag_name);
        if ($current_version === '' || !version_compare($latest_version, $current_version, '>')) {
            return;
        }

        if ($this->site_meets_requirements($release)) {
            return;
        }

        $needs = [];
        $has = [];
        if (!empty($release->hk_requires_php)) {
            /* translators: %s: PHP version */
            $needs[] = sprintf(__('PHP %s', 'hk-funeral-cpt'), $release->hk_requires_php);
            /* translators: %s: PHP version */
            $has[] = sprintf(__('PHP %s', 'hk-funeral-cpt'), PHP_VERSION);
        }
        if (!empty($release->hk_requires_wp)) {
            /* translators: %s: WordPress version */
            $needs[] = sprintf(__('WordPress %s', 'hk-funeral-cpt'), $release->hk_requires_wp);
            /* translators: %s: WordPress version */
            $has[] = sprintf(__('WordPress %s', 'hk-funeral-cpt'), get_bloginfo('version'));
        }

        $and = __(' and ', 'hk-funeral-cpt');

        printf(
            '<div class="notice notice-info is-dismissible"><p>%s</p></div>',
            esc_html(sprintf(
                /* translators: 1: new plugin version, 2: required versions, 3: this site's versions, 4: installed plugin version */
                __('HumanKind Funeral Suite %1$s needs %2$s or later. This site has %3$s, so it stays on %4$s, which keeps working. The update will be offered once this site meets those requirements.', 'hk-funeral-cpt'),
                $latest_version,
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

        // Clear the cache to force a fresh check
        delete_transient(self::CACHE_KEY);

        return $result;
    }
}
