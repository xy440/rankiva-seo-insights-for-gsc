<?php
/**
 * Google Search Console Authentication Handler.
 *
 * @package Rankiva
 * @since 1.0.0
 * @since 1.2.0 Added proxy token refresh support
 * @since 1.2.0 Added site info tracking for analytics
 * @since 1.2.4 Added admin_email to site info
 */

if (!defined('ABSPATH')) exit;

class SCSO_GSC_Auth {

    private $proxy_url = 'https://auth.theme-x.org/oauth/';
    private $use_proxy = true;
    
    private $client_id = '';
    private $client_secret = '';

    public function __construct() {
        
        $this->use_proxy = get_option('scso_use_proxy', true);
        
        if (!$this->use_proxy) {
            $this->client_id = get_option('scso_oauth_client_id', '');
            $this->client_secret = get_option('scso_oauth_client_secret', '');
        }
        
        if (defined('SCSO_PROXY_URL')) {
            $this->proxy_url = rtrim(SCSO_PROXY_URL, '/') . '/';
        }
        
        if (defined('SCSO_OAUTH_CLIENT_ID') && defined('SCSO_OAUTH_CLIENT_SECRET')) {
            $this->use_proxy = false;
            $this->client_id = SCSO_OAUTH_CLIENT_ID;
            $this->client_secret = SCSO_OAUTH_CLIENT_SECRET;
        }

        add_action('admin_init', [$this, 'handle_callback']);
        add_action('wp_ajax_scso_disconnect', [$this, 'ajax_disconnect']);
        add_action('wp_ajax_scso_complete_oauth', [$this, 'ajax_complete_oauth']);
        add_action('admin_menu', [$this, 'add_settings_page'], 99);
    }

    /**
     * Log message only if WP_DEBUG and WP_DEBUG_LOG are enabled
     */
    private function log($message, $is_error = false) {
        if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            $prefix = $is_error ? 'SCSO AUTH ERROR: ' : 'SCSO AUTH: ';
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log($prefix . $message);
        }
    }

    public function add_settings_page() {
        add_submenu_page(
            'scso-opportunities',
            esc_html__('OAuth Settings', 'rankiva-seo-insights-for-gsc'),
            esc_html__('OAuth Settings', 'rankiva-seo-insights-for-gsc'),
            'manage_options',
            'scso-oauth-settings',
            [$this, 'render_settings_page']
        );
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'rankiva-seo-insights-for-gsc'));
        }
        if (isset($_POST['scso_save_oauth_settings'])) {
            check_admin_referer('scso_oauth_settings');
            
            $auth_method = isset($_POST['scso_auth_method']) 
                ? sanitize_text_field(wp_unslash($_POST['scso_auth_method'])) 
                : 'proxy';
            
            $use_proxy = ($auth_method === 'proxy') ? 1 : 0;
            update_option('scso_use_proxy', $use_proxy, false);
            
            if (!$use_proxy) {
                $client_id = isset($_POST['scso_oauth_client_id']) 
                    ? sanitize_text_field(wp_unslash($_POST['scso_oauth_client_id'])) 
                    : '';
                
                $client_secret = isset($_POST['scso_oauth_client_secret']) 
                    ? sanitize_text_field(wp_unslash($_POST['scso_oauth_client_secret'])) 
                    : '';
                
                update_option('scso_oauth_client_id', $client_id, false);
                
                if (!empty($client_secret)) {
                    update_option('scso_oauth_client_secret', $client_secret, false);
                    $this->client_secret = $client_secret;
                }
                
                $this->client_id = $client_id;
                
                $existing_secret = get_option('scso_oauth_client_secret', '');
                if (empty($client_id) || empty($existing_secret)) {
                    echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Warning: Custom OAuth selected but credentials are incomplete.', 'rankiva-seo-insights-for-gsc') . '</p></div>';
                } else {
                    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved successfully!', 'rankiva-seo-insights-for-gsc') . '</p></div>';
                }
            } else {
                update_option('scso_oauth_client_id', '', false);
                update_option('scso_oauth_client_secret', '', false);
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved successfully! Using OAuth proxy.', 'rankiva-seo-insights-for-gsc') . '</p></div>';
            }
            
            $this->use_proxy = $use_proxy;
            
            if (get_option('scso_gsc_token')) {
                echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__('OAuth method changed. Please reconnect your Google Search Console account.', 'rankiva-seo-insights-for-gsc') . '</p></div>';
                $this->disconnect();
            }
        }
        
        $use_proxy = (int) get_option('scso_use_proxy', 1);
        $client_id = get_option('scso_oauth_client_id', '');
        $client_secret = get_option('scso_oauth_client_secret', '');
        
        require SCSO_DIR . 'views/oauth-settings.php';
    }

    public function is_connected() {
        $token = get_option('scso_gsc_token');
        return !empty($token['access_token']);
    }

    /**
     * True when the granted token actually includes Search Console access.
     * Google's consent screen has a checkbox for it; continuing without
     * ticking it connects the account with no GSC permission.
     */
    public function has_gsc_scope() {
        $token = get_option('scso_gsc_token');
        $scope = $token['scope'] ?? '';
        // Older tokens may not record scope; assume granted then.
        return '' === $scope || false !== strpos($scope, 'webmasters');
    }

    public function get_connect_url() {
        if ($this->use_proxy) {
            return $this->get_proxy_connect_url();
        } else {
            return $this->get_direct_connect_url();
        }
    }
    
    private function get_proxy_connect_url() {
        $nonce = wp_create_nonce('scso_oauth_callback');
        
        $return_url = add_query_arg([
            'page'   => 'scso-opportunities',
            'action' => 'scso_callback',
            'nonce'  => $nonce,
        ], admin_url('admin.php'));
        
        // Only what the proxy needs to complete OAuth. No admin email,
        // site name, or version fingerprint is sent.
        $proxy_params = [
            'return_url'     => $return_url,
            'site_url'       => home_url(),
            'plugin_version' => defined('SCSO_VERSION') ? SCSO_VERSION : '1.0.0',
        ];
        
        return $this->proxy_url . '?' . http_build_query($proxy_params);
    }
    
    private function get_direct_connect_url() {
        if (empty($this->client_id)) {
            return admin_url('admin.php?page=scso-oauth-settings');
        }
        
        $nonce = wp_create_nonce('scso_oauth_callback');
        
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id'     => $this->client_id,
            'redirect_uri'  => $this->get_redirect_uri(),
            'state'         => $nonce,
            'response_type' => 'code',
            'scope'         => implode(' ', [
                'openid',
                'email',
                'https://www.googleapis.com/auth/webmasters.readonly',
            ]),
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ]);
    }

    private function get_redirect_uri() {
        return add_query_arg([
            'page'   => 'scso-opportunities',
            'action' => 'scso_callback',
        ], admin_url('admin.php'));
    }

    public function handle_callback() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $action = isset($_GET['action']) ? sanitize_text_field(wp_unslash($_GET['action'])) : '';

        if ($action !== 'scso_callback') {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'rankiva-seo-insights-for-gsc'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
        if ($nonce === '' && isset($_GET['state'])) {
            $nonce = sanitize_text_field(wp_unslash($_GET['state']));
        }
        
        if (!wp_verify_nonce($nonce, 'scso_oauth_callback')) {
            wp_die(esc_html__('Security check failed. Please try again.', 'rankiva-seo-insights-for-gsc'));
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['oauth']) && $_GET['oauth'] === 'cancelled') {
            set_transient('scso_sync_error', __('Google authorization was cancelled.', 'rankiva-seo-insights-for-gsc'), HOUR_IN_SECONDS);
            wp_safe_redirect(admin_url('admin.php?page=scso-opportunities'));
            exit;
        }

        if ($this->use_proxy) {
            $this->handle_proxy_callback();
            return;
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        
        if (empty($code)) {
            wp_die(esc_html__('Missing authorization code from Google.', 'rankiva-seo-insights-for-gsc'));
        }
        
        $tokens = $this->exchange_code_direct($code);
        
        if (!$tokens) {
            wp_die(esc_html__('Failed to exchange authorization code for tokens.', 'rankiva-seo-insights-for-gsc'));
        }
        
        update_option('scso_gsc_token', $tokens, false);
        
        if (!empty($tokens['id_token'])) {
            $parts = explode('.', $tokens['id_token']);
            if (count($parts) === 3) {
                $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
                update_option('scso_gsc_account_id', sanitize_text_field($payload['sub'] ?? ''), false);
                update_option('scso_gsc_account_email', sanitize_email($payload['email'] ?? ''), false);
            }
        }
        
        delete_transient('scso_sync_error');
        
        wp_safe_redirect(admin_url('admin.php?page=scso-opportunities'));
        exit;
    }
    
    private function exchange_code_direct($code) {
        $response = wp_remote_post('https://oauth2.googleapis.com/token', [
            'timeout' => 30,
            'body' => [
                'code'          => $code,
                'client_id'     => $this->client_id,
                'client_secret' => $this->client_secret,
                'redirect_uri'  => $this->get_redirect_uri(),
                'grant_type'    => 'authorization_code',
            ],
        ]);
        
        if (is_wp_error($response)) {
            return false;
        }
        
        $tokens = json_decode(wp_remote_retrieve_body($response), true);
        
        if (empty($tokens['access_token'])) {
            return false;
        }
        
        $tokens['created_at'] = time();
        return $tokens;
    }

    private function handle_proxy_callback() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $temp_token = isset($_GET['scso_token']) ? sanitize_text_field(wp_unslash($_GET['scso_token'])) : '';

        if (empty($temp_token)) {
            wp_safe_redirect(admin_url('admin.php?page=scso-opportunities&oauth=cancelled'));
            exit;
        }

        $retrieve_url = rtrim($this->proxy_url, '/') . '/retrieve.php?token=' . urlencode($temp_token);
        $this->render_browser_proxy_callback($retrieve_url);
        exit;
    }

    /**
     * Save OAuth tokens to WordPress options.
     *
     * @param array $tokens Token payload.
     * @return void
     */
    private function persist_oauth_tokens($tokens) {
        // Whitelist: never persist arbitrary fields from a proxy/browser payload.
        $clean = [
            'access_token'  => sanitize_text_field($tokens['access_token'] ?? ''),
            'refresh_token' => sanitize_text_field($tokens['refresh_token'] ?? ''),
            'expires_in'    => absint($tokens['expires_in'] ?? 3600),
            'token_type'    => sanitize_text_field($tokens['token_type'] ?? 'Bearer'),
            'scope'         => sanitize_text_field($tokens['scope'] ?? ''),
            'created_at'    => time(),
        ];
        if (!empty($tokens['id_token'])) {
            $clean['id_token'] = sanitize_text_field($tokens['id_token']);
        }

        $account_id = '';
        $email      = '';
        if (!empty($clean['id_token'])) {
            $parts = explode('.', $clean['id_token']);
            if (count($parts) === 3) {
                $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
                $account_id = sanitize_text_field($payload['sub'] ?? '');
                $email      = sanitize_email($payload['email'] ?? '');
            }
        }
        if ($account_id === '') {
            $account_id = 'proxy-' . md5($clean['access_token']);
        }

        update_option('scso_gsc_account_id', $account_id, false);
        update_option('scso_gsc_account_email', $email, false);
        update_option('scso_gsc_token', $clean, false);
        delete_transient('scso_sync_error');
    }

    /**
     * Browser-side token retrieval fallback for hosts that block outbound HTTP.
     *
     * @param string $retrieve_url Proxy retrieve endpoint.
     * @return void
     */
    private function render_browser_proxy_callback($retrieve_url) {
        $complete_nonce = wp_create_nonce('scso_complete_oauth');
        $ajax_url = admin_url('admin-ajax.php');
        $redirect_url = admin_url('admin.php?page=scso-opportunities');

        require SCSO_DIR . 'views/oauth-callback-proxy.php';
    }

    /**
     * Complete OAuth connection using browser-fetched tokens.
     *
     * @return void
     */
    public function ajax_complete_oauth() {
        check_ajax_referer('scso_complete_oauth', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Unauthorized', 'rankiva-seo-insights-for-gsc')]);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $raw_tokens = isset($_POST['tokens']) ? wp_unslash($_POST['tokens']) : '';
        $tokens = json_decode($raw_tokens, true);

        if (empty($tokens['access_token'])) {
            wp_send_json_error(['message' => __('Invalid OAuth response.', 'rankiva-seo-insights-for-gsc')]);
        }

        $this->persist_oauth_tokens($tokens);
        wp_send_json_success(['redirect' => admin_url('admin.php?page=scso-opportunities')]);
    }

    /**
     * Get valid access token, refreshing if needed.
     *
     * @since 1.0.0
     * @since 1.2.1 Added proxy refresh support
     * @return string|false Access token or false if unavailable.
     */
    public function get_access_token() {
        $token = get_option('scso_gsc_token');
        if (empty($token['access_token'])) {
            $this->log('No access token found');
            return false;
        }

        $created = (int) ($token['created_at'] ?? 0);
        $expires = (int) ($token['expires_in'] ?? 3600);

        // Token still valid (with 5 minute buffer)
        if (time() < ($created + $expires - 300)) {
            return $token['access_token'];
        }

        $this->log('Token expired, attempting refresh...');

        // No refresh token available
        if (empty($token['refresh_token'])) {
            $this->log('No refresh token available', true);
            return false;
        }

        // Try to refresh
        if ($this->use_proxy) {
            $refreshed = $this->refresh_via_proxy($token['refresh_token']);
        } else {
            $refreshed = $this->refresh_access_token($token['refresh_token']);
        }

        if ($refreshed && !empty($refreshed['access_token'])) {
            if (empty($refreshed['refresh_token'])) {
                $refreshed['refresh_token'] = $token['refresh_token'];
            }
            $refreshed = [
                'access_token'  => sanitize_text_field($refreshed['access_token']),
                'refresh_token' => sanitize_text_field($refreshed['refresh_token']),
                'expires_in'    => absint($refreshed['expires_in'] ?? 3600),
                'token_type'    => sanitize_text_field($refreshed['token_type'] ?? 'Bearer'),
                'scope'         => sanitize_text_field($refreshed['scope'] ?? ''),
                'created_at'    => time(),
            ];
            update_option('scso_gsc_token', $refreshed, false);
            
            $this->log('Token refreshed successfully');
            return $refreshed['access_token'];
        }

        $this->log('Token refresh failed', true);
        return false;
    }

    /**
     * Refresh token via proxy server.
     *
     * @since 1.2.1
     * @param string $refresh_token The refresh token.
     * @return array|false New token data or false on failure.
     */
    private function refresh_via_proxy($refresh_token) {
        $refresh_url = rtrim($this->proxy_url, '/') . '/refresh.php';

        $this->log('Attempting proxy refresh at: ' . $refresh_url);

        $response = wp_remote_post($refresh_url, [
            'timeout' => 30,
            'body' => [
                'refresh_token' => $refresh_token,
            ],
        ]);

        if (is_wp_error($response)) {
            $this->log('Proxy refresh request failed: ' . $response->get_error_message(), true);
            return false;
        }

        $http_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($http_code !== 200) {
            $this->log('Proxy refresh returned HTTP ' . $http_code, true);
            return false;
        }

        $tokens = json_decode($body, true);

        if (empty($tokens['access_token'])) {
            $this->log('Proxy refresh returned no access_token', true);
            return false;
        }

        return $tokens;
    }

    /**
     * Refresh token directly with Google (for custom OAuth).
     *
     * @param string $refresh_token The refresh token.
     * @return array|false New token data or false on failure.
     */
    private function refresh_access_token($refresh_token) {
        $response = wp_remote_post('https://oauth2.googleapis.com/token', [
            'timeout' => 30,
            'body' => [
                'client_id'     => $this->client_id,
                'client_secret' => $this->client_secret,
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refresh_token,
            ],
        ]);

        if (is_wp_error($response)) {
            $this->log('Direct refresh failed: ' . $response->get_error_message(), true);
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        $tokens = json_decode($body, true);

        if (empty($tokens['access_token'])) {
            $this->log('Direct refresh returned no access_token', true);
            return false;
        }

        if (empty($tokens['refresh_token'])) {
            $tokens['refresh_token'] = $refresh_token;
        }

        return $tokens;
    }

    public function ajax_disconnect() {
        check_ajax_referer('scso_sync_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }
        $this->disconnect();
        wp_send_json_success();
    }

    public function disconnect() {
        // Best-effort revoke at Google so the refresh token dies with disconnect.
        $token = get_option('scso_gsc_token');
        $revoke = $token['refresh_token'] ?? ($token['access_token'] ?? '');
        if ($revoke) {
            wp_remote_post('https://oauth2.googleapis.com/revoke', [
                'timeout' => 10,
                'body'    => ['token' => $revoke],
            ]);
        }
        delete_option('scso_gsc_token');
        delete_option('scso_gsc_account_id');
        delete_option('scso_gsc_account_email');
        delete_option('scso_gsc_binding');
        delete_option('scso_gsc_property');
        delete_option('scso_sync_state');
        delete_option('scso_last_sync_time');
        delete_transient('scso_sync_lock');
        delete_transient('scso_sync_error');
        wp_clear_scheduled_hook('scso_run_sync_batch');
        wp_clear_scheduled_hook('scso_auto_sync');
    }
}