<?php
/**
 * Digits speed pack — works with the stock «DIGITS: WordPress Mobile Number Signup and Login»
 * plugin without editing it.
 *
 * Digits loads its phone-number library, example numbers, fonts and (in the dashboard) its
 * chart/table libraries from public CDNs on every page, and looks a visitor's country up on a
 * third-party host on the first request of every new IP. On servers with limited access to the
 * international internet each of those requests stalls the page for seconds.
 *
 * This module (off by default; settings → Other plugins → «Digits speed pack»):
 *
 *   1) serves the CDN files Digits asks for from copies bundled with this plugin and rewrites the
 *      one URL that is hard-coded inside Digits' own JavaScript (example numbers) at run time;
 *   2) removes the Google Fonts request of the Digits form font (or swaps it for the bundled
 *      IRANSans, see option 4);
 *   3) skips Digits' update polling (admin only) and gives the reCAPTCHA verification a bounded
 *      wait instead of PHP's 60 s default;
 *   4) optionally uses IRANSans (local files) for every Digits form;
 *   5) optionally pins Digits' "default country", which makes Digits skip its blocking
 *      IP-to-country lookup (only applied while the site has no default country of its own).
 *
 * Calls Digits makes with raw cURL (the add-on store list, the licence heartbeat) cannot be
 * intercepted from outside; the CloudTart build of Digits (DIGITS_CLOUDTART_BUILD) handles those.
 * Everything here only acts on exact Digits URLs/handles, so other plugins are never touched, and
 * only on Digits 8.x/9.x (filter `cloudtart_digits_speed_supported` overrides).
 */

if (!defined('ABSPATH')) {
    exit('Direct access is not allowed.');
}

class CloudTart_Digits_Speed {

    private static $instance = null;

    /** @var array */
    private $settings = [];
    private $supported = null;
    private $country_name = null;

    /**
     * Loaded while the plugin file is read (like the internal CDN) so the hooks exist before
     * Digits starts enqueueing. When the feature is off nothing is hooked: zero cost.
     */
    public static function boot() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __construct() {
        $this->settings = CloudTart_Support_Plugin_Settings::all();
        if (!$this->flag('enable_digits_speed')) {
            return;
        }

        if ($this->flag('digits_speed_localize')) {
            add_filter('script_loader_src', [$this, 'localize_script'], 5, 2);
            add_filter('style_loader_src', [$this, 'localize_style'], 5, 2);
            add_filter('script_loader_tag', [$this, 'example_numbers_shim'], 5, 3);
        }

        if ($this->flag('digits_speed_block_updates')) {
            add_filter('pre_http_request', [$this, 'skip_update_polling'], 1, 3);
            // reCAPTCHA is verified with file_get_contents(): bound the wait.
            add_action('wp_ajax_nopriv_digits_forms_ajax', [$this, 'bound_socket_timeout'], 1);
            add_action('wp_ajax_digits_forms_ajax', [$this, 'bound_socket_timeout'], 1);
        }

        if ($this->flag('digits_speed_font')) {
            add_action('wp_enqueue_scripts', [$this, 'enqueue_font'], 10000);
            add_action('login_enqueue_scripts', [$this, 'enqueue_font'], 10000);
        }

        if ($this->default_country_iso() !== '') {
            add_filter('default_option_dig_default_ccode', [$this, 'default_country'], 10, 3);
            add_filter('option_dig_default_ccode', [$this, 'default_country_stored']);
        }
    }

    private function flag($key) {
        return isset($this->settings[$key]) && $this->settings[$key] === '1';
    }

    /** Digits is present and is a version this module was written for. */
    private function is_supported() {
        if ($this->supported === null) {
            $this->supported = false;
            if (function_exists('digits_version')) {
                $version = (string) digits_version();
                $this->supported = (bool) apply_filters(
                    'cloudtart_digits_speed_supported',
                    version_compare($version, '8.0', '>=') && version_compare($version, '10', '<'),
                    $version
                );
            }
        }
        return $this->supported;
    }

    /** The CloudTart build of Digits already ships local copies of everything below. */
    private function digits_is_cloudtart_build() {
        return defined('DIGITS_CLOUDTART_BUILD');
    }

    /* ------------------------------------------------------------------
     * 1) CDN files -> bundled copies
     * ---------------------------------------------------------------- */

    private function asset_url($file) {
        $path = CLOUDTART_SUPPORT_DIR . 'assets/local-cdn-assets/' . $file;
        if (!file_exists($path)) {
            return '';
        }
        return add_query_arg('ver', CLOUDTART_SUPPORT_VERSION, CLOUDTART_SUPPORT_URL . 'assets/local-cdn-assets/' . $file);
    }

    private function on_digits_admin_page() {
        return is_admin() && isset($_GET['page']) && strpos((string) wp_unslash($_GET['page']), 'digits') === 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    }

    public function localize_script($src, $handle) {
        if (!is_string($src) || $src === '' || !$this->is_supported()) {
            return $src;
        }

        $map = [
            // Every page: phone number library.
            ['libphonenumber-mobile', '#^(?:https?:)?//unpkg\.com/libphonenumber-js@[^/]+/bundle/libphonenumber-max\.js#i', 'libphonenumber-max.js', false],
            // Digits dashboard only.
            ['igorescobar-jquery-mask', '#^(?:https?:)?//cdnjs\.cloudflare\.com/ajax/libs/jquery\.mask/[^/]+/jquery\.mask(?:\.min)?\.js#i', 'jquery.mask.min.js', true],
            ['apexcharts', '#^(?:https?:)?//cdn\.jsdelivr\.net/npm/apexcharts(?:@[^/]+)?(?:/dist/apexcharts(?:\.min)?\.js)?(?:\?|$)#i', 'apexcharts.min.js', true],
            ['datatables', '#^(?:https?:)?//cdn\.datatables\.net/v/dt/jszip-2\.5\.0/dt-1\.10\.20/[^?]*datatables\.min\.js#i', 'datatables-digits-1.10.20.min.js', true],
        ];

        foreach ($map as $rule) {
            if ($handle !== $rule[0] || !preg_match($rule[1], $src)) {
                continue;
            }
            if ($rule[3] && !$this->on_digits_admin_page()) {
                return $src;
            }
            $local = $this->asset_url($rule[2]);
            return $local !== '' ? $local : $src;
        }
        return $src;
    }

    /** Is this style the Google Fonts stylesheet of the Digits form font? */
    private function is_digits_google_font($src, $handle) {
        if (!is_string($src) || stripos($src, 'fonts.googleapis.com') === false) {
            return false;
        }
        if ($handle === 'google-roboto-regular') { // dashboard
            return true;
        }
        if (function_exists('digits_get_font_family')) {
            $parts = explode('@', (string) digits_get_font_family(), 2);
            if (count($parts) === 2 && $handle === $parts[0] . '-' . $parts[1]) {
                return true;
            }
        }
        return false;
    }

    public function localize_style($src, $handle) {
        if (!$this->is_supported() || !$this->is_digits_google_font($src, $handle)) {
            return $src;
        }
        if ($this->flag('digits_speed_font')) {
            $local = $this->font_css_url();
            if ($local !== '') {
                return $local;
            }
        }
        // An empty src makes WordPress skip the tag: no request at all.
        return '';
    }

    /**
     * Digits' login.js fetches the example numbers from unpkg.com (a redirect to the pinned version
     * on top of the request). The URL is part of Digits' script, so the rewrite happens in the
     * browser, right before that script runs. The CloudTart build of Digits already uses a local file.
     */
    public function example_numbers_shim($tag, $handle, $src) {
        if ($handle !== 'digits-login-script' || !$this->is_supported() || $this->digits_is_cloudtart_build()) {
            return $tag;
        }
        $url = $this->asset_url('examples.mobile.json');
        if ($url === '') {
            return $tag;
        }
        $shim = "(function(w){var f=w.fetch;if(!f||w.__ctDigitsExamples){return;}w.__ctDigitsExamples=1;"
            . "var re=/^(?:https?:)?\\/\\/unpkg\\.com\\/libphonenumber-js@[^\\/]+\\/examples\\.mobile\\.json/i,local=" . wp_json_encode($url) . ";"
            . "w.fetch=function(u,o){try{var s=typeof u==='string'?u:(u&&u.url);if(s&&re.test(s)){u=local;}}catch(e){}return f.call(this,u,o);};})(window);";
        return '<script id="cloudtart-digits-examples-shim">' . $shim . "</script>\n" . $tag;
    }

    /* ------------------------------------------------------------------
     * 3) update polling and reCAPTCHA wait
     * ---------------------------------------------------------------- */

    public function skip_update_polling($preempt, $args, $url) {
        if ($preempt !== false || !is_string($url) || !$this->is_supported() || $this->digits_is_cloudtart_build()) {
            return $preempt;
        }
        if (preg_match('#^https?://bridge\.unitedover\.com/updates/changelog/digits\.json#i', $url)) {
            return new WP_Error('cloudtart_digits_speed_skipped', 'Digits update polling is disabled by the CloudTart Digits speed pack.');
        }
        return $preempt;
    }

    public function bound_socket_timeout() {
        if ($this->is_supported() && function_exists('ini_set')) {
            @ini_set('default_socket_timeout', '8'); // phpcs:ignore WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged
        }
    }

    /* ------------------------------------------------------------------
     * 4) IRANSans
     * ---------------------------------------------------------------- */

    private function font_css_url() {
        if (!file_exists(CLOUDTART_SUPPORT_DIR . 'assets/css/digits-iransans.css')) {
            return '';
        }
        return add_query_arg('ver', CLOUDTART_SUPPORT_VERSION, CLOUDTART_SUPPORT_URL . 'assets/css/digits-iransans.css');
    }

    public function enqueue_font() {
        if (!$this->is_supported()) {
            return;
        }
        $url = $this->font_css_url();
        if ($url === '') {
            return;
        }
        wp_enqueue_style('cloudtart-digits-iransans', $url, [], null);
        wp_add_inline_style('cloudtart-digits-iransans',
            '.digits_secure_modal_box,.digits_ui,.digits_secure_modal_box *,.digits_ui *,.digits_font,.dig_ma-box,.dig_ma-box *,'
            . '.dig_ma-box input::placeholder,.digits_ui input::placeholder{font-family:"IRANSans",Tahoma,sans-serif!important}'
        );
    }

    /* ------------------------------------------------------------------
     * 5) default country (skips Digits' blocking IP-to-country lookup)
     * ---------------------------------------------------------------- */

    private function default_country_iso() {
        $iso = isset($this->settings['digits_speed_country']) ? strtoupper(trim((string) $this->settings['digits_speed_country'])) : '';
        return preg_match('/^[A-Z]{2}$/', $iso) ? $iso : '';
    }

    private function country_name() {
        if ($this->country_name === null) {
            // Re-entrancy guard: resolving the name must never end up in these option filters again.
            $this->country_name = '';
            if ($this->is_supported() && function_exists('dig_countrycodetocountry')) {
                $name = dig_countrycodetocountry($this->default_country_iso());
                $this->country_name = is_string($name) && strlen($name) > 2 ? $name : '';
            }
        }
        return $this->country_name;
    }

    /** Option missing: `get_option('dig_default_ccode')` / `get_option('dig_default_ccode', -1)`. */
    public function default_country($default, $option = '', $passed_default = true) {
        if ($default === false || $default === '' || (string) $default === '-1') {
            $name = $this->country_name();
            if ($name !== '') {
                return $name;
            }
        }
        return $default;
    }

    /** Option stored as -1 ("detect automatically"). */
    public function default_country_stored($value) {
        if ((string) $value === '-1' || $value === '') {
            $name = $this->country_name();
            if ($name !== '') {
                return $name;
            }
        }
        return $value;
    }
}
