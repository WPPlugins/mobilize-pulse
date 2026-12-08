<?php
/**
 * Fallback counting for visitors whose browser blocks the tracker (ad blockers, strict privacy modes). Off by default.
 *
 * On a page WordPress actually builds (not one served from a page cache), the plugin prints a random render id on the
 * tracker tag (data-sid) and, after the response has been sent, reports the pageview to the collector with that id.
 * When the browser tracker also reports the page it sends the same id, and the collector keeps only one of the two.
 * If the browser never does, the server's copy is counted and marked "counted from the server".
 *
 * The visitor's IP address and user agent are sent to the collector exactly as the browser would send them, hashed
 * there with the same daily salt and discarded; nothing is stored here.
 *
 * Global Privacy Control: a request with "Sec-GPC: 1" is never reported (the browser tracker doesn't count it either).
 * The collector also drops any server pageview flagged gpc, so an older or modified plugin can't count it.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Server_Fallback
{
    /** @var string Render id for this request, '' when fallback doesn't apply. */
    private static $rid = '';

    /** https://www.cloudflare.com/ips/ (same list as the collector's EdgeResolver). */
    const CLOUDFLARE = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14',
        '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32'];

    /** User agents never reported: crawlers, monitors, previews, cache warmers (WP Rocket, NitroPack…), scripts. */
    const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl\/|wget\/|python|httpclient|okhttp|axios|go-http|java\/|scrapy|phantom|selenium|puppeteer|playwright|facebookexternalhit|embedly|wordpress\/|wp rocket|nitropack|preload|cache-?warm|litespeed|validator|feed|fetch/i';

    /**
     * The request values the plugin reads (and only these): the visitor's address and the browser headers that the
     * collector's bot, privacy and location rules use. X-Forwarded-For, X-Real-IP and True-Client-IP are only read by
     * a mobilize_pulse_visitor_ip filter the site adds for its own trusted proxy.
     */
    const REQUEST_KEYS = ['REMOTE_ADDR', 'HTTPS', 'HTTP_HOST', 'REQUEST_URI', 'HTTP_REFERER', 'HTTP_USER_AGENT', 'HTTP_ACCEPT',
        'HTTP_ACCEPT_LANGUAGE', 'HTTP_SEC_GPC', 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_MOZ', 'HTTP_X_PURPOSE', 'HTTP_SEC_FETCH_MODE',
        'HTTP_ORIGIN', 'HTTP_SIGNATURE_AGENT', 'HTTP_X_FORWARDED_PROTO', 'HTTP_CF_CONNECTING_IP', 'HTTP_CF_IPCOUNTRY', 'HTTP_CF_REGION',
        'HTTP_CF_IPCITY', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP'];

    public static function init(): void
    {
        add_action('template_redirect', [__CLASS__, 'begin'], 1);
    }

    /**
     * The current request's values from REQUEST_KEYS, each unslashed and sanitized: addresses (page and referrer) with
     * esc_url_raw(), everything else with sanitize_text_field(). Public for tests and proxy mode.
     */
    public static function request(): array
    {
        $out = [];
        foreach (self::REQUEST_KEYS as $key) {
            if (!isset($_SERVER[$key]) || !is_scalar($_SERVER[$key])) {
                continue;
            }
            if ($key === 'REQUEST_URI') {
                $out[$key] = esc_url_raw(wp_unslash((string) $_SERVER[$key]));
            } elseif ($key === 'HTTP_REFERER') {
                // android-app:// is how the Google app on Android reports itself as the referrer.
                $out[$key] = esc_url_raw(wp_unslash((string) $_SERVER[$key]), ['http', 'https', 'android-app']);
            } else {
                $out[$key] = sanitize_text_field(wp_unslash((string) $_SERVER[$key]));
            }
        }
        return $out;
    }

    public static function render_id(): string
    {
        return self::$rid;
    }

    /** Decides early whether this request may be reported; prints nothing itself. */
    public static function begin(): void
    {
        $s = Mobilize_Pulse::settings();
        if ($s['server_fallback'] !== '1' || $s['server_key'] === '' || $s['site_key'] === '' || !self::eligible_request($s)) {
            return;
        }
        self::$rid = wp_generate_uuid4();
        add_action('shutdown', [__CLASS__, 'report'], 1);
    }

    /** A plain front-end page view by something that looks like a browser. */
    public static function eligible_request(array $s): bool
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ($method !== 'GET' || is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)
            || is_feed() || is_robots() || is_trackback() || is_preview() || is_customize_preview() || is_404()) {
            return false;
        }
        if ($s['track_admins'] !== '1' && current_user_can('edit_posts')) {
            return false;
        }
        $server = self::request();
        return !self::gpc_request($server) && !self::is_bot_request($server);
    }

    /** True when the visitor's browser sends Global Privacy Control ("Sec-GPC: 1"). Public for tests. */
    public static function gpc_request(array $server): bool
    {
        return isset($server['HTTP_SEC_GPC']) && trim((string) $server['HTTP_SEC_GPC']) === '1';
    }

    /** Public for tests. */
    public static function is_bot_request(array $server): bool
    {
        $ua = isset($server['HTTP_USER_AGENT']) ? (string) $server['HTTP_USER_AGENT'] : '';
        if ($ua === '' || preg_match(self::BOT_PATTERN, $ua) || preg_match('/' . Mobilize_Pulse::AI_TOKENS . '/i', $ua)) {
            return true;
        }
        // Real page loads ask for HTML and say which languages they read; prefetches announce themselves.
        $accept = isset($server['HTTP_ACCEPT']) ? (string) $server['HTTP_ACCEPT'] : '';
        if (stripos($accept, 'text/html') === false || empty($server['HTTP_ACCEPT_LANGUAGE'])) {
            return true;
        }
        $purpose = strtolower(($server['HTTP_SEC_PURPOSE'] ?? '') . ($server['HTTP_PURPOSE'] ?? '') . ($server['HTTP_X_MOZ'] ?? '') . ($server['HTTP_X_PURPOSE'] ?? ''));
        return strpos($purpose, 'prefetch') !== false || strpos($purpose, 'preview') !== false;
    }

    /**
     * True when this response is probably being stored by a page cache (so later visitors get the same HTML without
     * WordPress running). Those renders are skipped: the visit that filled the cache would be counted, but every later
     * cached view would have to rely on the browser anyway. Filter: mobilize_pulse_server_fallback_cached.
     *
     * @param array $headers Response headers as sent (headers_list()).
     */
    public static function page_cache_likely(array $headers): bool
    {
        $h = strtolower(implode("\n", $headers));
        if (preg_match('/^cache-control:.*(no-store|no-cache|private)/m', $h) || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)) {
            $cached = false; // explicitly not cacheable
        } elseif (is_user_logged_in()) {
            $cached = false; // page caches bypass logged-in users
        } elseif (preg_match('/^cf-edge-cache:.*cache/m', $h)) {
            $cached = true; // Cloudflare APO
        } elseif (defined('WPE_APIKEY') || function_exists('is_wpe') || getenv('IS_WPE')) {
            $cached = true; // WP Engine's page cache
        } elseif (defined('WP_ROCKET_VERSION') || defined('NITROPACK_VERSION') || class_exists('\\NitroPack\\SDK\\NitroPack', false)
            || defined('LSCWP_V') || defined('W3TC') || function_exists('wp_cache_phase2') || defined('WPFC_WP_CONTENT_BASENAME')
            || class_exists('Breeze_PurgeCache', false) || defined('SiteGround_Optimizer\\VERSION') || defined('KINSTAMU_VERSION')
            || (defined('WP_CACHE') && WP_CACHE)) {
            $cached = true; // a page-cache plugin or host cache is active
        } else {
            $cached = false;
        }
        return (bool) apply_filters('mobilize_pulse_server_fallback_cached', $cached, $headers);
    }

    /** After the response: report this render to the collector. */
    public static function report(): void
    {
        if (self::$rid === '' || http_response_code() !== 200) {
            return;
        }
        $headers = headers_list();
        foreach ($headers as $line) {
            if (stripos($line, 'content-type:') === 0 && stripos($line, 'text/html') === false) {
                return; // not a page
            }
        }
        if (self::page_cache_likely($headers)) {
            return;
        }
        $payload = self::payload(self::request(), Mobilize_Pulse::settings(), wp_get_document_title(), self::$rid);
        if ($payload === null || !empty($payload['gpc'])) {
            return; // no usable address, or the visitor opted out with Global Privacy Control
        }
        // Send after the visitor has their page: no time added to the response. Once the response is finished we can
        // afford to wait for delivery; otherwise fire and forget.
        $finished = false;
        if (function_exists('fastcgi_finish_request')) {
            $finished = fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            $finished = litespeed_finish_request();
        }
        $s = Mobilize_Pulse::settings();
        wp_remote_post(Mobilize_Pulse::collector($s) . '/api/server-pageview', [
            'blocking' => (bool) $finished,
            'timeout'  => $finished ? 3 : 1,
            'headers'  => ['Content-Type' => 'application/json', 'X-Pulse-Server-Key' => $s['server_key']],
            'body'     => wp_json_encode($payload),
        ]);
    }

    /**
     * The visitor's address: REMOTE_ADDR, or CF-Connecting-IP when the request came from a Cloudflare address (only
     * then: anyone else could forge it). Filterable for other trusted proxies: mobilize_pulse_visitor_ip.
     * Returns '' when there is no valid address. Public for tests and proxy mode.
     */
    public static function visitor_ip(array $server): string
    {
        $remote = isset($server['REMOTE_ADDR']) ? trim((string) $server['REMOTE_ADDR']) : '';
        $ip = $remote;
        if ($remote !== '' && self::in_ranges($remote, self::CLOUDFLARE) && !empty($server['HTTP_CF_CONNECTING_IP'])) {
            $ip = trim((string) $server['HTTP_CF_CONNECTING_IP']);
        }
        $ip = (string) apply_filters('mobilize_pulse_visitor_ip', $ip, $server);
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    /** Builds the report (public for tests). Null when no usable visitor address is known. */
    public static function payload(array $server, array $s, string $title, string $rid): ?array
    {
        $remote = isset($server['REMOTE_ADDR']) ? trim((string) $server['REMOTE_ADDR']) : '';
        $geo = [];
        // Behind Cloudflare, the site's own location headers (only trusted when the request came from Cloudflare).
        if ($remote !== '' && self::in_ranges($remote, self::CLOUDFLARE) && !empty($server['HTTP_CF_CONNECTING_IP'])) {
            $cc = strtoupper(substr((string) ($server['HTTP_CF_IPCOUNTRY'] ?? ''), 0, 2));
            if (preg_match('/^[A-Z]{2}$/', $cc) && $cc !== 'XX' && $cc !== 'T1') {
                $geo = ['cc' => $cc, 'rg' => substr((string) ($server['HTTP_CF_REGION'] ?? ''), 0, 80), 'ci' => substr((string) ($server['HTTP_CF_IPCITY'] ?? ''), 0, 80)];
            }
        }
        $ip = self::visitor_ip($server);
        if ($ip === '') {
            return null;
        }
        $scheme = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') || (($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        $host = isset($server['HTTP_HOST']) ? preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) $server['HTTP_HOST']) : (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $uri = isset($server['REQUEST_URI']) ? (string) $server['REQUEST_URI'] : '/';
        return array_merge([
            'k'   => $s['site_key'],
            'rid' => $rid,
            'u'   => $scheme . '://' . $host . $uri,
            'r'   => isset($server['HTTP_REFERER']) ? substr((string) $server['HTTP_REFERER'], 0, 1000) : null,
            't'   => mb_substr(Mobilize_Pulse::plain_text($title), 0, 200),
            'ip'  => $ip,
            'ua'  => substr((string) ($server['HTTP_USER_AGENT'] ?? ''), 0, 512),
            'al'  => substr((string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 100),
            // Global Privacy Control travels with the report; the collector drops flagged reports.
            'gpc' => self::gpc_request($server),
        ], $geo);
    }

    /** IPv4/IPv6 CIDR check without extensions. */
    public static function in_ranges(string $ip, array $ranges): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($ranges as $cidr) {
            list($net, $bits) = explode('/', $cidr);
            $netbin = filter_var($net, FILTER_VALIDATE_IP) ? inet_pton($net) : false;
            if ($netbin === false || strlen($netbin) !== strlen($bin)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netbin, 0, $bytes)) {
                continue;
            }
            $rem = $bits % 8;
            if ($rem === 0) {
                return true;
            }
            $mask = chr((0xFF << (8 - $rem)) & 0xFF);
            if ((ord($bin[$bytes]) & ord($mask)) === (ord($netbin[$bytes]) & ord($mask))) {
                return true;
            }
        }
        return false;
    }
}
