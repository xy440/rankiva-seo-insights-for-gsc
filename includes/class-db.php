<?php
/**
 * Database handler for Rankiva SEO Insights.
 *
 * @package Rankiva
 * @since 1.0.0
 * @since 1.2.0 Added position change tracking
 * @since 1.2.0 Fixed Plugin Check warnings with rewritten query methods
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Database class for SCSO plugin.
 */
class SCSO_DB {

    /**
     * Constructor.
     */
    public function __construct() {
        // Don't leave metrics behind for deleted posts.
        add_action('delete_post', [$this, 'delete_post_data']);
    }

    /**
     * Install database tables.
     *
     * @since 1.0.0
     */
    public static function install() {
        global $wpdb;

        $charset_collate = $wpdb->get_charset_collate();

        $sql_metrics = "CREATE TABLE {$wpdb->prefix}scso_metrics (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            url VARCHAR(500) NOT NULL,
            impressions INT DEFAULT 0,
            clicks INT DEFAULT 0,
            avg_position DECIMAL(5,2) DEFAULT 0,
            prev_position DECIMAL(5,2) DEFAULT NULL,
            position_change DECIMAL(5,2) DEFAULT NULL,
            ctr DECIMAL(5,2) DEFAULT 0,
            opportunity_score INT DEFAULT 0,
            opportunity_reason VARCHAR(255) DEFAULT '',
            marked_updated TINYINT(1) DEFAULT 0,
            snoozed_until DATETIME DEFAULT NULL,
            last_synced DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY post_id (post_id),
            KEY opportunity_score (opportunity_score),
            KEY last_synced (last_synced),
            KEY snoozed_until (snoozed_until),
            KEY position_change (position_change)
        ) {$charset_collate};";

        $sql_keywords = "CREATE TABLE {$wpdb->prefix}scso_keywords (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            keyword VARCHAR(500) NOT NULL,
            impressions INT DEFAULT 0,
            clicks INT DEFAULT 0,
            avg_position DECIMAL(5,2) DEFAULT 0,
            prev_position DECIMAL(5,2) DEFAULT NULL,
            position_change DECIMAL(5,2) DEFAULT NULL,
            ctr DECIMAL(5,2) DEFAULT 0,
            last_synced DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY post_keyword (post_id, keyword(191)),
            KEY post_id (post_id),
            KEY impressions (impressions)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql_metrics );
        dbDelta( $sql_keywords );
    }

    /**
     * Check if metrics data exists.
     *
     * @return bool
     */
    public function has_data() {
        global $wpdb;

        $cache_key = 'scso_has_data';
        $cached    = wp_cache_get( $cache_key, 'scso' );

        if ( false !== $cached ) {
            return (bool) $cached;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}scso_metrics WHERE impressions > %d",
                0
            )
        );

        wp_cache_set( $cache_key, $count > 0, 'scso', 300 );

        return $count > 0;
    }

    /**
     * Clear all data caches.
     */
    public function clear_caches() {
        wp_cache_delete( 'scso_has_data', 'scso' );
        wp_cache_delete( 'scso_stats', 'scso' );
    }

    /**
     * Get previous keyword positions for a post.
     *
     * @since 1.2.0
     * @param int $post_id Post ID.
     * @return array Associative array of keyword => position.
     */
    public function get_previous_keyword_positions( $post_id ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT keyword, avg_position FROM {$wpdb->prefix}scso_keywords WHERE post_id = %d",
                absint( $post_id )
            )
        );

        $positions = array();
        if ( $results ) {
            foreach ( $results as $row ) {
                $positions[ $row->keyword ] = (float) $row->avg_position;
            }
        }

        return $positions;
    }

    /**
     * Store keywords for a post with position change tracking.
     *
     * @since 1.1.0
     * @param int   $post_id  Post ID.
     * @param array $keywords Array of keyword data.
     */
    public function store_keywords( $post_id, $keywords ) {
        global $wpdb;

        if ( empty( $keywords ) ) {
            return;
        }

        $post_id = absint( $post_id );

        // Get previous positions before deleting.
        $prev_positions = $this->get_previous_keyword_positions( $post_id );

        // Delete existing keywords for this post.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete( $wpdb->prefix . 'scso_keywords', array( 'post_id' => $post_id ), array( '%d' ) );

        // Insert new keywords (limit to top 10) in one query.
        $keywords = array_slice( $keywords, 0, 10 );
        $values   = array();
        $params   = array();
        $now      = current_time( 'mysql' );
        foreach ( $keywords as $kw ) {
            $keyword      = sanitize_text_field( $kw['keyword'] );
            $new_position = round( (float) $kw['position'], 2 );
            $prev         = isset( $prev_positions[ $keyword ] ) ? $prev_positions[ $keyword ] : null;
            $change       = null !== $prev ? round( $prev - $new_position, 2 ) : null;
            $values[]     = '(%d, %s, %d, %d, %f, ' . ( null === $prev ? 'NULL' : '%f' ) . ', ' . ( null === $change ? 'NULL' : '%f' ) . ', %f, %s)';
            $params[]     = $post_id;
            $params[]     = $keyword;
            $params[]     = absint( $kw['impressions'] );
            $params[]     = absint( $kw['clicks'] );
            $params[]     = $new_position;
            if ( null !== $prev ) {
                $params[] = $prev;
            }
            if ( null !== $change ) {
                $params[] = $change;
            }
            $params[] = round( (float) $kw['ctr'], 2 );
            $params[] = $now;
        }
        if ( $values ) {
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $values contains only % placeholders / NULL literals; all data is in $params.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}scso_keywords
                    (post_id, keyword, impressions, clicks, avg_position, prev_position, position_change, ctr, last_synced)
                 VALUES " . implode( ', ', $values ),
                $params
            ) );
            // phpcs:enable
        }
    }

    /**
     * Get keywords for a specific post.
     *
     * @since 1.1.0
     * @param int $post_id Post ID.
     * @param int $limit   Max keywords to return.
     * @return array Array of keyword objects.
     */
    public function get_keywords( $post_id, $limit = 5 ) {
        global $wpdb;

        $post_id = absint( $post_id );
        $limit   = absint( $limit );

        $cache_key = 'scso_keywords_' . $post_id . '_' . $limit;
        $cached    = wp_cache_get( $cache_key, 'scso' );

        if ( false !== $cached ) {
            return $cached;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT keyword, impressions, clicks, avg_position, prev_position, position_change, ctr
                FROM {$wpdb->prefix}scso_keywords
                WHERE post_id = %d
                ORDER BY impressions DESC
                LIMIT %d",
                $post_id,
                $limit
            )
        );

        wp_cache_set( $cache_key, $results, 'scso', 300 );

        return $results;
    }

    /**
     * Get keywords for multiple posts at once.
     *
     * Uses individual queries per post to avoid dynamic IN clause issues.
     *
     * @since 1.1.0
     * @since 1.2.5 Rewritten to use loop instead of IN clause
     * @param array $post_ids Array of post IDs.
     * @param int   $limit    Max keywords per post.
     * @return array Associative array of post_id => keywords.
     */
    public function get_keywords_bulk( $post_ids, $limit = 5 ) {
        global $wpdb;

        $post_ids = array_values( array_filter( array_map( 'absint', (array) $post_ids ) ) );
        if ( empty( $post_ids ) ) {
            return array();
        }
        $limit        = max( 1, absint( $limit ) );
        $placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $results = $wpdb->get_results( $wpdb->prepare(
            "SELECT post_id, keyword, impressions, clicks, avg_position, prev_position, position_change, ctr
             FROM {$wpdb->prefix}scso_keywords
             WHERE post_id IN ({$placeholders})
             ORDER BY impressions DESC",
            $post_ids
        ) );

        $grouped = array();
        foreach ( (array) $results as $row ) {
            $pid = (int) $row->post_id;
            if ( ! isset( $grouped[ $pid ] ) ) {
                $grouped[ $pid ] = array();
            }
            if ( count( $grouped[ $pid ] ) < $limit ) {
                $grouped[ $pid ][] = $row;
            }
        }
        return $grouped;
    }

    /**
     * Clear all keywords data.
     *
     * @since 1.1.0
     */
    public function clear_keywords() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}scso_keywords" );
    }

    /**
     * Get opportunities with optional filters.
     *
     * @since 1.0.0
     * @since 1.2.5 Rewritten to use fixed query patterns
     * @param array $args Query arguments.
     * @return array
     */
    /**
     * Shared WHERE clause for opportunity list/count so filters
     * (including CTR gap) apply before pagination, not in the view.
     *
     * @return array [sql, params]
     */
    private function opportunities_where( $args ) {
        global $wpdb;

        $now    = current_time( 'mysql' );
        $where  = array();
        $params = array();

        if ( ! empty( $args['money_only'] ) ) {
            $where[] = 'm.impressions >= 100 AND m.avg_position BETWEEN 5 AND 20 AND m.opportunity_score >= 60 AND m.marked_updated = 0';
        } else {
            $where[] = 'm.impressions > 0';
        }

        if ( ! empty( $args['ctr_gap_only'] ) ) {
            // Mirrors scso_expected_ctr(): CTR below 70% of expected for position.
            $where[] = "m.impressions >= 50 AND m.ctr > 0 AND m.ctr < 0.7 * CASE
                WHEN m.avg_position <= 1 THEN 30
                WHEN m.avg_position <= 3 THEN 10
                WHEN m.avg_position <= 5 THEN 5
                WHEN m.avg_position <= 10 THEN 4
                WHEN m.avg_position <= 20 THEN 2
                ELSE 1 END";
        }

        if ( ! empty( $args['show_snoozed'] ) ) {
            $where[]  = 'm.snoozed_until > %s';
            $params[] = $now;
        } else {
            $where[]  = '(m.snoozed_until IS NULL OR m.snoozed_until <= %s)';
            $params[] = $now;
        }

        if ( ! empty( $args['search'] ) ) {
            $where[]  = 'p.post_title LIKE %s';
            $params[] = '%' . $wpdb->esc_like( $args['search'] ) . '%';
        }

        return array( implode( ' AND ', $where ), $params );
    }

    public function get_opportunities( $args = array() ) {
        global $wpdb;

        $args = wp_parse_args( $args, array(
            'limit' => 20, 'offset' => 0, 'money_only' => false,
            'search' => '', 'show_snoozed' => false, 'ctr_gap_only' => false,
        ) );
        list( $where, $params ) = $this->opportunities_where( $args );
        $params[] = absint( $args['limit'] );
        $params[] = absint( $args['offset'] );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT m.*, p.post_title, p.guid
             FROM {$wpdb->prefix}scso_metrics m
             INNER JOIN {$wpdb->posts} p ON m.post_id = p.ID
             WHERE {$where}
             ORDER BY m.opportunity_score DESC, m.impressions DESC
             LIMIT %d OFFSET %d",
            $params
        ) );
    }

    public function count_opportunities( $args = array() ) {
        global $wpdb;

        $args = wp_parse_args( $args, array(
            'money_only' => false, 'search' => '',
            'show_snoozed' => false, 'ctr_gap_only' => false,
        ) );
        list( $where, $params ) = $this->opportunities_where( $args );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$wpdb->prefix}scso_metrics m
             INNER JOIN {$wpdb->posts} p ON m.post_id = p.ID
             WHERE {$where}",
            $params
        ) );
    }

    /**
     * Get previous position for a post.
     *
     * @since 1.2.0
     * @param int $post_id Post ID.
     * @return float|null Previous position or null if not found.
     */
    public function get_previous_position( $post_id ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT avg_position FROM {$wpdb->prefix}scso_metrics WHERE post_id = %d",
                absint( $post_id )
            )
        );

        return null !== $result ? (float) $result : null;
    }

    /**
     * Count positions that improved since last sync.
     *
     * @since 1.2.0
     * @return int
     */
    public function count_positions_improved() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}scso_metrics WHERE position_change > %f AND position_change IS NOT NULL",
                0.3
            )
        );
    }

    /**
     * Count positions that dropped since last sync.
     *
     * @since 1.2.0
     * @return int
     */
    public function count_positions_dropped() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}scso_metrics WHERE position_change < %f AND position_change IS NOT NULL",
                -0.3
            )
        );
    }

    /**
     * Get stats for dashboard.
     *
     * @return array
     */
    public function stats() {
        global $wpdb;

        $cached = wp_cache_get( 'scso_stats', 'scso' );
        if ( false !== $cached ) {
            return $cached;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $posts_with_traffic = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}scso_metrics WHERE impressions > %d",
                0
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $high_opportunity = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}scso_metrics WHERE opportunity_score >= %d",
                60
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total_keywords = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT keyword) FROM {$wpdb->prefix}scso_keywords"
        );

        $positions_improved = $this->count_positions_improved();
        $positions_dropped  = $this->count_positions_dropped();

        $last_synced = get_option( 'scso_last_sync_time', '' );

        if ( empty( $last_synced ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $last_synced = $wpdb->get_var(
                "SELECT MAX(last_synced) FROM {$wpdb->prefix}scso_metrics"
            );
        }

        $stats = array(
            'posts_with_traffic' => $posts_with_traffic,
            'high_opportunity'   => $high_opportunity,
            'total_keywords'     => $total_keywords,
            'positions_improved' => $positions_improved,
            'positions_dropped'  => $positions_dropped,
            'last_synced'        => $last_synced,
        );
        wp_cache_set( 'scso_stats', $stats, 'scso', 300 );
        return $stats;
    }

    /**
     * Mark post as updated.
     *
     * @param int $post_id Post ID.
     */
    public function mark_updated( $post_id ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $wpdb->prefix . 'scso_metrics',
            array( 'marked_updated' => 1 ),
            array( 'post_id' => absint( $post_id ) ),
            array( '%d' ),
            array( '%d' )
        );
    }

    /**
     * Snooze post for given days.
     *
     * @param int $post_id Post ID.
     * @param int $days    Days to snooze.
     */
    public function snooze( $post_id, $days = 30 ) {
        global $wpdb;

        $days         = absint( $days );
        $snooze_until = gmdate( 'Y-m-d H:i:s', strtotime( '+' . $days . ' days' ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $wpdb->prefix . 'scso_metrics',
            array( 'snoozed_until' => $snooze_until ),
            array( 'post_id' => absint( $post_id ) ),
            array( '%s' ),
            array( '%d' )
        );
    }

    /**
     * Unsnooze post.
     *
     * @param int $post_id Post ID.
     */
    public function unsnooze( $post_id ) {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $wpdb->prefix . 'scso_metrics',
            array( 'snoozed_until' => null ),
            array( 'post_id' => absint( $post_id ) ),
            array( null ),
            array( '%d' )
        );
    }

    /**
     * Delete all data for a post.
     *
     * @param int $post_id Post ID.
     */
    public function delete_post_data( $post_id ) {
        global $wpdb;

        $post_id = absint( $post_id );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete( $wpdb->prefix . 'scso_metrics', array( 'post_id' => $post_id ), array( '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete( $wpdb->prefix . 'scso_keywords', array( 'post_id' => $post_id ), array( '%d' ) );
    }

}