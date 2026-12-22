<?php
/**
 * Answer feedback ("Was this helpful?") and the wp-admin feedback report.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores thumbs up / thumbs down votes in a database table and shows them in wp-admin.
 */
class LSC_Feedback {

	/**
	 * Database schema version.
	 */
	const DB_VERSION = '1';

	/**
	 * How long a vote token stays valid, in seconds (7 days).
	 */
	const TOKEN_TTL = 604800;

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lsc_feedback';
	}

	/**
	 * Create the table when the schema version is not current yet.
	 */
	public static function maybe_install() {
		if ( get_option( 'lsc_db_version' ) === self::DB_VERSION ) {
			return;
		}
		self::install();
	}

	/**
	 * Create or update the feedback table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			question text NOT NULL,
			answer mediumtext NOT NULL,
			sources longtext NULL,
			helpful tinyint(1) NOT NULL DEFAULT 0,
			token_hash char(64) NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY helpful (helpful),
			KEY created_at (created_at)
		) $charset;";

		dbDelta( $sql );
		update_option( 'lsc_db_version', self::DB_VERSION );
	}

	/**
	 * Base64url encode.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function b64url_encode( $value ) {
		return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' );
	}

	/**
	 * Base64url decode.
	 *
	 * @param string $value Encoded value.
	 * @return string
	 */
	private static function b64url_decode( $value ) {
		$value = (string) $value;
		$pad   = strlen( $value ) % 4;
		if ( $pad ) {
			$value .= str_repeat( '=', 4 - $pad );
		}
		return (string) base64_decode( strtr( $value, '-_', '+/' ) );
	}

	/**
	 * Make a signed token for one answer. The visitor sends it back with the vote.
	 *
	 * @param string $question Question.
	 * @param string $answer   Answer text.
	 * @param array  $sources  Source pages.
	 * @return string
	 */
	public static function make_token( $question, $answer, $sources ) {
		$answer  = function_exists( 'mb_substr' ) ? mb_substr( (string) $answer, 0, 4000 ) : substr( (string) $answer, 0, 4000 );
		$payload = wp_json_encode(
			array(
				'q' => (string) $question,
				'a' => $answer,
				's' => array_values( (array) $sources ),
				't' => time(),
			)
		);
		$encoded = self::b64url_encode( $payload );
		$sig     = hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
		return $encoded . '.' . $sig;
	}

	/**
	 * Check a vote token and read its data.
	 *
	 * @param string $token Vote token.
	 * @return array|null Null when the token is bad or too old.
	 */
	public static function read_token( $token ) {
		$parts = explode( '.', (string) $token );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		list( $encoded, $sig ) = $parts;
		$expected = hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected, $sig ) ) {
			return null;
		}
		$data = json_decode( self::b64url_decode( $encoded ), true );
		if ( ! is_array( $data ) || ! isset( $data['q'], $data['a'], $data['t'] ) ) {
			return null;
		}
		if ( time() - (int) $data['t'] > self::TOKEN_TTL ) {
			return null;
		}
		return $data;
	}

	/**
	 * Save a vote. A second vote on the same answer changes the first one.
	 *
	 * @param string $token   Vote token from the chat answer.
	 * @param int    $helpful 1 for thumbs up, 0 for thumbs down.
	 * @return true|WP_Error
	 */
	public static function save_vote( $token, $helpful ) {
		global $wpdb;

		$data = self::read_token( $token );
		if ( ! $data ) {
			return new WP_Error( 'lsc_bad_token', 'This answer is too old to rate. Please ask the question again.', array( 'status' => 400 ) );
		}

		$helpful = $helpful ? 1 : 0;
		$hash    = hash( 'sha256', (string) $token );
		$table   = self::table();
		$exists  = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE token_hash = %s", $hash ) );

		if ( $exists ) {
			$wpdb->update( $table, array( 'helpful' => $helpful ), array( 'id' => (int) $exists ), array( '%d' ), array( '%d' ) );
			return true;
		}

		$sources = isset( $data['s'] ) && is_array( $data['s'] ) ? $data['s'] : array();
		$ok      = $wpdb->insert(
			$table,
			array(
				'created_at' => current_time( 'mysql', true ),
				'question'   => (string) $data['q'],
				'answer'     => (string) $data['a'],
				'sources'    => wp_json_encode( $sources ),
				'helpful'    => $helpful,
				'token_hash' => $hash,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( ! $ok ) {
			return new WP_Error( 'lsc_db_error', 'Could not save your feedback. Please try again.', array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * Count votes. Null counts all votes.
	 *
	 * @param int|null $helpful 1, 0 or null.
	 * @return int
	 */
	public static function count_items( $helpful = null ) {
		global $wpdb;
		$table = self::table();
		if ( null === $helpful ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE helpful = %d", (int) $helpful ) );
	}

	/**
	 * Get votes, newest first.
	 *
	 * @param int|null $helpful  1, 0 or null for all.
	 * @param int      $paged    Page number.
	 * @param int      $per_page Rows per page.
	 * @return array
	 */
	public static function get_items( $helpful = null, $paged = 1, $per_page = 20 ) {
		global $wpdb;
		$table  = self::table();
		$offset = max( 0, ( (int) $paged - 1 ) * (int) $per_page );
		if ( null === $helpful ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table ORDER BY id DESC LIMIT %d OFFSET %d", (int) $per_page, $offset ), ARRAY_A );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE helpful = %d ORDER BY id DESC LIMIT %d OFFSET %d", (int) $helpful, (int) $per_page, $offset ), ARRAY_A );
	}

	/**
	 * Count thumbs up and thumbs down per source page.
	 *
	 * @return array Rows: {url, title, up, down}
	 */
	public static function source_stats() {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT sources, helpful FROM $table", ARRAY_A );
		$stats = array();

		foreach ( (array) $rows as $row ) {
			$sources = json_decode( (string) $row['sources'], true );
			if ( ! is_array( $sources ) ) {
				continue;
			}
			foreach ( $sources as $source ) {
				$url = isset( $source['url'] ) ? (string) $source['url'] : '';
				if ( '' === $url ) {
					continue;
				}
				if ( ! isset( $stats[ $url ] ) ) {
					$stats[ $url ] = array(
						'url'   => $url,
						'title' => isset( $source['title'] ) && '' !== $source['title'] ? (string) $source['title'] : $url,
						'up'    => 0,
						'down'  => 0,
					);
				}
				if ( (int) $row['helpful'] === 1 ) {
					$stats[ $url ]['up']++;
				} else {
					$stats[ $url ]['down']++;
				}
			}
		}

		// Pages with the most thumbs down come first.
		uasort(
			$stats,
			function ( $a, $b ) {
				if ( $a['down'] === $b['down'] ) {
					return $b['up'] - $a['up'];
				}
				return $b['down'] - $a['down'];
			}
		);

		return array_values( $stats );
	}

	/**
	 * Delete one vote.
	 *
	 * @param int $id Row ID.
	 * @return int|false
	 */
	public static function delete_item( $id ) {
		global $wpdb;
		return $wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Delete all votes.
	 */
	public static function delete_all() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( "TRUNCATE TABLE $table" );
	}

	/**
	 * Handle Delete and Clear all buttons on the feedback page.
	 */
	public static function handle_actions() {
		if ( ! isset( $_GET['page'] ) || 'lsc-feedback' !== $_GET['page'] || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Delete one vote.
		if ( isset( $_GET['lsc_delete'], $_GET['_wpnonce'] ) ) {
			if ( wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'lsc_delete_feedback_' . absint( $_GET['lsc_delete'] ) ) ) {
				self::delete_item( absint( $_GET['lsc_delete'] ) );
				wp_safe_redirect( add_query_arg( array( 'page' => 'lsc-feedback', 'lsc_msg' => 'deleted' ), admin_url( 'options-general.php' ) ) );
				exit;
			}
		}

		// Clear all votes.
		if ( isset( $_POST['lsc_clear_all'] ) && isset( $_POST['_wpnonce'] ) ) {
			if ( wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'lsc_clear_feedback' ) ) {
				self::delete_all();
				wp_safe_redirect( add_query_arg( array( 'page' => 'lsc-feedback', 'lsc_msg' => 'cleared' ), admin_url( 'options-general.php' ) ) );
				exit;
			}
		}
	}

	/**
	 * Print the Chat Feedback page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$filter = isset( $_GET['vote'] ) ? sanitize_key( wp_unslash( $_GET['vote'] ) ) : 'all';
		$which  = null;
		if ( 'up' === $filter ) {
			$which = 1;
		} elseif ( 'down' === $filter ) {
			$which = 0;
		}
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page = 20;

		$total  = self::count_items();
		$up     = self::count_items( 1 );
		$down   = self::count_items( 0 );
		$shown  = self::count_items( $which );
		$items  = self::get_items( $which, $paged, $per_page );
		$stats  = self::source_stats();
		$pages  = max( 1, (int) ceil( $shown / $per_page ) );
		$base   = admin_url( 'options-general.php?page=lsc-feedback' );
		$pct    = $total > 0 ? round( ( $up / $total ) * 100 ) : 0;
		$notice = isset( $_GET['lsc_msg'] ) ? sanitize_key( wp_unslash( $_GET['lsc_msg'] ) ) : '';

		$tabs = array(
			'all'  => array( 'label' => 'All', 'count' => $total, 'url' => $base ),
			'up'   => array( 'label' => '👍 Helpful', 'count' => $up, 'url' => add_query_arg( 'vote', 'up', $base ) ),
			'down' => array( 'label' => '👎 Not helpful', 'count' => $down, 'url' => add_query_arg( 'vote', 'down', $base ) ),
		);
		?>
		<div class="wrap lsc-admin lsc-feedback-page">
			<h1>Chat Feedback</h1>
			<p class="description">Each chat answer has a "Was this helpful?" thumbs up / thumbs down. Votes show up here. Use the "Not helpful" tab to see questions the chat could not answer well, and the page list below to see which source pages need better content.</p>

			<?php if ( 'deleted' === $notice ) : ?>
				<div class="lsc-notice lsc-notice-success">Feedback entry deleted.</div>
			<?php elseif ( 'cleared' === $notice ) : ?>
				<div class="lsc-notice lsc-notice-success">All feedback deleted.</div>
			<?php endif; ?>

			<div class="lsc-cards">
				<div class="lsc-card"><span class="lsc-card-num"><?php echo (int) $total; ?></span><span class="lsc-card-label">Votes</span></div>
				<div class="lsc-card lsc-card-up"><span class="lsc-card-num"><?php echo (int) $up; ?></span><span class="lsc-card-label">👍 Helpful</span></div>
				<div class="lsc-card lsc-card-down"><span class="lsc-card-num"><?php echo (int) $down; ?></span><span class="lsc-card-label">👎 Not helpful</span></div>
				<div class="lsc-card"><span class="lsc-card-num"><?php echo (int) $pct; ?>%</span><span class="lsc-card-label">Helpful rate</span></div>
			</div>

			<ul class="subsubsub lsc-tabs">
				<?php foreach ( $tabs as $key => $tab ) : ?>
					<li>
						<a href="<?php echo esc_url( $tab['url'] ); ?>" class="<?php echo $filter === $key ? 'current' : ''; ?>">
							<?php echo esc_html( $tab['label'] ); ?> <span class="count">(<?php echo (int) $tab['count']; ?>)</span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>

			<h2 class="title">Votes <?php echo 'down' === $filter ? 'on questions that did not help' : ( 'up' === $filter ? 'on helpful answers' : '' ); ?></h2>
			<table class="widefat striped lsc-feedback-table">
				<thead>
					<tr>
						<th class="lsc-fb-date">Date</th>
						<th>Question</th>
						<th>Answer</th>
						<th class="lsc-fb-src">Sources</th>
						<th class="lsc-fb-vote">Vote</th>
						<th class="lsc-fb-act"><span class="screen-reader-text">Delete</span></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $items ) ) : ?>
						<tr><td colspan="6">No feedback yet. Votes from the chat widget will show up here.</td></tr>
					<?php else : ?>
						<?php foreach ( $items as $item ) : ?>
							<?php
							$sources = json_decode( (string) $item['sources'], true );
							if ( ! is_array( $sources ) ) {
								$sources = array();
							}
							$stamp = strtotime( $item['created_at'] . ' UTC' );
							$del   = wp_nonce_url( add_query_arg( array( 'page' => 'lsc-feedback', 'lsc_delete' => (int) $item['id'] ), admin_url( 'options-general.php' ) ), 'lsc_delete_feedback_' . (int) $item['id'] );
							?>
							<tr>
								<td class="lsc-fb-date">
									<?php echo esc_html( date_i18n( 'M j, Y', $stamp ) ); ?><br>
									<span class="lsc-fb-time"><?php echo esc_html( date_i18n( 'g:i a', $stamp ) ); ?></span>
								</td>
								<td class="lsc-fb-question"><?php echo esc_html( $item['question'] ); ?></td>
								<td class="lsc-fb-answer"><?php echo esc_html( function_exists( 'mb_substr' ) ? mb_substr( (string) $item['answer'], 0, 180 ) : substr( (string) $item['answer'], 0, 180 ) ); ?><?php echo strlen( (string) $item['answer'] ) > 180 ? '…' : ''; ?></td>
								<td class="lsc-fb-src">
									<?php if ( empty( $sources ) ) : ?>
										<em>No page matched</em>
									<?php else : ?>
										<?php foreach ( $sources as $source ) : ?>
											<?php $url = isset( $source['url'] ) ? (string) $source['url'] : ''; ?>
											<?php if ( '' !== $url ) : ?>
												<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( isset( $source['title'] ) && '' !== $source['title'] ? $source['title'] : $url ); ?></a><br>
											<?php endif; ?>
										<?php endforeach; ?>
									<?php endif; ?>
								</td>
								<td class="lsc-fb-vote">
									<?php if ( 1 === (int) $item['helpful'] ) : ?>
										<span class="lsc-vote lsc-vote-up">👍 Helpful</span>
									<?php else : ?>
										<span class="lsc-vote lsc-vote-down">👎 Not helpful</span>
									<?php endif; ?>
								</td>
								<td class="lsc-fb-act">
									<a href="<?php echo esc_url( $del ); ?>" class="lsc-fb-delete" onclick="return confirm('Delete this feedback entry?');">Delete</a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
								'total'     => $pages,
								'current'   => $paged,
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>

			<h2 class="title">Pages that need better content</h2>
			<p class="description">Votes grouped by the source pages that the chat used in its answer. A high "Not helpful" count means the page text does not answer the questions people ask.</p>
			<table class="widefat striped lsc-source-table">
				<thead>
					<tr>
						<th>Source page</th>
						<th class="lsc-num">👍 Helpful</th>
						<th class="lsc-num">👎 Not helpful</th>
						<th class="lsc-num">Not helpful %</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $stats ) ) : ?>
						<tr><td colspan="4">No votes yet.</td></tr>
					<?php else : ?>
						<?php foreach ( $stats as $stat ) : ?>
							<?php $sum = $stat['up'] + $stat['down']; ?>
							<tr>
								<td><a href="<?php echo esc_url( $stat['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $stat['title'] ); ?></a></td>
								<td class="lsc-num"><?php echo (int) $stat['up']; ?></td>
								<td class="lsc-num"><?php echo (int) $stat['down']; ?></td>
								<td class="lsc-num"><?php echo $sum > 0 ? (int) round( ( $stat['down'] / $sum ) * 100 ) : 0; ?>%</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $total > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( $base ); ?>" class="lsc-clear-form" onsubmit="return confirm('Delete all feedback? This cannot be undone.');">
					<?php wp_nonce_field( 'lsc_clear_feedback' ); ?>
					<button type="submit" name="lsc_clear_all" value="1" class="button lsc-clear-btn">Clear all feedback</button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
