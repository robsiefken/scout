<?php
/**
 * Live page scraping through the MCP server.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads pages live. If a live read fails, the last good copy (up to 12 hours old)
 * is used as a fallback.
 */
class LSC_Scraper {

	/**
	 * How long a saved page copy stays valid as a fallback, in seconds.
	 */
	const CACHE_TTL = 43200;

	/**
	 * Fetch all given URLs live and return clean page text.
	 *
	 * @param array $rows     URL rows: {url, label}.
	 * @param array $settings Plugin settings.
	 * @return array {pages: array[], errors: string[]}
	 */
	public static function scrape( $rows, $settings ) {
		$result = array(
			'pages'  => array(),
			'errors' => array(),
		);

		$mcp = LSC_Settings::effective_mcp( $settings );
		if ( '' === $mcp['endpoint'] || '' === $mcp['tool'] ) {
			$result['errors'][] = 'The scraping MCP server is not set up.';
			return $result;
		}

		$client = new LSC_MCP_Client( $mcp['endpoint'], $mcp['headers'] );
		$init   = $client->initialize( 20 );
		if ( empty( $init['ok'] ) ) {
			$result['errors'][] = 'MCP connection failed: ' . $init['error'];
		}

		$args_list = array();
		foreach ( $rows as $row ) {
			$args_list[] = self::build_args( $mcp['args'], $row['url'] );
		}

		$responses = $client->call_tool_many( $mcp['tool'], $args_list, 30 );

		foreach ( array_values( $rows ) as $i => $row ) {
			$url    = (string) $row['url'];
			$label  = isset( $row['label'] ) ? (string) $row['label'] : '';
			$res    = isset( $responses[ $i ] ) ? $responses[ $i ] : array( 'ok' => false, 'error' => 'No reply.', 'text' => '' );
			$text   = '';
			$title  = '';

			if ( ! empty( $res['ok'] ) ) {
				list( $text, $title ) = self::extract_text( $res['text'] );
				$text                 = self::clean( $text );
			}

			if ( '' !== $text ) {
				set_transient(
					self::cache_key( $url ),
					array( 'text' => $text, 'title' => $title ),
					self::CACHE_TTL
				);
				$result['pages'][] = array(
					'url'    => $url,
					'label'  => $label,
					'title'  => '' !== $title ? $title : ( '' !== $label ? $label : self::url_label( $url ) ),
					'text'   => $text,
					'cached' => false,
				);
				continue;
			}

			// Live read failed. Use the last good copy if there is one.
			$cached = get_transient( self::cache_key( $url ) );
			if ( is_array( $cached ) && ! empty( $cached['text'] ) ) {
				$c_title = ! empty( $cached['title'] ) ? (string) $cached['title'] : ( '' !== $label ? $label : self::url_label( $url ) );
				$result['pages'][] = array(
					'url'    => $url,
					'label'  => $label,
					'title'  => $c_title,
					'text'   => (string) $cached['text'],
					'cached' => true,
				);
				$result['errors'][] = $url . ': live read failed, used a saved copy';
			} else {
				$err = ! empty( $res['error'] ) ? $res['error'] : 'no text was returned';
				$result['errors'][] = $url . ': ' . $err;
			}
		}

		return $result;
	}

	/**
	 * Transient key for a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function cache_key( $url ) {
		return 'lsc_page_' . md5( strtolower( trim( $url ) ) );
	}

	/**
	 * Fill the URL into the JSON arguments template.
	 *
	 * @param string $template JSON with {{url}} placeholders inside quotes.
	 * @param string $url      Page URL.
	 * @return array
	 */
	private static function build_args( $template, $url ) {
		$escaped = (string) wp_json_encode( (string) $url );
		$escaped = substr( $escaped, 1, -1 ); // Without the outer quotes.
		$json    = str_replace( '{{url}}', $escaped, (string) $template );
		$args    = json_decode( $json, true );
		if ( ! is_array( $args ) ) {
			$args = array( 'url' => (string) $url );
		}
		return $args;
	}

	/**
	 * Pull clean page text (and title when found) out of the tool text.
	 *
	 * Most scraping tools wrap the page in JSON: {markdown: "..."} or
	 * {data: {markdown: "..."}}. Plain text is used as it is.
	 *
	 * @param string $raw Tool text.
	 * @return array {text, title}
	 */
	private static function extract_text( $raw ) {
		$raw     = (string) $raw;
		$text    = '';
		$title   = '';
		$decoded = json_decode( trim( $raw ), true );

		if ( is_array( $decoded ) ) {
			$title = self::pick_string( $decoded, array( array( 'metadata', 'title' ), array( 'meta', 'title' ), array( 'data', 'metadata', 'title' ), array( 'data', 'title' ), array( 'title' ) ) );
			$text  = self::pick_string(
				$decoded,
				array(
					array( 'markdown' ),
					array( 'data', 'markdown' ),
					array( 'content' ),
					array( 'data', 'content' ),
					array( 'text' ),
					array( 'data', 'text' ),
					array( 'html' ),
					array( 'data', 'html' ),
				)
			);
		}

		if ( '' === trim( $text ) ) {
			$text = $raw;
		}

		// Try to find a title in markdown front matter or the first heading.
		if ( '' === $title ) {
			if ( preg_match( '/^---\s*\n(.*?)\n---\s*\n/s', $text, $m ) ) {
				if ( preg_match( '/^title:\s*(.+)$/mi', $m[1], $tm ) ) {
					$title = trim( $tm[1], " \t\"'" );
				}
			}
		}
		if ( '' === $title && preg_match( '/^#\s+(.+)$/m', $text, $m ) ) {
			$title = trim( $m[1] );
		}

		return array( $text, wp_strip_all_tags( $title ) );
	}

	/**
	 * Read a nested string value from an array.
	 *
	 * @param array $data Data.
	 * @param array $paths List of key paths.
	 * @return string
	 */
	private static function pick_string( $data, $paths ) {
		foreach ( $paths as $path ) {
			$cur = $data;
			foreach ( $path as $key ) {
				if ( ! is_array( $cur ) || ! isset( $cur[ $key ] ) ) {
					$cur = null;
					break;
				}
				$cur = $cur[ $key ];
			}
			if ( is_string( $cur ) && '' !== trim( $cur ) ) {
				return $cur;
			}
		}
		return '';
	}

	/**
	 * Turn markdown page text into plain readable text.
	 *
	 * @param string $text Raw page text.
	 * @return string
	 */
	private static function clean( $text ) {
		$text = (string) $text;

		// Remove YAML front matter.
		$text = preg_replace( '/^---\s*\n.*?\n---\s*\n/s', '', $text );

		// Remove HTML comments and scripts/styles.
		$text = preg_replace( '/<!--.*?-->/s', '', $text );
		$text = preg_replace( '#<(script|style|noscript)[^>]*>.*?</\1>#is', '', $text );

		// Remove images, keep link text, drop raw HTML tags.
		$text = preg_replace( '/!\[[^\]]*\]\([^)]*\)/', '', $text );
		$text = preg_replace( '/\[([^\]]+)\]\([^)]*\)/', '$1', $text );
		$text = wp_strip_all_tags( $text );

		// Markdown heading marks and list markers at line start.
		$text = preg_replace( '/^[ \t]*#{1,6}[ \t]+/m', '', $text );
		$text = str_replace( array( '**', '__', '~~' ), '', $text );

		// Normalize white space.
		$text = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $text );
		$text = preg_replace( '/[ ]{2,}/', ' ', $text );
		$text = preg_replace( '/\n{3,}/', "\n\n", $text );
		$text = trim( (string) $text );

		// Keep the text small enough to search quickly.
		$limit = 20000;
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) > $limit : strlen( $text ) > $limit ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
		}

		return $text;
	}

	/**
	 * Short readable name from a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function url_label( $url ) {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return (string) wp_parse_url( $url, PHP_URL_HOST );
		}
		$parts = explode( '/', $path );
		$last  = end( $parts );
		$last  = str_replace( array( '-', '_' ), ' ', rawurldecode( $last ) );
		return ucwords( $last );
	}
}
