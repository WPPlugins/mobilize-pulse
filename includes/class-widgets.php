<?php
/**
 * WordPress dashboard widgets: "Traffic" (headline numbers, a 30-day chart, people on the site now) and
 * "Top pages and sources". Both render a skeleton and fill in from one admin-ajax call (assets/admin.js), which reads
 * the cached numbers from Mobilize_Pulse_Stats. People can hide either widget from Screen Options as usual.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Widgets
{
    const TRAFFIC = 'mobilize_pulse_traffic';
    const TOP = 'mobilize_pulse_top';

    public static function init(): void
    {
        add_action('wp_dashboard_setup', [__CLASS__, 'register']);
    }

    public static function register(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!Mobilize_Pulse_Stats::can_view($s)) {
            return;
        }
        wp_add_dashboard_widget(self::TRAFFIC, self::title(__('Traffic', 'mobilize-pulse')), [__CLASS__, 'render_traffic'], null, null, 'normal', 'high');
        if ($s['site_key'] !== '') {
            wp_add_dashboard_widget(self::TOP, self::title(__('Top pages and sources', 'mobilize-pulse')), [__CLASS__, 'render_top'], null, null, 'side', 'high');
        }
    }

    /** Plain-text title (also shown in Screen Options); admin.css adds the Pulse mark in front of it on the dashboard. */
    private static function title(string $text): string
    {
        /* translators: %s: widget name, e.g. "Traffic" */
        return sprintf(__('Mobilize Pulse · %s', 'mobilize-pulse'), $text);
    }

    public static function render_traffic(): void
    {
        $s = Mobilize_Pulse::settings();
        if ($s['site_key'] === '') {
            self::connect_prompt();
            return;
        }
        ?>
        <div class="mp-widget mp-skin" data-mp-widget="traffic" aria-busy="true">
            <div class="mp-widget-head">
                <div>
                    <div class="mp-eyebrow" data-mp-range><?php esc_html_e('Last 30 days', 'mobilize-pulse'); ?></div>
                    <div class="mp-widget-property" data-mp-property><?php echo esc_html($s['property_name'] !== '' ? $s['property_name'] : wp_parse_url(home_url(), PHP_URL_HOST)); ?></div>
                </div>
                <span class="mp-live" data-mp-live hidden><span class="mp-live-dot" aria-hidden="true"></span><span data-mp-live-text></span></span>
            </div>
            <div class="mp-kpis" data-mp-kpis>
                <?php for ($i = 0; $i < 4; $i++) : ?>
                    <div class="mp-kpi mp-kpi--skeleton"><span class="mp-skel mp-skel--label"></span><span class="mp-skel mp-skel--value"></span><span class="mp-skel mp-skel--chip"></span></div>
                <?php endfor; ?>
            </div>
            <div class="mp-chart-card">
                <div class="mp-chart-head">
                    <div class="mp-tabs" role="tablist" aria-label="<?php esc_attr_e('Chart metric', 'mobilize-pulse'); ?>">
                        <button type="button" role="tab" class="mp-tab" aria-selected="true" data-mp-metric="visitors"><?php esc_html_e('Visitors', 'mobilize-pulse'); ?></button>
                        <button type="button" role="tab" class="mp-tab" aria-selected="false" data-mp-metric="pageviews"><?php esc_html_e('Pageviews', 'mobilize-pulse'); ?></button>
                    </div>
                    <div class="mp-legend" aria-hidden="true">
                        <span><i class="mp-legend-line"></i><?php esc_html_e('Last 30 days', 'mobilize-pulse'); ?></span>
                        <span><i class="mp-legend-line mp-legend-line--prev"></i><?php esc_html_e('30 days before', 'mobilize-pulse'); ?></span>
                    </div>
                </div>
                <div class="mp-chart" data-mp-chart><div class="mp-skel mp-skel--chart"></div></div>
            </div>
            <div class="mp-message" data-mp-message hidden></div>
            <?php self::footer(); ?>
        </div>
        <?php
    }

    public static function render_top(): void
    {
        ?>
        <div class="mp-widget mp-skin" data-mp-widget="top" aria-busy="true">
            <div class="mp-segmented" role="tablist" aria-label="<?php esc_attr_e('List', 'mobilize-pulse'); ?>">
                <button type="button" role="tab" aria-selected="true" data-mp-list="pages"><?php esc_html_e('Top pages', 'mobilize-pulse'); ?></button>
                <button type="button" role="tab" aria-selected="false" data-mp-list="sources"><?php esc_html_e('Top sources', 'mobilize-pulse'); ?></button>
            </div>
            <ol class="mp-list" data-mp-rows>
                <?php for ($i = 0; $i < 5; $i++) : ?>
                    <li class="mp-row mp-row--skeleton"><span class="mp-skel mp-skel--row"></span></li>
                <?php endfor; ?>
            </ol>
            <div class="mp-message" data-mp-message hidden></div>
            <?php self::footer(); ?>
        </div>
        <?php
    }

    private static function footer(): void
    {
        $s = Mobilize_Pulse::settings();
        $dash = $s['dashboard_url'] !== '' ? $s['dashboard_url'] : Mobilize_Pulse_Connect::dashboard() . '/';
        ?>
        <div class="mp-widget-foot">
            <span class="mp-foot-note">
                <span class="mp-badge-cookieless"><?php esc_html_e('Cookieless', 'mobilize-pulse'); ?></span>
                <span data-mp-updated></span>
                <button type="button" class="mp-refresh" data-mp-refresh aria-label="<?php esc_attr_e('Refresh numbers', 'mobilize-pulse'); ?>" title="<?php esc_attr_e('Refresh numbers', 'mobilize-pulse'); ?>">
                    <svg viewBox="0 0 20 20" width="14" height="14" aria-hidden="true"><path d="M16 10a6 6 0 1 1-1.76-4.24M16 4v3.5h-3.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
            </span>
            <span class="mp-foot-links">
                <a class="mp-link-quiet" href="<?php echo esc_url(Mobilize_Pulse::overview_url()); ?>"><?php esc_html_e('More stats', 'mobilize-pulse'); ?></a>
                <a class="mp-link-arrow" data-mp-dashboard href="<?php echo esc_url($dash); ?>" target="_blank" rel="noopener"><?php esc_html_e('Full report', 'mobilize-pulse'); ?><span aria-hidden="true"> →</span></a>
            </span>
        </div>
        <?php
    }

    private static function connect_prompt(): void
    {
        ?>
        <div class="mp-widget mp-skin mp-empty">
            <img src="<?php echo esc_url(Mobilize_Pulse::asset('images/pulse-icon.svg')); ?>" alt="" width="44" height="44" />
            <h3><?php esc_html_e('See your traffic right here', 'mobilize-pulse'); ?></h3>
            <p><?php esc_html_e('Connect this site to Mobilize Pulse for visitors, pageviews and leads over the last 30 days, without cookies or a consent banner.', 'mobilize-pulse'); ?></p>
            <?php if (current_user_can('manage_options')) : ?>
                <?php Mobilize_Pulse_Connect::button(__('Connect to Mobilize Pulse', 'mobilize-pulse'), 'mp-btn mp-btn--primary'); ?>
            <?php endif; ?>
        </div>
        <?php
    }
}
