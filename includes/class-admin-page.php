<?php

/**
 * Admin page controller for Rankiva – SEO Insights for Google Search Console.
 *
 * Responsible for:
 * - Registering the admin menu
 * - Handling page routing (connect, sync required, main dashboard)
 * - Fetching data from DB layer
 * - Passing data to view templates
 * - Handling AJAX actions (mark updated, snooze, unsnooze)
 *
 * @package SearchConsoleSEOOpportunities
 */

if (!defined('ABSPATH')) exit;


/**
 * Class SCSO_Admin_Page
 *
 * Orchestrates the admin UI for SEO Opportunities.
 * Acts as a controller between:
 * - Auth layer
 * - Database layer
 * - View templates
 */
class SCSO_Admin_Page {

    /**
     * Google authentication handler.
     *
     * @var SCSO_Auth
     */
    private $auth;
        
    /**
     * Database handler for SEO opportunities.
     *
     * @var SCSO_DB
     */
    private $db;

    /**
     * Constructor.
     *
     * @param SCSO_Auth $auth Auth handler instance.
     * @param SCSO_DB   $db   Database handler instance.
     */
    public function __construct( $auth, $db ) {
        $this->auth = $auth;
        $this->db   = $db;

        add_action('admin_menu', [$this, 'register_menu']);

        add_action('wp_ajax_scso_mark_updated', [$this, 'ajax_mark_updated']);
        add_action('wp_ajax_scso_snooze', [$this, 'ajax_snooze']);
        add_action('wp_ajax_scso_unsnooze', [$this, 'ajax_unsnooze']);
        add_action('wp_ajax_scso_rerun_audit', [$this, 'ajax_rerun_audit']);
        add_action('wp_ajax_scso_dismiss_review', [$this, 'ajax_dismiss_review']);
        add_action('wp_ajax_scso_toggle_digest', [$this, 'ajax_toggle_digest']);
        add_action('admin_notices', [$this, 'maybe_review_notice']);
        add_action('admin_head', [$this, 'suppress_third_party_notices']);
    }

    /**
     * Registers the admin menu page.
     *
     * @return void
     */
    public function register_menu() {
        add_menu_page(
            esc_html__('Rankiva', 'rankiva-seo-insights-for-gsc'),
            esc_html__('Rankiva', 'rankiva-seo-insights-for-gsc'),
            'manage_options',
            'scso-opportunities',
            [$this, 'render'],
            'dashicons-chart-line',
            30
        );
    }

    /**
     * Weekly digest setting, shown on the single Rankiva page
     * (under the audit when not connected, under the dashboard when connected).
     *
     * @since 1.3.0
     */
    private function maybe_save_digest() {
        if (isset($_POST['scso_save_digest'])) {
            check_admin_referer('scso_digest_settings');
            if (!current_user_can('manage_options')) {
                return;
            }
            update_option('scso_digest_enabled', !empty($_POST['scso_digest_enabled']) ? 1 : 0, false);
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Settings saved.', 'rankiva-seo-insights-for-gsc') . '</p></div>';
        }
    }


    /**
     * AJAX: toggle the weekly digest (switch on the audit card).
     *
     * @since 1.3.0
     */
    public function ajax_toggle_digest() {
        check_ajax_referer('scso_sync_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        $enabled = !empty($_POST['enabled']) && '1' === sanitize_text_field(wp_unslash($_POST['enabled']));
        update_option('scso_digest_enabled', $enabled ? 1 : 0, false);
        wp_send_json_success(['enabled' => $enabled]);
    }

    /**
     * AJAX: re-run the instant audit.
     *
     * @since 1.3.0
     */
    public function ajax_rerun_audit() {
        check_ajax_referer('scso_sync_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        if (get_transient('scso_audit_lock')) {
            wp_send_json_error('Audit already running');
        }
        set_transient('scso_audit_lock', 1, 5 * MINUTE_IN_SECONDS);
        try {
            $audit = (new SCSO_Site_Audit())->get(true);
        } finally {
            delete_transient('scso_audit_lock');
        }
        wp_send_json_success(['score' => $audit['score'], 'total' => $audit['total']]);
    }

    /**
     * Ask for a review once the user has had a week of synced data.
     * Shown only on Rankiva pages; dismissible forever.
     *
     * @since 1.3.0
     */
    public function maybe_review_notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        if (strpos($page, 'scso-') !== 0 || !current_user_can('manage_options')) {
            return;
        }
        if (get_option('scso_review_dismissed')) {
            return;
        }
        $first_sync = (int) get_option('scso_first_sync_time', 0);
        if (!$first_sync || time() - $first_sync < WEEK_IN_SECONDS || !$this->db->has_data()) {
            return;
        }
        ?>
        <div class="notice notice-info is-dismissible" id="scso-review-notice">
            <p>
                <?php esc_html_e('Rankiva has been tracking your Search Console opportunities for a week. If it helped you find posts worth updating, a quick review helps other site owners find it too.', 'rankiva-seo-insights-for-gsc'); ?>
                <a href="https://wordpress.org/support/plugin/rankiva-seo-insights-for-gsc/reviews/#new-post" target="_blank" rel="noopener noreferrer">
                    <?php esc_html_e('Leave a review', 'rankiva-seo-insights-for-gsc'); ?>
                </a>
            </p>
        </div>
        <?php
    }

    /**
     * AJAX: dismiss the review notice permanently.
     *
     * @since 1.3.0
     */
    public function ajax_dismiss_review() {
        check_ajax_referer('scso_sync_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        update_option('scso_review_dismissed', 1, false);
        wp_send_json_success();
    }

    /**
     * Renders the admin page.
     *
     * Routing logic:
     * - If not connected → Connect screen
     * - If sync required → Sync required screen
     * - Otherwise → Main dashboard
     *
     * @return void
     */

    /**
     * Keep Rankiva screens clean: no third-party banners (Elementor etc.)
     * inside our panels. Our own review notice is re-added.
     */
    public function suppress_third_party_notices() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        if (strpos($page, 'scso-') !== 0) {
            return;
        }
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        add_action('admin_notices', [$this, 'maybe_review_notice']);
    }

    private function current_tab($connected) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameter.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        if (!in_array($tab, ['opportunities', 'audit'], true)) {
            $tab = $connected ? 'opportunities' : 'audit';
        }
        return $tab;
    }

    private function render_tabs($active) {
        $base = admin_url('admin.php?page=scso-opportunities');
        ?>
        <h1 class="screen-reader-text"><?php esc_html_e('Rankiva', 'rankiva-seo-insights-for-gsc'); ?></h1>
        <hr class="wp-header-end" style="display:none">
        <div class="wrap scso-tabs-wrap">
            <nav class="scso-tabs" aria-label="<?php esc_attr_e('Rankiva sections', 'rankiva-seo-insights-for-gsc'); ?>">
                <a class="scso-tab <?php echo 'opportunities' === $active ? 'is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('tab', 'opportunities', $base)); ?>"><?php esc_html_e('SEO Opportunities', 'rankiva-seo-insights-for-gsc'); ?></a>
                <a class="scso-tab <?php echo 'audit' === $active ? 'is-active' : ''; ?>" href="<?php echo esc_url(add_query_arg('tab', 'audit', $base)); ?>"><?php esc_html_e('Site Audit', 'rankiva-seo-insights-for-gsc'); ?></a>
            </nav>
            <label class="scso-digest-bar" title="<?php esc_attr_e('Weekly email with audit issues and, when connected, top Search Console opportunities', 'rankiva-seo-insights-for-gsc'); ?>">
                <span class="scso-digest-bar-text">✉️ <?php esc_html_e('Weekly digest', 'rankiva-seo-insights-for-gsc'); ?> <span class="scso-digest-badge"><?php echo SCSO_Scheduler::digest_enabled() ? esc_html__('On', 'rankiva-seo-insights-for-gsc') : esc_html__('Off', 'rankiva-seo-insights-for-gsc'); ?></span></span>
                <span class="scso-switch">
                    <input type="checkbox" id="scso-digest-toggle" <?php checked(SCSO_Scheduler::digest_enabled()); ?>>
                    <span class="scso-switch-track"><span class="scso-switch-thumb"></span></span>
                </span>
            </label>
        </div>
        <?php
    }

    private function render_audit_tab($connected) {
        $scso_audit     = (new SCSO_Site_Audit())->get();
        $scso_connected = $connected;
        echo '<div class="wrap scso-audit-wrap">';
        require SCSO_DIR . 'views/audit-panel.php';
        echo '</div>';
    }

    public function render() {
        $this->maybe_save_digest();

        $connected = $this->auth->is_connected();
        $tab       = $this->current_tab($connected);

        if (!$connected) {
            delete_transient('scso_sync_error');
            $this->render_tabs($tab);
            if ('opportunities' === $tab) {
                $this->render_connect_prompt();
            } else {
                $this->render_audit_tab(false);
            }
            return;
        }

        if ($this->is_sync_required()) {
            $this->render_tabs($tab);
            if ('audit' === $tab) {
                $this->render_audit_tab(true);
            } else {
                $this->render_need_sync_screen();
            }
            return;
        }

        if ('audit' === $tab) {
            $this->render_tabs($tab);
            $this->render_audit_tab(true);
            return;
        }

        $this->render_tabs($tab);

        // Clear error when successfully viewing main page
        delete_transient('scso_sync_error');

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a read-only filter form
        $page         = isset($_GET['p']) ? absint($_GET['p']) : 1;
        $page         = max(1, $page);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameter
        $limit        = isset($_GET['per_page']) ? intval($_GET['per_page']) : 20; // Add per_page support
        $limit        = in_array($limit, [10, 20, 50, 100]) ? $limit : 20; // Validate
        $offset       = ($page - 1) * $limit;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a read-only filter form
        $search       = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a read-only filter form
        $money_only   = ! empty($_GET['money_only']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a read-only filter form
        $ctr_gap_only = !empty($_GET['ctr_gap_only']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a read-only filter form
        $show_snoozed = !empty($_GET['show_snoozed']);

        $rows = $this->db->get_opportunities([
            'limit'        => $limit,
            'offset'       => $offset,
            'money_only'   => $money_only,
            'search'       => $search,
            'show_snoozed' => $show_snoozed,
            'ctr_gap_only' => $ctr_gap_only,
        ]);

        $total_rows  = $this->db->count_opportunities([
            'money_only'   => $money_only,
            'search'       => $search,
            'show_snoozed' => $show_snoozed,
            'ctr_gap_only' => $ctr_gap_only,
        ]);

        $total_pages = max(1, ceil($total_rows / $limit));

        $stats    = $this->db->stats();
        $property = get_option('scso_gsc_property');
        ?>

        <div class="wrap">

            <?php
            /**
             * Admin page header.
             *
             * Displays the page title, description,
             * and disconnect button.
             */
            require_once SCSO_DIR . 'views/header.php';
            ?>

            <?php
            /**
             * Connection status banner.
             *
             * Shows:
             * - Connected property
             * - Pending verification notice
             * - Localhost warning (if applicable)
             *
             * Expected variables:
             * @var string|null $property
             *
             */
            require_once SCSO_DIR . 'views/connection-status.php';
            ?>

            <?php
            /**
             * Stats cards section.
             *
             * Displays:
             * - High opportunity count
             * - Posts with traffic
             * - Last sync time
             *
             * Expected variables:
             * @var array $scso_stats
             */
            $scso_stats = $stats;
            require_once SCSO_DIR . 'views/stats-cards.php';
            ?>

            <?php
            /**
             * Filters form for opportunities list.
             *
             * Expected variables:
             * @var array $scso_filters {
             *   @type string $search
             *   @type bool   $money_only
             *   @type bool   $ctr_gap_only
             *   @type bool   $show_snoozed
             * }
             *
             */
            $scso_filters = [
                'search'       => $search,
                'money_only'   => $money_only,
                'ctr_gap_only' => $ctr_gap_only,
                'show_snoozed' => $show_snoozed,
            ];

            require_once SCSO_DIR . 'views/filters-form.php';
            ?>

            <?php
            /**
             * Opportunities list view.
             *
             * Renders each opportunity card.
             *
             * Expected variables:
             * @var array            $rows
             * @var bool             $ctr_gap_only
             * @var bool             $show_snoozed
             * @var SCSO_Admin_Page  $scso_admin
             *
             */
            $scso_admin = $this;
            require_once SCSO_DIR . 'views/opportunities-list.php';
            ?>
            

            <?php
            /**
             * Pagination controls for opportunities list.
             *
             * Expected variables:
             * @var int    $scso_page
             * @var int    $scso_total_pages
             * @var string $scso_search
             * @var bool   $scso_money_only
             * @var bool   $scso_ctr_gap_only
             * @var bool   $scso_show_snoozed
             * @var bool   $scso_limit
             */
            $scso_page         = $page;
            $scso_total_pages  = $total_pages;
            $scso_search       = $search;
            $scso_money_only   = $money_only;
            $scso_ctr_gap_only = $ctr_gap_only;
            $scso_show_snoozed = $show_snoozed;
            $scso_limit        = $limit;

            require_once SCSO_DIR . 'views/pagination.php';

                ?>

        </div>
        <?php
    }

    /**
     * Google Search Console connection screen.
     *
     * Expected variables:
     * @var SCSO_Auth $auth
     *
     * @package SearchConsoleSEOOpportunities
     */
    private function render_connect_prompt() {
        echo '<div class="wrap"><h1 class="screen-reader-text">' . esc_html__('Rankiva', 'rankiva-seo-insights-for-gsc') . '</h1><hr class="wp-header-end"></div>';
        // Opportunities tab before connection: connect prompt.
        $auth = $this->auth;
        require SCSO_DIR . 'views/connect-screen.php';
    }

    /**
     * Renders the sync required screen.
     *
     * Displays sync errors (if any) and allows
     * the user to run a one-time sync or disconnect.
     *
     * @return void
     */
    private function render_need_sync_screen() {
        // Check for sync error from transient
        $sync_error = get_transient('scso_sync_error');
        // First connect (no data yet): start sync automatically,
        // no extra click. Account-change confirmation stays manual.
        $scso_auto_sync = !$sync_error && 0 === $this->db->count_opportunities(['show_snoozed' => true]);
        require_once SCSO_DIR . 'views/sync-required-screen.php';
    ?>
    
    <?php
    }

    /**
     * AJAX: Mark a post as updated.
     *
     * @return void Sends JSON response.
     */
    public function ajax_mark_updated() {
        check_ajax_referer('scso_sync_nonce', 'nonce');

        if (!isset($_POST['post_id'])) {
            wp_send_json_error('Missing post_id');
        }

        if (!current_user_can('edit_post', absint($_POST['post_id']))) {
            wp_send_json_error('Unauthorized');
        }

        $this->db->mark_updated(absint($_POST['post_id']));
        wp_send_json_success();
    }

    /**
     * AJAX: Snooze a post for 30 days.
     *
     * @return void Sends JSON response.
     */
    public function ajax_snooze() {
        check_ajax_referer('scso_sync_nonce', 'nonce');

        if (!isset($_POST['post_id'])) {
            wp_send_json_error('Missing post_id');
        }

        if (!current_user_can('edit_post', absint($_POST['post_id']))) {
            wp_send_json_error('Unauthorized');
        }

        $this->db->snooze(absint($_POST['post_id']), 30);
        wp_send_json_success();
    }

    /**
     * AJAX: Remove snooze from a post.
     *
     * @return void Sends JSON response.
     */
    public function ajax_unsnooze() {
        check_ajax_referer('scso_sync_nonce', 'nonce');

        if (!isset($_POST['post_id'])) {
            wp_send_json_error('Missing post_id');
        }

        if (!current_user_can('edit_post', absint($_POST['post_id']))) {
            wp_send_json_error('Unauthorized');
        }

        $this->db->unsnooze(absint($_POST['post_id']));
        wp_send_json_success();
    }

    /**
     * Determines whether a sync is required.
     *
     * Checks:
     * - Sync state
     * - Property presence
     * - Account binding hash
     *
     * @return bool True if sync is required.
     */
    private function is_sync_required() {

        $state      = get_option('scso_sync_state', []);
        $binding    = get_option('scso_gsc_binding');
        $account_id = get_option('scso_gsc_account_id');
        $property   = get_option('scso_gsc_property');

        if (empty($state['done'])) {
            return true;
        }

        if (! $property) {
            return true;
        }

        if (!$binding) {
            return true;
        }

        if (!$account_id) {
            $account_id = 'property-' . md5($property);
        }

        $current_binding = md5($account_id . '|' . $property);

        if (! hash_equals($binding, $current_binding)) {
            return true;
        }

        return false;
    }

    /**
     * Determines if a post qualifies as a "Money Post".
     *
     * @param object $row Opportunity row object.
     * @return bool
     */
    public function is_money_post( $row ) {
        return (
            $row->impressions >= 100 &&
            $row->avg_position >= 5 &&
            $row->avg_position <= 20
        );
    }

    /**
     * Detects if the site is running on localhost.
     *
     * @return bool
     */
    private function is_localhost() {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
        $host = isset($_SERVER['HTTP_HOST']) 
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) 
            : '';
        
        // More comprehensive localhost detection
        return in_array($host, [
            'localhost',
            '127.0.0.1',
            'local.test',
            '::1',
        ], true) || preg_match('/\.local$/', $host);
    }
}