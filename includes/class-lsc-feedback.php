<?php
/**
 * Chat answer feedback: thumbs up / thumbs down and the report page.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saves one vote per answer and shows the report under Settings > Chat Feedback.
 */
class LSC_Feedback {

	/**
	 * Database version of the feedback table.
	 */
	const DB_VERSION = '1.0';

	/**
	 * Votes kept in the table. Older rows are removed when the table is full.
	 */
	const MAX_ROWS = 5000;

	/**
	 * Feedback table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lsc_feedback';
	}

	/**
	 * Create the feedback table when the plugin is activated.
	 */
	public static function install() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				token char(32) NOT NULL,
				question text NOT NULL,
				answer text NOT NULL,
				sources longtext NULL,
				helpful tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				voted_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY helpful (helpful),
				KEY voted_at (voted_at)
			) {$charset};"
		);
		update_option( 'lsc_db_version', self::DB_VERSION );
	}

	/**
	 * Create or update the table when the plugin code is newer than the table.
	 */
	public static function maybe_install() {
		if ( get_option( 'lsc_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
	}

	/**
	 * Add the report page under Settings.
	 */
	public static function menu() {
		add_options_page(
			'Chat Feedback',
			'Chat Feedback',
			'manage_options',
			'lsc-feedback',
			array( __CLASS__, 'page' )
		);
	}

	/**
	 * Signed token for one chat answer. The same question and answer always
	 * give the same token, so a vote is saved once per answer.
	 *
	 * @param string $question Question.
	 * @param string $answer   Answer.
	 * @param array  $sources  Sources.
	 * @return string 32 hex characters.
	 */
	public static function make_token( $question, $answer, $sources ) {
		$urls = array();
		foreach ( (array) $sources as $source ) {
			$urls[] = isset( $source['url'] ) ? (string) $source['url'] : '';
		}
		$data = $question . "\n" . $answer . "\n" . implode( "\n", $urls );
		return substr( hash_hmac( 'sha256', $data, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Save a vote for a chat answer.
	 *
	 * @param string $token   32 hex characters from the chat reply.
	 * @param int    $helpful 1 for thumbs up, 0 for thumbs down.
	 * @return true|WP_Error
	 */
	public static function save_vote( $token, $helpful ) {
		global $wpdb;

		if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $token ) ) {
			return new WP_Error( 'lsc_bad_token', 'Invalid feedback token.', array( 'status' => 400 ) );
		}
		$helpful = $helpful ? 1 : 0;
		$table   = self::table();
		$now     = current_time( 'mysql', true );

		// A visitor can vote only once for the same answer.
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, helpful FROM {$table} WHERE token = %s", $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing ) {
			return new WP_Error( 'lsc_already_voted', 'You already voted for this answer.', array( 'status' => 409 ) );
		}

		// The vote arrives right after the answer: keep the last question/answer
		// in a short-lived transient so the row has the text for the report.
		$last = get_transient( 'lsc_last_answer_' . $token );
		$row  = array(
			'token'      => $token,
			'question'   => is_array( $last ) && isset( $last['question'] ) ? (string) $last['question'] : '',
			'answer'     => is_array( $last ) && isset( $last['answer'] ) ? (string) $last['answer'] : '',
			'sources'    => is_array( $last ) && isset( $last['sources'] ) ? wp_json_encode( $last['sources'] ) : '[]',
			'helpful'    => $helpful,
			'created_at' => $now,
			'voted_at'   => $now,
		);

		$ok = $wpdb->insert( $table, $row, array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' ) );
		if ( ! $ok ) {
			return new WP_Error( 'lsc_db_error', 'Could not save your feedback. Please try again.', array( 'status' => 500 ) );
		}
		delete_transient( 'lsc_last_answer_' . $token );
		self::trim();
		return true;
	}

	/**
	 * Keep the table at most MAX_ROWS rows.
	 */
	private static function trim() {
		global $wpdb;
		$table = self::table();
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $count > self::MAX_ROWS ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY id ASC LIMIT %d", $count - self::MAX_ROWS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Report page: Settings > Chat Feedback.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$table = self::table();

		// Delete one row.
		if ( isset( $_POST['lsc_fb_delete'], $_POST['lsc_fb_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lsc_fb_nonce'] ) ), 'lsc_fb_delete' ) ) {
			$id = absint( $_POST['lsc_fb_delete'] );
			if ( $id ) {
				$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
				echo '<div class="notice notice-success"><p>Vote deleted.</p></div>';
			}
		}

		// Clear all votes.
		if ( isset( $_POST['lsc_fb_clear'], $_POST['lsc_fb_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lsc_fb_nonce'] ) ), 'lsc_fb_delete' ) ) {
			$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			echo '<div class="notice notice-success"><p>All votes deleted.</p></div>';
		}

		$total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$up      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE helpful = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$down    = $total - $up;
		$pct     = $total > 0 ? (int) round( $up * 100 / $total ) : 0;
		$rows    = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 300" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$nonce   = wp_create_nonce( 'lsc_fb_delete' );
		$dash    = admin_url( 'options-general.php?page=lsc-feedback' );

		// Questions that got the most "No" votes and worked questions that got "Yes".
		$failed = array();
		$worked = array();
		foreach ( (array) $rows as $row ) {
			$q = trim( $row->question );
			if ( '' === $q || '1' === (string) $row->helpful ) {
				if ( '' !== $q && '1' === (string) $row->helpful ) {
					$worked[ $q ] = ( isset( $worked[ $q ] ) ? $worked[ $q ] : 0 ) + 1;
				}
				continue;
			}
			$failed[ $q ] = ( isset( $failed[ $q ] ) ? $failed[ $q ] : 0 ) + 1;
		}
		arsort( $failed );
		arsort( $worked );
		$failed = array_slice( $failed, 0, 10, true );
		$worked = array_slice( $worked, 0, 10, true );

		?>
		<div class="wrap lsc-feedback">
			<h1>Chat Feedback</h1>
			<p>Every chat answer asks <em>Was this helpful?</em>. Votes show which questions failed and which source pages need better content.</p>

			<div class="lsc-fb-stats">
				<div class="lsc-fb-stat"><span class="lsc-fb-num"><?php echo (int) $total; ?></span><span class="lsc-fb-lab\">All votes</span></div>
				<div class="lsc-fb-stat lsc-fb-up"><span class="lsc-fb-num"><?php echo (int) $up; ?></span><span class="lsc-fb-lab">Helpful</span></div>
				<div class="lsc-fb-stat lsc-fb-down"><span class="lsc-fb-num"><?php echo (int) $down; ?></span><span class="lsc-fb-lab">Not helpful</span></div>
				<div class="lsc-fb-stat"><span class="lsc-fb-num"><?php echo (int) $pct; ?>%</span><span class="lsc-fb-lab">Helpful share</span></div>
			</div>

			<?php if ( $total > 0 ) : ?>
			<div class="lsc-fb-cols">
				<div class="lsc-fb-box">
					<h2>Questions that failed</h2>
					<?php if ( $failed ) : ?>
						<ul class="lsc-fb-list">
						<?php foreach ( $failed as $q => $n ) : ?>
							<li><span class="lsc-fb-bad"><?php echo (int) $n; ?> &times; No</span> <?php echo esc_html( $q ); ?></li>
						<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="lsc-fb-empty">No "No" votes yet.</p>
					<?php endif; ?>
				</div>
				<div class="lsc-fb-box">
					<h2>Questions that worked</h2>
					<?php if ( $worked ) : ?>
						<ul class="lsc-fb-list">
						<?php foreach ( $worked as $q => $n ) : ?>
							<li><span class="lsc-fb-good"><?php echo (int) $n; ?> &times; Yes</span> <?php echo esc_html( $q ); ?></li>
						<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="lsc-fb-empty">No "Yes" votes yet.</p>
					<?php endif; ?>
				</div>
			</div>

			<form method="post" action="<?php echo esc_url( $dash ); ?>" class="lsc-fb-clear" onsubmit="return confirm('Delete all votes? This cannot be undone.');">
				<input type="hidden" name="lsc_fb_nonce" value="<?php echo esc_attr( $nonce ); ?>">
				<button type="submit" name="lsc_fb_clear" value="1" class="button">Delete all votes</button>
			</form>

			<h2>All votes</h2>
			<table class="widefat striped lsc-fb-table">
				<thead>
					<tr>
						<th style="width:80px">Vote</th>
						<th>Question</th>
						<th>Answer</th>
						<th style="width:220px">Sources</th>
						<th style="width:140px">Time (UTC)</th>
						<th style="width:70px"></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<?php
					$sources = json_decode( (string) $row->sources, true );
					$sources = is_array( $sources ) ? $sources : array();
					?>
					<tr>
						<td><?php echo '1' === (string) $row->helpful ? '<span class="lsc-fb-good">Yes</span>' : '<span class="lsc-fb-bad">No</span>'; ?></td>
						<td><?php echo esc_html( $row->question ); ?></td>
						<td class="lsc-fb-answer"><?php echo esc_html( function_exists( 'mb_substr' ) ? mb_substr( $row->answer, 0, 400 ) : substr( $row->answer, 0, 400 ) ); ?><?php echo strlen( $row->answer ) > 400 ? '…' : ''; ?></td>
						<td>
							<?php foreach ( $sources as $s ) : ?>
								<?php if ( ! empty( $s['url'] ) ) : ?>
									<a href="<?php echo esc_url( $s['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( ! empty( $s['title'] ) ? $s['title'] : $s['url'] ); ?></a><br>
								<?php endif; ?>
							<?php endforeach; ?>
						</td>
						<td><?php echo esc_html( $row->voted_at ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( $dash ); ?>" onsubmit="return confirm('Delete this vote?');">
								<input type="hidden" name="lsc_fb_nonce" value="<?php echo esc_attr( $nonce ); ?>">
								<button type="submit" name="lsc_fb_delete" value="<?php echo (int) $row->id; ?>" class="button-link lsc-fb-del">Delete</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="6">No votes yet. Votes show here after visitors use the chat.</td></tr>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( count( (array) $rows ) >= 300 ) : ?>
				<p class="description">Showing the latest 300 votes.</p>
			<?php endif; ?>
			<?php else : ?>
				<p class="lsc-fb-empty">No votes yet. Votes show here after visitors use the chat.</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
