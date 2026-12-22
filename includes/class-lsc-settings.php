<?php
/**
 * Settings page and stored settings.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings > Scout: pages to search, MCP server, widget options and a test box.
 */
class LSC_Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'lsc_settings';

	/**
	 * Single instance.
	 *
	 * @var LSC_Settings|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return LSC_Settings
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
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'urls'         => array(),
			'provider'     => 'firecrawl',
			'api_key'      => '',
			'max_urls'     => 6,
			'max_pages'    => 6,
			'widget_title' => 'Ask Scout for help',
			'widget_intro' => 'How may I assist you today?',
			'show_widget'  => 1,
			'button_label' => 'Ask Scout',
		);
	}

	/**
	 * Activation: save defaults without overwriting saved settings.
	 */
	public static function activate() {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) ) {
			add_option( self::OPTION, self::defaults() );
		}
	}

	/**
	 * Current settings, merged with defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION );
		$saved = is_array( $saved ) ? $saved : array();
		$all   = array_merge( self::defaults(), $saved );
		if ( ! is_array( $all['urls'] ) ) {
			$all['urls'] = array();
		}
		return $all;
	}

	/**
	 * MCP server, tool name, argument template and headers for the chosen provider.
	 *
	 * @param array $settings Settings.
	 * @return array {endpoint, tool, args, headers}
	 */
	public static function effective_mcp( $settings ) {
		$key      = trim( (string) ( isset( $settings['api_key'] ) ? $settings['api_key'] : '' ) );
		$provider = isset( $settings['provider'] ) ? $settings['provider'] : 'firecrawl';

		if ( 'geonode' === $provider ) {
			return array(
				'endpoint' => 'https://mcp.geonode.com/mcp',
				'tool'     => 'scrape',
				'args'     => '{"url": "{{url}}"}',
				'headers'  => array(),
			);
		}

		$headers = array();
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		return array(
			'endpoint' => 'https://mcp.firecrawl.dev/v2/mcp',
			'tool'     => 'firecrawl_scrape',
			'args'     => '{"url": "{{url}}", "formats": ["markdown"], "onlyMainContent": true}',
			'headers'  => $headers,
		);
	}

	/**
	 * Add the settings page under Settings.
	 */
	public function menu() {
		add_options_page( 'Scout', 'Scout', 'manage_options', 'lsc-settings', array( $this, 'page' ) );
	}

	/**
	 * Load the admin script and styles on the settings page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public function assets( $hook ) {
		if ( 'settings_page_lsc-settings' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'lsc-admin', LSC_URL . 'assets/css/admin.css', array(), LSC_VERSION );
		wp_enqueue_script( 'lsc-admin', LSC_URL . 'assets/js/admin.js', array(), LSC_VERSION, true );
		wp_localize_script(
			'lsc-admin',
			'LSC_ADMIN',
			array(
				'restUrl' => esc_url_raw( rest_url( 'live-scraper-chat/v1/ask' ) ),
				'strings' => array(
					'ask'     => 'Ask a test question, for example: what is the refund policy?',
					'askNow'  => 'Ask now',
					'loading' => 'Reading the pages live…',
					'sources' => 'Sources',
					'error'   => 'The test failed. Please try again.',
				),
			)
		);
	}

	/**
	 * Register the option and its sanitize callback.
	 */
	public function register() {
		register_setting(
			'lsc_settings_group',
			self::OPTION,
			array( 'sanitize_callback' => array( $this, 'sanitize' ) )
		);
	}

	/**
	 * Clean the submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize( $input ) {
		$old = self::get();
		$out = self::defaults();
		if ( ! is_array( $input ) ) {
			return $old;
		}

		$out['provider']     = ( isset( $input['provider'] ) && 'geonode' === $input['provider'] ) ? 'geonode' : 'firecrawl';
		$out['api_key']      = isset( $input['api_key'] ) ? sanitize_text_field( (string) $input['api_key'] ) : '';
		$out['widget_title'] = isset( $input['widget_title'] ) && '' !== trim( (string) $input['widget_title'] ) ? sanitize_text_field( (string) $input['widget_title'] ) : 'Ask Scout for help';
		$out['widget_intro'] = isset( $input['widget_intro'] ) && '' !== trim( (string) $input['widget_intro'] ) ? sanitize_text_field( (string) $input['widget_intro'] ) : 'How may I assist you today?';
		$out['show_widget']  = empty( $input['show_widget'] ) ? 0 : 1;
		$out['button_label'] = isset( $input['button_label'] ) && '' !== trim( (string) $input['button_label'] ) ? sanitize_text_field( (string) $input['button_label'] ) : 'Ask Scout';

		$rows = array();
		$seen = array();
		if ( isset( $input['urls'] ) && is_array( $input['urls'] ) ) {
			foreach ( $input['urls'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$url = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
				if ( '' === $url ) {
					continue;
				}
				if ( ! preg_match( '#^https?://#i', $url ) ) {
					$url = 'https://' . ltrim( $url, '/' );
				}
				$url = esc_url_raw( $url, array( 'http', 'https' ) );
				if ( '' === $url || isset( $seen[ $url ] ) ) {
					continue;
				}
				$seen[ $url ] = true;
				$rows[]       = array(
					'url'     => $url,
					'label'   => isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '',
					'enabled' => empty( $row['enabled'] ) ? 0 : 1,
				);
			}
		}
		$out['urls'] = array_values( $rows );

		$out['max_urls'] = isset( $input['max_urls'] ) ? max( 1, min( 10, (int) $input['max_urls'] ) ) : 3;
		$out['max_urls'] = max( 1, min( 20, count( $out['urls'] ) > $out['max_urls'] ? count( $out['urls'] ) : $out['max_urls'] ) );
		$out['max_pages'] = $out['max_urls'];

		return $out;
	}

	/**
	 * Print the settings page.
	 */
	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s        = self::get();
		$mcp      = self::effective_mcp( $s );
		$provider = $s['provider'];
		$check    = isset( $_GET['settings-updated'] ) ? ' <span class="lsc-saved">Saved</span>' : '';
		?>
		<div class="wrap lsc-settings">
			<h1>Scout <span class="lsc-version">v<?php echo esc_html( LSC_VERSION ); ?></span><?php echo wp_kses_post( $check ); ?></h1>
			<p class="lsc-lead">Scout reads the pages you choose in real time through a free web-scraping MCP server and answers visitor questions from them.</p>

			<form method="post" action="options.php">
				<?php settings_fields( 'lsc_settings_group' ); ?>

				<div class="lsc-card">
					<h2>Pages the chatbot can search</h2>
					<p class="lsc-hint">These pages are read live on every question. Use the switch to turn a page on or off without deleting it. The label is the name shown in the chat sources.</p>
					<table class="lsc-urls">
						<thead>
							<tr>
								<th class="lsc-col-on">On</th>
								<th class="lsc-col-label">Label</th>
								<th>Page URL</th>
								<th class="lsc-col-del"></th>
							</tr>
						</thead>
						<tbody id="lsc-url-rows">
							<?php
							$rows = $s['urls'];
							if ( empty( $rows ) ) {
								$rows = array( array( 'url' => '', 'label' => '', 'enabled' => 1 ) );
							}
							foreach ( $rows as $i => $row ) :
								?>
								<tr class="lsc-url-row">
									<td class="lsc-col-on">
										<label class="lsc-switch" title="Read this page">
											<input type="hidden" name="lsc_settings[urls][<?php echo (int) $i; ?>][enabled]" value="0">
											<input type="checkbox" class="lsc-url-enabled" name="lsc_settings[urls][<?php echo (int) $i; ?>][enabled]" value="1" <?php checked( ! empty( $row['enabled'] ) ); ?>>
											<span class="lsc-slider"></span>
											<span class="screen-reader-text">On</span>
										</label>
									</td>
									<td class="lsc-col-label"><input type="text" name="lsc_settings[urls][<?php echo (int) $i; ?>][label]" value="<?php echo esc_attr( $row['label'] ); ?>" placeholder="e.g. Tuition fees" class="regular-text lsc-url-label"></td>
									<td><input type="text" name="lsc_settings[urls][<?php echo (int) $i; ?>][url]" value="<?php echo esc_attr( $row['url'] ); ?>" placeholder="https://example.com/page" class="large-text lsc-url-input"></td>
									<td class="lsc-col-del"><button type="button" class="button-link lsc-url-remove" title="Remove this page">Remove</button></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p><button type="button" class="button" id="lsc-add-url">Add page</button></p>
					<p><label for="lsc-max-urls">Max pages per question:</label> <input type="number" id="lsc-max-urls" name="lsc_settings[max_urls]" min="1" max="10" value="<?php echo (int) ( count( $s['urls'] ) > $s['max_urls'] ? count( $s['urls'] ) : $s['max_urls'] ); ?>" class="small-text"> <span class="description">Pages are read in the order above. Set this at least as high as the number of pages you want read on one question.</span></p>
				</div>

				<div class="lsc-card">
					<h2>Web-scraping MCP server</h2>
					<p class="lsc-hint">Both servers run a real browser on the page and return clean page text. No key is needed. A free API key gives a higher rate limit when the server is busy.</p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">Service</th>
							<td>
								<label><input type="radio" name="lsc_settings[provider]" value="firecrawl" <?php checked( 'firecrawl', $provider ); ?>> Firecrawl <span class="description">(default, optional free key)</span></label><br>
								<label><input type="radio" name="lsc_settings[provider]" value="geonode" <?php checked( 'geonode', $provider ); ?>> Geonode <span class="description">(no key needed)</span></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="lsc-mcp-key">API key (optional)</label></th>
							<td>
								<input type="password" id="lsc-mcp-key" name="lsc_settings[api_key]" value="<?php echo esc_attr( $s['api_key'] ); ?>" class="regular-text" autocomplete="off" placeholder="Firecrawl key (fc-…)">
								<p class="description">Used for Firecrawl only. Leave empty to use Firecrawl without a key.</p>
							</td>
						</tr>
						<tr>
							<th scope="row">Active server</th>
							<td><code><?php echo esc_html( $mcp['endpoint'] ); ?></code> <span class="description">tool: <code><?php echo esc_html( $mcp['tool'] ); ?></code></span></td>
						</tr>
					</table>
				</div>

				<div class="lsc-card">
					<h2>Chat widget</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="lsc-widget-title">Title</label></th>
							<td><input type="text" id="lsc-widget-title" name="lsc_settings[widget_title]" value="<?php echo esc_attr( $s['widget_title'] ); ?>" class="regular-text"></td>
						</tr>
						<tr>
							<th scope="row"><label for="lsc-widget-intro">Welcome message</label></th>
							<td><input type="text" id="lsc-widget-intro" name="lsc_settings[widget_intro]" value="<?php echo esc_attr( $s['widget_intro'] ); ?>" class="large-text"></td>
						</tr>
						<tr>
							<th scope="row"><label for="lsc-button-label">Button label</label></th>
							<td><input type="text" id="lsc-button-label" name="lsc_settings[button_label]" value="<?php echo esc_attr( $s['button_label'] ); ?>" class="regular-text"></td>
						</tr>
						<tr>
							<th scope="row">Floating button</th>
							<td>
								<label><input type="checkbox" name="lsc_settings[show_widget]" value="1" <?php checked( ! empty( $s['show_widget'] ) ); ?>> Show the chat button on all public pages</label>
								<p class="description">Turn off to hide the floating button. To place the chat inside one page, add the shortcode <code>[scraper_chat]</code> to that page.</p>
							</td>
						</tr>
					</table>
				</div>

				<?php submit_button( 'Save settings' ); ?>
			</form>

			<div class="lsc-card lsc-test">
				<h2>Test the chatbot</h2>
				<p class="lsc-hint">Uses the saved settings above. Save first if you changed them.</p>
				<div class="lsc-test-row">
					<input type="text" id="lsc-test-q" class="regular-text" placeholder="Ask a test question, for example: what is the refund policy?">
					<button type="button" class="button button-primary" id="lsc-test-go">Ask now</button>
				</div>
				<div id="lsc-test-out" class="lsc-test-out" aria-live="polite"></div>
			</div>
		</div>
		<?php
	}
}
