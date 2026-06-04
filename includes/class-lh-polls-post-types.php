<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_Polls_Post_Types {

	private static $instance = null;

	const CLOSED_STATUS = 'lh_poll_closed';

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init',                  array( $this, 'register_post_types' ) );
		add_action( 'add_meta_boxes',        array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post',             array( $this, 'save_poll_meta' ), 10, 2 );
		add_action( 'before_delete_post',    array( $this, 'before_delete_poll' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		add_filter( 'wp_insert_post_data',   array( $this, 'validate_poll_options' ), 10, 2 );
		add_action( 'admin_notices',         array( $this, 'poll_validation_notice' ) );

		// admin-post handlers
		add_action( 'admin_post_lh_poll_delete_vote', array( $this, 'handle_delete_vote' ) );
	}

	// -------------------------------------------------------------------------
	// Post type + status registration
	// -------------------------------------------------------------------------

	public function register_post_types() {
		register_post_status( self::CLOSED_STATUS, array(
			'label'                     => _x( 'Closed', 'poll status', 'lh-polls' ),
			'label_count'               => _n_noop(
				'Closed <span class="count">(%s)</span>',
				'Closed <span class="count">(%s)</span>',
				'lh-polls'
			),
			'public'                    => false,
			'publicly_queryable'        => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'exclude_from_search'       => true,
			// WP Statuses plugin compatibility — restrict to lh_poll only
			'post_type'                 => array( 'lh_poll' ),
		) );

		register_post_type( 'lh_poll', array(
			'labels' => array(
				'name'               => __( 'Polls', 'lh-polls' ),
				'singular_name'      => __( 'Poll', 'lh-polls' ),
				'add_new'            => __( 'Add New', 'lh-polls' ),
				'add_new_item'       => __( 'Add New Poll', 'lh-polls' ),
				'edit_item'          => __( 'Edit Poll', 'lh-polls' ),
				'new_item'           => __( 'New Poll', 'lh-polls' ),
				'search_items'       => __( 'Search Polls', 'lh-polls' ),
				'not_found'          => __( 'No polls found', 'lh-polls' ),
				'not_found_in_trash' => __( 'No polls found in Trash', 'lh-polls' ),
			),
			'public'             => false,
			'publicly_queryable' => false,
			'show_ui'            => true,
			'show_in_menu'       => true,
			'show_in_rest'       => true,
			'menu_icon'          => 'dashicons-chart-bar',
			'supports'           => array( 'title', 'revisions' ),
			'capability_type'    => 'post',
		) );
	}

	// -------------------------------------------------------------------------
	// Admin scripts — add Closed to publish metabox dropdown
	// -------------------------------------------------------------------------

	public function enqueue_admin_scripts( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'lh_poll' !== $screen->post_type ) {
			return;
		}

		$post_id        = absint( $_GET['post'] ?? 0 );
		$current_status = $post_id ? get_post_status( $post_id ) : 'draft';

		wp_register_script(
			'lh-polls-admin',
			LH_POLLS_URL . 'blocks/lh-polls/admin.js',
			array( 'jquery' ),
			LH_POLLS_VERSION,
			true
		);

		wp_localize_script( 'lh-polls-admin', 'lhPollsAdmin', array(
			'closedStatus' => self::CLOSED_STATUS,
			'closedLabel'  => _x( 'Closed', 'poll status', 'lh-polls' ),
			'currentStatus' => $current_status,
		) );

		wp_enqueue_script( 'lh-polls-admin' );
	}

	// -------------------------------------------------------------------------
	// Meta boxes
	// -------------------------------------------------------------------------

	public function add_meta_boxes() {
		add_meta_box(
			'lh_poll_settings',
			__( 'Poll Settings', 'lh-polls' ),
			array( $this, 'render_settings_metabox' ),
			'lh_poll',
			'side',
			'high'
		);

		add_meta_box(
			'lh_poll_options',
			__( 'Options', 'lh-polls' ),
			array( $this, 'render_options_metabox' ),
			'lh_poll',
			'normal',
			'high'
		);

		add_meta_box(
			'lh_poll_votes',
			__( 'Votes', 'lh-polls' ),
			array( $this, 'render_votes_metabox' ),
			'lh_poll',
			'normal',
			'default'
		);
	}

	// -------------------------------------------------------------------------
	// Settings metabox — allow multiple only, status handled by WP publish box
	// -------------------------------------------------------------------------

	public function render_settings_metabox( $post ) {
		wp_nonce_field( 'lh_poll_settings_nonce', 'lh_poll_settings_nonce' );
		$allow_multiple = get_post_meta( $post->ID, '_poll_allow_multiple', true );
		?>
		<p>
			<label>
				<input type="checkbox" name="lh_poll_allow_multiple" value="1" <?php checked( $allow_multiple, '1' ); ?> />
				<?php esc_html_e( 'Allow multiple choices', 'lh-polls' ); ?>
			</label>
		</p>
		<p class="description">
			<?php esc_html_e( 'To close a poll, set its status to Closed using the Status dropdown above.', 'lh-polls' ); ?>
		</p>
		<?php
	}

	public function save_poll_meta( $post_id, $post ) {
		if ( 'lh_poll' !== $post->post_type ) {
			return;
		}
		if ( ! isset( $_POST['lh_poll_settings_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( $_POST['lh_poll_settings_nonce'], 'lh_poll_settings_nonce' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// Save allow_multiple setting
		update_post_meta( $post_id, '_poll_allow_multiple', isset( $_POST['lh_poll_allow_multiple'] ) ? '1' : '0' );

		// Save options
		$options    = isset( $_POST['lh_poll_options'] ) ? (array) $_POST['lh_poll_options'] : array();
		$new_option = isset( $_POST['lh_poll_new_option'] ) ? sanitize_text_field( wp_unslash( $_POST['lh_poll_new_option'] ) ) : '';
		$menu_order = 0;

		foreach ( $options as $row ) {
			$option_id = absint( $row['option_id'] ?? 0 );
			$label     = sanitize_text_field( wp_unslash( $row['label'] ?? '' ) );
			$delete    = ! empty( $row['delete'] );

			if ( ! $option_id ) {
				continue;
			}
			if ( $delete ) {
				LH_Polls_DB::delete_option( $option_id );
				continue;
			}
			if ( $label ) {
				LH_Polls_DB::update_option( $option_id, $label, $menu_order );
				$menu_order++;
			}
		}

		if ( $new_option ) {
			LH_Polls_DB::insert_option( $post_id, $new_option, $menu_order );
		}

		// Add manual vote if submitted
		if ( isset( $_POST['lh_poll_add_vote_nonce'] ) &&
			wp_verify_nonce( $_POST['lh_poll_add_vote_nonce'], 'lh_poll_add_vote_' . $post_id ) &&
			isset( $_POST['lh_poll_add_vote'] ) ) {

			$vote_data      = (array) $_POST['lh_poll_add_vote'];
			$vote_option_id = absint( $vote_data['option_id'] ?? 0 );
			$vote_user_id   = absint( $vote_data['user_id'] ?? 0 );
			$vote_comment   = sanitize_textarea_field( wp_unslash( $vote_data['comment'] ?? '' ) );

			if ( $vote_option_id && $vote_user_id ) {
				if ( ! LH_Polls_DB::user_voted_on_option( $vote_option_id, $vote_user_id ) ) {
					LH_Polls_Comments::insert_vote( $post_id, $vote_option_id, $vote_user_id, $vote_comment );
				}
			}
		}
	}

	// -------------------------------------------------------------------------
	// Options metabox
	// -------------------------------------------------------------------------

	public function render_options_metabox( $post ) {
		$options     = LH_Polls_DB::get_options( $post->ID );
		$vote_counts = LH_Polls_DB::get_vote_counts( $post->ID );
		?>
		<p class="description" style="margin-bottom:0.75em;">
			<?php esc_html_e( 'Options are saved when you click Update Post.', 'lh-polls' ); ?>
		</p>
		<table class="widefat" id="lh-poll-options-table">
			<thead>
				<tr>
					<th style="width:2em;"><?php esc_html_e( '#', 'lh-polls' ); ?></th>
					<th><?php esc_html_e( 'Label', 'lh-polls' ); ?></th>
					<th style="width:6em;"><?php esc_html_e( 'Votes', 'lh-polls' ); ?></th>
					<th style="width:5em;"></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( $options ) :
					foreach ( $options as $i => $option ) :
						$votes = isset( $vote_counts[ (int) $option->option_id ] ) ? $vote_counts[ (int) $option->option_id ] : 0;
				?>
				<tr>
					<td><?php echo absint( $i + 1 ); ?></td>
					<td>
						<input type="hidden" name="lh_poll_options[<?php echo esc_attr( $i ); ?>][option_id]"
							value="<?php echo esc_attr( $option->option_id ); ?>" />
						<input type="text" name="lh_poll_options[<?php echo esc_attr( $i ); ?>][label]"
							value="<?php echo esc_attr( $option->label ); ?>"
							class="widefat" />
					</td>
					<td><?php echo absint( $votes ); ?></td>
					<td>
						<?php if ( 0 === $votes ) : ?>
							<label style="color:#b32d2e;">
								<input type="checkbox" name="lh_poll_options[<?php echo esc_attr( $i ); ?>][delete]" value="1" />
								<?php esc_html_e( 'Delete', 'lh-polls' ); ?>
							</label>
						<?php else : ?>
							<em style="color:#646970;"><?php esc_html_e( 'Has votes', 'lh-polls' ); ?></em>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; else : ?>
				<tr><td colspan="4"><em><?php esc_html_e( 'No options yet.', 'lh-polls' ); ?></em></td></tr>
				<?php endif; ?>
			</tbody>
			<tfoot>
				<tr>
					<td colspan="4">
						<strong><?php esc_html_e( 'New option:', 'lh-polls' ); ?></strong>
						<input type="text" name="lh_poll_new_option" value="" style="width:60%;"
							placeholder="<?php esc_attr_e( 'Option label', 'lh-polls' ); ?>" />
					</td>
				</tr>
			</tfoot>
		</table>
		<?php
	}

	// -------------------------------------------------------------------------
	// Votes metabox
	// -------------------------------------------------------------------------

	public function render_votes_metabox( $post ) {
		if ( isset( $_GET['lh_vote_action'] ) ) {
			$action_key = sanitize_key( $_GET['lh_vote_action'] );
			$type = in_array( $action_key, array( 'error', 'already_voted', 'no_user' ), true ) ? 'error' : 'success';
			$messages = array(
				'deleted'       => __( 'Vote deleted.', 'lh-polls' ),
				'added'         => __( 'Vote added.', 'lh-polls' ),
				'changed'       => __( 'Vote changed.', 'lh-polls' ),
				'error'         => __( 'Action failed. Please try again.', 'lh-polls' ),
				'already_voted' => __( 'That user has already voted for that option.', 'lh-polls' ),
				'no_user'       => __( 'Please select a user.', 'lh-polls' ),
			);
			$msg = $messages[ $action_key ] ?? '';
			if ( $msg ) {
				echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( $msg ) . '</p></div>';
			}
		}

		$options      = LH_Polls_DB::get_options( $post->ID );
		$vote_counts  = LH_Polls_DB::get_vote_counts( $post->ID );
		$total_votes  = array_sum( $vote_counts );
		$redirect_url = get_edit_post_link( $post->ID, 'url' );

		echo '<p><strong>' . esc_html( sprintf(
			_n( '%s vote total', '%s votes total', $total_votes, 'lh-polls' ),
			number_format_i18n( $total_votes )
		) ) . '</strong></p>';

		if ( empty( $options ) ) {
			echo '<p>' . esc_html__( 'Add options before votes can be recorded.', 'lh-polls' ) . '</p>';
			return;
		}

		foreach ( $options as $option ) {
			$option_votes = LH_Polls_DB::get_votes_for_option( $option->option_id );
			$count        = isset( $vote_counts[ (int) $option->option_id ] ) ? $vote_counts[ (int) $option->option_id ] : 0;
			?>
			<h4 style="margin-bottom:0.25em;">
				<?php echo esc_html( $option->label ); ?>
				<span style="font-weight:normal;color:#646970;">
					&mdash; <?php echo esc_html( sprintf( _n( '%s vote', '%s votes', $count, 'lh-polls' ), number_format_i18n( $count ) ) ); ?>
				</span>
			</h4>

			<?php if ( $option_votes ) : ?>
				<table class="widefat striped" style="margin-bottom:1em;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Voter', 'lh-polls' ); ?></th>
							<th><?php esc_html_e( 'Comment', 'lh-polls' ); ?></th>
							<th><?php esc_html_e( 'Date', 'lh-polls' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $option_votes as $vote ) :
							$user       = get_userdata( $vote->user_id );
							$delete_url = wp_nonce_url(
								add_query_arg( array(
									'action'     => 'lh_poll_delete_vote',
									'comment_id' => $vote->comment_id,
									'poll_id'    => $post->ID,
									'redirect'   => urlencode( $redirect_url ),
								), admin_url( 'admin-post.php' ) ),
								'lh_poll_delete_vote_' . $vote->comment_id
							);
						?>
						<tr>
							<td>
								<?php if ( $user ) : ?>
									<a href="<?php echo esc_url( get_edit_user_link( $user->ID ) ); ?>">
										<?php echo esc_html( $user->display_name ); ?>
									</a>
								<?php else : ?>
									<?php esc_html_e( 'Unknown user', 'lh-polls' ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $vote->comment_content ?: '—' ); ?></td>
							<td><?php echo esc_html( $vote->voted_at ); ?></td>
							<td>
								<a href="<?php echo esc_url( $delete_url ); ?>"
								   onclick="return confirm('<?php esc_attr_e( 'Delete this vote?', 'lh-polls' ); ?>');"
								   style="color:#b32d2e;">
									<?php esc_html_e( 'Delete', 'lh-polls' ); ?>
								</a>
							</td>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p style="color:#646970;margin-bottom:1em;"><em><?php esc_html_e( 'No votes for this option.', 'lh-polls' ); ?></em></p>
			<?php endif; ?>
			<?php
		}
		?>

		<hr>
		<h4><?php esc_html_e( 'Add Vote Manually', 'lh-polls' ); ?></h4>
		<p class="description"><?php esc_html_e( 'Fill in and click Update Post to add a vote.', 'lh-polls' ); ?></p>
		<?php wp_nonce_field( 'lh_poll_add_vote_' . $post->ID, 'lh_poll_add_vote_nonce' ); ?>
		<table class="form-table" style="margin-top:0;">
			<tr>
				<th scope="row"><label for="lh_vote_option"><?php esc_html_e( 'Option', 'lh-polls' ); ?></label></th>
				<td>
					<select name="lh_poll_add_vote[option_id]" id="lh_vote_option">
						<option value="0"><?php esc_html_e( '— Select an option —', 'lh-polls' ); ?></option>
						<?php foreach ( $options as $option ) : ?>
							<option value="<?php echo esc_attr( $option->option_id ); ?>">
								<?php echo esc_html( $option->label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="lh_vote_user"><?php esc_html_e( 'User', 'lh-polls' ); ?></label></th>
				<td>
					<?php wp_dropdown_users( array(
						'name'              => 'lh_poll_add_vote[user_id]',
						'id'                => 'lh_vote_user',
						'show_option_none'  => __( '— Select a user —', 'lh-polls' ),
						'option_none_value' => '0',
						'selected'          => 0,
					) ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="lh_vote_comment"><?php esc_html_e( 'Comment', 'lh-polls' ); ?></label></th>
				<td>
					<textarea name="lh_poll_add_vote[comment]" id="lh_vote_comment" rows="2" cols="40" maxlength="500"
						placeholder="<?php esc_attr_e( 'Optional', 'lh-polls' ); ?>"></textarea>
				</td>
			</tr>
		</table>
		<?php
	}

	// -------------------------------------------------------------------------
	// Vote admin-post handlers
	// -------------------------------------------------------------------------

	public function handle_delete_vote() {
		$comment_id = isset( $_GET['comment_id'] ) ? absint( $_GET['comment_id'] ) : 0;
		$poll_id    = isset( $_GET['poll_id'] )    ? absint( $_GET['poll_id'] )    : 0;
		$redirect   = isset( $_GET['redirect'] )   ? esc_url_raw( urldecode( $_GET['redirect'] ) ) : '';

		if ( ! $comment_id || ! $poll_id || ! $redirect ) {
			wp_die( esc_html__( 'Invalid request.', 'lh-polls' ) );
		}
		if ( ! wp_verify_nonce( $_GET['_wpnonce'], 'lh_poll_delete_vote_' . $comment_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'lh-polls' ) );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'lh-polls' ) );
		}

		LH_Polls_DB::delete_vote_by_comment( $comment_id );
		wp_delete_comment( $comment_id, true );

		wp_safe_redirect( add_query_arg( 'lh_vote_action', 'deleted', $redirect ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Cleanup on poll deletion
	// -------------------------------------------------------------------------

	public function before_delete_poll( $post_id ) {
		if ( 'lh_poll' !== get_post_type( $post_id ) ) {
			return;
		}
		$option_ids = LH_Polls_DB::get_option_ids( $post_id );
		foreach ( $option_ids as $option_id ) {
			LH_Polls_DB::delete_option( $option_id );
		}
		LH_Polls_DB::flush_poll_cache( $post_id );
	}

	// -------------------------------------------------------------------------
	// Validation
	// -------------------------------------------------------------------------

	/**
	 * Prevent publishing a poll with fewer than two options.
	 * Forces post_status back to draft and stores a transient notice.
	 */
	public function validate_poll_options( $data, $postarr ) {
		if ( 'lh_poll' !== $data['post_type'] ) {
			return $data;
		}

		// Only intercept publish and lh_poll_closed transitions
		if ( ! in_array( $data['post_status'], array( 'publish', self::CLOSED_STATUS ), true ) ) {
			return $data;
		}

		$post_id = absint( $postarr['ID'] ?? 0 );
		if ( ! $post_id ) {
			return $data;
		}

		// Count options after accounting for pending deletes in this save
		// We check DB count — save_poll_meta runs on save_post (priority 10)
		// and wp_insert_post_data fires before that, so we count existing
		// options plus any new one being added minus any being deleted.
		$existing    = LH_Polls_DB::get_option_ids( $post_id );
		$submitted   = isset( $_POST['lh_poll_options'] ) ? (array) $_POST['lh_poll_options'] : array();
		$new_option  = isset( $_POST['lh_poll_new_option'] ) ? sanitize_text_field( wp_unslash( $_POST['lh_poll_new_option'] ) ) : '';

		$count = count( $existing );
		foreach ( $submitted as $row ) {
			if ( ! empty( $row['delete'] ) && absint( $row['option_id'] ?? 0 ) ) {
				$count--;
			}
		}
		if ( $new_option ) {
			$count++;
		}

		if ( $count < 2 ) {
			// Force back to draft and store a notice
			$data['post_status'] = 'draft';
			set_transient( 'lh_polls_validation_' . $post_id, 'min_options', 30 );
		}

		return $data;
	}

	/**
	 * Show admin notice if a poll was forced back to draft due to validation.
	 */
	public function poll_validation_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'lh_poll' !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}

		$post_id = absint( $_GET['post'] ?? 0 );
		if ( ! $post_id ) {
			return;
		}

		$notice = get_transient( 'lh_polls_validation_' . $post_id );
		if ( ! $notice ) {
			return;
		}

		delete_transient( 'lh_polls_validation_' . $post_id );

		if ( 'min_options' === $notice ) {
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'This poll needs at least two options before it can be published. Status has been set back to Draft.', 'lh-polls' ) .
				'</p></div>';
		}
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Check whether a poll is open (accepting votes).
	 * A poll is open only when its post_status is publish.
	 *
	 * @param int $poll_id
	 * @return bool
	 */
	public static function poll_is_open( $poll_id ) {
		return 'publish' === get_post_status( $poll_id );
	}
}
