<?php
/**
 * Front-end chat widget and shortcode.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the chat widget on public pages and handles the [scraper_chat] shortcode.
 */
class LSC_Frontend {

	/**
	 * Single instance.
	 *
	 * @var LSC_Frontend|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return LSC_Frontend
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
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_widget' ) );
		add_shortcode( 'scraper_chat', array( $this, 'shortcode' ) );
	}

	/**
	 * Register the widget script and give it its settings.
	 */
	public function register_assets() {
		$settings = LSC_Settings::get();

		wp_register_script( 'lsc-widget', LSC_URL . 'assets/js/widget.js', array(), LSC_VERSION, true );
		wp_localize_script(
			'lsc-widget',
			'LSC_WIDGET',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'live-scraper-chat/v1/ask' ) ),
				'feedbackUrl' => esc_url_raw( rest_url( 'live-scraper-chat/v1/feedback' ) ),
				'cssUrl'      => LSC_URL . 'assets/css/widget.css?ver=' . LSC_VERSION,
				'title'   => $settings['widget_title'],
				'intro'   => $settings['widget_intro'],
				'strings' => array(
					'placeholder' => 'Type your question…',
					'send'        => 'Send',
					'thinking'    => 'Reading the pages live…',
					'sources'     => 'Sources',
					'read'        => 'Read live from %d page(s) in %s s',
					'saved'       => 'One or more pages could not be read live. A saved copy was used.',
					'error'       => 'Something went wrong. Please try again.',
					'close'       => 'Close chat',
					'open'        => 'Open chat',
					'fbQuestion'  => 'Was this helpful?',
					'fbYes'       => 'Yes',
					'fbNo'        => 'No',
					'fbUp'        => 'Yes, this helped',
					'fbDown'      => 'No, this did not help',
					'fbThanks'    => 'Thanks for your feedback.',
					'fbError'     => 'Could not save your feedback. Please try again.',
				),
			)
		);
	}

	/**
	 * Print the floating chat button on all public pages.
	 */
	public function render_widget() {
		if ( is_admin() || is_feed() || is_embed() ) {
			return;
		}
		$settings = LSC_Settings::get();
		if ( empty( $settings['show_widget'] ) ) {
			return;
		}
		if ( is_singular() && has_shortcode( get_post_field( 'post_content', get_the_ID() ), 'scraper_chat' ) ) {
			return; // The page embeds the chat itself.
		}
		wp_enqueue_script( 'lsc-widget' );
		echo '<div id="lsc-widget-root" data-lsc="floating"></div>' . "\n";
	}

	/**
	 * Shortcode: [scraper_chat] prints the chat inside the page.
	 *
	 * @return string
	 */
	public function shortcode() {
		wp_enqueue_script( 'lsc-widget' );
		return '<div class="lsc-inline-root" data-lsc="inline"></div>';
	}
}
