<?php
/**
 * Settings for Scout.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page, option handling and MCP preset data.
 */
class LSC_Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'lsc_settings';

	/**
	 * Settings group.
	 */
	const GROUP = 'lsc_group';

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
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'urls'           => array(),
			'mcp_preset'     => 'rotate',
			'mcp_api_key'    => '',
			'max_urls'       => 8,
			'exa_search'     => 0,
			'exa_api_key'    => '',
			'google_search'  => 0,
			'serper_api_key' => '',
			'show_widget'    => 1,
			'widget_title'   => 'Ask Scout for help',
			'widget_intro'   => 'How may I assist you today?',
		);
	}

	/**
	 * Free web-scraping MCP server presets.
	 *
	 * Each preset is an MCP Streamable HTTP endpoint with one tool that takes a URL
	 * and returns page text (markdown). {{url}} in the args template is replaced by
	 * the page URL.
	 *
	 * The first entry, "rotate", is not a server: it uses all the free services in
	 * turn, one after the other, so one question does not use up the free limit of
	 * a single service.
	 *
	 * @return array
	 */
	public static function presets() {
		return array(
			'rotate'    => array(
				'label'    => 'Rotate all free services (no key needed)',
				'endpoint' => 'All free services in turn',
				'tool'     => 'see the list below',
				'args'     => '',
				'auth'     => 'none',
				'rotate'   => true,
				'help'     => 'No key needed. Each page read goes to the next free service: Firecrawl, Geonode, You.com, Jina AI, Exa and Keenable. The starting service moves on with every question, so the free limits of all the services add up. If a service fails or is at its limit, the page is tried on the next service. The API key field is not used in this mode.',
			),
			'firecrawl' => array(
				'label'    => 'Firecrawl (no key needed)',
				'endpoint' => 'https://mcp.firecrawl.dev/v2/mcp',
				'tool'     => 'firecrawl_scrape',
				'args'     => '{"url":"{{url}}","formats":["markdown"],"onlyMainContent":true}',
				'auth'     => 'bearer',
				'help'     => 'No key needed. This uses the free keyless trial of the Firecrawl MCP server (daily limit). A free Firecrawl API key gives a higher limit.',
			),
			'geonode'   => array(
				'label'    => 'Geonode (no key needed)',
				'endpoint' => 'https://mcp.geonode.com/mcp',
				'tool'     => 'extract',
				'args'     => '{"extract_request":{"url":"{{url}}","formats":["markdown"]}}',
				'auth'     => 'bearer',
				'help'     => 'No key needed. The free level allows 5 requests a minute. A free Geonode API key gives more requests.',
			),
			'you'       => array(
				'label'    => 'You.com (no key needed)',
				'endpoint' => 'https://api.you.com/mcp/free',
				'tool'     => 'you-extract',
				'args'     => '{"url":"{{url}}"}',
				'auth'     => 'bearer',
				'help'     => 'No key needed. The free level allows 100 page reads a day. A You.com API key gives a higher limit.',
			),
			'jina'      => array(
				'label'    => 'Jina AI Reader (no key needed)',
				'endpoint' => 'https://mcp.jina.ai/v1',
				'tool'     => 'read_url',
				'args'     => '{"url":"{{url}}","withAllLinks":true}',
				'auth'     => 'bearer',
				'help'     => 'No key needed for page reading (20 requests a minute). A free Jina API key gives 10 million tokens and a higher rate limit.',
			),
			'exa'       => array(
				'label'    => 'Exa (no key needed)',
				'endpoint' => 'https://mcp.exa.ai/mcp',
				'tool'     => 'web_fetch_exa',
				'args'     => '{"urls":["{{url}}"],"maxCharacters":12000}',
				'auth'     => 'x-api-key',
				'help'     => 'No key needed for page reading at a free rate limit. An Exa API key gives a higher limit.',
			),
		);
	}

	/**
	 * Activation: save the defaults when no option exists yet.
	 */
	public static function activate() {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults() );
		}
	}

	/**
	 * Get the settings merged with the defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$settings = wp_parse_args( $saved, self::defaults() );
		if ( ! is_array( $settings['urls'] ) ) {
			$settings['urls'] = array();
		}
		// Fill in missing row fields (settings saved before a field existed).
		$rows = array();
		foreach ( $settings['urls'] as $row ) {
			if ( ! is_array( $row ) || empty( $row['url'] ) ) {
				continue;
			}
			$rows[] = array(
				'url'      => (string) $row['url'],
				'label'    => isset( $row['label'] ) ? (string) $row['label'] : '',
				'keywords' => isset( $row['keywords'] ) ? (string) $row['keywords'] : '',
				'enabled'  => ! empty( $row['enabled'] ) ? 1 : 0,
			);
		}
		$settings['urls'] = $rows;
		return $settings;
	}

	/**
	 * Get the MCP connection details that are in use.
	 *
	 * @param array $settings Plugin settings.
	 * @return array {endpoint, tool, args, headers}
	 */
	public static function effective_mcp( $settings ) {
		$presets = self::presets();
		$preset  = isset( $settings['mcp_preset'] ) && isset( $presets[ $settings['mcp_preset'] ] ) ? $settings['mcp_preset'] : 'rotate';
		$p       = $presets[ $preset ];

		// Rotation mode: no single endpoint; the scraper uses rotation_services().
		if ( ! empty( $p['rotate'] ) ) {
			return array(
				'rotate'   => true,
				'endpoint' => '',
				'tool'     => '',
				'args'     => '',
				'headers'  => array(),
			);
		}

		$headers = array();
		$key     = isset( $settings['mcp_api_key'] ) ? trim( (string) $settings['mcp_api_key'] ) : '';
		if ( '' !== $key ) {
			if ( isset( $p['auth'] ) && 'x-api-key' === $p['auth'] ) {
				$headers['x-api-key'] = $key;
			} else {
				$headers['Authorization'] = 'Bearer ' . $key;
			}
		}

		return array(
			'rotate'   => false,
			'endpoint' => $p['endpoint'],
			'tool'     => $p['tool'],
			'args'     => $p['args'],
			'headers'  => $headers,
		);
	}

	/**
	 * The free services that take turns when services rotate.
	 *
	 * @return array[] Each: {key, label, endpoint, tool, args, headers}
	 */
	public static function rotation_services() {
		$out = array();
		foreach ( self::presets() as $key => $p ) {
			if ( ! empty( $p['rotate'] ) ) {
				continue;
			}
			$out[] = array(
				'key'      => $key,
				'label'    => $p['label'],
				'endpoint' => $p['endpoint'],
				'tool'     => $p['tool'],
				'args'     => $p['args'],
				'headers'  => array(),
			);
		}
		// Keenable Fetch is part of the rotation only, not a single-service choice.
		$out[] = array(
			'key'      => 'keenable',
			'label'    => 'Keenable Fetch (no key needed)',
			'endpoint' => 'https://api.keenable.ai/mcp-public',
			'tool'     => 'fetch_page_content',
			'args'     => '{"urls":["{{url}}"],"max_age_hours":0}',
			'headers'  => array(),
		);
		return $out;
	}

	/**
	 * Register hooks.
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LSC_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Load the admin CSS and JS on the plugin pages only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function admin_assets( $hook ) {
		// The same admin CSS styles the settings page and the Chat Feedback page.
		if ( ! in_array( $hook, array( 'settings_page_lsc-settings', 'settings_page_lsc-feedback' ), true ) ) {
			return;
		}
		wp_enqueue_style( 'lsc-admin', LSC_URL . 'assets/css/admin.css', array(), LSC_VERSION );

		// The admin JS is only for the settings page.
		if ( 'settings_page_lsc-settings' !== $hook ) {
			return;
		}
		wp_enqueue_script( 'lsc-admin', LSC_URL . 'assets/js/admin.js', array(), LSC_VERSION, true );

		$presets = array();
		foreach ( self::presets() as $key => $p ) {
			$presets[ $key ] = array(
				'help'     => $p['help'],
				'endpoint' => $p['endpoint'],
				'tool'     => $p['tool'],
			);
		}

		wp_localize_script(
			'lsc-admin',
			'LSC_ADMIN',
			array(
				'restUrl' => esc_url_raw( rest_url( 'live-scraper-chat/v1/ask' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'presets' => $presets,
			)
		);
	}

	/**
	 * Add the settings link on the Plugins page.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=lsc-settings' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">Settings</a>' );
		return $links;
	}

	/**
	 * Add the settings page and the feedback page under Settings.
	 */
	public function menu() {
		add_options_page(
			'Scout',
			'Scout',
			'manage_options',
			'lsc-settings',
			array( $this, 'render_page' )
		);
		add_options_page(
			'Chat Feedback',
			'Chat Feedback',
			'manage_options',
			'lsc-feedback',
			array( 'LSC_Feedback', 'render_page' )
		);
	}

	/**
	 * Register the option and the sanitize callback.
	 */
	public function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array( 'sanitize_callback' => array( $this, 'sanitize' ), 'type' => 'array' )
		);
	}

	/**
	 * Clean the settings before they are saved.
	 *
	 * @param mixed $input Raw form values.
	 * @return array
	 */
	public function sanitize( $input ) {
		$defaults = self::defaults();
		$presets  = self::presets();
		$input    = is_array( $input ) ? wp_unslash( $input ) : array();
		$out      = $defaults;
		$out['urls'] = array();

		// URL list.
		if ( isset( $input['urls'] ) && is_array( $input['urls'] ) ) {
			$seen = array();
			foreach ( $input['urls'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$url = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
				if ( '' === $url ) {
					continue;
				}
				$url    = esc_url_raw( $url, array( 'http', 'https' ) );
				$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
				if ( '' === $url || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
					add_settings_error( self::OPTION, 'lsc_bad_url', 'One URL was not valid and was skipped: ' . esc_html( $row['url'] ) );
					continue;
				}
				if ( isset( $seen[ $url ] ) ) {
					continue;
				}
				$seen[ $url ] = true;
				$out['urls'][] = array(
					'url'      => $url,
					'label'    => isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '',
					'keywords' => isset( $row['keywords'] ) ? sanitize_text_field( (string) $row['keywords'] ) : '',
					'enabled'  => ! empty( $row['enabled'] ) ? 1 : 0,
				);
			}
		}

		// Scraping service.
		$preset            = isset( $input['mcp_preset'] ) ? sanitize_key( (string) $input['mcp_preset'] ) : 'rotate';
		$out['mcp_preset'] = isset( $presets[ $preset ] ) ? $preset : 'rotate';
		$out['mcp_api_key'] = isset( $input['mcp_api_key'] ) ? trim( sanitize_text_field( (string) $input['mcp_api_key'] ) ) : '';

		$max             = isset( $input['max_urls'] ) ? absint( $input['max_urls'] ) : $defaults['max_urls'];
		$out['max_urls'] = max( 1, min( 20, $max ? $max : $defaults['max_urls'] ) );

		// Exa search.
		$out['exa_search']  = ! empty( $input['exa_search'] ) ? 1 : 0;
		$out['exa_api_key'] = isset( $input['exa_api_key'] ) ? trim( sanitize_text_field( (string) $input['exa_api_key'] ) ) : '';

		// Google search fallback (through Serper).
		$out['google_search']  = ! empty( $input['google_search'] ) ? 1 : 0;
		$out['serper_api_key'] = isset( $input['serper_api_key'] ) ? trim( sanitize_text_field( (string) $input['serper_api_key'] ) ) : '';

		// Widget.
		$out['show_widget']  = ! empty( $input['show_widget'] ) ? 1 : 0;
		$title               = isset( $input['widget_title'] ) ? sanitize_text_field( (string) $input['widget_title'] ) : '';
		$out['widget_title'] = '' !== $title ? $title : $defaults['widget_title'];
		$intro               = isset( $input['widget_intro'] ) ? sanitize_textarea_field( (string) $input['widget_intro'] ) : '';
		$out['widget_intro'] = '' !== $intro ? $intro : $defaults['widget_intro'];

		return $out;
	}

	/**
	 * Print the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s       = self::get();
		$presets = self::presets();
		$preset  = isset( $presets[ $s['mcp_preset'] ] ) ? $s['mcp_preset'] : 'rotate';
		$mcp     = self::effective_mcp( $s );
		$rows    = $s['urls'];
		?>
		<div class="wrap lsc-admin">
			<h1>Scout</h1>
			<p class="description">
				Visitors ask a question in the chat. For each question, the plugin opens every enabled page below through a web-scraping MCP server (a tool that runs a real browser in the cloud) and reads the live page text. Then it answers from that text.
			</p>

			<?php settings_errors(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>

				<h2 class="title">1. Pages the chatbot can search</h2>
				<p class="description">Add, remove, edit or turn off pages. Only enabled pages are read. The chatbot also reads links on the same site that it finds on an enabled page. It picks the links whose link text matches the question best: up to 3 linked pages from each enabled page, and up to 6 linked pages in total for one question. The chatbot reads up to <strong><?php echo (int) $s['max_urls']; ?></strong> enabled pages for each question (change this below).</p>
				<p class="description"><strong>Keywords (optional):</strong> add words or short phrases for a page, separated by commas (for example: teams, meeting, class). Pages without keywords are always read. If the question contains a keyword from one or more pages, the chatbot reads those pages too. If the question contains no keyword, it reads all enabled pages.</p>
				<table class="widefat striped lsc-url-table" id="lsc-url-table">
					<thead>
						<tr>
							<th class="lsc-col-on">On</th>
							<th class="lsc-col-label">Label (optional)</th>
							<th class="lsc-col-keywords">Keywords (optional)</th>
							<th>URL</th>
							<th class="lsc-col-del"><span class="screen-reader-text">Remove</span></th>
						</tr>
					</thead>
					<tbody id="lsc-url-rows">
						<?php
						$i = 0;
						foreach ( $rows as $row ) :
							?>
							<tr class="lsc-url-row">
								<td class="lsc-col-on">
									<label class="screen-reader-text" for="lsc-url-on-<?php echo (int) $i; ?>">Enabled</label>
									<input type="checkbox" id="lsc-url-on-<?php echo (int) $i; ?>" name="lsc_settings[urls][<?php echo (int) $i; ?>][enabled]" value="1" <?php checked( ! empty( $row['enabled'] ) ); ?>>
								</td>
								<td class="lsc-col-label">
									<label class="screen-reader-text" for="lsc-url-label-<?php echo (int) $i; ?>">Label</label>
									<input type="text" class="regular-text" id="lsc-url-label-<?php echo (int) $i; ?>" name="lsc_settings[urls][<?php echo (int) $i; ?>][label]" value="<?php echo esc_attr( $row['label'] ); ?>" placeholder="For example: Share Your Screen">
								</td>
								<td class="lsc-col-keywords">
									<label class="screen-reader-text" for="lsc-url-keywords-<?php echo (int) $i; ?>">Keywords</label>
									<input type="text" class="regular-text" id="lsc-url-keywords-<?php echo (int) $i; ?>" name="lsc_settings[urls][<?php echo (int) $i; ?>][keywords]" value="<?php echo esc_attr( $row['keywords'] ); ?>" placeholder="For example: teams, meeting, class">
								</td>
								<td>
									<label class="screen-reader-text" for="lsc-url-url-<?php echo (int) $i; ?>">URL</label>
									<input type="url" class="large-text code" id="lsc-url-url-<?php echo (int) $i; ?>" name="lsc_settings[urls][<?php echo (int) $i; ?>][url]" value="<?php echo esc_attr( $row['url'] ); ?>" placeholder="https://e.swedishinstitute.edu/knowledge-base/...">
								</td>
								<td class="lsc-col-del">
									<button type="button" class="button-link lsc-remove-url" aria-label="Remove this URL">Remove</button>
								</td>
							</tr>
							<?php
							$i++;
						endforeach;
						?>
					</tbody>
				</table>
				<p><button type="button" class="button" id="lsc-add-url">+ Add URL</button></p>
				<p class="description lsc-empty-note" id="lsc-empty-note" <?php echo $rows ? 'style="display:none"' : ''; ?>>No pages yet. Click "Add URL" to add the first page.</p>

				<template id="lsc-url-template">
					<tr class="lsc-url-row">
						<td class="lsc-col-on">
							<input type="checkbox" name="lsc_settings[urls][__i__][enabled]" value="1" checked>
						</td>
						<td class="lsc-col-label">
							<input type="text" class="regular-text" name="lsc_settings[urls][__i__][label]" value="" placeholder="For example: Share Your Screen">
						</td>
						<td class="lsc-col-keywords">
							<input type="text" class="regular-text" name="lsc_settings[urls][__i__][keywords]" value="" placeholder="For example: teams, meeting, class">
						</td>
						<td>
							<input type="url" class="large-text code" name="lsc_settings[urls][__i__][url]" value="" placeholder="https://e.swedishinstitute.edu/knowledge-base/...">
						</td>
						<td class="lsc-col-del">
							<button type="button" class="button-link lsc-remove-url" aria-label="Remove this URL">Remove</button>
						</td>
					</tr>
				</template>

				<h2 class="title">2. Web-scraping MCP server</h2>
				<p class="description">This is the tool that fetches and reads each page live, in a real browser in the cloud. All options work without any account or key. The default, "Rotate all free services", uses all of them in turn so their free limits add up.</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="lsc-mcp-preset">Scraping service</label></th>
						<td>
							<select id="lsc-mcp-preset" name="lsc_settings[mcp_preset]">
								<?php foreach ( $presets as $key => $p ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $preset, $key ); ?>><?php echo esc_html( $p['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description" id="lsc-preset-help"><?php echo esc_html( $presets[ $preset ]['help'] ); ?></p>
							<p class="description">Endpoint in use: <code id="lsc-endpoint-preview"><?php echo esc_html( $mcp['endpoint'] ); ?></code> &middot; Tool: <code id="lsc-tool-preview"><?php echo esc_html( $mcp['tool'] ); ?></code></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lsc-mcp-key">API key (optional)</label></th>
						<td>
							<input type="password" class="regular-text" id="lsc-mcp-key" name="lsc_settings[mcp_api_key]" value="<?php echo esc_attr( $s['mcp_api_key'] ); ?>" autocomplete="new-password" spellcheck="false">
							<p class="description">Used for the service you pick above. Leave empty to use the free level. Not used when the services rotate.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lsc-max-urls">Max pages per question</label></th>
						<td>
							<input type="number" class="small-text" id="lsc-max-urls" name="lsc_settings[max_urls]" min="1" max="20" value="<?php echo (int) $s['max_urls']; ?>">
							<p class="description">Each enabled page is fetched live for every question. More pages means slower answers and more requests to the scraping service.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Exa search</th>
						<td>
							<label for="lsc-exa-search">
								<input type="checkbox" id="lsc-exa-search" name="lsc_settings[exa_search]" value="1" <?php checked( ! empty( $s['exa_search'] ) ); ?>>
								Find pages with Exa search first
							</label>
							<p class="description">When on, Scout asks Exa for the top pages about the question on this site, reads those pages live, and answers from them. If Exa finds no pages, or the search fails, Scout reads the page list above instead. Needs an Exa API key.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lsc-exa-key">Exa API key</label></th>
						<td>
							<input type="password" class="regular-text" id="lsc-exa-key" name="lsc_settings[exa_api_key]" value="<?php echo esc_attr( $s['exa_api_key'] ); ?>" autocomplete="new-password" spellcheck="false">
							<p class="description">Used only for Exa search. Get a key at https://dashboard.exa.ai/api-keys.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Google search fallback</th>
						<td>
							<label for="lsc-google-search">
								<input type="checkbox" id="lsc-google-search" name="lsc_settings[google_search]" value="1" <?php checked( ! empty( $s['google_search'] ) ); ?>>
								Search Google when the pages have no answer
							</label>
							<p class="description">When on, and no passage on the pages matches the question, Scout runs a Google search for the question and reads the top 3 results live. The answer then says it comes from the web. Google's own search API is closed to new customers, so Scout uses Serper, which returns Google results. Needs a Serper API key.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lsc-serper-key">Serper API key</label></th>
						<td>
							<input type="password" class="regular-text" id="lsc-serper-key" name="lsc_settings[serper_api_key]" value="<?php echo esc_attr( $s['serper_api_key'] ); ?>" autocomplete="new-password" spellcheck="false">
							<p class="description">Used only for the Google search fallback. Get a free key (2,500 searches, no card) at https://serper.dev.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">3. Chat widget</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Floating chat button</th>
						<td>
							<label for="lsc-show-widget">
								<input type="checkbox" id="lsc-show-widget" name="lsc_settings[show_widget]" value="1" <?php checked( ! empty( $s['show_widget'] ) ); ?>>
								Show the chat button on all public pages
							</label>
							<p class="description">You can also place the chat inside a page with the shortcode <code>[scraper_chat]</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lsc-widget-title">Chat title and button label</label></th>
						<td><input type="text" class="regular-text" id="lsc-widget-title" name="lsc_settings[widget_title]" value="<?php echo esc_attr( $s['widget_title'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="lsc-widget-intro">Welcome message</label></th>
						<td><textarea class="large-text" rows="2" id="lsc-widget-intro" name="lsc_settings[widget_intro]"><?php echo esc_textarea( $s['widget_intro'] ); ?></textarea></td>
					</tr>
				</table>

				<?php submit_button( 'Save Settings' ); ?>
			</form>

			<hr>
			<h2 class="title">Test the chatbot</h2>
			<p class="description">Save your settings first. This sends a real question to the chatbot. It reads the enabled pages live, just like a visitor question.</p>
			<p>
				<label class="screen-reader-text" for="lsc-test-question">Test question</label>
				<input type="text" class="regular-text" id="lsc-test-question" placeholder="For example: How do I share my screen?" maxlength="500">
				<button type="button" class="button button-secondary" id="lsc-test-btn">Ask</button>
			</p>
			<div id="lsc-test-status" class="description" role="status"></div>
			<div id="lsc-test-result" class="lsc-test-result" hidden></div>
		</div>
		<?php
	}
}
