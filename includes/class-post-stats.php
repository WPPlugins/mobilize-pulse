<?php
/**
 * Pulse numbers next to the content (1.1): a "Views (30 days)" column in the Posts, Pages and other public post type
 * lists, a "Mobilize Pulse" panel in the block editor's document sidebar, and the pages losing visits on Pulse › Overview.
 *
 * One call to Mobilize Pulse (POST /api/wp/pages, the property's server key) returns the last 30 days per page path,
 * aggregates only, plus the landing pages that lost 30%+ of their visits. It's cached for an hour in a transient and
 * loaded after the page (admin-ajax, assets/post-stats.js), so list screens and the editor never wait on Pulse.
 * Same people as the widgets (administrators, or editors when the setting allows).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Post_Stats
{
    const CACHE = 'mobilize_pulse_pages_';
    const TTL = HOUR_IN_SECONDS;
    const ERROR_TTL = 2 * MINUTE_IN_SECONDS;
    const COLUMN = 'mobilize_pulse_views';

    public static function init(): void
    {
        add_action('wp_ajax_mobilize_pulse_pages', [__CLASS__, 'ajax']);
        add_action('admin_init', [__CLASS__, 'columns']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'list_assets']);
        add_action('enqueue_block_editor_assets', [__CLASS__, 'editor_assets']);
    }

    /** Turned on, connected with a server key, and the person may see Pulse numbers. */
    public static function enabled(array $s): bool
    {
        return $s['post_stats'] === '1' && $s['site_key'] !== '' && $s['server_key'] !== '' && current_user_can(Mobilize_Pulse_Stats::capability($s));
    }

    /** Public post types that have a list screen (posts, pages, products, custom types). Attachments are left out. */
    public static function post_types(): array
    {
        $types = get_post_types(['public' => true, 'show_ui' => true], 'names');
        unset($types['attachment']);
        return array_values($types);
    }

    public static function columns(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!self::enabled($s)) {
            return;
        }
        foreach (self::post_types() as $type) {
            add_filter('manage_' . $type . '_posts_columns', [__CLASS__, 'add_column']);
            add_action('manage_' . $type . '_posts_custom_column', [__CLASS__, 'render_column'], 10, 2);
        }
    }

    public static function add_column(array $columns): array
    {
        $out = [];
        $added = false;
        foreach ($columns as $key => $label) {
            if ($key === 'date' && !$added) {
                $out[self::COLUMN] = __('Views (30 days)', 'mobilize-pulse');
                $added = true;
            }
            $out[$key] = $label;
        }
        if (!$added) {
            $out[self::COLUMN] = __('Views (30 days)', 'mobilize-pulse');
        }
        return $out;
    }

    /** A placeholder that assets/post-stats.js fills; published content only (drafts have no visits yet). */
    public static function render_column(string $column, int $post_id): void
    {
        if ($column !== self::COLUMN) {
            return;
        }
        if (get_post_status($post_id) !== 'publish') {
            echo '<span class="mp-views mp-views--none" aria-label="' . esc_attr__('Not published', 'mobilize-pulse') . '">—</span>';
            return;
        }
        $path = self::path_of((string) get_permalink($post_id));
        echo '<span class="mp-views" data-mp-path="' . esc_attr($path) . '"><span class="mp-views-wait" aria-hidden="true">·</span></span>';
    }

    /**
     * A URL's path the way Pulse stores it (UrlSanitizer.NormalizePath): decoded, lower case, no trailing slash, "/" for
     * the home page. Public for tests.
     */
    public static function path_of(string $url): string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $path = strtolower(rawurldecode($path));
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    public static function cache_key(array $s): string
    {
        return self::CACHE . substr(hash('sha256', $s['site_key'] . '|' . $s['server_key'] . '|' . Mobilize_Pulse_Connect::dashboard()), 0, 24);
    }

    /** ['ok' => true, 'data' => array, 'fetched' => int] or ['ok' => false, 'code' => string, 'message' => string]. Public for tests. */
    public static function get(array $s): array
    {
        if ($s['site_key'] === '' || $s['server_key'] === '') {
            return ['ok' => false, 'code' => 'not_connected', 'message' => __('Connect this site to Mobilize Pulse to see page numbers.', 'mobilize-pulse')];
        }
        $key = self::cache_key($s);
        $cached = get_transient($key);
        if (is_array($cached) && isset($cached['ok'])) {
            return $cached;
        }
        $result = self::fetch($s);
        set_transient($key, $result, $result['ok'] ? self::TTL : self::ERROR_TTL);
        return $result;
    }

    /** One call to Pulse. Public for tests. */
    public static function fetch(array $s): array
    {
        $res = wp_remote_post(Mobilize_Pulse_Connect::dashboard() . '/api/wp/pages', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-Pulse-Server-Key' => $s['server_key']],
            'body'    => wp_json_encode(['k' => $s['site_key']]),
        ]);
        if (is_wp_error($res)) {
            return ['ok' => false, 'code' => 'network', 'message' => __('Couldn\'t reach Mobilize Pulse just now.', 'mobilize-pulse'), 'fetched' => time()];
        }
        $code = (int) wp_remote_retrieve_response_code($res);
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        if ($code === 200 && is_array($body) && isset($body['pages']) && is_array($body['pages'])) {
            return ['ok' => true, 'data' => self::clean($body), 'fetched' => time()];
        }
        $messages = [
            401 => __('Mobilize Pulse didn\'t accept this site\'s keys. Reconnect the plugin.', 'mobilize-pulse'),
            403 => __('Reports for this Mobilize Pulse account are paused.', 'mobilize-pulse'),
            429 => __('Mobilize Pulse is busy. Page numbers come back in a couple of minutes.', 'mobilize-pulse'),
        ];
        return ['ok' => false, 'code' => (string) $code, 'message' => $messages[$code] ?? __('Couldn\'t load page numbers from Mobilize Pulse.', 'mobilize-pulse'), 'fetched' => time()];
    }

    /** Only the fields the screens use, with the types they expect; nothing from the answer is trusted as markup. */
    public static function clean(array $b): array
    {
        $int = function ($v) { return is_numeric($v) ? max(0, (int) $v) : 0; };
        $pages = [];
        foreach (array_slice(is_array($b['pages']) ? $b['pages'] : [], 0, 1000) as $p) {
            if (!is_array($p) || !isset($p['path']) || !is_string($p['path']) || $p['path'] === '' || $p['path'][0] !== '/') {
                continue;
            }
            $path = mb_substr($p['path'], 0, 500);
            // A path listed twice keeps its first (biggest) row.
            if (!isset($pages[$path])) {
                $pages[$path] = [$int($p['pageviews'] ?? 0), $int($p['visitors'] ?? 0), $int($p['entries'] ?? 0)];
            }
        }
        $losing = [];
        foreach (array_slice(isset($b['losing']) && is_array($b['losing']) ? $b['losing'] : [], 0, 10) as $l) {
            if (!is_array($l) || !isset($l['path']) || !is_string($l['path']) || $l['path'] === '' || $l['path'][0] !== '/') {
                continue;
            }
            $losing[] = [
                'path'     => mb_substr(sanitize_text_field($l['path']), 0, 500),
                'title'    => isset($l['title']) && is_string($l['title']) ? mb_substr(sanitize_text_field($l['title']), 0, 300) : '',
                'visits'   => $int($l['visits'] ?? 0),
                'previous' => $int($l['previousVisits'] ?? 0),
                'drop'     => is_numeric($l['dropPercent'] ?? null) ? round((float) $l['dropPercent'], 1) : 0.0,
            ];
        }
        $content = esc_url_raw((string) ($b['contentUrl'] ?? ''), ['https']);
        if (stripos($content, Mobilize_Pulse_Connect::dashboard() . '/') !== 0) {
            $content = Mobilize_Pulse_Connect::dashboard() . '/'; // only ever link to the Pulse dashboard
        }
        return [
            'pages'      => $pages,
            'floor'      => $int($b['floor'] ?? 0),
            'losing'     => $losing,
            'contentUrl' => $content,
        ];
    }

    /** admin-ajax: the page numbers, for people allowed to see Pulse numbers. */
    public static function ajax(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!current_user_can(Mobilize_Pulse_Stats::capability($s)) || !check_ajax_referer('mobilize_pulse_pages', 'nonce', false)) {
            wp_send_json_error(['message' => __('Not allowed.', 'mobilize-pulse')], 403);
        }
        $r = self::get($s);
        if (!$r['ok']) {
            wp_send_json_error(['code' => $r['code'], 'message' => $r['message']]);
        }
        $data = $r['data'];
        // Edit links depend on who asks, so they're added here, never cached.
        foreach ($data['losing'] as $i => $row) {
            $data['losing'][$i]['edit'] = self::edit_link($row['path']);
        }
        wp_send_json_success($data);
    }

    /** Settings for assets/post-stats.js. */
    private static function script_data(): array
    {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('mobilize_pulse_pages'),
            'locale'  => str_replace('_', '-', get_user_locale()),
            'home'    => self::path_of(home_url('/')),
            'i18n'    => [
                'panel'     => __('Mobilize Pulse', 'mobilize-pulse'),
                'last30'    => __('Last 30 days', 'mobilize-pulse'),
                'pageviews' => __('Pageviews', 'mobilize-pulse'),
                'visitors'  => __('Visitors', 'mobilize-pulse'),
                'entries'   => __('Visits started here', 'mobilize-pulse'),
                'none'      => __('No views yet', 'mobilize-pulse'),
                /* translators: %s: a number of views */
                'under'     => __('Under %s', 'mobilize-pulse'),
                'loading'   => __('Loading…', 'mobilize-pulse'),
                'draft'     => __('Numbers appear here once this is published and gets visits.', 'mobilize-pulse'),
                'failed'    => __('Couldn\'t load page numbers.', 'mobilize-pulse'),
                'open'      => __('Open the full report', 'mobilize-pulse'),
                /* translators: %1$s: visits now, %2$s: visits the 30 days before, %3$s: percent drop */
                'losingRow' => __('%1$s visits, down from %2$s (−%3$s%%)', 'mobilize-pulse'),
                'noLosing'  => __('No page lost a big share of its visits against the 30 days before.', 'mobilize-pulse'),
                'edit'      => __('Edit', 'mobilize-pulse'),
            ],
        ];
    }

    private static function enqueue(array $deps = []): void
    {
        wp_enqueue_style('mobilize-pulse-post-stats', Mobilize_Pulse::asset('post-stats.css'), [], MOBILIZE_PULSE_VERSION);
        wp_enqueue_script('mobilize-pulse-post-stats', Mobilize_Pulse::asset('post-stats.js'), $deps, MOBILIZE_PULSE_VERSION, true);
        wp_localize_script('mobilize-pulse-post-stats', 'mobilizePulsePages', self::script_data());
    }

    /** List screens (edit.php for public types) and Pulse › Overview (losing pages). */
    public static function list_assets(string $hook): void
    {
        $s = Mobilize_Pulse::settings();
        if (!self::enabled($s)) {
            return;
        }
        $overview = $hook !== '' && $hook === Mobilize_Pulse::$pages['overview'];
        $list = $hook === 'edit.php' && function_exists('get_current_screen') && ($screen = get_current_screen()) && in_array($screen->post_type, self::post_types(), true);
        if ($overview || $list) {
            self::enqueue();
        }
    }

    /** The block editor's "Mobilize Pulse" document panel (public post types only). */
    public static function editor_assets(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!self::enabled($s)) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && !in_array($screen->post_type, self::post_types(), true)) {
            return;
        }
        self::enqueue(['wp-plugins', 'wp-element', 'wp-data', 'wp-edit-post']);
    }

    /** Pulse › Overview card: pages losing visits (filled by assets/post-stats.js). */
    public static function render_losing_card(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!self::enabled($s)) {
            return;
        }
        ?>
        <section class="mp-card mp-list-card mp-losing-card" aria-labelledby="mp-h-losing">
            <div class="mp-list-head">
                <h2 id="mp-h-losing" class="mp-card-title"><?php esc_html_e('Pages losing visits', 'mobilize-pulse'); ?></h2>
                <span class="mp-list-unit"><?php esc_html_e('Last 30 days vs the 30 before', 'mobilize-pulse'); ?></span>
            </div>
            <ol class="mp-list" data-mp-losing aria-busy="true">
                <?php for ($i = 0; $i < 3; $i++) : ?>
                    <li class="mp-row mp-row--skeleton"><span class="mp-skel mp-skel--row"></span></li>
                <?php endfor; ?>
            </ol>
            <p class="mp-muted mp-losing-note"><?php esc_html_e('Visits that started on each page. Check where its visits came from before: a lost search ranking, a removed link or an ended campaign.', 'mobilize-pulse'); ?></p>
        </section>
        <?php
    }

    /**
     * The edit link for a losing page's path, when it's one of this site's posts. Public for the ajax answer; the script
     * asks for these through the losing rows (url_to_postid on the server).
     */
    public static function edit_link(string $path): string
    {
        if (!function_exists('url_to_postid')) {
            return '';
        }
        $id = url_to_postid(home_url($path));
        return $id && current_user_can('edit_post', $id) ? (string) get_edit_post_link($id, 'raw') : '';
    }
}
