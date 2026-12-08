<?php
/**
 * Last-30-day numbers for the dashboard widgets, read from Mobilize Pulse with the property's server key.
 *
 * The answer holds aggregates only (totals, a daily trend, top pages and sources, people on the site now) and is
 * cached in a transient for 10 minutes, so loading wp-admin doesn't call Pulse. The widgets load it after the page
 * (admin-ajax), so a slow answer never holds up the WordPress dashboard.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Stats
{
    const CACHE = 'mobilize_pulse_stats_';
    const TTL = 10 * MINUTE_IN_SECONDS;
    const ERROR_TTL = 2 * MINUTE_IN_SECONDS;
    /** A manual refresh is ignored while the cached answer is younger than this. */
    const MIN_REFRESH = 60;
    /** Ranges the Overview page offers (the widgets always use 30d). */
    const RANGES = ['7d', '30d', '90d'];

    public static function range(string $r): string
    {
        return in_array($r, self::RANGES, true) ? $r : '30d';
    }

    public static function init(): void
    {
        add_action('wp_ajax_mobilize_pulse_stats', [__CLASS__, 'ajax']);
    }

    /** Who may see Pulse numbers (widgets and Pulse › Overview): administrators, or (setting) editors too. */
    public static function capability(array $s): string
    {
        return $s['widget_access'] === 'editors' ? 'edit_others_posts' : 'manage_options';
    }

    /** The dashboard widgets: turned on, and the person may see Pulse numbers. */
    public static function can_view(array $s): bool
    {
        return $s['widgets'] === '1' && current_user_can(self::capability($s));
    }

    /** Cache key for the current keys: a reconnect, a new property or a rotated server key starts fresh. */
    public static function cache_key(array $s, string $range = '30d'): string
    {
        return self::CACHE . substr(hash('sha256', $s['site_key'] . '|' . $s['server_key'] . '|' . Mobilize_Pulse_Connect::dashboard() . '|' . self::range($range)), 0, 24);
    }

    /**
     * The widget data: ['ok' => true, 'data' => array, 'fetched' => int] or ['ok' => false, 'code' => string, 'message' => string].
     * Public for tests.
     */
    public static function get(array $s, bool $refresh = false, string $range = '30d'): array
    {
        $range = self::range($range);
        if ($s['site_key'] === '') {
            return ['ok' => false, 'code' => 'not_connected', 'message' => __('Connect this site to Mobilize Pulse to see its numbers here.', 'mobilize-pulse')];
        }
        if ($s['server_key'] === '') {
            return ['ok' => false, 'code' => 'no_server_key', 'message' => __('The widgets need the server key. Press Connect to Mobilize Pulse again to fill it in.', 'mobilize-pulse')];
        }
        $key = self::cache_key($s, $range);
        $cached = get_transient($key);
        if (is_array($cached) && isset($cached['ok'])) {
            $young = isset($cached['fetched']) && time() - (int) $cached['fetched'] < self::MIN_REFRESH;
            if (!$refresh || $young) {
                return $cached;
            }
        }
        $result = self::fetch($s, $range);
        set_transient($key, $result, $result['ok'] ? self::TTL : self::ERROR_TTL);
        return $result;
    }

    /** One call to Pulse. Public for tests. */
    public static function fetch(array $s, string $range = '30d'): array
    {
        $res = wp_remote_post(Mobilize_Pulse_Connect::dashboard() . '/api/wp/stats', [
            'timeout' => 12,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-Pulse-Server-Key' => $s['server_key']],
            'body'    => wp_json_encode(['k' => $s['site_key'], 'r' => self::range($range)]),
        ]);
        if (is_wp_error($res)) {
            return ['ok' => false, 'code' => 'network', 'message' => __('Couldn\'t reach Mobilize Pulse just now. The widget tries again in a couple of minutes.', 'mobilize-pulse'), 'fetched' => time()];
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        if ($code === 200 && is_array($body) && isset($body['current'], $body['trend']) && is_array($body['trend'])) {
            return ['ok' => true, 'data' => self::clean($body), 'fetched' => time()];
        }
        if ($code === 401) {
            return ['ok' => false, 'code' => 'keys', 'message' => __('Mobilize Pulse didn\'t accept this site\'s keys (the server key may have been rotated). Reconnect the plugin.', 'mobilize-pulse'), 'fetched' => time()];
        }
        if ($code === 403) {
            return ['ok' => false, 'code' => 'inactive', 'message' => __('Reports for this Mobilize Pulse account are paused. Open the dashboard to see why.', 'mobilize-pulse'), 'fetched' => time()];
        }
        if ($code === 429) {
            return ['ok' => false, 'code' => 'busy', 'message' => __('Mobilize Pulse is busy. The widget tries again in a couple of minutes.', 'mobilize-pulse'), 'fetched' => time()];
        }
        /* translators: %d: HTTP status code */
        return ['ok' => false, 'code' => 'unexpected', 'message' => sprintf(__('Unexpected answer from Mobilize Pulse (HTTP %d).', 'mobilize-pulse'), $code), 'fetched' => time()];
    }

    /** Keeps only the fields the widgets use, with the types they expect (nothing from the answer is trusted as markup). */
    public static function clean(array $b): array
    {
        $num = function ($v) { return is_numeric($v) ? 0 + $v : null; };
        $kpis = function ($k) use ($num) {
            if (!is_array($k)) {
                return null;
            }
            return [
                'visitors'        => (int) ($num($k['visitors'] ?? 0) ?? 0),
                'visits'          => (int) ($num($k['visits'] ?? 0) ?? 0),
                'pageviews'       => (int) ($num($k['pageviews'] ?? 0) ?? 0),
                'bounceRate'      => (float) ($num($k['bounceRate'] ?? 0) ?? 0),
                'avgVisitSeconds' => (int) round((float) ($num($k['avgVisitSeconds'] ?? 0) ?? 0)),
                'leads'           => isset($k['leads']) && is_numeric($k['leads']) ? (int) $k['leads'] : null,
            ];
        };
        $days = function ($list) use ($num) {
            $out = [];
            foreach (array_slice(is_array($list) ? $list : [], 0, 100) as $d) {
                if (!is_array($d) || !isset($d['date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d['date'])) {
                    continue;
                }
                $out[] = ['date' => (string) $d['date'], 'visitors' => (int) ($num($d['visitors'] ?? 0) ?? 0), 'visits' => (int) ($num($d['visits'] ?? 0) ?? 0), 'pageviews' => (int) ($num($d['pageviews'] ?? 0) ?? 0)];
            }
            return $out;
        };
        $rows = function ($list) use ($num) {
            $out = [];
            foreach (array_slice(is_array($list) ? $list : [], 0, 10) as $r) {
                if (!is_array($r) || !isset($r['label'])) {
                    continue;
                }
                $out[] = [
                    'label'  => mb_substr(sanitize_text_field((string) $r['label']), 0, 300),
                    'detail' => isset($r['detail']) && $r['detail'] !== null ? mb_substr(sanitize_text_field((string) $r['detail']), 0, 300) : '',
                    'value'  => (int) ($num($r['value'] ?? 0) ?? 0),
                ];
            }
            return $out;
        };
        $dashboard = esc_url_raw((string) ($b['dashboardUrl'] ?? ''), ['https']);
        if (stripos($dashboard, Mobilize_Pulse_Connect::dashboard() . '/') !== 0) {
            $dashboard = Mobilize_Pulse_Connect::dashboard() . '/'; // only ever link to the Pulse dashboard
        }
        return [
            'property'      => sanitize_text_field((string) ($b['property'] ?? '')),
            'range'         => sanitize_text_field((string) ($b['range'] ?? '')),
            'days'          => max(1, min(366, (int) ($num($b['days'] ?? 30) ?? 30))),
            'current'       => $kpis($b['current']),
            'previous'      => $kpis($b['previous'] ?? null),
            'trend'         => $days($b['trend']),
            'previousTrend' => $days($b['previousTrend'] ?? []),
            'topPages'      => $rows($b['topPages'] ?? []),
            'topSources'    => $rows($b['topSources'] ?? []),
            'channels'      => $rows($b['channels'] ?? []),
            'countries'     => $rows($b['countries'] ?? []),
            'devices'       => $rows($b['devices'] ?? []),
            'goals'         => $rows($b['goals'] ?? []),
            'liveNow'       => isset($b['liveNow']) && is_numeric($b['liveNow']) ? (int) $b['liveNow'] : null,
            'dashboardUrl'  => $dashboard,
        ];
    }

    /** admin-ajax: Pulse numbers for people allowed to see them (widgets and Pulse › Overview). */
    public static function ajax(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!current_user_can(self::capability($s)) || !check_ajax_referer('mobilize_pulse_stats', 'nonce', false)) {
            wp_send_json_error(['message' => __('Not allowed.', 'mobilize-pulse')], 403);
        }
        // phpcs:disable WordPress.Security.NonceVerification -- checked above
        $refresh = !empty($_POST['refresh']);
        $range = isset($_POST['range']) ? sanitize_key(wp_unslash($_POST['range'])) : '30d';
        // phpcs:enable
        $r = self::get($s, $refresh, $range);
        if (!$r['ok']) {
            wp_send_json_error([
                'code'    => $r['code'],
                'message' => $r['message'],
                // Fixing keys is an administrator's job: only they get the button.
                'connect' => in_array($r['code'], ['not_connected', 'no_server_key', 'keys'], true) && current_user_can('manage_options')
                    ? Mobilize_Pulse::settings_url() : '',
            ]);
        }
        wp_send_json_success(['stats' => $r['data'], 'fetched' => (int) $r['fetched']]);
    }
}
