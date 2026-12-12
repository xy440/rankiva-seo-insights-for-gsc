<?php
/**
 * Instant site audit — works with NO Google Search Console connection.
 *
 * Scans published content already in WordPress and flags the issues that
 * keep posts from ranking: orphan pages (no internal links pointing to
 * them), thin content, stale content, missing meta descriptions, title
 * length problems, missing featured images, noindex flags and posts
 * with no outbound internal links.
 *
 * Results are cached in an option so the audit page is instant after the
 * first run; the scan itself is capped (filterable) to stay fast on
 * large sites.
 *
 * @package Rankiva
 * @since 1.3.0
 */

if (!defined('ABSPATH')) exit;

class SCSO_Site_Audit {

    const CACHE_KEY = 'scso_audit_cache';

    /**
     * Return the cached audit, running it first if there is none.
     *
     * @param bool $force Re-run even if a cache exists.
     * @return array Audit result (see run()).
     */
    public function get($force = false) {
        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (!is_array($cached)) {
                $cached = get_option(self::CACHE_KEY);
            }
            if (is_array($cached) && !empty($cached['ran_at'])
                && time() - (int) $cached['ran_at'] < DAY_IN_SECONDS) {
                return $cached;
            }
        }
        $result = $this->run();
        update_option(self::CACHE_KEY, $result, false);
        set_transient(self::CACHE_KEY, $result, DAY_IN_SECONDS);
        return $result;
    }

    /**
     * Run the audit.
     *
     * @return array {
     *     @type int   $score       0-100 site health score.
     *     @type int   $total       Posts scanned.
     *     @type int   $ran_at      Unix timestamp.
     *     @type bool  $capped      True if the scan hit the post cap.
     *     @type array $issues      issue_key => ['count'=>int,'items'=>[['id','title','edit','detail'],...]]
     *     @type bool  $site_noindex True if Settings > Reading discourages search engines.
     * }
     */
    public function run() {
        global $wpdb;

        $post_types = array_values(array_filter((array) apply_filters('scso_audit_post_types', $this->default_post_types())));
        if (empty($post_types)) {
            $post_types = ['post', 'page'];
        }
        $cap        = max(50, (int) apply_filters('scso_audit_max_posts', 2000));
        $thin_words = max(50, (int) apply_filters('scso_audit_thin_words', 300));
        $stale_days = max(30, (int) apply_filters('scso_audit_stale_days', 365));

        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $posts = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_content, post_excerpt, post_type, post_modified
             FROM {$wpdb->posts}
             WHERE post_status = 'publish' AND post_type IN ({$placeholders})
             ORDER BY post_modified DESC LIMIT %d",
            array_merge($post_types, [$cap + 1])
        ));

        $capped = count($posts) > $cap;
        if ($capped) {
            $posts = array_slice($posts, 0, $cap);
        }
        $total = count($posts);

        // Map normalized permalink path => post ID for internal-link matching.
        $path_map   = [];
        $permalinks = [];
        foreach ($posts as $post) {
            $permalink = get_permalink($post->ID);
            $permalinks[$post->ID] = $permalink;
            $path = $this->normalize_path($permalink);
            if ($path !== '' && $path !== '/') {
                $path_map[$path] = (int) $post->ID;
            }
            // Plain permalinks (?p=123) and ID-based links.
            $path_map['?p=' . (int) $post->ID]       = (int) $post->ID;
            $path_map['?page_id=' . (int) $post->ID] = (int) $post->ID;
        }

        // Prime the meta cache in bulk: avoids ~1 query per post below.
        if (!empty($posts)) {
            update_postmeta_cache(wp_list_pluck($posts, 'ID'));
        }

        $front_page_id = (int) get_option('page_on_front');
        $home_host     = wp_parse_url(home_url(), PHP_URL_HOST);

        // First pass: internal links in/out per post.
        $inbound  = array_fill_keys(array_map('intval', wp_list_pluck($posts, 'ID')), 0);
        $outbound = $inbound;
        foreach ($posts as $post) {
            $targets = $this->internal_link_targets($post->post_content, $home_host, $path_map);
            $outbound[(int) $post->ID] = count($targets);
            foreach ($targets as $target_id) {
                if ($target_id !== (int) $post->ID && isset($inbound[$target_id])) {
                    $inbound[$target_id]++;
                }
            }
        }

        $issues = [
            'orphan'       => ['count' => 0, 'items' => []],
            'thin'         => ['count' => 0, 'items' => []],
            'stale'        => ['count' => 0, 'items' => []],
            'no_meta'      => ['count' => 0, 'items' => []],
            'title_length' => ['count' => 0, 'items' => []],
            'no_image'     => ['count' => 0, 'items' => []],
            'noindex'      => ['count' => 0, 'items' => []],
            'no_outbound'  => ['count' => 0, 'items' => []],
        ];

        $now = current_time('timestamp');

        foreach ($posts as $post) {
            $id    = (int) $post->ID;
            $title = $post->post_title !== '' ? $post->post_title : __('(no title)', 'rankiva-seo-insights-for-gsc');
            $item  = [
                'id'    => $id,
                'title' => $title,
                'edit'  => get_edit_post_link($id, 'raw'),
                'url'   => $permalinks[$id],
            ];

            if ($id !== $front_page_id && $inbound[$id] === 0 && $total > 1) {
                $this->add_issue($issues, 'orphan', $item, __('No internal links point to this post', 'rankiva-seo-insights-for-gsc'));
            }

            $words = $this->word_count($post->post_content);
            if ($words < $thin_words) {
                $this->add_issue($issues, 'thin', $item, sprintf(
                    /* translators: %d: word count */
                    __('Only %d words', 'rankiva-seo-insights-for-gsc'),
                    $words
                ));
            }

            $age_days = (int) floor(($now - strtotime($post->post_modified)) / DAY_IN_SECONDS);
            if ($age_days > $stale_days) {
                $this->add_issue($issues, 'stale', $item, sprintf(
                    /* translators: %d: days since last update */
                    __('Not updated in %d days', 'rankiva-seo-insights-for-gsc'),
                    $age_days
                ));
            }

            if (!$this->has_meta_description($post)) {
                $this->add_issue($issues, 'no_meta', $item, __('No meta description set', 'rankiva-seo-insights-for-gsc'));
            }

            $title_len = mb_strlen(wp_strip_all_tags($post->post_title));
            if ($title_len > 60 || ($title_len > 0 && $title_len < 20)) {
                $this->add_issue($issues, 'title_length', $item, sprintf(
                    /* translators: %d: title length in characters */
                    __('Title is %d characters (aim for 30–60)', 'rankiva-seo-insights-for-gsc'),
                    $title_len
                ));
            }

            if (post_type_supports($post->post_type, 'thumbnail') && !has_post_thumbnail($id)) {
                $this->add_issue($issues, 'no_image', $item, __('No featured image', 'rankiva-seo-insights-for-gsc'));
            }

            if ($this->is_noindex($id)) {
                $this->add_issue($issues, 'noindex', $item, __('Set to noindex in your SEO plugin', 'rankiva-seo-insights-for-gsc'));
            }

            if ($outbound[$id] === 0 && $total > 1) {
                $this->add_issue($issues, 'no_outbound', $item, __('Links to no other post on your site', 'rankiva-seo-insights-for-gsc'));
            }
        }

        return [
            'score'        => $this->score($issues, $total),
            'total'        => $total,
            'ran_at'       => time(), // Unix time; $now is site-local for age math.
            'capped'       => $capped,
            'cap'          => $cap,
            'issues'       => $issues,
            'site_noindex' => !(bool) get_option('blog_public', 1),
        ];
    }

    /**
     * Human labels + fix hints for each issue type, in display order.
     *
     * @return array issue_key => ['label','hint','icon']
     */
    public static function issue_labels() {
        return [
            'orphan'       => [
                'icon'  => '🏝️',
                'label' => __('Orphan posts (no links from other posts)', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('No other post content links to these (menu/widget links are not counted). Google finds them late and ranks them lower — add internal links from related posts.', 'rankiva-seo-insights-for-gsc'),
            ],
            'noindex'      => [
                'icon'  => '🚫',
                'label' => __('Hidden from Google (noindex)', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('These posts tell Google not to index them. Remove noindex unless that is intentional.', 'rankiva-seo-insights-for-gsc'),
            ],
            'thin'         => [
                'icon'  => '📄',
                'label' => __('Thin content', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('Very short posts rarely rank. Expand them or merge them into a stronger post.', 'rankiva-seo-insights-for-gsc'),
            ],
            'stale'        => [
                'icon'  => '🕰️',
                'label' => __('Stale content', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('Not updated in over a year. Refreshing proven posts is usually the fastest traffic win.', 'rankiva-seo-insights-for-gsc'),
            ],
            'no_meta'      => [
                'icon'  => '🏷️',
                'label' => __('Missing meta description', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('Google writes its own snippet when you do not. A written description usually earns more clicks.', 'rankiva-seo-insights-for-gsc'),
            ],
            'title_length' => [
                'icon'  => '✂️',
                'label' => __('Title too long or too short', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('Titles over ~60 characters get cut off in Google. Very short titles waste ranking space.', 'rankiva-seo-insights-for-gsc'),
            ],
            'no_outbound'  => [
                'icon'  => '🔗',
                'label' => __('No internal links out', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('These posts link to nothing else on your site. Internal links spread ranking strength.', 'rankiva-seo-insights-for-gsc'),
            ],
            'no_image'     => [
                'icon'  => '🖼️',
                'label' => __('No featured image', 'rankiva-seo-insights-for-gsc'),
                'hint'  => __('Featured images drive clicks from social shares and Google Discover.', 'rankiva-seo-insights-for-gsc'),
            ],
        ];
    }

    private function default_post_types() {
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);
        return array_values($types);
    }

    private function add_issue(&$issues, $key, $item, $detail) {
        $issues[$key]['count']++;
        if (count($issues[$key]['items']) < 10) {
            $item['detail'] = $detail;
            $issues[$key]['items'][] = $item;
        }
    }

    /**
     * Score = 100 minus weighted share of posts with each issue.
     */
    private function score($issues, $total) {
        if ($total === 0) {
            return 0;
        }
        $weights = [
            'orphan'       => 25,
            'noindex'      => 20,
            'thin'         => 15,
            'stale'        => 10,
            'no_meta'      => 10,
            'no_outbound'  => 10,
            'title_length' => 5,
            'no_image'     => 5,
        ];
        $deduct = 0;
        foreach ($weights as $key => $weight) {
            $deduct += $weight * min(1, $issues[$key]['count'] / $total);
        }
        return max(0, min(100, (int) round(100 - $deduct)));
    }

    private function normalize_path($url) {
        $path = wp_parse_url($url, PHP_URL_PATH);
        if (!$path) {
            return '';
        }
        return '/' . trim($path, '/') . '/';
    }

    /**
     * IDs of scanned posts linked from this content (internal links only).
     */
    private function internal_link_targets($content, $home_host, $path_map) {
        if (!preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $content, $matches)) {
            return [];
        }
        $targets = [];
        foreach ($matches[1] as $href) {
            $href = html_entity_decode($href);
            $host = wp_parse_url($href, PHP_URL_HOST);
            if ($host && $home_host && strcasecmp($host, $home_host) !== 0) {
                continue; // External link.
            }
            $query = wp_parse_url($href, PHP_URL_QUERY);
            if ($query) {
                parse_str($query, $params);
                foreach (['p', 'page_id'] as $param) {
                    $key = '?' . $param . '=' . (isset($params[$param]) ? (int) $params[$param] : 0);
                    if (isset($path_map[$key])) {
                        $targets[$path_map[$key]] = true;
                    }
                }
            }
            $path = $this->normalize_path($href);
            if ($path !== '' && $path !== '/' && isset($path_map[$path])) {
                $targets[$path_map[$path]] = true;
            }
        }
        return array_keys($targets);
    }

    private function word_count($content) {
        $text = wp_strip_all_tags(strip_shortcodes($content));
        $text = preg_replace('/\s+/', ' ', trim($text));
        return $text === '' ? 0 : count(explode(' ', $text));
    }

    private function has_meta_description($post) {
        $keys = [
            '_yoast_wpseo_metadesc',     // Yoast SEO
            'rank_math_description',     // Rank Math
            '_aioseo_description',       // All in One SEO
            '_seopress_titles_desc',     // SEOPress
            '_rankiva_meta_description', // Rankiva (future editor field)
        ];
        foreach ($keys as $key) {
            $value = get_post_meta($post->ID, $key, true);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
        return trim((string) $post->post_excerpt) !== '';
    }

    private function is_noindex($post_id) {
        if ((string) get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true) === '1') {
            return true;
        }
        $rank_math_robots = get_post_meta($post_id, 'rank_math_robots', true);
        if (is_array($rank_math_robots) && in_array('noindex', $rank_math_robots, true)) {
            return true;
        }
        if ((string) get_post_meta($post_id, '_seopress_robots_index', true) === 'yes') {
            return true;
        }
        return false;
    }
}
