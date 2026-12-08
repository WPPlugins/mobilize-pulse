<?php
/**
 * "Connect to Mobilize Pulse": fills in the site key, server key and collector without copying anything.
 *
 * 1. The admin presses Connect: we keep a random state and a PKCE verifier for 10 minutes and send the browser to
 *    the dashboard with the state and SHA-256 challenge only.
 * 2. The admin signs in to Pulse and picks the property; the dashboard sends the browser back here with a
 *    single-use code (5 minutes).
 * 3. We check the state and swap the code for the keys server-to-server, proving with the verifier that we
 *    started the flow. Keys never travel in a browser URL.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Connect
{
    const TRANSIENT = 'mobilize_pulse_connect_';
    const NOTICE = 'mobilize_pulse_connect_notice_';

    public static function init(): void
    {
        add_action('admin_post_mobilize_pulse_connect', [__CLASS__, 'start']);
        add_action('admin_post_mobilize_pulse_disconnect', [__CLASS__, 'disconnect']);
        add_action('admin_init', [__CLASS__, 'maybe_finish']);
    }

    /** The dashboard address (filterable for staging). */
    public static function dashboard(): string
    {
        return untrailingslashit((string) apply_filters('mobilize_pulse_dashboard_url', Mobilize_Pulse::DASHBOARD));
    }

    /**
     * Where the dashboard sends the browser back. This stays at the original Settings › Mobilize Pulse address (still
     * registered, hidden from the menu since 0.5): the dashboard only accepts that address, and it keeps Connect
     * working with every dashboard version. maybe_finish() then moves the admin to Pulse › Settings.
     */
    public static function return_url(): string
    {
        return admin_url('options-general.php?page=mobilize-pulse&mp_connect=1');
    }

    public static function button(string $label, string $class): void
    {
        printf('<a class="%s" href="%s">%s</a> ', esc_attr($class),
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=mobilize_pulse_connect'), 'mobilize_pulse_connect')), esc_html($label));
    }

    public static function disconnect_button(): void
    {
        printf('<a class="button-link-delete" href="%s" data-mp-confirm="%s">%s</a>',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=mobilize_pulse_disconnect'), 'mobilize_pulse_disconnect')),
            esc_attr__('Disconnect this site from Mobilize Pulse? Tracking stops until you connect again.', 'mobilize-pulse'),
            esc_html__('Disconnect', 'mobilize-pulse'));
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url for the PKCE state and challenge (RFC 7636)
    }

    /** PKCE S256 challenge for a verifier. */
    public static function challenge(string $verifier): string
    {
        return self::base64url(hash('sha256', $verifier, true));
    }

    /** Step 1: remember state + verifier for this admin, send the browser to the dashboard. */
    public static function start(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'mobilize-pulse'), 403);
        }
        check_admin_referer('mobilize_pulse_connect');
        $state = self::base64url(random_bytes(24));
        $verifier = self::base64url(random_bytes(32)); // 43 characters
        set_transient(self::TRANSIENT . get_current_user_id(), ['state' => $state, 'verifier' => $verifier], 10 * MINUTE_IN_SECONDS);
        $url = self::dashboard() . '/connect/wordpress?' . http_build_query([
            'site'      => home_url('/'),
            'return'    => self::return_url(),
            'state'     => $state,
            'challenge' => self::challenge($verifier),
            'v'         => MOBILIZE_PULSE_VERSION,
        ], '', '&', PHP_QUERY_RFC3986);
        add_filter('allowed_redirect_hosts', [__CLASS__, 'allow_dashboard_host']);
        wp_safe_redirect($url);
        exit;
    }

    /** Lets wp_safe_redirect() send the admin to the Pulse dashboard (and only there) when Connect starts. */
    public static function allow_dashboard_host($hosts): array
    {
        $hosts = (array) $hosts;
        $host = wp_parse_url(self::dashboard(), PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $hosts[] = $host;
        }
        return $hosts;
    }

    /** Step 3: back from the dashboard with ?code&state. */
    public static function maybe_finish(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification -- the state parameter is the CSRF check here
        if (!isset($_GET['page'], $_GET['mp_connect']) || sanitize_key(wp_unslash($_GET['page'])) !== 'mobilize-pulse' || !current_user_can('manage_options')) {
            return;
        }
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        // phpcs:enable
        $key = self::TRANSIENT . get_current_user_id();
        $saved = get_transient($key);
        delete_transient($key); // one attempt per Connect press
        $result = self::finish($code, $state, is_array($saved) ? $saved : null);
        set_transient(self::NOTICE . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(Mobilize_Pulse::settings_url());
        exit;
    }

    /**
     * Verifies the state and exchanges the code. Returns ['ok' => bool, 'message' => string, 'link' => ?string].
     * Public for tests.
     */
    public static function finish(string $code, string $state, ?array $saved): array
    {
        if ($code === '' || !$saved || !isset($saved['state'], $saved['verifier']) || !hash_equals((string) $saved['state'], $state)) {
            return ['ok' => false, 'message' => __('The connection expired or didn\'t start here. Press Connect to Mobilize Pulse to try again.', 'mobilize-pulse')];
        }
        $res = wp_remote_post(self::dashboard() . '/api/wp/connect/exchange', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => wp_json_encode(['code' => $code, 'verifier' => $saved['verifier'], 'site' => home_url('/')]),
        ]);
        if (is_wp_error($res)) {
            /* translators: %s: error message */
            return ['ok' => false, 'message' => sprintf(__('Couldn\'t reach Mobilize Pulse: %s', 'mobilize-pulse'), $res->get_error_message())];
        }
        $data = json_decode((string) wp_remote_retrieve_body($res), true);
        if (wp_remote_retrieve_response_code($res) !== 200 || !is_array($data) || empty($data['siteKey'])) {
            return ['ok' => false, 'message' => __('Mobilize Pulse didn\'t accept the connection (it may have expired). Press Connect to try again.', 'mobilize-pulse')];
        }

        $collector = esc_url_raw(untrailingslashit((string) ($data['collectorUrl'] ?? '')), ['https']);
        $dashboard = esc_url_raw((string) ($data['dashboardUrl'] ?? ''), ['https']);
        $settings = Mobilize_Pulse::settings();
        $settings['site_key'] = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $data['siteKey']);
        $settings['server_key'] = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($data['serverKey'] ?? ''));
        $settings['collector_url'] = $collector === Mobilize_Pulse::DEFAULT_COLLECTOR ? '' : $collector;
        $settings['property_name'] = sanitize_text_field((string) ($data['propertyName'] ?? ''));
        $settings['account_name'] = sanitize_text_field((string) ($data['accountName'] ?? ''));
        $settings['dashboard_url'] = $dashboard;
        $settings['connected_at'] = gmdate('c');

        Mobilize_Pulse::$saving_connection = true;
        update_option(Mobilize_Pulse::OPTION, $settings);
        Mobilize_Pulse::$saving_connection = false;

        return [
            'ok'      => true,
            /* translators: %s: property name or site key */
            'message' => sprintf(__('Connected to %s on Mobilize Pulse.', 'mobilize-pulse'), $settings['property_name'] !== '' ? $settings['property_name'] : $settings['site_key']),
            'link'    => $dashboard,
        ];
    }

    public static function disconnect(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'mobilize-pulse'), 403);
        }
        check_admin_referer('mobilize_pulse_disconnect');
        $settings = Mobilize_Pulse::settings();
        foreach (['site_key', 'server_key', 'collector_url', 'property_name', 'account_name', 'dashboard_url', 'connected_at'] as $k) {
            $settings[$k] = '';
        }
        Mobilize_Pulse::$saving_connection = true;
        update_option(Mobilize_Pulse::OPTION, $settings);
        Mobilize_Pulse::$saving_connection = false;
        set_transient(self::NOTICE . get_current_user_id(), ['ok' => true, 'message' => __('Disconnected. Tracking is off until you connect again.', 'mobilize-pulse')], 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(Mobilize_Pulse::settings_url());
        exit;
    }

    /** Success or error notice after Connect / Disconnect. */
    public static function notices(): void
    {
        $key = self::NOTICE . get_current_user_id();
        $n = get_transient($key);
        if (!is_array($n) || empty($n['message'])) {
            return;
        }
        delete_transient($key);
        printf('<div class="notice %s is-dismissible"><p>%s', esc_attr(!empty($n['ok']) ? 'notice-success' : 'notice-error'), esc_html($n['message']));
        if (!empty($n['link'])) {
            printf(' <a href="%s" target="_blank" rel="noopener">%s</a>', esc_url($n['link']), esc_html__('Open the dashboard', 'mobilize-pulse'));
        }
        echo '</p></div>';
    }
}
