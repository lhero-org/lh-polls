<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_Polls_Comments {

	private static $instance = null;

	const COMMENT_TYPE = 'lh_vote';

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Exclude vote comments from standard queries and feeds
		add_filter( 'comments_clauses',    array( $this, 'exclude_votes_from_queries' ), 10, 2 );
		add_filter( 'comment_feed_where',  array( $this, 'exclude_votes_from_feed' ) );
		add_filter( 'get_comments_number', array( $this, 'exclude_votes_from_count' ), 10, 2 );

		// Keep vote row in sync when a comment is deleted via WP UI
		add_action( 'deleted_comment', array( $this, 'on_comment_deleted' ) );
	}

	/**
	 * Exclude lh_vote comments from all standard WP_Comment_Query calls
	 * unless the query explicitly requests them.
	 */
	public function exclude_votes_from_queries( $clauses, $query ) {
		if ( self::COMMENT_TYPE === $query->query_vars['type'] ) {
			return $clauses;
		}
		if ( empty( $query->query_vars['type'] ) ) {
			$clauses['where'] .= " AND comment_type != '" . self::COMMENT_TYPE . "'";
		}
		return $clauses;
	}

	/**
	 * Exclude vote comments from feeds.
	 */
	public function exclude_votes_from_feed( $where ) {
		return $where . " AND comment_type != '" . self::COMMENT_TYPE . "'";
	}

	/**
	 * Exclude vote comments from displayed comment counts on non-poll posts.
	 */
	public function exclude_votes_from_count( $count, $post_id ) {
		if ( 'lh_poll' === get_post_type( $post_id ) ) {
			return $count; // comment_count on polls = total votes — correct
		}
		return $count;
	}

	/**
	 * When a vote comment is deleted via WP UI (e.g. comments screen),
	 * clean up the corresponding vote row.
	 *
	 * @param int $comment_id
	 */
	public function on_comment_deleted( $comment_id ) {
		LH_Polls_DB::delete_vote_by_comment( $comment_id );
	}

	/**
	 * Insert a vote: creates the comment and the vote row atomically.
	 * Returns vote_id on success, WP_Error on failure.
	 *
	 * @param int    $poll_id
	 * @param int    $option_id
	 * @param int    $user_id
	 * @param string $comment_text
	 * @return int|WP_Error
	 */
	public static function insert_vote( $poll_id, $option_id, $user_id, $comment_text = '' ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'invalid_user', __( 'Invalid user.', 'lh-polls' ) );
		}

		// Insert the comment first
		$comment_id = wp_insert_comment( array(
			'comment_post_ID'      => absint( $poll_id ),
			'comment_author'       => $user->display_name,
			'comment_author_email' => $user->user_email,
			'comment_author_url'   => '',
			'comment_content'      => sanitize_textarea_field( $comment_text ),
			'comment_type'         => self::COMMENT_TYPE,
			'comment_approved'     => 1,
			'user_id'              => $user_id,
		) );

		if ( ! $comment_id ) {
			return new WP_Error( 'comment_failed', __( 'Could not create vote comment.', 'lh-polls' ) );
		}

		// Insert the vote row
		$vote_id = LH_Polls_DB::insert_vote( $poll_id, $option_id, $user_id, $comment_id );

		if ( ! $vote_id ) {
			// Vote insert failed (likely unique constraint) — roll back the comment
			wp_delete_comment( $comment_id, true );
			return new WP_Error( 'vote_failed', __( 'Could not record vote. You may have already voted for this option.', 'lh-polls' ) );
		}

		return $vote_id;
	}
}
