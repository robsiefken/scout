<?php
/**
 * Plugin updates from the GitHub repository.
 *
 * WordPress checks the readme.txt "Stable tag" on the repository's main branch.
 * When that version is higher than the installed one, WordPress offers the
 * update on the Plugins and Updates pages and installs the new files through
 * its normal plugin updater.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * GitHub update checker and installer helper.
 */
class LSC_Updates {

	/**
	 * GitHub repository, as owner/name.
	 */
	const REPO = 'robsiefken/scout';

	/**
	 * Branch that holds the current plugin files.
	 */
	const BRANCH = 'main';

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source' ), 10, 4 );
	}

	/**
	 * Version of the plugin in the repository (readme.txt Stable tag).
	 *
	 * @return string Empty string when the repository cannot be read.
	 */
	public static function remote_version() {
		// The time value skips the GitHub content cache (5 minutes), so a new
		// version shows on the first update check after a push.
		$url = 'https://raw.githubusercontent.com/' . self::REPO . '/' . self::BRANCH . '/readme.txt?nocache=' . time();
		$res = wp_remote_get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => 'Scout/' . ( defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return '';
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( preg_match( '/^Stable tag:\s*([0-9A-Za-z.\-]+)\s*$/mi', $body, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Download URL of the current plugin files on the main branch.
	 *
	 * @return string
	 */
	public static function package_url() {
		return 'https://github.com/' . self::REPO . '/archive/refs/heads/' . self::BRANCH . '.zip';
	}

	/**
	 * Add the update to the WordPress update list when the repository has a newer version.
	 *
	 * @param mixed $transient Update plugins transient.
	 * @return mixed
	 */
	public static function check_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$remote = self::remote_version();
		if ( '' === $remote || ! version_compare( $remote, LSC_VERSION, '>' ) ) {
			return $transient;
		}
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		$basename = plugin_basename( LSC_FILE );
		// WordPress reads the update entry as an object (for example $update->new_version).
		$transient->response[ $basename ] = (object) array(
			'slug'         => 'scout',
			'plugin'       => $basename,
			'new_version'  => $remote,
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => self::package_url(),
			'icons'        => array(),
			'banners'      => array(),
			'tested'       => '7.2',
			'requires_php' => '7.4',
		);
		return $transient;
	}

	/**
	 * Data for the "View details" window of the update.
	 *
	 * @param mixed  $result Result.
	 * @param string $action API action.
	 * @param object $args   API arguments.
	 * @return mixed
	 */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) || 'scout' !== $args->slug ) {
			return $result;
		}
		$remote = self::remote_version();
		if ( '' === $remote ) {
			$remote = LSC_VERSION;
		}
		return (object) array(
			'name'          => 'Scout',
			'slug'          => 'scout',
			'version'       => $remote,
			'author'        => '<a href="https://www.swedishinstitute.edu/">Swedish Institute</a>',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => 'A chatbot that reads the pages you choose in real time through a free web-scraping MCP server and answers visitor questions from them.',
				'changelog'   => 'Updates come from the GitHub repository: <a href="https://github.com/' . esc_attr( self::REPO ) . '/commits/' . esc_attr( self::BRANCH ) . '">github.com/' . esc_html( self::REPO ) . '</a>.',
			),
			'download_link' => self::package_url(),
		);
	}

	/**
	 * Make sure the unpacked package has the folder name that WordPress expects.
	 *
	 * A GitHub ZIP (scout-main) has a wrapper folder with the plugin files at its
	 * top. WordPress would install it as a second plugin (scout-main) next to
	 * the installed one. This renames the wrapper folder to the folder this
	 * plugin is installed in, so updates and ZIP uploads replace the plugin in
	 * place and no second copy is installed.
	 *
	 * Older GitHub ZIPs have a live-scraper-chatbot folder inside the wrapper
	 * folder. That inner folder is used as the source.
	 *
	 * @param string $source        Folder with the unpacked files.
	 * @param string $remote_source Working folder.
	 * @param object $upgrader      Upgrader object.
	 * @param array  $hook_extra    Extra data about the update or install.
	 * @return string
	 */
	public static function fix_source( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;

		if ( is_wp_error( $source ) || ! is_array( $hook_extra ) ) {
			return $source;
		}

		// An update of this plugin, or a plugin ZIP upload.
		$basename   = plugin_basename( LSC_FILE );
		$folder     = dirname( $basename ); // Folder this plugin is installed in, for example live-scraper-chatbot or scout-main.
		$is_update  = ( isset( $hook_extra['plugin'] ) && $hook_extra['plugin'] === $basename )
			|| ( isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) && in_array( $basename, $hook_extra['plugins'], true ) );
		$is_install = isset( $hook_extra['type'], $hook_extra['action'] ) && 'plugin' === $hook_extra['type'] && 'install' === $hook_extra['action'];
		if ( ! $is_update && ! $is_install || '' === $folder || '.' === $folder || '/' === $folder ) {
			return $source;
		}

		$source = trailingslashit( $source );
		if ( $folder === basename( untrailingslashit( $source ) ) ) {
			return $source;
		}

		// GitHub ZIP with a live-scraper-chatbot folder inside the wrapper folder.
		if ( file_exists( $source . 'live-scraper-chatbot/live-scraper-chatbot.php' ) ) {
			return $source . 'live-scraper-chatbot/';
		}

		// GitHub ZIP of the main branch: plugin files at the top of the wrapper folder.
		if ( ! file_exists( $source . 'live-scraper-chatbot.php' ) ) {
			return $source;
		}
		$new_source = trailingslashit( dirname( untrailingslashit( $source ) ) ) . $folder;
		if ( ! $wp_filesystem || ! $wp_filesystem->move( $source, $new_source, true ) ) {
			return $source;
		}
		return trailingslashit( $new_source );
	}
}
