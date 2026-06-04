<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_Polls_Block {

	private static $instance = null;

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init',              array( $this, 'register_block' ) );
		add_action( 'template_redirect', array( $this, 'handle_form_post' ) );
	}

	// -------------------------------------------------------------------------
	// Block registration
	// -------------------------------------------------------------------------

	public function register_block() {
		register_block_type( 'lh-polls/poll', array(
			'attributes'      => array(
				'pollId' => array( 'type' => 'number', 'default' => 0 ),
			),
			'render_callback' => array( $this, 'render' ),
			'editor_script'   => 'lh-polls-block-editor',
			'editor_style'    => 'lh-polls-block-editor-style',
			'style'           => 'lh-polls-block-style',
		) );

		$this->register_assets();
	}

	private function register_assets() {
		$block_url = LH_POLLS_URL . 'blocks/lh-polls/';

		wp_register_script(
			'lh-polls-block-editor',
			$block_url . 'editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-editor', 'wp-components', 'wp-i18n', 'wp-api-fetch' ),
			LH_POLLS_VERSION,
			true
		);

		wp_register_style( 'lh-polls-block-style',        $block_url . 'style.css',  array(),                         LH_POLLS_VERSION );
		wp_register_style( 'lh-polls-block-editor-style', $block_url . 'editor.css', array( 'lh-polls-block-style' ), LH_POLLS_VERSION );
	}

	// -------------------------------------------------------------------------
	// Form handler — fires on template_redirect for any front-end page
	// -------------------------------------------------------------------------

	public function handle_form_post() {
		if ( 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		if ( empty( $_POST['lh_poll_action'] ) ) {
			return;
		}

		$action  = sanitize_key( $_POST['lh_poll_action'] );
		$poll_id = absint( $_POST['lh_poll_id'] ?? 0 );
		$redirect = esc_url_raw( wp_unslash( $_POST['lh_poll_redirect'] ?? '' ) );

		if ( ! $poll_id || ! $redirect ) {
			return;
		}

		if ( ! wp_verify_nonce( $_POST['lh_poll_nonce'] ?? '', 'lh_poll_' . $action . '_' . $poll_id ) ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'error' );
		}

		if ( ! is_user_logged_in() ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'error' );
		}

		$poll = get_post( $poll_id );
		if ( ! $poll || 'lh_poll' !== $poll->post_type ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'error' );
		}

		if ( ! LH_Polls_Post_Types::poll_is_open( $poll_id ) ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'closed' );
		}

		if ( 'vote' === $action ) {
			$this->process_vote( $poll_id, $redirect );
		} elseif ( 'change_vote' === $action ) {
			$this->process_change_vote( $poll_id, $redirect );
		}
	}

	private function process_vote( $poll_id, $redirect ) {
		$allow_multiple = get_post_meta( $poll_id, '_poll_allow_multiple', true );
		$user_id        = get_current_user_id();
		$comment_text   = sanitize_textarea_field( wp_unslash( $_POST['lh_poll_comment'] ?? '' ) );
		$option_ids     = array_filter( array_map( 'absint', (array) ( $_POST['option_ids'] ?? array() ) ) );

		if ( empty( $option_ids ) ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'invalid' );
		}

		if ( ! $allow_multiple ) {
			if ( count( $option_ids ) > 1 ) {
				$this->redirect_with_msg( $redirect, $poll_id, 'invalid' );
			}
			if ( LH_Polls_DB::user_voted_on_poll( $poll_id, $user_id ) ) {
				$this->redirect_with_msg( $redirect, $poll_id, 'already' );
			}
		}

		$valid_ids = LH_Polls_DB::get_option_ids( $poll_id );
		foreach ( $option_ids as $option_id ) {
			if ( ! in_array( $option_id, $valid_ids, true ) ) {
				$this->redirect_with_msg( $redirect, $poll_id, 'invalid' );
			}
			if ( LH_Polls_DB::user_voted_on_option( $option_id, $user_id ) ) {
				$this->redirect_with_msg( $redirect, $poll_id, 'already' );
			}
		}

		foreach ( $option_ids as $option_id ) {
			$result = LH_Polls_Comments::insert_vote( $poll_id, $option_id, $user_id, $comment_text );
			if ( is_wp_error( $result ) ) {
				$this->redirect_with_msg( $redirect, $poll_id, 'error' );
			}
		}

		$this->purge_cache( $poll_id, $redirect );
		$this->redirect_with_msg( $redirect, $poll_id, 'voted' );
	}

	private function process_change_vote( $poll_id, $redirect ) {
		$allow_multiple = get_post_meta( $poll_id, '_poll_allow_multiple', true );
		$user_id        = get_current_user_id();

		if ( $allow_multiple ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'error' );
		}

		$option_ids = array_filter( array_map( 'absint', (array) ( $_POST['option_ids'] ?? array() ) ) );
		if ( count( $option_ids ) !== 1 ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'invalid' );
		}

		$new_option_id = reset( $option_ids );
		$valid_ids     = LH_Polls_DB::get_option_ids( $poll_id );
		if ( ! in_array( $new_option_id, $valid_ids, true ) ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'invalid' );
		}

		$comment_text = sanitize_textarea_field( wp_unslash( $_POST['lh_poll_comment'] ?? '' ) );

		$old_comment_ids = LH_Polls_DB::delete_user_votes_for_poll( $poll_id, $user_id );
		foreach ( $old_comment_ids as $old_comment_id ) {
			wp_delete_comment( $old_comment_id, true );
		}

		$result = LH_Polls_Comments::insert_vote( $poll_id, $new_option_id, $user_id, $comment_text );
		if ( is_wp_error( $result ) ) {
			$this->redirect_with_msg( $redirect, $poll_id, 'error' );
		}

		$this->purge_cache( $poll_id, $redirect );
		$this->redirect_with_msg( $redirect, $poll_id, 'changed' );
	}

	// -------------------------------------------------------------------------
	// Render
	// -------------------------------------------------------------------------

	public function render( $attributes ) {
		$poll_id = isset( $attributes['pollId'] ) ? absint( $attributes['pollId'] ) : 0;
		if ( ! $poll_id ) {
			return '';
		}

		$poll = get_post( $poll_id );
		if ( ! $poll || 'lh_poll' !== $poll->post_type ) {
			return '';
		}
		// Only render published or closed polls — don't surface drafts
		if ( ! in_array( $poll->post_status, array( 'publish', LH_Polls_Post_Types::CLOSED_STATUS ), true ) ) {
			return '';
		}

		$options        = LH_Polls_DB::get_options( $poll_id );
		$is_open        = LH_Polls_Post_Types::poll_is_open( $poll_id );
		$allow_multiple = get_post_meta( $poll_id, '_poll_allow_multiple', true );
		$user_id        = get_current_user_id();
		$user_votes     = $user_id ? LH_Polls_DB::get_user_voted_option_ids( $poll_id, $user_id ) : array();
		$vote_counts    = LH_Polls_DB::get_vote_counts( $poll_id );
		$total_votes    = array_sum( $vote_counts );
		$has_voted      = ! empty( $user_votes );
		$can_change     = $has_voted && ! $allow_multiple && $is_open;
		$can_vote       = $user_id && $is_open && ! $has_voted;

		// Fetch existing comment text to pre-populate the comment field on change-vote
		$existing_comment = '';
		if ( $can_change && ! empty( $user_votes ) ) {
			global $wpdb;
			$vote_table = LH_Polls_DB::votes_table();
			$vote = $wpdb->get_row( $wpdb->prepare(
				"SELECT v.comment_id, c.comment_content
				 FROM {$vote_table} v
				 LEFT JOIN {$wpdb->comments} c ON c.comment_ID = v.comment_id
				 WHERE v.poll_id = %d AND v.user_id = %d
				 LIMIT 1",
				$poll_id,
				$user_id
			) );
			if ( $vote && $vote->comment_content ) {
				$existing_comment = $vote->comment_content;
			}
		}
		$show_inputs    = $can_vote || $can_change;
		$input_type     = $allow_multiple ? 'checkbox' : 'radio';
		$action         = $can_change ? 'change_vote' : 'vote';
		$redirect       = get_permalink() . '#lh-poll-' . $poll_id;

		ob_start();
		?>
		<div class="lh-poll wp-block-lh-polls-poll" id="lh-poll-<?php echo esc_attr( $poll_id ); ?>">
			<h3 class="lh-poll__title"><?php echo esc_html( $poll->post_title ); ?></h3>

			<?php
			if ( isset( $_GET['lh_poll_msg'] ) && isset( $_GET['lh_poll_id'] ) && absint( $_GET['lh_poll_id'] ) === $poll_id ) {
				$messages = array(
					'voted'   => __( 'Thanks for your vote!', 'lh-polls' ),
					'changed' => __( 'Your vote has been updated.', 'lh-polls' ),
					'already' => __( 'You have already voted for that option.', 'lh-polls' ),
					'closed'  => __( 'This poll is closed.', 'lh-polls' ),
					'invalid' => __( 'Invalid option selected.', 'lh-polls' ),
					'error'   => __( 'Something went wrong. Please try again.', 'lh-polls' ),
				);
				$msg  = $messages[ sanitize_key( $_GET['lh_poll_msg'] ) ] ?? '';
				$type = in_array( $_GET['lh_poll_msg'], array( 'voted', 'changed' ), true ) ? 'success' : 'error';
				if ( $msg ) {
					echo '<p class="lh-poll__message lh-poll__message--' . esc_attr( $type ) . '">' . esc_html( $msg ) . '</p>';
				}
			}
			?>

			<?php if ( ! $user_id ) : ?>
				<p class="lh-poll__notice">
					<?php printf(
						/* translators: %s: login link */
						esc_html__( 'Please %s to vote.', 'lh-polls' ),
						'<a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'log in', 'lh-polls' ) . '</a>'
					); ?>
				</p>
			<?php endif; ?>

			<?php if ( empty( $options ) ) : ?>
				<p class="lh-poll__notice"><?php esc_html_e( 'No options available.', 'lh-polls' ); ?></p>
			<?php else : ?>

				<?php if ( $show_inputs ) : ?>
				<form method="post" action="<?php echo esc_url( get_permalink() ); ?>#lh-poll-<?php echo esc_attr( $poll_id ); ?>" class="lh-poll__form">
					<input type="hidden" name="lh_poll_action"   value="<?php echo esc_attr( $action ); ?>" />
					<input type="hidden" name="lh_poll_id"       value="<?php echo esc_attr( $poll_id ); ?>" />
					<input type="hidden" name="lh_poll_redirect" value="<?php echo esc_attr( $redirect ); ?>" />
					<?php wp_nonce_field( 'lh_poll_' . $action . '_' . $poll_id, 'lh_poll_nonce' ); ?>
				<?php endif; ?>

				<ul class="lh-poll__options">
					<?php foreach ( $options as $option ) :
						$count      = isset( $vote_counts[ (int) $option->option_id ] ) ? $vote_counts[ (int) $option->option_id ] : 0;
						$percent    = $total_votes > 0 ? round( ( $count / $total_votes ) * 100 ) : 0;
						$voted_here = in_array( (int) $option->option_id, $user_votes, true );
					?>
					<li class="lh-poll__option<?php echo $voted_here ? ' lh-poll__option--voted' : ''; ?>">

						<?php if ( $show_inputs ) : ?>
							<label class="lh-poll__label">
								<input type="<?php echo esc_attr( $input_type ); ?>"
									name="option_ids[]"
									value="<?php echo esc_attr( $option->option_id ); ?>"
									class="lh-poll__input"
									<?php checked( $voted_here ); ?> />
								<?php echo esc_html( $option->label ); ?>
							</label>
						<?php else : ?>
							<span class="lh-poll__label"><?php echo esc_html( $option->label ); ?></span>
						<?php endif; ?>

						<div class="lh-poll__bar-wrap">
							<div class="lh-poll__bar" style="width:<?php echo esc_attr( $percent ); ?>%"></div>
						</div>
						<span class="lh-poll__count">
							<?php echo esc_html( sprintf(
								_n( '%1$s vote (%2$s%%)', '%1$s votes (%2$s%%)', $count, 'lh-polls' ),
								number_format_i18n( $count ),
								$percent
							) ); ?>
						</span>

					</li>
					<?php endforeach; ?>
				</ul>

				<?php if ( $show_inputs ) : ?>
					<div class="lh-poll__comment-wrap">
						<label for="lh-poll-comment-<?php echo esc_attr( $poll_id ); ?>" class="lh-poll__comment-label">
							<?php esc_html_e( 'Add a comment (optional)', 'lh-polls' ); ?>
						</label>
						<textarea id="lh-poll-comment-<?php echo esc_attr( $poll_id ); ?>"
							name="lh_poll_comment"
							class="lh-poll__comment" rows="2" maxlength="500"
							placeholder="<?php esc_attr_e( 'Share your thoughts…', 'lh-polls' ); ?>"><?php echo esc_textarea( $existing_comment ); ?></textarea>
					</div>
					<?php if ( $can_change && $existing_comment ) : ?>
					<script>
					( function() {
						var poll     = document.getElementById( 'lh-poll-<?php echo esc_js( (string) $poll_id ); ?>' );
						var textarea = document.getElementById( 'lh-poll-comment-<?php echo esc_js( (string) $poll_id ); ?>' );
						if ( ! poll || ! textarea ) return;
						var original   = <?php echo wp_json_encode( $existing_comment ); ?>;
						var voted_for  = <?php echo wp_json_encode( (string) ( $user_votes[0] ?? '' ) ); ?>;
						poll.querySelectorAll( '.lh-poll__input' ).forEach( function( input ) {
							input.addEventListener( 'change', function() {
								if ( ! input.checked ) return;
								textarea.value = ( input.value === voted_for ) ? original : '';
							} );
						} );
					} )();
					</script>
					<?php endif; ?>
					<button type="submit" class="lh-poll__submit wp-element-button">
						<?php echo $can_change ? esc_html__( 'Change vote', 'lh-polls' ) : esc_html__( 'Vote', 'lh-polls' ); ?>
					</button>
				</form>
				<?php endif; ?>

			<?php endif; ?>

			<?php if ( ! $is_open ) : ?>
				<p class="lh-poll__closed-notice">
					<?php esc_html_e( 'This poll is now closed.', 'lh-polls' ); ?>
				</p>
			<?php endif; ?>

			<p class="lh-poll__total">
				<?php echo esc_html( sprintf(
					_n( '%s vote total', '%s votes total', $total_votes, 'lh-polls' ),
					number_format_i18n( $total_votes )
				) ); ?>
			</p>

			<?php if ( current_user_can( 'edit_post', $poll_id ) ) : ?>
				<p class="lh-poll__edit-link">
					<a href="<?php echo esc_url( get_edit_post_link( $poll_id ) ); ?>">
						<?php esc_html_e( 'Edit poll', 'lh-polls' ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function purge_cache( $poll_id, $redirect ) {
		wp_update_post( array(
			'ID'                => $poll_id,
			'post_modified'     => current_time( 'mysql' ),
			'post_modified_gmt' => current_time( 'mysql', true ),
		) );
		$page_url = strtok( $redirect, '#' );
		do_action( 'litespeed_purge_url', $page_url );
	}

	private function redirect_with_msg( $redirect, $poll_id, $msg ) {
		$url = add_query_arg( array(
			'lh_poll_msg' => $msg,
			'lh_poll_id'  => $poll_id,
		), $redirect );
		wp_safe_redirect( $url );
		exit;
	}
}
