<?php
/**
 * Plugin Name:       Mobilize Pulse
 * Plugin URI:        https://mobilizepulse.com/
 * Description:       Cookieless, privacy-first website analytics from Mobilize Cloud. Needs a Mobilize Pulse account. No cookies or device storage, and no IP addresses kept.
 * Version:           1.1.1
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Mobilize Cloud
 * Author URI:        https://www.mobilizecloud.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mobilize-pulse
 */

/*
 * Mobilize Pulse for WordPress. Copyright (C) 2026 Mobilize Cloud.
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later
 * version. This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the
 * implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for details.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('MOBILIZE_PULSE_VERSION', '1.1.1');
define('MOBILIZE_PULSE_FILE', __FILE__);

require_once __DIR__ . '/includes/class-connect.php';
require_once __DIR__ . '/includes/class-server-fallback.php';
require_once __DIR__ . '/includes/class-proxy.php';
require_once __DIR__ . '/includes/class-stats.php';
require_once __DIR__ . '/includes/class-widgets.php';
require_once __DIR__ . '/includes/class-overview.php';
require_once __DIR__ . '/includes/class-post-stats.php';

final class Mobilize_Pulse
{
    const OPTION = 'mobilize_pulse_settings';
    const DEFAULT_COLLECTOR = 'https://c.mobilizepulse.com';
    const DASHBOARD = 'https://app.mobilizepulse.com';

    public static function init(): void
    {
        Mobilize_Pulse_Connect::init();
        Mobilize_Pulse_Server_Fallback::init();
        Mobilize_Pulse_Proxy::init();
        Mobilize_Pulse_Stats::init();
        Mobilize_Pulse_Widgets::init();
        Mobilize_Pulse_Post_Stats::init();
        add_action('admin_enqueue_scripts', [__CLASS__, 'admin_scripts']);
        add_action('wp_ajax_mobilize_pulse_test', [__CLASS__, 'ajax_test_connection']);

        add_action('wp_head', [__CLASS__, 'render_tracker'], 1);
        add_action('wp_footer', [__CLASS__, 'render_goals'], 99);
        add_action('template_redirect', [__CLASS__, 'report_ai_fetch'], 0);
        add_action('do_robotstxt', [__CLASS__, 'report_ai_fetch'], 0);

        // Change markers: shown on Pulse charts so traffic shifts can be read next to site changes.
        add_action('upgrader_process_complete', [__CLASS__, 'on_upgrade'], 10, 2);
        add_action('activated_plugin', function ($plugin) { self::send_change('plugin_activated', 'Activated plugin: ' . self::plugin_name($plugin)); });
        add_action('deactivated_plugin', function ($plugin) { self::send_change('plugin_deactivated', 'Deactivated plugin: ' . self::plugin_name($plugin)); });
        add_action('switch_theme', function ($name) { self::send_change('theme_switch', 'Switched theme to ' . $name); });
        add_action('transition_post_status', [__CLASS__, 'on_publish'], 10, 3);
        add_action('admin_menu', [__CLASS__, 'admin_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [__CLASS__, 'action_links']);

        // Keep page optimizers (WP Rocket, LiteSpeed, Autoptimize) from delaying or re-hosting the tracker.
        $exclude = function ($list) { $list = (array) $list; $list[] = 'pulse.js'; $list[] = 'window.pulse'; return $list; };
        add_filter('rocket_delay_js_exclusions', $exclude);
        add_filter('rocket_exclude_js', $exclude);
        add_filter('rocket_exclude_defer_js', $exclude);
        add_filter('litespeed_optm_js_defer_exc', $exclude);
        add_filter('litespeed_optimize_js_excludes', $exclude);
        add_filter('autoptimize_filter_js_exclude', function ($list) { return trim($list . ', pulse.js, window.pulse', ', '); });
    }

    public static function settings(): array
    {
        $defaults = [
            'site_key'      => '',
            'collector_url' => '',
            'track_admins'  => '0',
            'auto_goals'    => '1',
            'server_key'    => '',
            'ai_tracking'   => '1',
            'goal_params'   => 'sent',
            'server_fallback' => '0',
            'proxy_mode'    => '0',
            // Dashboard widgets (0.5): on by default for administrators; 'editors' also shows them to editors.
            'widgets'       => '1',
            'widget_access' => 'admins',
            // Page numbers (1.1): Views column in content lists, block editor panel, pages losing visits. Same people as the widgets.
            'post_stats'    => '1',
            // Filled by "Connect to Mobilize Pulse": what this site is connected to (display only).
            'property_name' => '',
            'account_name'  => '',
            'dashboard_url' => '',
            'connected_at'  => '',
        ];
        return wp_parse_args((array) get_option(self::OPTION, []), $defaults);
    }

    /**
     * The collector address to use. Empty means the default; the old *.azurecontainerapps.io address is
     * moved to the default automatically, because that address will stop accepting browser traffic.
     */
    public static function collector(array $s): string
    {
        $url = untrailingslashit(trim((string) $s['collector_url']));
        $host = $url === '' ? '' : (string) wp_parse_url($url, PHP_URL_HOST);
        if ($url === '' || preg_match('/\.azurecontainerapps\.io$/i', $host) || stripos($url, 'https://') !== 0) {
            return self::DEFAULT_COLLECTOR;
        }
        return $url;
    }

    /** Attributes that tell optimizers (NitroPack, Cloudflare Rocket Loader, WP Rocket, LiteSpeed, Autoptimize, PageSpeed) to leave the tags alone. */
    private static function hands_off(): array
    {
        return ['data-cfasync' => 'false', 'nitro-exclude' => true, 'data-no-optimize' => '1', 'data-no-defer' => '1', 'data-no-minify' => '1', 'data-pagespeed-no-defer' => true];
    }

    /** Adds the tracker script tag. No cookies or storage are used by the tracker. */
    public static function render_tracker(): void
    {
        $s = self::settings();
        if ($s['site_key'] === '') {
            return;
        }
        if ($s['track_admins'] !== '1' && current_user_can('edit_posts')) {
            return; // Don't count site editors by default.
        }
        if (is_preview() || is_customize_preview()) {
            return;
        }

        $params = array_values(array_filter(array_map('trim', explode(',', (string) $s['goal_params']))));
        $sid = Mobilize_Pulse_Server_Fallback::render_id();
        // Proxy mode: the script and its events go through this site (first party); otherwise straight to the collector.
        $proxy = Mobilize_Pulse_Proxy::enabled($s);
        $collector = self::collector($s);
        wp_print_inline_script_tag(
            'window.pulse=window.pulse||function(){(window.pulse.q=window.pulse.q||[]).push(arguments)};' . ($params ? self::goal_param_script($params) : ''),
            self::hands_off()
        );
        $attrs = array_merge(self::hands_off(), [
            'defer'     => true,
            'src'       => esc_url($proxy ? Mobilize_Pulse_Proxy::script_url() : $collector . '/pulse.js'),
            'data-site' => $s['site_key'],
            'data-api'  => esc_url($proxy ? Mobilize_Pulse_Proxy::event_url() : $collector . '/api/event'),
        ]);
        if ($sid !== '') {
            $attrs['data-sid'] = $sid;
        }
        wp_print_script_tag($attrs);
    }

    /**
     * Thank-you redirects: when the page opens with one of these query parameters (e.g. ?sent=contact after a
     * theme form), record a "Form Submit" goal. Read in the head, before a theme script can tidy the URL.
     * Values that mean failure are ignored.
     */
    private static function goal_param_script(array $params): string
    {
        return '(function(){try{var q=new URLSearchParams(location.search),p=' . wp_json_encode($params) . ',i,v;' .
            'for(i=0;i<p.length;i++){v=q.get(p[i]);if(v!==null&&!/^(0|false|no|error|errors|fail|failed|invalid|spam)$/i.test(v)){' .
            'pulse("Form Submit",{form:/^(1|true|yes|ok|)$/i.test(v)?p[i]:v.slice(0,60)});break;}}}catch(e){}})();';
    }

    /**
     * AI crawlers and assistants (ChatGPT-User, GPTBot, ClaudeBot, PerplexityBot…) don't run JavaScript,
     * so the tracker never sees them. When one requests a page, tell the collector server-to-server:
     * page URL and user agent only (the collector classifies the bot and discards the user agent).
     * Non-blocking, so it adds no noticeable time to the response.
     *
     * Note: full-page caches that answer before PHP runs (e.g. WP Engine's edge cache) hide these
     * requests from WordPress; ask the host to exclude AI user agents from the page cache.
     */
    public static function report_ai_fetch(): void
    {
        static $sent = false;
        $s = self::settings();
        if ($sent || $s['ai_tracking'] !== '1' || $s['server_key'] === '' || $s['site_key'] === '') {
            return;
        }
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 400) : '';
        if ($ua === '' || !preg_match('/' . self::AI_TOKENS . '/i', $ua)) {
            return;
        }
        $sent = true;
        $scheme = is_ssl() ? 'https' : 'http';
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : wp_parse_url(home_url(), PHP_URL_HOST);
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        wp_remote_post(self::collector($s) . '/api/ai-fetch', [
            'blocking' => false,
            'timeout'  => 1,
            'headers'  => ['Content-Type' => 'application/json', 'X-Pulse-Server-Key' => $s['server_key']],
            'body'     => wp_json_encode(['k' => $s['site_key'], 'u' => $scheme . '://' . $host . $uri, 'ua' => $ua]),
        ]);
    }

    /** Sends a change marker to Pulse (non-blocking). Needs the server key. */
    public static function send_change(string $kind, string $title, string $url = ''): void
    {
        $s = self::settings();
        if ($s['server_key'] === '' || $s['site_key'] === '') {
            return;
        }
        wp_remote_post(self::collector($s) . '/api/change', [
            'blocking' => false,
            'timeout'  => 1,
            'headers'  => ['Content-Type' => 'application/json', 'X-Pulse-Server-Key' => $s['server_key']],
            'body'     => wp_json_encode(['k' => $s['site_key'], 'kind' => $kind, 'title' => mb_substr(self::plain_text($title), 0, 120), 'u' => $url]),
        ]);
    }

    /** Titles come HTML-escaped from WordPress (&#8217;, &amp;): send readable text. */
    public static function plain_text(string $text): string
    {
        return trim(html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function on_upgrade($upgrader, $extra): void
    {
        $type = isset($extra['type']) ? $extra['type'] : '';
        if ($type === 'plugin' && !empty($extra['plugins'])) {
            $names = array_map([__CLASS__, 'plugin_name'], (array) $extra['plugins']);
            self::send_change('plugin_update', 'Updated ' . (count($names) === 1 ? 'plugin: ' : count($names) . ' plugins: ') . implode(', ', array_slice($names, 0, 4)));
        } elseif ($type === 'theme' && !empty($extra['themes'])) {
            self::send_change('theme_update', 'Updated theme: ' . implode(', ', (array) $extra['themes']));
        } elseif ($type === 'core') {
            self::send_change('core_update', 'Updated WordPress to ' . get_bloginfo('version'));
        }
    }

    public static function on_publish($new, $old, $post): void
    {
        if ($new !== 'publish' || $old === 'publish' || !($post instanceof WP_Post) || wp_is_post_revision($post)) {
            return;
        }
        $type = get_post_type_object($post->post_type);
        if (!$type || !$type->public) {
            return;
        }
        self::send_change('publish', 'Published ' . strtolower($type->labels->singular_name) . ': ' . get_the_title($post), (string) get_permalink($post));
    }

    /** A plugin's display name from its basename (e.g. "akismet/akismet.php"), via get_plugins(): no plugin paths built here. */
    private static function plugin_name(string $file): string
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        return !empty($plugins[$file]['Name']) ? (string) $plugins[$file]['Name'] : dirname($file);
    }

    /** Lower-case user-agent tokens of known AI crawlers and assistants (kept in sync with Shared/Ai/AiBots.cs). */
    const AI_TOKENS = 'chatgpt-user|oai-searchbot|gptbot|claude-user|claude-searchbot|claudebot|anthropic-ai|perplexity-user|perplexitybot|mistralai-user|duckassistbot|youbot|google-cloudvertexbot|gemini-deep-research|meta-externalfetcher|meta-externalagent|amazonbot|applebot-extended|bytespider|ccbot|cohere-ai|diffbot|xai-bot|deepseekbot';

    /** Automatic conversion goals for common form plugins and WooCommerce. */
    public static function render_goals(): void
    {
        $s = self::settings();
        if ($s['site_key'] === '' || $s['auto_goals'] !== '1') {
            return;
        }
        $js = '(function(){if(!window.pulse)return;'
            // Contact Form 7
            . "document.addEventListener('wpcf7mailsent',function(e){pulse('Form Submit',{form:'cf7-'+(e.detail&&e.detail.contactFormId||'')});});"
            // WPForms (AJAX submit)
            . "document.addEventListener('wpformsAjaxSubmitSuccess',function(e){pulse('Form Submit',{form:'wpforms-'+(e.detail&&e.detail.formId||'')});});"
            // Gravity Forms
            . "if(window.jQuery){jQuery(document).on('gform_confirmation_loaded',function(event,formId){pulse('Form Submit',{form:'gf-'+formId});});}"
            . self::more_forms_script()
            . self::purchase_script()
            . '})();';
        wp_print_inline_script_tag($js, self::hands_off());
    }

    /**
     * Form builders added in 1.1 (each fires a jQuery event after a successful AJAX submit; ids only, never field values):
     * Elementor Pro (submit_success), Ninja Forms (nfFormSubmitResponse), Fluent Forms (fluentform_submission_success),
     * Formidable (frmFormComplete) and Forminator (forminator:form:submit:success). A form that both fires an event and
     * shows a thank-you page counts once: each submit marks its form element for a few seconds. Public for tests.
     */
    public static function more_forms_script(): string
    {
        return 'if(window.jQuery){var $=window.jQuery,d=$(document),once=function(el,name){var f=el&&el.jquery?el[0]:el;if(f&&f.nodeType===1){if(f.__mpSent)return;f.__mpSent=1;setTimeout(function(){f.__mpSent=0;},3000);}pulse("Form Submit",{form:name});},'
            . 'idOf=function(el,attrs){var f=el&&el.jquery?el:$(el);for(var i=0;i<attrs.length;i++){var v=f.attr(attrs[i])||f.find("[name=\""+attrs[i]+"\"]").val();if(v)return String(v).slice(0,40);}return "";};'
            // Elementor Pro: the form element is the event target; form_id is a hidden field.
            . 'd.on("submit_success",function(e){if(!e.target||!$(e.target).hasClass("elementor-form"))return;once(e.target,"elementor-"+idOf(e.target,["form_id","name"]));});'
            // Ninja Forms: the response carries the form id.
            . 'd.on("nfFormSubmitResponse",function(e,r){var id=r&&(r.id||(r.response&&r.response.data&&r.response.data.form_id))||"";once(null,"ninja-"+String(id).slice(0,40));});'
            // Fluent Forms: data.form is the jQuery form, with data-form_id.
            . '$(document.body).on("fluentform_submission_success",function(e,data){var f=data&&data.form;once(f,"fluent-"+(f?(f.attr("data-form_id")||f.data("form_id")||""):""));});'
            // Formidable: (event, form, response); the form id is a hidden field.
            . 'd.on("frmFormComplete",function(e,form){once(form,"formidable-"+idOf(form,["form_id"]));});'
            // Forminator: the form element is the event target, data-form-id on it.
            . 'd.on("forminator:form:submit:success",function(e){once(e.target,"forminator-"+(e.target&&$(e.target).attr("data-form-id")||""));});'
            . '}';
    }

    /**
     * WooCommerce "order received" page: one Purchase goal per order, with its value and currency (no customer data).
     * The order is marked when first reported, so reloading the thank-you page never counts it twice.
     */
    private static function purchase_script(): string
    {
        if (!function_exists('is_order_received_page') || !is_order_received_page() || !function_exists('wc_get_order')) {
            return '';
        }
        $order_id = absint(get_query_var('order-received'));
        $order = $order_id ? wc_get_order($order_id) : false;
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if (!$order || !hash_equals((string) $order->get_order_key(), $key) || $order->get_meta('_mobilize_pulse_tracked')) {
            return '';
        }
        $order->update_meta_data('_mobilize_pulse_tracked', time());
        $order->save();
        // revenue: { amount, currency } (tracker API, RevenueRules.cs): the order total and its ISO 4217 code only. No order id,
        // items, coupon or customer details. Totals of zero (free orders) send the goal without revenue.
        $total = round((float) $order->get_total(), 2);
        $currency = preg_replace('/[^A-Z]/', '', strtoupper((string) $order->get_currency()));
        $props = [];
        if ($total > 0 && strlen($currency) === 3) {
            $props['revenue'] = ['amount' => $total, 'currency' => $currency];
        }
        return 'pulse("Purchase",' . ($props ? wp_json_encode($props) : '{}') . ');';
    }

    /** Hook suffixes of the plugin's admin pages, filled by admin_menu(). */
    public static $pages = ['overview' => '', 'settings' => '', 'legacy' => ''];

    /** Pulse › Settings. */
    public static function settings_url(): string
    {
        return admin_url('admin.php?page=mobilize-pulse');
    }

    /** Pulse › Overview. */
    public static function overview_url(): string
    {
        return admin_url('admin.php?page=' . Mobilize_Pulse_Overview::SLUG);
    }

    /**
     * Left-nav menu "Pulse" (0.5): Overview (Pulse numbers, for whoever may see them) and Settings (administrators).
     * The old Settings › Mobilize Pulse address stays registered but hidden: bookmarks redirect to Pulse › Settings and
     * the Connect flow keeps returning there (Mobilize_Pulse_Connect::return_url).
     */
    public static function admin_menu(): void
    {
        $view = Mobilize_Pulse_Stats::capability(self::settings());
        $parent = Mobilize_Pulse_Overview::SLUG;
        // An administrator can always reach Settings; with "administrators and editors" the menu also opens for editors.
        $menu_cap = current_user_can('manage_options') ? 'manage_options' : $view;
        self::$pages['overview'] = (string) add_menu_page(__('Mobilize Pulse', 'mobilize-pulse'), __('Pulse', 'mobilize-pulse'), $menu_cap, $parent,
            [Mobilize_Pulse_Overview::class, 'render'], self::menu_icon()); // no position: WordPress puts it after the core items (WordPress.org review, Dec 7)
        add_submenu_page($parent, __('Mobilize Pulse overview', 'mobilize-pulse'), __('Overview', 'mobilize-pulse'), $view, $parent, [Mobilize_Pulse_Overview::class, 'render']);
        self::$pages['settings'] = (string) add_submenu_page($parent, __('Mobilize Pulse settings', 'mobilize-pulse'), __('Settings', 'mobilize-pulse'), 'manage_options', 'mobilize-pulse', [__CLASS__, 'settings_page']);

        self::$pages['legacy'] = (string) add_options_page(__('Mobilize Pulse', 'mobilize-pulse'), __('Mobilize Pulse', 'mobilize-pulse'), 'manage_options', 'mobilize-pulse', [__CLASS__, 'settings_page']);
        remove_submenu_page('options-general.php', 'mobilize-pulse');
        if (self::$pages['legacy'] !== '') {
            add_action('load-' . self::$pages['legacy'], [__CLASS__, 'legacy_redirect']);
        }
    }

    /** Settings › Mobilize Pulse (before 0.5) → Pulse › Settings. Connect's return is handled earlier, on admin_init. */
    public static function legacy_redirect(): void
    {
        wp_safe_redirect(self::settings_url());
        exit;
    }

    /** The Pulse mark as a menu icon (single colour, so WordPress tints it to the admin colour scheme). */
    public static function menu_icon(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 -15 120 120"><g fill="black">'
            . '<circle cx="45.6" cy="30" r="30"/><circle cx="87" cy="29" r="15"/><circle cx="90" cy="60" r="30"/>'
            . '<circle cx="30" cy="60" r="30"/><rect x="30" y="50" width="60" height="40"/></g></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SVG data URI, the format add_menu_page() expects
    }

    public static function register_settings(): void
    {
        register_setting('mobilize_pulse', self::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [__CLASS__, 'sanitize'],
        ]);
    }

    /** Set while "Connect to Mobilize Pulse" saves keys it has already validated. */
    public static $saving_connection = false;

    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        if (self::$saving_connection) {
            return wp_parse_args($input, self::settings());
        }
        $old = self::settings();
        $collector = esc_url_raw(untrailingslashit(trim((string) ($input['collector_url'] ?? ''))), ['https']);
        if ($collector !== '' && stripos($collector, 'https://') !== 0) {
            $collector = ''; // https only; empty means the default collector
            add_settings_error(self::OPTION, 'collector', __('The collector address must start with https://. Using the default instead.', 'mobilize-pulse'));
        }
        // The server key field is masked: submitting it empty keeps the saved key.
        $server_key = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($input['server_key'] ?? ''));
        if ($server_key === '' && empty($input['clear_server_key'])) {
            $server_key = $old['server_key'];
        }
        $site_key = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($input['site_key'] ?? ''));
        $same_site = $site_key === $old['site_key'];
        return [
            'site_key'        => $site_key,
            'collector_url'   => $collector,
            'track_admins'    => empty($input['track_admins']) ? '0' : '1',
            'auto_goals'      => empty($input['auto_goals']) ? '0' : '1',
            'server_key'      => $server_key,
            'ai_tracking'     => empty($input['ai_tracking']) ? '0' : '1',
            'goal_params'     => implode(', ', array_filter(array_map(function ($p) { return preg_replace('/[^A-Za-z0-9_\-]/', '', $p); }, explode(',', (string) ($input['goal_params'] ?? ''))))),
            'server_fallback' => empty($input['server_fallback']) ? '0' : '1',
            'proxy_mode'      => empty($input['proxy_mode']) ? '0' : '1',
            'widgets'         => empty($input['widgets']) ? '0' : '1',
            'widget_access'   => ($input['widget_access'] ?? '') === 'editors' ? 'editors' : 'admins',
            'post_stats'      => empty($input['post_stats']) ? '0' : '1',
            // A hand-edited site key means this is no longer the connected property.
            'property_name'   => $same_site ? $old['property_name'] : '',
            'account_name'    => $same_site ? $old['account_name'] : '',
            'dashboard_url'   => $same_site ? $old['dashboard_url'] : '',
            'connected_at'    => $same_site ? $old['connected_at'] : '',
        ];
    }

    /** Settings → "Test connection": checks the site key and server key with the collector. Records nothing. */
    public static function ajax_test_connection(): void
    {
        if (!current_user_can('manage_options') || !check_ajax_referer('mobilize_pulse_test', 'nonce', false)) {
            wp_send_json_error(['message' => __('Not allowed.', 'mobilize-pulse')], 403);
        }
        $s = self::settings();
        if ($s['site_key'] === '') {
            wp_send_json_error(['message' => __('Add a site key first (or press Connect to Mobilize Pulse).', 'mobilize-pulse')]);
        }
        $res = wp_remote_post(self::collector($s) . '/api/server-check?k=' . rawurlencode($s['site_key']), [
            'timeout' => 8,
            'headers' => ['X-Pulse-Server-Key' => $s['server_key']],
        ]);
        if (is_wp_error($res)) {
            /* translators: 1: collector address, 2: error message */
            wp_send_json_error(['message' => sprintf(__('Couldn\'t reach %1$s: %2$s', 'mobilize-pulse'), self::collector($s), $res->get_error_message())]);
        }
        $code = wp_remote_retrieve_response_code($res);
        $body = json_decode((string) wp_remote_retrieve_body($res), true);
        $problem = is_array($body) && isset($body['problem']) ? $body['problem'] : '';
        if ($code === 200) {
            if (Mobilize_Pulse_Proxy::enabled($s)) {
                delete_transient(Mobilize_Pulse_Proxy::CACHE); // proxy mode: refetch the tracker on the next page view
            }
            wp_send_json_success(['message' => __('Connected. Pulse is receiving from this site.', 'mobilize-pulse')]);
        }
        if ($code === 404 || $problem === 'site_key') {
            wp_send_json_error(['message' => __('The collector doesn\'t recognise this site key. Reconnect, or check the key in the Pulse dashboard.', 'mobilize-pulse')]);
        }
        if ($code === 401 || $problem === 'server_key') {
            $msg = $s['server_key'] === ''
                ? __('The site key works. No server key is set, so AI crawler tracking, change markers and fallback counting are off.', 'mobilize-pulse')
                : __('The site key works, but the server key doesn\'t match this property.', 'mobilize-pulse');
            $s['server_key'] === '' ? wp_send_json_success(['message' => $msg]) : wp_send_json_error(['message' => $msg]);
        }
        /* translators: %d: HTTP status code */
        wp_send_json_error(['message' => sprintf(__('Unexpected answer from the collector (HTTP %d).', 'mobilize-pulse'), (int) $code)]);
    }

    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::settings_url()) . '">' . esc_html__('Settings', 'mobilize-pulse') . '</a>');
        return $links;
    }

    /** URL of a file in assets/. */
    public static function asset(string $path): string
    {
        return plugins_url('assets/' . ltrim($path, '/'), MOBILIZE_PULSE_FILE);
    }

    /**
     * Pulse styles and script on the settings page and, when the widgets show, on the WordPress dashboard. Everything is
     * served from the plugin itself: no web fonts, CDNs or other third parties in wp-admin.
     */
    public static function admin_scripts(string $hook): void
    {
        $s = self::settings();
        $settings = $hook !== '' && $hook === self::$pages['settings'];
        $overview = $hook !== '' && $hook === self::$pages['overview'] && current_user_can(Mobilize_Pulse_Stats::capability($s));
        $dashboard = $hook === 'index.php' && Mobilize_Pulse_Stats::can_view($s);
        if (!$settings && !$overview && !$dashboard) {
            return;
        }
        wp_enqueue_style('mobilize-pulse-admin', self::asset('admin.css'), [], MOBILIZE_PULSE_VERSION);
        wp_enqueue_script('mobilize-pulse-admin', self::asset('admin.js'), [], MOBILIZE_PULSE_VERSION, true);
        wp_localize_script('mobilize-pulse-admin', 'mobilizePulse', [
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'statsNonce'  => $dashboard || $overview ? wp_create_nonce('mobilize_pulse_stats') : '',
            'locale'      => str_replace('_', '-', get_user_locale()),
            'icon'        => self::asset('images/pulse-icon.svg'),
            'i18n'        => [
                'visitors'      => __('Visitors', 'mobilize-pulse'),
                'visits'        => __('Visits', 'mobilize-pulse'),
                'pageviews'     => __('Pageviews', 'mobilize-pulse'),
                'leads'         => __('Leads', 'mobilize-pulse'),
                'bounceRate'    => __('Bounce rate', 'mobilize-pulse'),
                'avgVisit'      => __('Avg. visit', 'mobilize-pulse'),
                /* translators: %s: number of days */
                'vsPrevious'    => __('vs the previous %s days', 'mobilize-pulse'),
                /* translators: %s: number of days */
                'lastDays'      => __('Last %s days', 'mobilize-pulse'),
                /* translators: %s: number of days */
                'daysBefore'    => __('%s days before', 'mobilize-pulse'),
                'noPrevious'    => __('No earlier data', 'mobilize-pulse'),
                'liveOne'       => __('1 person on the site now', 'mobilize-pulse'),
                /* translators: %s: number of people */
                'liveMany'      => __('%s people on the site now', 'mobilize-pulse'),
                /* translators: %s: how long ago, e.g. "4 min" */
                'updated'       => __('Updated %s ago', 'mobilize-pulse'),
                'justNow'       => __('Updated just now', 'mobilize-pulse'),
                'noData'        => __('No visits yet in the last 30 days. Numbers appear here as soon as Pulse records the first visit.', 'mobilize-pulse'),
                'noRows'        => __('Nothing to show yet.', 'mobilize-pulse'),
                'direct'        => __('Direct', 'mobilize-pulse'),
                'reconnect'     => __('Open Pulse settings', 'mobilize-pulse'),
                'failed'        => __('Couldn\'t load the numbers. Try again in a minute.', 'mobilize-pulse'),
                /* translators: %1$s: metric, e.g. "visitors" */
                'chartLabel'    => __('Daily %1$s, compared with the period before', 'mobilize-pulse'),
                'previousShort' => __('Before', 'mobilize-pulse'),
            ],
        ]);
    }

    public static function settings_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::settings();
        $connected = $s['site_key'] !== '' && $s['property_name'] !== '';
        $name = self::OPTION;
        $dashboard = $s['dashboard_url'] !== '' ? $s['dashboard_url'] : Mobilize_Pulse_Connect::dashboard() . '/';
        ?>
        <div class="wrap mp-wrap mp-skin">
            <h1 class="screen-reader-text"><?php esc_html_e('Mobilize Pulse', 'mobilize-pulse'); ?></h1>
            <header class="mp-masthead">
                <div class="mp-masthead-brand">
                    <img class="mp-logo" src="<?php echo esc_url(self::asset('images/pulse-logo-reverse.svg')); ?>" alt="<?php esc_attr_e('Mobilize Pulse', 'mobilize-pulse'); ?>" width="182" height="30" />
                    <span class="mp-version">v<?php echo esc_html(MOBILIZE_PULSE_VERSION); ?></span>
                </div>
                <nav class="mp-masthead-links" aria-label="<?php esc_attr_e('Mobilize Pulse links', 'mobilize-pulse'); ?>">
                    <?php if ($s['site_key'] !== '') : ?>
                        <a href="<?php echo esc_url(self::overview_url()); ?>"><?php esc_html_e('Overview', 'mobilize-pulse'); ?></a>
                    <?php endif; ?>
                    <a href="https://mobilizepulse.com/docs/install" target="_blank" rel="noopener"><?php esc_html_e('Help center', 'mobilize-pulse'); ?></a>
                    <?php if ($s['site_key'] !== '') : ?>
                        <a class="mp-btn mp-btn--light" href="<?php echo esc_url($dashboard); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open dashboard', 'mobilize-pulse'); ?><span aria-hidden="true"> ↗</span></a>
                    <?php endif; ?>
                </nav>
            </header>
            <hr class="wp-header-end" />
            <?php settings_errors(self::OPTION); Mobilize_Pulse_Connect::notices(); ?>

            <section class="mp-card mp-connection<?php echo $connected ? ' is-connected' : ''; ?>" aria-labelledby="mp-connection-title">
                <?php if ($connected) : ?>
                    <div class="mp-connection-main">
                        <div>
                            <span class="mp-status mp-status--ok"><span class="mp-live-dot" aria-hidden="true"></span><?php esc_html_e('Connected and collecting', 'mobilize-pulse'); ?></span>
                            <h2 id="mp-connection-title" class="mp-connection-title"><?php echo esc_html($s['property_name']); ?></h2>
                            <p class="mp-muted"><?php
                            if ($s['account_name'] !== '') {
                                /* translators: %s: account name */
                                echo esc_html(sprintf(__('Reports to the %s account on Mobilize Pulse.', 'mobilize-pulse'), $s['account_name']));
                            } else {
                                esc_html_e('Reports to Mobilize Pulse.', 'mobilize-pulse');
                            }
                            ?></p>
                        </div>
                        <div class="mp-actions">
                            <?php if ($s['dashboard_url'] !== '') : ?>
                                <a class="mp-btn mp-btn--primary" href="<?php echo esc_url($s['dashboard_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open the dashboard', 'mobilize-pulse'); ?></a>
                            <?php endif; ?>
                            <?php Mobilize_Pulse_Connect::button(__('Change property', 'mobilize-pulse'), 'mp-btn mp-btn--ghost'); ?>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="mp-connection-main mp-connection-main--empty">
                        <div>
                            <span class="mp-eyebrow"><?php esc_html_e('Get started', 'mobilize-pulse'); ?></span>
                            <h2 id="mp-connection-title" class="mp-connection-title"><?php esc_html_e('Analytics without the cookie banner', 'mobilize-pulse'); ?></h2>
                            <p class="mp-muted"><?php esc_html_e('Sign in to Mobilize Pulse and choose the property for this site. The keys are filled in for you, and tracking starts right away.', 'mobilize-pulse'); ?></p>
                            <ul class="mp-trust">
                                <li><?php esc_html_e('No cookies or device storage', 'mobilize-pulse'); ?></li>
                                <li><?php esc_html_e('No personal data kept', 'mobilize-pulse'); ?></li>
                                <li><?php esc_html_e('Nothing shared with ad platforms', 'mobilize-pulse'); ?></li>
                            </ul>
                        </div>
                        <div class="mp-actions">
                            <?php Mobilize_Pulse_Connect::button(__('Connect to Mobilize Pulse', 'mobilize-pulse'), 'mp-btn mp-btn--primary mp-btn--lg'); ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php self::status_row($s); ?>
            </section>

            <form method="post" action="options.php" class="mp-form">
                <?php settings_fields('mobilize_pulse'); ?>
                <div class="mp-grid">
                    <section class="mp-card" aria-labelledby="mp-h-widgets">
                        <h2 id="mp-h-widgets" class="mp-card-title"><?php esc_html_e('Dashboard widgets', 'mobilize-pulse'); ?></h2>
                        <p class="mp-card-intro"><?php esc_html_e('Visitors, pageviews and leads for the last 30 days, a traffic chart and your top pages and sources, on the WordPress dashboard.', 'mobilize-pulse'); ?></p>
                        <?php self::toggle('widgets', __('Show Mobilize Pulse on the dashboard', 'mobilize-pulse'), __('Numbers are read with the server key and refreshed every 10 minutes. Only totals are shown, never individual visitors.', 'mobilize-pulse'), $s); ?>
                        <?php self::toggle('post_stats', __('Show page numbers next to your content', 'mobilize-pulse'), __('A Views (30 days) column in the Posts and Pages lists, a Mobilize Pulse panel in the editor, and the pages losing visits on Pulse › Overview. Refreshed every hour.', 'mobilize-pulse'), $s); ?>
                        <fieldset class="mp-field">
                            <legend><?php esc_html_e('Who sees them', 'mobilize-pulse'); ?></legend>
                            <div class="mp-choice">
                                <label><input type="radio" name="<?php echo esc_attr($name); ?>[widget_access]" value="admins" <?php checked($s['widget_access'], 'admins'); ?> /> <span><?php esc_html_e('Administrators', 'mobilize-pulse'); ?></span></label>
                                <label><input type="radio" name="<?php echo esc_attr($name); ?>[widget_access]" value="editors" <?php checked($s['widget_access'], 'editors'); ?> /> <span><?php esc_html_e('Administrators and editors', 'mobilize-pulse'); ?></span></label>
                            </div>
                        </fieldset>
                    </section>

                    <section class="mp-card" aria-labelledby="mp-h-goals">
                        <h2 id="mp-h-goals" class="mp-card-title"><?php esc_html_e('Goals', 'mobilize-pulse'); ?></h2>
                        <p class="mp-card-intro"><?php esc_html_e('Count form submissions and sales as conversions, with no extra code.', 'mobilize-pulse'); ?></p>
                        <?php self::toggle('auto_goals', __('Track forms and purchases automatically', 'mobilize-pulse'), __('Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Ninja Forms, Fluent Forms, Formidable and Forminator submissions, and WooCommerce purchases with their order value.', 'mobilize-pulse'), $s); ?>
                        <div class="mp-field">
                            <label for="mp-goal-params"><?php esc_html_e('Thank-you parameters', 'mobilize-pulse'); ?></label>
                            <input id="mp-goal-params" class="mp-input" name="<?php echo esc_attr($name); ?>[goal_params]" value="<?php echo esc_attr($s['goal_params']); ?>" placeholder="sent" />
                            <p class="mp-help"><?php echo wp_kses(__('For theme or custom forms: when a page opens with one of these query parameters (for example <code>?sent=contact</code> after a form), Pulse records a Form Submit goal. Separate several with commas; leave empty to turn off.', 'mobilize-pulse'), ['code' => []]); ?></p>
                        </div>
                    </section>

                    <section class="mp-card" aria-labelledby="mp-h-tracking">
                        <h2 id="mp-h-tracking" class="mp-card-title"><?php esc_html_e('Tracking', 'mobilize-pulse'); ?></h2>
                        <?php self::toggle('ai_tracking', __('Report AI crawler and assistant visits', 'mobilize-pulse'), __('ChatGPT, Claude, Perplexity and other AI readers don\'t run JavaScript; the plugin tells Pulse about them from the server. Needs the server key.', 'mobilize-pulse'), $s); ?>
                        <?php self::toggle('track_admins', __('Also count logged-in editors and admins', 'mobilize-pulse'), __('Off by default, so your own team doesn\'t inflate the numbers.', 'mobilize-pulse'), $s); ?>
                        <?php self::toggle('server_fallback', __('Count visitors whose browser blocks the tracker', 'mobilize-pulse'), __('When WordPress builds a page, the plugin also tells Pulse about the visit from the server. If the visitor\'s browser reports the same page, Pulse counts it once; if not (usually an ad blocker), it\'s counted and marked "counted from the server". Pages served from a page cache (WP Engine, WP Rocket, NitroPack, LiteSpeed, Cloudflare APO and similar) are skipped, so on fully cached sites this adds little. Known bots are never sent. Needs the server key.', 'mobilize-pulse'), $s, __('Beta', 'mobilize-pulse')); ?>
                    </section>

                    <section class="mp-card" aria-labelledby="mp-h-proxy">
                        <h2 id="mp-h-proxy" class="mp-card-title"><?php esc_html_e('Proxy mode', 'mobilize-pulse'); ?></h2>
                        <?php
                        self::toggle('proxy_mode', __('Serve the tracker from this site', 'mobilize-pulse'),
                            /* translators: 1: script address on this site, 2: event address on this site */
                            sprintf(__('First-party tracking that ad blockers don\'t stop: the script loads from %1$s and events go to %2$s, and WordPress forwards them to Mobilize Pulse with the visitor\'s address signed by the server key (used for the daily visitor code and location, then discarded; nothing is stored here). Each tracker event becomes a small request to this server (page views, engaged time, and a short "still here" signal every 30 seconds while someone is active), so on very busy sites prefer the Cloudflare Worker setup on the Pulse Install page.', 'mobilize-pulse'),
                                wp_parse_url(Mobilize_Pulse_Proxy::script_url(), PHP_URL_PATH) ?: '/wp-json/',
                                wp_parse_url(Mobilize_Pulse_Proxy::event_url(), PHP_URL_PATH) ?: '/wp-json/'),
                            $s);
                        ?>
                        <?php if ($s['proxy_mode'] === '1' && $s['server_key'] === '') : ?>
                            <p class="mp-callout mp-callout--warn"><?php esc_html_e('Proxy mode is off until a server key is set (Connect to Mobilize Pulse fills it in).', 'mobilize-pulse'); ?></p>
                        <?php endif; ?>
                    </section>
                </div>

                <details class="mp-card mp-advanced" <?php echo $connected ? '' : 'open'; ?>>
                    <summary><span class="mp-card-title"><?php esc_html_e('Advanced / manual setup', 'mobilize-pulse'); ?></span><span class="mp-muted"><?php esc_html_e('Site key, collector and server key', 'mobilize-pulse'); ?></span></summary>
                    <div class="mp-advanced-body">
                        <div class="mp-field">
                            <label for="mp-site-key"><?php esc_html_e('Site key', 'mobilize-pulse'); ?></label>
                            <input id="mp-site-key" class="mp-input mp-input--mono" name="<?php echo esc_attr($name); ?>[site_key]" value="<?php echo esc_attr($s['site_key']); ?>" placeholder="pk_..." />
                            <p class="mp-help"><?php esc_html_e('Shown on the Install page in the Pulse dashboard.', 'mobilize-pulse'); ?></p>
                        </div>
                        <div class="mp-field">
                            <label for="mp-collector"><?php esc_html_e('Collector URL', 'mobilize-pulse'); ?></label>
                            <input id="mp-collector" class="mp-input mp-input--mono" type="url" name="<?php echo esc_attr($name); ?>[collector_url]" value="<?php echo esc_attr($s['collector_url']); ?>" placeholder="<?php echo esc_attr(self::DEFAULT_COLLECTOR); ?>" pattern="https://.*" />
                            <p class="mp-help"><?php
                            /* translators: %s: default collector address */
                            echo esc_html(sprintf(__('Leave empty to use %s. https:// only.', 'mobilize-pulse'), self::DEFAULT_COLLECTOR));
                            if (self::collector($s) !== untrailingslashit((string) $s['collector_url']) && $s['collector_url'] !== '') {
                                /* translators: %s: default collector address */
                                echo ' <strong>' . esc_html(sprintf(__('The saved address is out of date; Pulse is using %s instead.', 'mobilize-pulse'), self::DEFAULT_COLLECTOR)) . '</strong>';
                            }
                            ?></p>
                        </div>
                        <div class="mp-field">
                            <label for="mp-server-key"><?php esc_html_e('Server key', 'mobilize-pulse'); ?></label>
                            <div class="mp-input-row">
                                <input id="mp-server-key" class="mp-input mp-input--mono" type="password" name="<?php echo esc_attr($name); ?>[server_key]" value="" placeholder="<?php echo esc_attr($s['server_key'] !== '' ? __('Saved (leave empty to keep it)', 'mobilize-pulse') : 'sk_...'); ?>" autocomplete="off" />
                                <button type="button" class="mp-btn mp-btn--ghost" id="mp-server-key-toggle" aria-controls="mp-server-key" data-show="<?php esc_attr_e('Show', 'mobilize-pulse'); ?>" data-hide="<?php esc_attr_e('Hide', 'mobilize-pulse'); ?>"><?php esc_html_e('Show', 'mobilize-pulse'); ?></button>
                            </div>
                            <?php if ($s['server_key'] !== '') : ?>
                                <label class="mp-check"><input type="checkbox" name="<?php echo esc_attr($name); ?>[clear_server_key]" value="1" /> <?php esc_html_e('Remove the saved key', 'mobilize-pulse'); ?></label>
                            <?php endif; ?>
                            <p class="mp-help"><?php esc_html_e('Private. Enables the dashboard widgets, AI crawler tracking, change markers, fallback counting and proxy mode. Shown on the Install page in the Pulse dashboard.', 'mobilize-pulse'); ?></p>
                        </div>
                        <?php if ($connected) : ?>
                            <p class="mp-danger-zone"><?php Mobilize_Pulse_Connect::disconnect_button(); ?></p>
                        <?php endif; ?>
                    </div>
                </details>

                <div class="mp-savebar">
                    <p class="mp-muted"><?php esc_html_e('Privacy-first analytics from Mobilize Cloud.', 'mobilize-pulse'); ?></p>
                    <?php submit_button(__('Save changes', 'mobilize-pulse'), 'mp-btn mp-btn--primary', 'submit', false); ?>
                </div>
            </form>
        </div>
        <?php
    }

    /** A switch-style checkbox for one setting. The description is plain text (escaped here). */
    private static function toggle(string $key, string $label, string $help, array $s, string $badge = ''): void
    {
        $id = 'mp-' . str_replace('_', '-', $key);
        ?>
        <div class="mp-toggle-row">
            <input type="checkbox" class="mp-switch" role="switch" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr(self::OPTION); ?>[<?php echo esc_attr($key); ?>]" value="1" <?php checked($s[$key], '1'); ?> aria-describedby="<?php echo esc_attr($id); ?>-help" />
            <div class="mp-toggle-text">
                <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?><?php if ($badge !== '') : ?> <span class="mp-pill"><?php echo esc_html($badge); ?></span><?php endif; ?></label>
                <p class="mp-help" id="<?php echo esc_attr($id); ?>-help"><?php echo esc_html($help); ?></p>
            </div>
        </div>
        <?php
    }

    /** What's set up, plus Test connection. */
    private static function status_row(array $s): void
    {
        $items = [
            [$s['site_key'] !== '', __('Site key', 'mobilize-pulse')],
            [$s['server_key'] !== '', __('Server key', 'mobilize-pulse')],
            [$s['ai_tracking'] === '1' && $s['server_key'] !== '', __('AI crawlers', 'mobilize-pulse')],
            [$s['server_fallback'] === '1' && $s['server_key'] !== '', __('Fallback counting', 'mobilize-pulse')],
            [Mobilize_Pulse_Proxy::enabled($s), __('Proxy mode', 'mobilize-pulse')],
            [Mobilize_Pulse_Stats::can_view($s) && $s['server_key'] !== '', __('Dashboard widgets', 'mobilize-pulse')],
        ];
        echo '<div class="mp-status-bar"><ul class="mp-chips">';
        foreach ($items as $item) {
            printf('<li class="mp-chip %1$s"><span class="mp-chip-icon" aria-hidden="true"></span>%2$s<span class="screen-reader-text"> %3$s</span></li>',
                esc_attr($item[0] ? 'is-on' : 'is-off'), esc_html($item[1]), esc_html($item[0] ? __('(on)', 'mobilize-pulse') : __('(off)', 'mobilize-pulse')));
        }
        echo '</ul>';
        printf('<div class="mp-test"><span class="mp-collector">%1$s <code>%2$s</code></span><button type="button" class="mp-btn mp-btn--ghost mp-btn--sm" id="mp-test" data-nonce="%3$s" data-checking="%4$s" data-failed="%5$s">%6$s</button><span id="mp-test-result" class="mp-test-result" role="status"></span></div>',
            esc_html__('Collector', 'mobilize-pulse'), esc_html((string) wp_parse_url(self::collector($s), PHP_URL_HOST)),
            esc_attr(wp_create_nonce('mobilize_pulse_test')), esc_attr__('Checking…', 'mobilize-pulse'), esc_attr__('The check failed. Try again.', 'mobilize-pulse'),
            esc_html__('Test connection', 'mobilize-pulse'));
        echo '</div>';
    }
}

Mobilize_Pulse::init();
