<?php
/**
 * Pulse › Overview: the site's Mobilize Pulse numbers inside WordPress, for the last 7, 30 or 90 days. Headline
 * numbers against the period before, a daily chart, and top pages, sources, channels, countries, devices and goals.
 * The page renders a skeleton; assets/admin.js fills it from the same cached admin-ajax call as the dashboard widgets.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Mobilize_Pulse_Overview
{
    const SLUG = 'mobilize-pulse-overview';

    public static function render(): void
    {
        $s = Mobilize_Pulse::settings();
        if (!current_user_can(Mobilize_Pulse_Stats::capability($s))) {
            return;
        }
        $dashboard = $s['dashboard_url'] !== '' ? $s['dashboard_url'] : Mobilize_Pulse_Connect::dashboard() . '/';
        $property = $s['property_name'] !== '' ? $s['property_name'] : (string) wp_parse_url(home_url(), PHP_URL_HOST);
        ?>
        <div class="wrap mp-wrap mp-skin mp-overview">
            <h1 class="screen-reader-text"><?php esc_html_e('Mobilize Pulse overview', 'mobilize-pulse'); ?></h1>
            <header class="mp-masthead">
                <div class="mp-masthead-brand">
                    <img class="mp-logo" src="<?php echo esc_url(Mobilize_Pulse::asset('images/pulse-logo-reverse.svg')); ?>" alt="<?php esc_attr_e('Mobilize Pulse', 'mobilize-pulse'); ?>" width="182" height="30" />
                </div>
                <nav class="mp-masthead-links" aria-label="<?php esc_attr_e('Mobilize Pulse links', 'mobilize-pulse'); ?>">
                    <?php if (current_user_can('manage_options')) : ?>
                        <a href="<?php echo esc_url(Mobilize_Pulse::settings_url()); ?>"><?php esc_html_e('Settings', 'mobilize-pulse'); ?></a>
                    <?php endif; ?>
                    <?php if ($s['site_key'] !== '') : ?>
                        <a class="mp-btn mp-btn--light" data-mp-dashboard href="<?php echo esc_url($dashboard); ?>" target="_blank" rel="noopener"><?php esc_html_e('Full report', 'mobilize-pulse'); ?><span aria-hidden="true"> ↗</span></a>
                    <?php endif; ?>
                </nav>
            </header>
            <hr class="wp-header-end" />

            <?php if ($s['site_key'] === '') : ?>
                <section class="mp-card mp-empty mp-empty--page">
                    <img src="<?php echo esc_url(Mobilize_Pulse::asset('images/pulse-icon.svg')); ?>" alt="" width="56" height="56" />
                    <h2><?php esc_html_e('See your traffic right here', 'mobilize-pulse'); ?></h2>
                    <p><?php esc_html_e('Connect this site to Mobilize Pulse for visitors, pageviews, leads, top pages and sources, without cookies or a consent banner.', 'mobilize-pulse'); ?></p>
                    <?php if (current_user_can('manage_options')) : ?>
                        <?php Mobilize_Pulse_Connect::button(__('Connect to Mobilize Pulse', 'mobilize-pulse'), 'mp-btn mp-btn--primary mp-btn--lg'); ?>
                    <?php else : ?>
                        <p class="mp-muted"><?php esc_html_e('Ask an administrator to connect this site.', 'mobilize-pulse'); ?></p>
                    <?php endif; ?>
                </section>
            <?php else : ?>
            <div data-mp-overview data-mp-range-value="30d" aria-busy="true">
                <div class="mp-overview-head">
                    <div class="mp-overview-title">
                        <span class="mp-eyebrow" data-mp-range-label><?php esc_html_e('Last 30 days', 'mobilize-pulse'); ?></span>
                        <h2 class="mp-connection-title" data-mp-property><?php echo esc_html($property); ?></h2>
                    </div>
                    <div class="mp-overview-tools">
                        <span class="mp-live" data-mp-live hidden><span class="mp-live-dot" aria-hidden="true"></span><span data-mp-live-text></span></span>
                        <div class="mp-choice mp-range" role="radiogroup" aria-label="<?php esc_attr_e('Date range', 'mobilize-pulse'); ?>">
                            <?php foreach (['7d' => __('7 days', 'mobilize-pulse'), '30d' => __('30 days', 'mobilize-pulse'), '90d' => __('90 days', 'mobilize-pulse')] as $key => $label) : ?>
                                <label><input type="radio" name="mp-range" value="<?php echo esc_attr($key); ?>" <?php checked($key, '30d'); ?> data-mp-range /><span><?php echo esc_html($label); ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="mp-kpis mp-kpis--six" data-mp-kpis>
                    <?php for ($i = 0; $i < 6; $i++) : ?>
                        <div class="mp-kpi mp-kpi--skeleton"><span class="mp-skel mp-skel--label"></span><span class="mp-skel mp-skel--value"></span><span class="mp-skel mp-skel--chip"></span></div>
                    <?php endfor; ?>
                </div>

                <section class="mp-card mp-chart-card mp-chart-card--big" aria-labelledby="mp-h-trend">
                    <div class="mp-chart-head">
                        <h2 id="mp-h-trend" class="mp-card-title"><?php esc_html_e('Traffic', 'mobilize-pulse'); ?></h2>
                        <div class="mp-tabs" role="tablist" aria-label="<?php esc_attr_e('Chart metric', 'mobilize-pulse'); ?>">
                            <button type="button" role="tab" class="mp-tab" aria-selected="true" data-mp-metric="visitors"><?php esc_html_e('Visitors', 'mobilize-pulse'); ?></button>
                            <button type="button" role="tab" class="mp-tab" aria-selected="false" data-mp-metric="visits"><?php esc_html_e('Visits', 'mobilize-pulse'); ?></button>
                            <button type="button" role="tab" class="mp-tab" aria-selected="false" data-mp-metric="pageviews"><?php esc_html_e('Pageviews', 'mobilize-pulse'); ?></button>
                        </div>
                    </div>
                    <div class="mp-legend" aria-hidden="true">
                        <span><i class="mp-legend-line"></i><span data-mp-legend-cur><?php esc_html_e('Last 30 days', 'mobilize-pulse'); ?></span></span>
                        <span><i class="mp-legend-line mp-legend-line--prev"></i><span data-mp-legend-prev><?php esc_html_e('30 days before', 'mobilize-pulse'); ?></span></span>
                    </div>
                    <div class="mp-chart" data-mp-chart><div class="mp-skel mp-skel--chart"></div></div>
                </section>

                <div class="mp-message" data-mp-message hidden></div>

                <div class="mp-lists">
                    <?php
                    $lists = [
                        'topPages'   => [__('Top pages', 'mobilize-pulse'), __('Pageviews', 'mobilize-pulse')],
                        'topSources' => [__('Top sources', 'mobilize-pulse'), __('Visits', 'mobilize-pulse')],
                        'channels'   => [__('Channels', 'mobilize-pulse'), __('Visits', 'mobilize-pulse')],
                        'countries'  => [__('Countries', 'mobilize-pulse'), __('Visitors', 'mobilize-pulse')],
                        'devices'    => [__('Devices', 'mobilize-pulse'), __('Visits', 'mobilize-pulse')],
                        'goals'      => [__('Goals', 'mobilize-pulse'), __('Conversions', 'mobilize-pulse')],
                    ];
                    foreach ($lists as $key => $names) :
                        ?>
                        <section class="mp-card mp-list-card" aria-labelledby="mp-h-<?php echo esc_attr($key); ?>">
                            <div class="mp-list-head">
                                <h2 id="mp-h-<?php echo esc_attr($key); ?>" class="mp-card-title"><?php echo esc_html($names[0]); ?></h2>
                                <span class="mp-list-unit"><?php echo esc_html($names[1]); ?></span>
                            </div>
                            <ol class="mp-list" data-mp-list-key="<?php echo esc_attr($key); ?>">
                                <?php for ($i = 0; $i < 5; $i++) : ?>
                                    <li class="mp-row mp-row--skeleton"><span class="mp-skel mp-skel--row"></span></li>
                                <?php endfor; ?>
                            </ol>
                        </section>
                    <?php endforeach; ?>
                    <?php Mobilize_Pulse_Post_Stats::render_losing_card(); ?>
                </div>

                <div class="mp-savebar mp-overview-foot">
                    <span class="mp-foot-note">
                        <span class="mp-badge-cookieless"><?php esc_html_e('Cookieless', 'mobilize-pulse'); ?></span>
                        <span><?php esc_html_e('Totals only, never individual visitors.', 'mobilize-pulse'); ?></span>
                        <span data-mp-updated></span>
                        <button type="button" class="mp-refresh" data-mp-refresh aria-label="<?php esc_attr_e('Refresh numbers', 'mobilize-pulse'); ?>" title="<?php esc_attr_e('Refresh numbers', 'mobilize-pulse'); ?>">
                            <svg viewBox="0 0 20 20" width="14" height="14" aria-hidden="true"><path d="M16 10a6 6 0 1 1-1.76-4.24M16 4v3.5h-3.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                    </span>
                    <a class="mp-btn mp-btn--primary" data-mp-dashboard href="<?php echo esc_url($dashboard); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open the full report', 'mobilize-pulse'); ?></a>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
