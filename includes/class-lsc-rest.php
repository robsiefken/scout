<?php
/**
 * REST endpoints for the chat and for answer feedback.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes:
 * - POST /wp-json/live-scraper-chat/v1/ask
 * - POST /wp-json/live-scraper-chat/v1/feedback
 */
class LSC_Rest {

	/**
	 * Rate limit: questions per minute for one visitor.
	 */
	const ASK_LIMIT = 10;

	/**
	 * Rate limit: votes per minute for one visitor.
	 */
	const VOTE_LIMIT = 40;

	/**
	 * Single instance.
	 *
	 * @var LSC_Rest|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return LSC_Rest
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes() {
		register_rest_route(
			'live-scraper-chat/v1',
			'/ask',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'ask' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'question' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);

		register_rest_route(
			'live-scraper-chat/v1',
			'/feedback',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'feedback' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token'   => array(
						'required' => true,
						'type'     => 'string',
					),
					'helpful' => array(
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Answer one question. Reads the enabled pages live first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function ask( $request ) {
		$settings = LSC_Settings::get();
		$question = trim( (string) $request->get_param( 'question' ) );
		$question = function_exists( 'mb_substr' ) ? mb_substr( $question, 0, 500 ) : substr( $question, 0, 500 );
		$len      = function_exists( 'mb_strlen' ) ? mb_strlen( $question ) : strlen( $question );

		if ( $len < 2 ) {
			return new WP_Error( 'lsc_empty_question', 'Please type a question.', array( 'status' => 400 ) );
		}
		if ( $this->is_rate_limited( 'lsc_rl_', self::ASK_LIMIT ) ) {
			return new WP_Error( 'lsc_rate_limit', 'Too many questions in a short time. Please wait a minute and try again.', array( 'status' => 429 ) );
		}

		// Enabled pages, in the order set in the settings page.
		$rows = array();
		foreach ( $settings['urls'] as $row ) {
			if ( ! empty( $row['enabled'] ) && ! empty( $row['url'] ) ) {
				$rows[] = $row;
			}
		}
		// Keyword rule: if the question has a keyword of a page, use only pages
		// with a matching keyword. No match: use all enabled pages. This runs
		// before the max-pages cut, so a matching page is never cut off.
		$rows = array_values( LSC_Scraper::select_rows( $rows, $question ) );
		$rows = array_slice( $rows, 0, max( 1, min( 20, (int) $settings['max_urls'] ) ) );

		// Exa search (optional): find the top pages for the question on this
		// site and read those. The page list above is the fallback.
		$search_rows = LSC_Search::exa_rows( $question, $settings );
		if ( empty( $rows ) && empty( $search_rows ) ) {
			return new WP_Error( 'lsc_no_pages', 'No pages are set up yet. An admin must add pages under Settings > Scout.', array( 'status' => 400 ) );
		}

		// Give the scraping calls time on slower hosts.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 );
		}

		$start  = microtime( true );
		$scrape = empty( $search_rows ) ? array(
			'pages'  => array(),
			'errors' => array(),
		) : LSC_Scraper::scrape( $search_rows, $settings, $question );
		if ( empty( $scrape['pages'] ) && ! empty( $rows ) ) {
			// No search result could be read: use the enabled page list instead.
			$scrape = LSC_Scraper::scrape( $rows, $settings, $question );
		}

		// Extra notes for a logged-in admin (the Test the chatbot box).
		$is_admin    = current_user_can( 'manage_options' );
		$admin_notes = $is_admin ? self::test_notices( $settings, $scrape['errors'] ) : array();

		if ( empty( $scrape['pages'] ) ) {
			$detail  = ! empty( $scrape['errors'] ) ? ' (' . implode( '; ', array_slice( $scrape['errors'], 0, 3 ) ) . ')' : '';
			$message = 'I could not read the pages right now. Please try again in a moment.' . $detail;
			if ( ! empty( $admin_notes ) ) {
				$message .= ' ' . implode( ' ', $admin_notes );
			}
			return new WP_Error( 'lsc_read_failed', $message, array( 'status' => 502 ) );
		}

		$answer = LSC_Answer::build( $question, $scrape['pages'] );

		$data = array(
			'answer'     => $answer['answer'],
			'sources'    => $answer['sources'],
			'vote_token' => LSC_Feedback::make_token( $question, $answer['answer'], $answer['sources'] ),
			'pages_read' => count( $scrape['pages'] ),
			'live'       => ! in_array( true, array_column( $scrape['pages'], 'cached' ), true ),
			'elapsed'    => number_format( microtime( true ) - $start, 2, '.', '' ),
		);
		if ( $is_admin ) {
			$data['notices'] = $admin_notes;
		}

		return rest_ensure_response( $data );
	}

	/**
	 * Notes for a logged-in admin about a test read: why a saved copy was used.
	 *
	 * This covers the two Firecrawl key problems: no key is set (so the free
	 * trial is used and can fail) and a key that Firecrawl does not accept.
	 *
	 * @param array    $settings Plugin settings.
	 * @param string[] $errors   Live read errors from the scraper.
	 * @return string[] Notice texts.
	 */
	public static function test_notices( $settings, $errors ) {
		$notices = array();
		if ( empty( $errors ) ) {
			return $notices;
		}
		$preset = isset( $settings['mcp_preset'] ) ? (string) $settings['mcp_preset'] : '';
		if ( 'firecrawl' !== $preset ) {
			return $notices;
		}
		$key = isset( $settings['mcp_api_key'] ) ? trim( (string) $settings['mcp_api_key'] ) : '';
		if ( '' === $key ) {
			$notices[] = 'Firecrawl has no API key, so the free Firecrawl trial was used. It failed or reached its limit, and a saved copy was used for at least one page. Add a free Firecrawl API key under Settings > Scout to get a higher limit.';
			return $notices;
		}
		$text = implode( ' | ', (array) $errors );
		if ( preg_match( '/\b(401|403)\b|unauthori[sz]ed|forbidden|invalid api key|api key (is )?(invalid|missing|wrong|incorrect)|incorrect api key/i', $text ) ) {
			$notices[] = 'Firecrawl did not accept the API key. Check the API key under Settings > Scout. A saved copy was used for the pages Firecrawl could not read.';
		}
		return $notices;
	}

	/**
	 * Save a thumbs up / thumbs down vote for one chat answer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function feedback( $request ) {
		$token   = trim( (string) $request->get_param( 'token' ) );
		$helpful = rest_sanitize_boolean( $request->get_param( 'helpful' ) ) ? 1 : 0;

		if ( '' === $token ) {
			return new WP_Error( 'lsc_bad_token', 'Missing feedback token.', array( 'status' => 400 ) );
		}
		if ( $this->is_rate_limited( 'lsc_fb_rl_', self::VOTE_LIMIT ) ) {
			return new WP_Error( 'lsc_rate_limit', 'Too many votes in a short time. Please wait a minute and try again.', array( 'status' => 429 ) );
		}

		$saved = LSC_Feedback::save_vote( $token, $helpful );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Simple per-visitor rate limit using a short transient.
	 *
	 * @param string $prefix Transient key prefix.
	 * @param int    $max    Allowed requests per minute.
	 * @return bool True when the visitor must wait.
	 */
	private function is_rate_limited( $prefix, $max ) {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = $prefix . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, 60 );
		return false;
	}
}
