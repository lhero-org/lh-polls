<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_Polls_DB {

	private static $instance = null;

	const DB_VERSION    = '1.0.0';
	const CACHE_TTL     = DAY_IN_SECONDS;

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->maybe_upgrade();
		add_action( 'wpmu_new_blog', array( $this, 'new_blog' ) );
	}

	// -------------------------------------------------------------------------
	// Table name helpers
	// -------------------------------------------------------------------------

	public static function options_table() {
		global $wpdb;
		return $wpdb->prefix . 'lh_poll_options';
	}

	public static function votes_table() {
		global $wpdb;
		return $wpdb->prefix . 'lh_poll_votes';
	}

	// -------------------------------------------------------------------------
	// Cache key helpers
	// -------------------------------------------------------------------------

	private static function key_options( $poll_id ) {
		return 'lh_polls_options_' . (int) $poll_id;
	}

	private static function key_option_ids( $poll_id ) {
		return 'lh_polls_option_ids_' . (int) $poll_id;
	}

	private static function key_vote_counts( $poll_id ) {
		return 'lh_polls_counts_' . (int) $poll_id;
	}

	private static function key_votes_for_option( $option_id ) {
		return 'lh_polls_option_votes_' . (int) $option_id;
	}

	private static function key_user_voted_on_poll( $poll_id, $user_id ) {
		return 'lh_polls_uvp_' . (int) $poll_id . '_' . (int) $user_id;
	}

	private static function key_user_voted_option_ids( $poll_id, $user_id ) {
		return 'lh_polls_uvoi_' . (int) $poll_id . '_' . (int) $user_id;
	}

	private static function key_user_voted_on_option( $option_id, $user_id ) {
		return 'lh_polls_uvo_' . (int) $option_id . '_' . (int) $user_id;
	}

	// -------------------------------------------------------------------------
	// Cache flush
	// -------------------------------------------------------------------------

	/**
	 * Flush all cached data for a poll.
	 * Called after any vote insert, delete, or change.
	 *
	 * @param int $poll_id
	 * @param int $user_id  The user whose per-user cache should also be cleared.
	 */
	public static function flush_poll_cache( $poll_id, $user_id = 0 ) {
		$poll_id = (int) $poll_id;

		// Poll-level keys
		delete_transient( self::key_options( $poll_id ) );
		delete_transient( self::key_option_ids( $poll_id ) );
		delete_transient( self::key_vote_counts( $poll_id ) );

		// Option-level keys — fetch option IDs directly from DB to avoid stale cache
		global $wpdb;
		$option_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_id FROM " . self::options_table() . " WHERE poll_id = %d",
			$poll_id
		) );
		foreach ( $option_ids as $option_id ) {
			delete_transient( self::key_votes_for_option( $option_id ) );
			if ( $user_id ) {
				delete_transient( self::key_user_voted_on_option( $option_id, $user_id ) );
			}
		}

		// Per-user poll-level keys
		if ( $user_id ) {
			delete_transient( self::key_user_voted_on_poll( $poll_id, $user_id ) );
			delete_transient( self::key_user_voted_option_ids( $poll_id, $user_id ) );
		}
	}

	// -------------------------------------------------------------------------
	// Schema install / upgrade
	// -------------------------------------------------------------------------

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		$options_sql = "CREATE TABLE " . self::options_table() . " (
			option_id  BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			poll_id    BIGINT(20) UNSIGNED NOT NULL,
			label      VARCHAR(255)        NOT NULL DEFAULT '',
			menu_order INT(11)             NOT NULL DEFAULT 0,
			PRIMARY KEY (option_id),
			KEY poll_id (poll_id)
		) $charset;";

		$votes_sql = "CREATE TABLE " . self::votes_table() . " (
			vote_id    BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			poll_id    BIGINT(20) UNSIGNED NOT NULL,
			option_id  BIGINT(20) UNSIGNED NOT NULL,
			user_id    BIGINT(20) UNSIGNED NOT NULL,
			comment_id BIGINT(20) UNSIGNED NOT NULL,
			voted_at   DATETIME            NOT NULL,
			PRIMARY KEY (vote_id),
			UNIQUE KEY option_user (option_id, user_id),
			KEY poll_id (poll_id),
			KEY poll_user (poll_id, user_id)
		) $charset;";

		dbDelta( $options_sql );
		dbDelta( $votes_sql );

		update_option( 'lh_polls_db_version', self::DB_VERSION );
	}

	public function maybe_upgrade() {
		if ( get_option( 'lh_polls_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public function new_blog( $blog_id ) {
		switch_to_blog( $blog_id );
		self::install();
		restore_current_blog();
	}

	// -------------------------------------------------------------------------
	// Options
	// -------------------------------------------------------------------------

	/**
	 * Get all options for a poll, ordered by menu_order.
	 */
	public static function get_options( $poll_id ) {
		$poll_id = (int) $poll_id;
		$key     = self::key_options( $poll_id );
		$cached  = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$results = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM " . self::options_table() . " WHERE poll_id = %d ORDER BY menu_order ASC, option_id ASC",
			$poll_id
		) );

		set_transient( $key, $results, self::CACHE_TTL );
		return $results;
	}

	/**
	 * Get a single option row. Not cached — admin use only.
	 */
	public static function get_option( $option_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::options_table() . " WHERE option_id = %d",
			$option_id
		) );
	}

	/**
	 * Insert a new option. Flushes poll cache.
	 */
	public static function insert_option( $poll_id, $label, $menu_order = 0 ) {
		global $wpdb;
		$inserted = $wpdb->insert(
			self::options_table(),
			array(
				'poll_id'    => absint( $poll_id ),
				'label'      => sanitize_text_field( $label ),
				'menu_order' => absint( $menu_order ),
			),
			array( '%d', '%s', '%d' )
		);
		if ( $inserted ) {
			self::flush_poll_cache( $poll_id );
			return (int) $wpdb->insert_id;
		}
		return false;
	}

	/**
	 * Update an option. Flushes poll cache.
	 */
	public static function update_option( $option_id, $label, $menu_order = 0 ) {
		global $wpdb;
		$option = self::get_option( $option_id );
		$result = (bool) $wpdb->update(
			self::options_table(),
			array(
				'label'      => sanitize_text_field( $label ),
				'menu_order' => absint( $menu_order ),
			),
			array( 'option_id' => absint( $option_id ) ),
			array( '%s', '%d' ),
			array( '%d' )
		);
		if ( $result && $option ) {
			self::flush_poll_cache( $option->poll_id );
		}
		return $result;
	}

	/**
	 * Delete an option and all its votes. Flushes poll cache.
	 */
	public static function delete_option( $option_id ) {
		global $wpdb;
		$option = self::get_option( $option_id );

		// Fetch comment IDs linked to this option's votes before deleting
		$comment_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT comment_id FROM " . self::votes_table() . " WHERE option_id = %d",
			absint( $option_id )
		) );

		// Delete vote rows for this option
		$wpdb->delete( self::votes_table(), array( 'option_id' => absint( $option_id ) ), array( '%d' ) );

		// Delete the linked comments
		foreach ( $comment_ids as $comment_id ) {
			wp_delete_comment( (int) $comment_id, true );
		}

		// Delete the option row
		$wpdb->delete( self::options_table(), array( 'option_id' => absint( $option_id ) ), array( '%d' ) );

		if ( $option ) {
			self::flush_poll_cache( $option->poll_id );
		}
	}

	/**
	 * Get all option IDs for a poll.
	 */
	public static function get_option_ids( $poll_id ) {
		$poll_id = (int) $poll_id;
		$key     = self::key_option_ids( $poll_id );
		$cached  = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_id FROM " . self::options_table() . " WHERE poll_id = %d",
			$poll_id
		) );
		$ids = array_map( 'intval', $ids );

		set_transient( $key, $ids, self::CACHE_TTL );
		return $ids;
	}

	// -------------------------------------------------------------------------
	// Votes
	// -------------------------------------------------------------------------

	/**
	 * Insert a vote row. Flushes poll cache.
	 */
	public static function insert_vote( $poll_id, $option_id, $user_id, $comment_id ) {
		global $wpdb;
		$inserted = $wpdb->insert(
			self::votes_table(),
			array(
				'poll_id'    => absint( $poll_id ),
				'option_id'  => absint( $option_id ),
				'user_id'    => absint( $user_id ),
				'comment_id' => absint( $comment_id ),
				'voted_at'   => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%d', '%d', '%s' )
		);
		if ( $inserted ) {
			self::flush_poll_cache( $poll_id, $user_id );
			return (int) $wpdb->insert_id;
		}
		return false;
	}

	/**
	 * Delete a vote row by comment ID. Flushes poll cache.
	 */
	public static function delete_vote_by_comment( $comment_id ) {
		global $wpdb;
		$vote = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::votes_table() . " WHERE comment_id = %d",
			$comment_id
		) );
		$result = (bool) $wpdb->delete(
			self::votes_table(),
			array( 'comment_id' => absint( $comment_id ) ),
			array( '%d' )
		);
		if ( $result && $vote ) {
			self::flush_poll_cache( $vote->poll_id, $vote->user_id );
		}
		return $result;
	}

	/**
	 * Delete all vote rows for a poll.
	 */
	public static function delete_votes_for_poll( $poll_id ) {
		global $wpdb;
		$wpdb->delete( self::votes_table(), array( 'poll_id' => absint( $poll_id ) ), array( '%d' ) );
		self::flush_poll_cache( $poll_id );
	}

	/**
	 * Delete all vote rows for a user on a poll, returning comment IDs. Flushes poll cache.
	 */
	public static function delete_user_votes_for_poll( $poll_id, $user_id ) {
		global $wpdb;
		$comment_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT comment_id FROM " . self::votes_table() . " WHERE poll_id = %d AND user_id = %d",
			$poll_id,
			$user_id
		) );
		if ( $comment_ids ) {
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM " . self::votes_table() . " WHERE poll_id = %d AND user_id = %d",
				$poll_id,
				$user_id
			) );
			self::flush_poll_cache( $poll_id, $user_id );
		}
		return array_map( 'intval', $comment_ids );
	}

	/**
	 * Check whether a user has voted on a specific option.
	 */
	public static function user_voted_on_option( $option_id, $user_id ) {
		$option_id = (int) $option_id;
		$user_id   = (int) $user_id;
		$key       = self::key_user_voted_on_option( $option_id, $user_id );
		$cached    = get_transient( $key );
		if ( false !== $cached ) {
			return (bool) $cached;
		}

		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . self::votes_table() . " WHERE option_id = %d AND user_id = %d",
			$option_id,
			$user_id
		) );
		$result = $count > 0;

		set_transient( $key, (int) $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * Check whether a user has voted on any option of a poll.
	 */
	public static function user_voted_on_poll( $poll_id, $user_id ) {
		$poll_id = (int) $poll_id;
		$user_id = (int) $user_id;
		$key     = self::key_user_voted_on_poll( $poll_id, $user_id );
		$cached  = get_transient( $key );
		if ( false !== $cached ) {
			return (bool) $cached;
		}

		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM " . self::votes_table() . " WHERE poll_id = %d AND user_id = %d",
			$poll_id,
			$user_id
		) );
		$result = $count > 0;

		set_transient( $key, (int) $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * Get option IDs the user has voted on for a poll.
	 */
	public static function get_user_voted_option_ids( $poll_id, $user_id ) {
		$poll_id = (int) $poll_id;
		$user_id = (int) $user_id;
		$key     = self::key_user_voted_option_ids( $poll_id, $user_id );
		$cached  = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_id FROM " . self::votes_table() . " WHERE poll_id = %d AND user_id = %d",
			$poll_id,
			$user_id
		) );
		$ids = array_map( 'intval', $ids );

		set_transient( $key, $ids, self::CACHE_TTL );
		return $ids;
	}

	/**
	 * Get all vote rows for a poll option, with comment data joined.
	 */
	public static function get_votes_for_option( $option_id ) {
		$option_id = (int) $option_id;
		$key       = self::key_votes_for_option( $option_id );
		$cached    = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$results = $wpdb->get_results( $wpdb->prepare(
			"SELECT v.*, c.comment_content, c.comment_date
			 FROM " . self::votes_table() . " v
			 LEFT JOIN {$wpdb->comments} c ON c.comment_ID = v.comment_id
			 WHERE v.option_id = %d
			 ORDER BY v.voted_at DESC
			 LIMIT 50",
			$option_id
		) );

		set_transient( $key, $results, self::CACHE_TTL );
		return $results;
	}

	/**
	 * Get vote counts keyed by option_id for a poll.
	 */
	public static function get_vote_counts( $poll_id ) {
		$poll_id = (int) $poll_id;
		$key     = self::key_vote_counts( $poll_id );
		$cached  = get_transient( $key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_id, COUNT(*) AS cnt FROM " . self::votes_table() . " WHERE poll_id = %d GROUP BY option_id",
			$poll_id
		) );
		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row->option_id ] = (int) $row->cnt;
		}

		set_transient( $key, $counts, self::CACHE_TTL );
		return $counts;
	}

	/**
	 * Get the vote row for a user on a specific option. Not cached — admin use only.
	 */
	public static function get_vote( $option_id, $user_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM " . self::votes_table() . " WHERE option_id = %d AND user_id = %d",
			$option_id,
			$user_id
		) );
	}

	/**
	 * Get all vote rows for a user on a poll. Not cached — used in write paths only.
	 */
	public static function get_user_votes_for_poll( $poll_id, $user_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM " . self::votes_table() . " WHERE poll_id = %d AND user_id = %d",
			$poll_id,
			$user_id
		) );
	}
}
