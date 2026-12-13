<?php
/**
 * Self-updates from GitHub Releases (STORE_CONNECT_BLUEPRINT.md §6). Tag vX.Y.Z on the repo -> every
 * vendor's WP admin offers the update; a marked pre-release serves as the staging channel (opt-in via a
 * constant). No wordpress.org listing needed. Reads the public Releases API; no token required for a
 * public repo, and the check is cached to respect rate limits.
 *
 * Since 0.6.3 every package is checked against the SHA-256 digest the release workflow publishes beside
 * it before WordPress unpacks it (verified_download). 0.6.2 and earlier install without that check, so
 * the step up to 0.6.3 is the last unchecked one.
 */

if (! defined('ABSPATH')) {
    exit;
}

class SGY_Connect_Updater
{
    const REPO = 'Surplus-GY/sgy-connect-woo';
    const TRANSIENT = 'sgy_connect_latest_release';
    const TTL = 21600; // 6 hours

    public function register()
    {
        add_filter('pre_set_site_transient_update_plugins', [$this, 'inject_update']);
        add_filter('plugins_api', [$this, 'plugin_info'], 20, 3);
        add_filter('upgrader_source_selection', [$this, 'fix_source_dir'], 10, 4);
        add_filter('upgrader_pre_download', [$this, 'verified_download'], 10, 4);
    }

    /** Where this plugin's release zips are served from. Nothing else is installed as an update. */
    const RELEASE_DOWNLOAD_PREFIX = 'https://github.com/' . self::REPO . '/releases/download/';

    /**
     * Download OUR update package ourselves and install it only if its SHA-256 matches the digest the
     * release workflow published beside it (`<zip name>.sha256`). Anything else fails closed: no
     * digest, an unreadable digest, a package outside this repository's releases, or a mismatch all
     * stop the update with an error, and nothing is unpacked.
     *
     * Returning a local file path makes WordPress skip its own download and use ours; returning
     * $reply unchanged leaves every other plugin's update alone.
     */
    public function verified_download($reply, $package, $upgrader = null, $hook_extra = [])
    {
        if ($reply !== false || ! $this->is_our_package($package, $hook_extra)) {
            return $reply;
        }
        if (strpos((string) $package, self::RELEASE_DOWNLOAD_PREFIX) !== 0) {
            return new WP_Error('sgy_connect_package_refused', 'Surplus GY Connect updates are only installed from the plugin\'s own GitHub releases.');
        }

        $digest = wp_remote_get($package . '.sha256', ['timeout' => 15, 'headers' => ['User-Agent' => 'sgy-connect']]);
        $expected = '';
        if (! is_wp_error($digest) && (int) wp_remote_retrieve_response_code($digest) === 200
            && preg_match('/^\s*([a-f0-9]{64})\b/i', (string) wp_remote_retrieve_body($digest), $m)) {
            $expected = strtolower($m[1]);
        }
        if ($expected === '') {
            return new WP_Error('sgy_connect_digest_missing', 'The update was not installed: its SHA-256 digest could not be read, so the download cannot be checked.');
        }

        if (! function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = download_url($package, 300);
        if (is_wp_error($file)) {
            return $file;
        }

        $actual = hash_file('sha256', $file);
        if (! is_string($actual) || ! hash_equals($expected, strtolower($actual))) {
            @unlink($file);
            SGY_Connect_Logger::log('outbound', 'plugin_update', 'error', 'update refused: package digest mismatch');

            return new WP_Error('sgy_connect_digest_mismatch', 'The update was not installed: the downloaded file does not match its published SHA-256 digest.');
        }

        return $file;
    }

    /** Is this download the update of this plugin (by the upgrader's context, or by the package URL)? */
    private function is_our_package($package, $hook_extra)
    {
        if (is_array($hook_extra) && ! empty($hook_extra['plugin']) && $hook_extra['plugin'] === SGY_CONNECT_BASENAME) {
            return true;
        }

        return is_string($package) && strpos($package, 'github.com/' . self::REPO . '/') !== false;
    }

    /**
     * GitHub's source zipball extracts to a commit-named folder (e.g. Surplus-GY-sgy-connect-woo-<sha>/),
     * and even an asset zip may not be named "sgy-connect". WordPress installs a plugin into a folder named
     * after the zip's top directory, so without this the update would land in the wrong folder and
     * deactivate the plugin. Rename the extracted source to the plugin's own slug during OUR update only.
     */
    public function fix_source_dir($source, $remote_source, $upgrader, $hook_extra = [])
    {
        if (empty($hook_extra['plugin']) || $hook_extra['plugin'] !== SGY_CONNECT_BASENAME) {
            return $source;
        }
        $desired = trailingslashit($remote_source) . 'sgy-connect';
        if (untrailingslashit($source) === untrailingslashit($desired)) {
            return $source;
        }
        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source, $desired, true)) {
            return trailingslashit($desired);
        }

        return $source;
    }

    private function latest_release()
    {
        $cached = get_transient(self::TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }

        // Include pre-releases only when the store explicitly opts into the staging channel.
        $usePrerelease = defined('SGY_CONNECT_BETA') && SGY_CONNECT_BETA;
        $url = 'https://api.github.com/repos/' . self::REPO . '/releases' . ($usePrerelease ? '?per_page=5' : '/latest');

        $res = wp_remote_get($url, ['timeout' => 15, 'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'sgy-connect']]);
        if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
            return null;
        }
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        $release = $usePrerelease ? (is_array($body) ? ($body[0] ?? null) : null) : $body;
        if (! is_array($release) || empty($release['tag_name'])) {
            return null;
        }

        $data = [
            'version' => ltrim($release['tag_name'], 'v'),
            'zip'     => $this->zip_url($release),
            'url'     => isset($release['html_url']) ? $release['html_url'] : '',
            'notes'   => isset($release['body']) ? $release['body'] : '',
        ];
        set_transient(self::TRANSIENT, $data, self::TTL);

        return $data;
    }

    /**
     * The built .zip asset that has a published `.sha256` digest beside it, or '' when there is none.
     * The source zipball is no longer a fallback: it has no digest, so verified_download() would
     * refuse it, and offering an update that can only fail helps nobody.
     */
    private function zip_url($release)
    {
        if (empty($release['assets']) || ! is_array($release['assets'])) {
            return '';
        }
        $names = [];
        foreach ($release['assets'] as $asset) {
            if (isset($asset['name'])) {
                $names[$asset['name']] = true;
            }
        }
        foreach ($release['assets'] as $asset) {
            if (isset($asset['name']) && substr($asset['name'], -4) === '.zip' && ! empty($asset['browser_download_url'])
                && isset($names[$asset['name'] . '.sha256'])) {
                return $asset['browser_download_url'];
            }
        }

        return '';
    }

    public function inject_update($transient)
    {
        if (empty($transient->checked)) {
            return $transient;
        }
        $latest = $this->latest_release();
        if (! $latest || ! $latest['zip']) {
            return $transient;
        }
        if (version_compare($latest['version'], SGY_CONNECT_VERSION, '>')) {
            $transient->response[SGY_CONNECT_BASENAME] = (object) [
                'slug'        => 'sgy-connect',
                'plugin'      => SGY_CONNECT_BASENAME,
                'new_version' => $latest['version'],
                'url'         => $latest['url'],
                'package'     => $latest['zip'],
            ];
        }

        return $transient;
    }

    public function plugin_info($result, $action, $args)
    {
        if ($action !== 'plugin_information' || empty($args->slug) || $args->slug !== 'sgy-connect') {
            return $result;
        }
        $latest = $this->latest_release();
        if (! $latest) {
            return $result;
        }

        return (object) [
            'name'          => 'Surplus GY Connect',
            'slug'          => 'sgy-connect',
            'version'       => $latest['version'],
            'author'        => 'Surplus GY',
            'homepage'      => $latest['url'],
            'download_link' => $latest['zip'],
            'sections'      => ['changelog' => wp_kses_post(nl2br($latest['notes']))],
        ];
    }
}
