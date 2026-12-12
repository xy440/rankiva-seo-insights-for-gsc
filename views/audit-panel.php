<?php
if (!defined('ABSPATH')) exit;
/**
 * Instant site audit panel. Works with no GSC connection.
 *
 * Expected variables:
 * @var array $scso_audit     Result from SCSO_Site_Audit::get().
 * @var bool  $scso_connected Whether GSC is connected.
 *
 * @package Rankiva
 * @since 1.3.0
 */

$scso_labels = SCSO_Site_Audit::issue_labels();
$scso_score  = (int) $scso_audit['score'];
$scso_status = $scso_score >= 80
    ? ['class' => 'scso-status-good', 'label' => __('Healthy', 'rankiva-seo-insights-for-gsc'), 'color' => '#818cf8']
    : ($scso_score >= 50
        ? ['class' => 'scso-status-ok', 'label' => __('Fair', 'rankiva-seo-insights-for-gsc'), 'color' => '#fbbf24']
        : ['class' => 'scso-status-bad', 'label' => __('Critical', 'rankiva-seo-insights-for-gsc'), 'color' => '#fb7185']);
// Gauge: r=52, circumference = 2*pi*52 ≈ 326.7
$scso_circumference = 326.7;
$scso_offset = round($scso_circumference * (1 - max(0, min(100, $scso_score)) / 100), 1);

$scso_impact = [
    'orphan'       => ['sev' => 'danger', 'label' => __('High Impact', 'rankiva-seo-insights-for-gsc')],
    'noindex'      => ['sev' => 'danger', 'label' => __('High Impact', 'rankiva-seo-insights-for-gsc')],
    'thin'         => ['sev' => 'warn', 'label' => __('Medium Impact', 'rankiva-seo-insights-for-gsc')],
    'no_meta'      => ['sev' => 'warn', 'label' => __('Medium Impact', 'rankiva-seo-insights-for-gsc')],
    'title_length' => ['sev' => 'warn', 'label' => __('Medium Impact', 'rankiva-seo-insights-for-gsc')],
    'no_outbound'  => ['sev' => 'warn', 'label' => __('Medium Impact', 'rankiva-seo-insights-for-gsc')],
    'stale'        => ['sev' => 'warn', 'label' => __('Low Impact', 'rankiva-seo-insights-for-gsc')],
    'no_image'     => ['sev' => 'warn', 'label' => __('Low Impact', 'rankiva-seo-insights-for-gsc')],
];
$scso_total_issues = 0;
$scso_passed = 0;
foreach ($scso_labels as $scso_key => $scso_label) {
    $scso_total_issues += (int) $scso_audit['issues'][$scso_key]['count'];
    if ((int) $scso_audit['issues'][$scso_key]['count'] === 0) {
        $scso_passed++;
    }
}
$scso_needs_action = count($scso_labels) - $scso_passed;
?>
<div class="scso-audit" id="scso-audit-panel">
    <div class="scso-scan-bar"></div>
    <div class="scso-audit-head">
        <div class="scso-gauge-wrap" aria-label="<?php esc_attr_e('Site audit score', 'rankiva-seo-insights-for-gsc'); ?>">
            <svg class="scso-gauge-svg" viewBox="0 0 120 120" aria-hidden="true">
                <circle class="scso-gauge-track" cx="60" cy="60" r="52" fill="none" stroke-width="10"></circle>
                <circle class="scso-gauge-progress" cx="60" cy="60" r="52" fill="none" stroke-width="10"
                        stroke="<?php echo esc_attr($scso_status['color']); ?>" stroke-linecap="round"
                        stroke-dasharray="<?php echo esc_attr($scso_circumference); ?>" style="stroke-dashoffset:<?php echo esc_attr($scso_offset); ?>"></circle>
            </svg>
            <div class="scso-gauge-center">
                <div class="scso-gauge-num-row">
                    <span class="scso-audit-score-num"><?php echo esc_html($scso_score); ?></span>
                    <span class="scso-audit-score-max">/100</span>
                </div>
                <span class="scso-gauge-status <?php echo esc_attr($scso_status['class']); ?>"><?php echo esc_html($scso_status['label']); ?></span>
            </div>
        </div>
        <div class="scso-audit-head-text">
            <span class="scso-eyebrow"><span class="scso-eyebrow-dot"></span><?php esc_html_e('Rankiva · Instant Audit', 'rankiva-seo-insights-for-gsc'); ?></span>
            <h2><?php esc_html_e('Instant Site Audit', 'rankiva-seo-insights-for-gsc'); ?></h2>
            <p class="scso-audit-desc">
                <?php
                printf(
                    /* translators: %d: number of posts scanned */
                    !empty($scso_connected)
                        /* translators: %d: number of posts scanned */
                        ? esc_html__('Scanned %d published posts. Fix the issues below — your SEO Opportunities tab shows which of these posts Google already sends impressions to.', 'rankiva-seo-insights-for-gsc')
                        /* translators: %d: number of posts scanned */
                        : esc_html__('Scanned %d published posts — no Google connection needed. Fix the issues below, then connect Search Console to see which fixes Google will reward first.', 'rankiva-seo-insights-for-gsc'),
                    (int) $scso_audit['total']
                );
                ?>
            </p>
            <div class="scso-head-footer">
                <div class="scso-stats-strip">
                    <span class="scso-stat-pill"><strong><?php echo esc_html(number_format_i18n((int) $scso_audit['total'])); ?></strong> <?php esc_html_e('posts scanned', 'rankiva-seo-insights-for-gsc'); ?></span>
                    <span class="scso-stat-pill"><strong><?php echo esc_html(number_format_i18n($scso_total_issues)); ?></strong> <?php esc_html_e('issues found', 'rankiva-seo-insights-for-gsc'); ?></span>
                    <span class="scso-stat-pill"><strong><?php echo esc_html(number_format_i18n($scso_passed)); ?></strong> <?php esc_html_e('checks passed', 'rankiva-seo-insights-for-gsc'); ?></span>
                </div>
                <span class="scso-audit-meta">
                    <?php
                    printf(
                        /* translators: %s: time ago */
                        esc_html__('Last run: %s ago', 'rankiva-seo-insights-for-gsc'),
                        esc_html(human_time_diff(min(time(), (int) $scso_audit['ran_at'])))
                    );
                    if (!empty($scso_audit['capped'])) {
                        echo ' · ' . sprintf(
                            /* translators: %d: post cap */
                            esc_html__('Showing the %d most recently updated posts', 'rankiva-seo-insights-for-gsc'),
                            (int) $scso_audit['cap']
                        );
                    }
                    ?>
                    <button type="button" class="scso-btn-ghost" id="scso-audit-rerun">⟳ <?php esc_html_e('Re-run audit', 'rankiva-seo-insights-for-gsc'); ?></button>
                </span>
            </div>
        </div>
    </div>

    <?php if (!empty($scso_audit['site_noindex'])) : ?>
        <div class="scso-audit-urgent">
            <strong><?php esc_html_e('Urgent:', 'rankiva-seo-insights-for-gsc'); ?></strong>
            <?php esc_html_e('Settings > Reading is set to discourage search engines from indexing this site. Google is being told to stay away.', 'rankiva-seo-insights-for-gsc'); ?>
            <a href="<?php echo esc_url(admin_url('options-reading.php')); ?>"><?php esc_html_e('Fix it now', 'rankiva-seo-insights-for-gsc'); ?></a>
        </div>
    <?php endif; ?>

    <?php if ((int) $scso_audit['total'] === 0) : ?>
        <p class="scso-audit-desc"><?php esc_html_e('No published posts found yet. Publish your first post and re-run the audit.', 'rankiva-seo-insights-for-gsc'); ?></p>
    <?php else : ?>
        <div class="scso-section-bar">
            <span class="scso-section-title"><?php esc_html_e('Diagnostic Checks', 'rankiva-seo-insights-for-gsc'); ?></span>
            <div class="scso-filter-group" role="group" aria-label="<?php esc_attr_e('Filter checks', 'rankiva-seo-insights-for-gsc'); ?>">
                <button type="button" class="scso-filter-btn is-active" data-scso-filter="all"><?php esc_html_e('All', 'rankiva-seo-insights-for-gsc'); ?> (<?php echo esc_html(count($scso_labels)); ?>)</button>
                <button type="button" class="scso-filter-btn" data-scso-filter="action"><?php esc_html_e('Needs Action', 'rankiva-seo-insights-for-gsc'); ?> (<?php echo esc_html($scso_needs_action); ?>)</button>
                <button type="button" class="scso-filter-btn" data-scso-filter="passed"><?php esc_html_e('Passed', 'rankiva-seo-insights-for-gsc'); ?> (<?php echo esc_html($scso_passed); ?>)</button>
            </div>
        </div>
        <div class="scso-audit-grid">
            <?php foreach ($scso_labels as $scso_key => $scso_label) :
                $scso_issue  = $scso_audit['issues'][$scso_key];
                $scso_count  = (int) $scso_issue['count'];
                $scso_sev    = $scso_count === 0 ? 'ok' : ($scso_impact[$scso_key]['sev'] ?? 'warn');
                $scso_badge  = $scso_count === 0 ? __('Passed', 'rankiva-seo-insights-for-gsc') : ($scso_impact[$scso_key]['label'] ?? '');
                $scso_state  = $scso_count === 0 ? 'passed' : 'action';
                ?>
                <div class="scso-audit-card scso-sev-<?php echo esc_attr($scso_sev); ?>" data-scso-state="<?php echo esc_attr($scso_state); ?>">
                    <div class="scso-card-top">
                        <div class="scso-card-identity">
                            <span class="scso-icon-box"><?php echo esc_html($scso_label['icon']); ?></span>
                            <div class="scso-card-metric">
                                <span class="scso-audit-count"><?php echo esc_html(number_format_i18n($scso_count)); ?></span>
                                <span class="scso-audit-label"><?php echo esc_html($scso_label['label']); ?></span>
                            </div>
                        </div>
                        <span class="scso-sev-badge"><?php echo esc_html($scso_badge); ?></span>
                    </div>
                    <p class="scso-audit-hint"><?php echo esc_html($scso_label['hint']); ?></p>
                    <?php if ($scso_count > 0) : ?>
                        <div class="scso-audit-items">
                            <?php foreach ($scso_issue['items'] as $scso_i => $scso_item) : ?>
                                <a class="scso-item-btn<?php echo $scso_i >= 2 ? ' scso-item-hidden' : ''; ?>" href="<?php echo esc_url($scso_item['edit']); ?>">
                                    <span class="scso-item-info">
                                        <span class="scso-item-title"><?php echo esc_html($scso_item['title']); ?></span>
                                        <span class="scso-audit-detail"><?php echo esc_html($scso_item['detail']); ?></span>
                                    </span>
                                    <span class="scso-item-arrow">↗</span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($scso_count > 2) : ?>
                            <button type="button" class="scso-more-btn" data-scso-more>
                                <?php
                                printf(
                                    /* translators: %d: remaining count */
                                    esc_html__('+ %d more', 'rankiva-seo-insights-for-gsc'),
                                    (int) $scso_count - 2
                                );
                                ?>
                            </button>
                        <?php endif; ?>
                    <?php else : ?>
                        <div class="scso-clear-box">✓ <?php esc_html_e('All clear', 'rankiva-seo-insights-for-gsc'); ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if (empty($scso_connected)) : ?>
        <div class="scso-audit-cta">
            <div class="scso-cta-left">
                <span class="scso-cta-icon">✦</span>
                <p class="scso-cta-copy"><strong><?php esc_html_e('Next step:', 'rankiva-seo-insights-for-gsc'); ?></strong>
                <?php esc_html_e('Connect Google Search Console and Rankiva will rank these fixes by real Google impressions — so you fix the posts closest to page 1 first.', 'rankiva-seo-insights-for-gsc'); ?></p>
            </div>
            <?php if (isset($this) && isset($this->auth)) : ?>
                <a class="scso-btn-primary" href="<?php echo esc_url($this->auth->get_connect_url()); ?>"><?php esc_html_e('Connect Search Console', 'rankiva-seo-insights-for-gsc'); ?> →</a>
            <?php endif; ?>
        </div>
        <p class="scso-audit-privacy">
            🔒 <?php esc_html_e('Read-only access. You can disconnect at any time.', 'rankiva-seo-insights-for-gsc'); ?>
            <?php esc_html_e('Connecting uses our OAuth proxy (auth.theme-x.org): it receives your site URL and OAuth tokens to complete Google sign-in and token refresh. Your Search Console performance data goes directly from Google to your site. Prefer no proxy? Use your own Google OAuth credentials under Rankiva > OAuth Settings.', 'rankiva-seo-insights-for-gsc'); ?>
        </p>
    <?php endif; ?>

</div>
