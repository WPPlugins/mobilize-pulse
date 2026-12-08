<?php
/**
 * Proxy mode (optional, off by default): first-party tracking that ad blockers don't stop.
 *
 * The tracker is served from this site (GET /wp-json/mobilize-pulse/v1/s.js, a cached copy of the collector's
 * pulse.js) and sends its events here (POST /wp-json/mobilize-pulse/v1/e). This server forwards each event to the
 * configured collector and signs who the visitor is:
 *
 *   X-Pulse-Forwarded-For: <visitor IP>          X-Pulse-Forwarded-UA: <visitor user agent>
 *   X-Pulse-Proxy-Ts: <unix seconds>             X-Pulse-Proxy-Sig: hex HMAC-SHA256(server key, ip|sha256(ua)|ts|site key)
 *
 * The collector uses the forwarded address and user agent exactly like a direct request (hashed with the daily salt,
 * then discarded) only when the signature is valid for this property's server key and less than two minutes old.
 * Nothing is stored here. Visitors whose browser sends Global Privacy Control are never forwarded.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Proxy
{
    const NS = 'mobilize-pulse/v1';
    const SCRIPT_ROUTE = '/s.js';
    const EVENT_ROUTE = '/e';
    const CACHE = 'mobilize_pulse_tracker_js';         // transient: fresh copy (6 hours)
    const BACKUP = 'mobilize_pulse_tracker_js_backup'; // option (not autoloaded): last good copy if the collector is unreachable
    const MAX_BODY = 8192;

    public static function init(): void
    {
        add_action('rest_api_init', [__CLASS__, 'routes']);
        add_filter('rest_pre_serve_request', [__CLASS__, 'serve_script'], 10, 4);
    }

    /** On when the setting is on and both keys are set (the server key signs the forwarded visitor). */
    public static function enabled(array $s): bool
    {
        return $s['proxy_mode'] === '1' && $s['site_key'] !== '' && $s['server_key'] !== '';
    }

    public static function script_url(): string
    {
        return rest_url(self::NS . self::SCRIPT_ROUTE);
    }

    public static function event_url(): string
    {
        return rest_url(self::NS . self::EVENT_ROUTE);
    }

    public static function routes(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!self::enabled($s)) {
            return;
        }
        // Public by design: these are what every visitor's browser loads and posts to (like the collector itself).
        register_rest_route(self::NS, self::SCRIPT_ROUTE, [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'script_response'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(self::NS, self::EVENT_ROUTE, [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'forward_event'],
            'permission_callback' => '__return_true',
        ]);
    }

    /** The tracker, cached for 6 hours; the last good copy is served if the collector can't be reached. */
    public static function script(): string
    {
        $cached = get_transient(self::CACHE);
        if (is_string($cached) && self::looks_like_tracker($cached)) {
            return $cached;
        }
        $res = wp_remote_get(Mobilize_Pulse::collector(Mobilize_Pulse::settings()) . '/pulse.js', ['timeout' => 5]);
        $body = is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200 ? '' : (string) wp_remote_retrieve_body($res);
        if (self::looks_like_tracker($body)) {
            set_transient(self::CACHE, $body, 6 * HOUR_IN_SECONDS);
            update_option(self::BACKUP, $body, false);
            return $body;
        }
        $backup = get_option(self::BACKUP, '');
        if (is_string($backup) && self::looks_like_tracker($backup)) {
            set_transient(self::CACHE, $backup, 10 * MINUTE_IN_SECONDS); // retry the collector in 10 minutes
            return $backup;
        }
        return '';
    }

    /** Only ever serve the Mobilize Pulse tracker (its build banner), never an error page or anything else. Public for tests. */
    public static function looks_like_tracker(string $js): bool
    {
        return strlen($js) > 1000 && strlen($js) < 200000 && strpos($js, '/*! Mobilize Pulse tracker.') === 0;
    }

    public static function script_response(): WP_REST_Response
    {
        $js = self::script();
        return new WP_REST_Response($js, $js === '' ? 503 : 200);
    }

    /** The REST API would JSON-encode the script: send it as JavaScript instead. */
    public static function serve_script($served, $result, $request, $server)
    {
        if ($served || !($request instanceof WP_REST_Request) || $request->get_route() !== '/' . self::NS . self::SCRIPT_ROUTE || !($result instanceof WP_REST_Response)) {
            return $served;
        }
        $js = (string) $result->get_data();
        status_header($result->get_status());
        header('Content-Type: application/javascript; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: ' . ($js === '' ? 'no-store' : 'public, max-age=3600'));
        echo $js; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- verified tracker JavaScript (looks_like_tracker), served as application/javascript
        return true;
    }

    /** Forwards one tracker event to the collector with a signed visitor address and user agent. */
    public static function forward_event(WP_REST_Request $request): WP_REST_Response
    {
        $s = Mobilize_Pulse::settings();
        $server = Mobilize_Pulse_Server_Fallback::request();
        $body = (string) $request->get_body();
        if (strlen($body) > self::MAX_BODY) {
            return new WP_REST_Response(null, 413);
        }
        if (Mobilize_Pulse_Server_Fallback::gpc_request($server)) {
            return new WP_REST_Response(null, 202); // Global Privacy Control: accept and drop, like the collector
        }
        $data = json_decode($body, true);
        // Only this site's own key: the endpoint is not a relay for other properties.
        if (!is_array($data) || !isset($data['k']) || !is_string($data['k']) || !hash_equals($s['site_key'], $data['k'])) {
            return new WP_REST_Response(null, 400);
        }
        $ip = Mobilize_Pulse_Server_Fallback::visitor_ip($server);
        if ($ip === '') {
            return new WP_REST_Response(null, 400);
        }
        $ua = substr((string) ($server['HTTP_USER_AGENT'] ?? ''), 0, 512);
        $res = wp_remote_post(Mobilize_Pulse::collector($s) . '/api/event', [
            'timeout'  => 3,
            'headers'  => self::forward_headers($server, $s, $ip, $ua, time()),
            'body'     => $body,
        ]);
        $code = is_wp_error($res) ? 502 : (int) wp_remote_retrieve_response_code($res);
        return new WP_REST_Response(null, $code >= 200 && $code < 300 ? 202 : ($code === 429 ? 429 : 502));
    }

    /** Headers for the collector (public for tests). Location headers are never forwarded: the collector uses its own lookup. */
    public static function forward_headers(array $server, array $s, string $ip, string $ua, int $ts): array
    {
        $headers = [
            'Content-Type'          => 'text/plain',
            'User-Agent'            => 'MobilizePulse-WordPress/' . MOBILIZE_PULSE_VERSION,
            'X-Pulse-Forwarded-For' => $ip,
            'X-Pulse-Forwarded-UA'  => $ua,
            'X-Pulse-Proxy-Ts'      => (string) $ts,
            'X-Pulse-Proxy-Sig'     => self::sign($s['server_key'], $ip, $ua, $ts, $s['site_key']),
        ];
        // What the collector's bot checks and privacy rules read from a browser request.
        $pass = ['HTTP_ACCEPT_LANGUAGE' => 'Accept-Language', 'HTTP_SEC_FETCH_MODE' => 'Sec-Fetch-Mode', 'HTTP_ORIGIN' => 'Origin',
            'HTTP_SEC_GPC' => 'Sec-GPC', 'HTTP_SIGNATURE_AGENT' => 'Signature-Agent'];
        foreach ($pass as $key => $name) {
            if (isset($server[$key]) && $server[$key] !== '') {
                $headers[$name] = substr(preg_replace('/[\r\n]/', '', (string) $server[$key]), 0, 300);
            }
        }
        return $headers;
    }

    /** HMAC-SHA256 over ip|sha256(ua)|ts|site key, keyed with the server key (same as the collector's ProxySignature). */
    public static function sign(string $server_key, string $ip, string $ua, int $ts, string $site_key): string
    {
        return hash_hmac('sha256', $ip . '|' . hash('sha256', $ua) . '|' . $ts . '|' . $site_key, $server_key);
    }
}
