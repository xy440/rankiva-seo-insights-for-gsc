<?php
/**
 * Background schedule: daily auto-sync + weekly email digest.
 *
 * Before 1.3.0 the plugin only synced when the user remembered to click
 * "Sync Now", so data went stale and users churned. Now:
 * - Connected sites sync automatically once a day (WP-Cron).
 * - Every site gets a weekly digest email with its top SEO fixes
 *   (audit issues always; GSC opportunities when connected).
 *   The digest can be turned off on the Rankiva page.
 *
 * @package Rankiva
 * @since 1.3.0
 */

if (!defined('ABSPATH')) exit;

class SCSO_Scheduler {

    const AUTO_SYNC_HOOK = 'scso_auto_sync';
    const DIGEST_HOOK    = 'scso_weekly_digest';

    private $auth;
    private $db;

    public function __construct($auth, $db) {
        $this->auth = $auth;
        $this->db   = $db;

        add_action('init', [$this, 'ensure_scheduled']);
        add_action(self::AUTO_SYNC_HOOK, [$this, 'run_auto_sync']);
        add_action(self::DIGEST_HOOK, [$this, 'send_digest']);
    }

    /**
     * Keep both events scheduled exactly once. Cheap: wp_next_scheduled
     * reads the already-loaded cron option.
     */
    public function ensure_scheduled() {
        if (!is_admin() && !wp_doing_cron()) {
            return; // No frontend cost.
        }
        if ($this->auth->is_connected() && !wp_next_scheduled(self::AUTO_SYNC_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::AUTO_SYNC_HOOK);
        }
        if (!wp_next_scheduled(self::DIGEST_HOOK)) {
            // First digest in a week, then weekly. Users see value in
            // the dashboard first; the email is the reminder to return.
            wp_schedule_event(time() + WEEK_IN_SECONDS, 'weekly', self::DIGEST_HOOK);
        }
    }

    public static function clear_all() {
        wp_clear_scheduled_hook(self::AUTO_SYNC_HOOK);
        wp_clear_scheduled_hook(self::DIGEST_HOOK);
        wp_clear_scheduled_hook('scso_run_sync_batch');
    }

    /**
     * Daily auto-sync. Reuses the normal sync pipeline (including its
     * rate-limit guard) but respects the manual-sync lock.
     */
    public function run_auto_sync() {
        if (!$this->auth->is_connected()) {
            return;
        }
        // run_sync() owns the cross-process lock.
        $sync = $GLOBALS['scso_sync'] ?? new SCSO_GSC_Sync($this->auth, $this->db);
        $sync->run_sync();
    }

    public static function digest_enabled() {
        return (bool) get_option('scso_digest_enabled', 1);
    }

    /**
     * Build and send the weekly digest to the site admin.
     *
     * @return bool Whether wp_mail accepted the message.
     */
    public function send_digest() {
        if (!self::digest_enabled()) {
            return false;
        }

        $audit = (new SCSO_Site_Audit())->get(); // 24h cache; digest must not force a heavy scan.
        if ($audit['total'] === 0) {
            return false; // Nothing to report on an empty site.
        }

        $site_name = get_bloginfo('name');
        $dashboard = admin_url('admin.php?page=scso-opportunities');
        $audit_url = admin_url('admin.php?page=scso-opportunities');

        $lines   = [];
        $lines[] = sprintf(
            /* translators: %s: site name */
            __('Your weekly SEO check for %s', 'rankiva-seo-insights-for-gsc'),
            $site_name
        );
        $lines[] = '';
        $lines[] = sprintf(
            /* translators: 1: score, 2: posts scanned */
            __('Site health score: %1$d/100 (based on %2$d published posts)', 'rankiva-seo-insights-for-gsc'),
            $audit['score'],
            $audit['total']
        );
        $lines[] = '';

        if ($audit['site_noindex']) {
            $lines[] = __('⚠️ URGENT: Settings > Reading is set to discourage search engines from indexing this site. Google is being told to stay away.', 'rankiva-seo-insights-for-gsc');
            $lines[] = '';
        }

        // Top audit issues by count.
        $labels = SCSO_Site_Audit::issue_labels();
        $issues = $audit['issues'];
        $severity = ['noindex' => 6, 'orphan' => 5, 'thin' => 4, 'stale' => 3, 'no_meta' => 2, 'no_outbound' => 2, 'title_length' => 1, 'no_image' => 1];
        uksort($issues, function ($a, $b) use ($issues, $severity) {
            $score_a = ($severity[$a] ?? 0) * min($issues[$a]['count'], 50);
            $score_b = ($severity[$b] ?? 0) * min($issues[$b]['count'], 50);
            return $score_b <=> $score_a;
        });
        $shown = 0;
        foreach ($issues as $key => $issue) {
            if ($issue['count'] === 0 || $shown >= 4) {
                continue;
            }
            $lines[] = sprintf(
                '%s %s: %d %s',
                $labels[$key]['icon'],
                $labels[$key]['label'],
                $issue['count'],
                _n('post', 'posts', $issue['count'], 'rankiva-seo-insights-for-gsc')
            );
            foreach (array_slice($issue['items'], 0, 3) as $item) {
                $lines[] = '   - ' . $item['title'] . ' (' . $item['detail'] . ')';
                $lines[] = '     ' . $item['edit'];
            }
            $lines[] = '';
            $shown++;
        }
        if ($shown === 0) {
            $lines[] = __('No content issues found this week. Nice work.', 'rankiva-seo-insights-for-gsc');
            $lines[] = '';
        }

        // GSC opportunities when connected.
        if ($this->auth->is_connected() && $this->db->has_data()) {
            $rows = $this->db->get_opportunities(['limit' => 5, 'offset' => 0]);
            if (!empty($rows)) {
                $lines[] = __('🎯 Top Google Search Console opportunities:', 'rankiva-seo-insights-for-gsc');
                foreach ($rows as $row) {
                    $lines[] = sprintf(
                        '   - %s — position %s, %d impressions, score %d/100',
                        get_the_title($row->post_id),
                        number_format((float) $row->avg_position, 1),
                        (int) $row->impressions,
                        (int) $row->opportunity_score
                    );
                    $lines[] = '     ' . get_edit_post_link($row->post_id, 'raw');
                }
                $lines[] = '';
            }
        } else {
            $lines[] = __('Connect Google Search Console in Rankiva to also see which posts Google already ranks — and which ones are closest to page 1.', 'rankiva-seo-insights-for-gsc');
            $lines[] = '';
        }

        $lines[] = sprintf(
            /* translators: %s: dashboard URL */
            __('Open your Rankiva dashboard: %s', 'rankiva-seo-insights-for-gsc'),
            $dashboard
        );
        $lines[] = sprintf(
            /* translators: %s: audit URL */
            __('Full site audit: %s', 'rankiva-seo-insights-for-gsc'),
            $audit_url
        );
        $lines[] = '';
        $lines[] = __('You receive this once a week from the Rankiva plugin. Turn it off any time on the Rankiva page.', 'rankiva-seo-insights-for-gsc');

        $subject = sprintf(
            /* translators: 1: site name, 2: score */
            __('[%1$s] Weekly SEO check — health score %2$d/100', 'rankiva-seo-insights-for-gsc'),
            $site_name,
            $audit['score']
        );

        return wp_mail(get_option('admin_email'), $subject, implode("\n", $lines));
    }
}
