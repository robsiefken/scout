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
 *
 * The plugin also reads links on the same site that are found on each enabled
 * page (one level deep), so answers can use the linked pages too. It picks the
 * links whose link text matches the question best.
 */
class LSC_Scraper {

	/**
	 * How long a saved page copy stays valid as a fallback, in seconds.
	 */
	const CACHE_TTL = 43200;

	/**
	 * Max linked pages read from one enabled page.
	 */
	const MAX_LINKS_PER_PAGE = 3;

	/**
	 * Max linked pages read for one question (all enabled pages together).
	 */
	const MAX_LINKS_TOTAL = 6;

	/**
	 * Max characters kept from one page.
	 */
	const MAX_TEXT = 60000;

	/**
	 * Split the keyword list of one URL row into clean keywords.
	 *
	 * Keywords are separated by commas. Each keyword is made lower case and
	 * has its accents removed, so matching does not depend on capital letters.
	 *
	 * @param array|string $row URL row, or the raw keyword text.
	 * @return string[] Clean keywords, in the order given.
	 */
	public static function row_keywords( $row ) {
		$raw = is_array( $row ) ? ( isset( $row['keywords'] ) ? (string) $row['keywords'] : '' ) : (string) $row;
		$out = array();
		foreach ( (array) preg_split( '/[,;\r\n]+/', $raw ) as $part ) {
			$kw = self::normalize_text( $part );
			if ( '' !== $kw && ! in_array( $kw, $out, true ) ) {
				$out[] = $kw;
			}
		}
		return $out;
	}

	/**
	 * Lower case text without accents. Only letters and digits are kept, and
	 * runs of other characters become one space, so "e-mail" and "e mail" match.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize_text( $text ) {
		$text = function_exists( 'remove_accents' ) ? remove_accents( (string) $text ) : (string) $text;
		$text = strtolower( $text );
		$text = preg_replace( '/[^a-z0-9]+/', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * True when the question contains the keyword as a whole word, or as a
	 * plural with a trailing "s" or "es". "team" matches "teams"; "pay"
	 * does not match "paylocity".
	 *
	 * @param string $question_key Normalized question text.
	 * @param string $keyword      Normalized keyword.
	 * @return bool
	 */
	private static function question_has_keyword( $question_key, $keyword ) {
		$pattern = '/(?<![a-z0-9])' . preg_quote( $keyword, '/' ) . '(?:e?s)?(?![a-z0-9])/';
		return 1 === preg_match( $pattern, $question_key );
	}

	/**
	 * Pick the URL rows to read for a question by the keywords of each row.
	 *
	 * Rows without keywords are always used. When a keyword of one or more
	 * other rows is in the question, those rows are used too. Rows with
	 * keywords that do not match are left out. When no keyword is in the
	 * question, all rows are used.
	 *
	 * @param array  $rows     URL rows: {url, label, keywords}.
	 * @param string $question Visitor question.
	 * @return array Rows to read, in the same order. Keys are kept.
	 */
	public static function select_rows( $rows, $question ) {
		$q = self::normalize_text( (string) $question );
		if ( '' === $q || empty( $rows ) ) {
			return $rows;
		}
		$matched = array();
		$hit     = false;
		foreach ( $rows as $i => $row ) {
			$keywords = self::row_keywords( $row );
			if ( empty( $keywords ) ) {
				$matched[ $i ] = $row;
				continue;
			}
			foreach ( $keywords as $kw ) {
				if ( self::question_has_keyword( $q, $kw ) ) {
					$matched[ $i ] = $row;
					$hit          = true;
					break;
				}
			}
		}
		return $hit ? $matched : $rows;
	}

	/**
	 * Fetch all given URLs live and return clean page text.
	 *
	 * Rows without keywords are always read. Rows with keywords are read when
	 * a keyword matches the question; when no keyword matches, all rows are
	 * read (see select_rows()).
	 *
	 * Linked pages on the same site as an enabled page are also read, one level
	 * deep (links on a linked page are not followed). The links are picked by
	 * matching their link text to the question. When $follow_links is false,
	 * links on the pages are not read (used for web search results).
	 *
	 * @param array  $rows         URL rows: {url, label, keywords}.
	 * @param array  $settings     Plugin settings.
	 * @param string $question     Visitor question. Page keywords and link text are matched against it.
	 * @param bool   $follow_links Read same-site links found on the pages.
	 * @return array {pages: array[], errors: string[]}
	 */
	public static function scrape( $rows, $settings, $question = '', $follow_links = true ) {
		$result = array(
			'pages'  => array(),
			'errors' => array(),
		);

		// Keyword rule: rows without keywords are always read; rows with keywords
		// are read when one of their keywords is in the question.
		$rows = self::select_rows( $rows, $question );

		$mcp = LSC_Settings::effective_mcp( $settings );
		if ( empty( $mcp['rotate'] ) && ( '' === $mcp['endpoint'] || '' === $mcp['tool'] ) ) {
			$result['errors'][] = 'The scraping MCP server is not set up.';
			return $result;
		}

		$rows      = array_values( $rows );
		$urls      = array();
		$seen      = array();
		foreach ( $rows as $row ) {
			$urls[] = (string) $row['url'];
			$key    = self::url_key( $row['url'] );
			if ( '' !== $key ) {
				$seen[ $key ] = true;
			}
		}

		$responses  = self::fetch_urls( $urls, $settings, 30, $result['errors'] );
		$page_links = array();

		foreach ( $rows as $i => $row ) {
			$url   = (string) $row['url'];
			$label = isset( $row['label'] ) ? (string) $row['label'] : '';
			$res   = isset( $responses[ $i ] ) ? $responses[ $i ] : array( 'ok' => false, 'error' => 'No reply.', 'text' => '' );
			$text  = '';
			$title = '';
			$links = array();

			if ( ! empty( $res['ok'] ) ) {
				list( $raw_text, $title ) = self::extract_text( $res['text'] );
				$text                     = self::clean( $raw_text );
				if ( $follow_links ) {
					$links = self::find_links( $raw_text, $url );
				}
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

				// Keep this page's same-site links. They are picked for reading
				// after all pages are read, by how well the link text matches the question.
				$page_links[ $i ] = $links;
				continue;
			}

			// Live read failed. Use the last good copy if there is one.
			$err  = ! empty( $res['error'] ) ? $res['error'] : 'no text was returned';
			$page = self::from_cache( $url, $label );
			if ( $page ) {
				$result['pages'][]  = $page;
				$result['errors'][] = $url . ': live read failed (' . $err . '), used a saved copy';
			} else {
				$result['errors'][] = $url . ': ' . $err;
			}
		}

		// Pick the linked pages whose link text matches the question best.
		$link_rows = self::pick_links( $page_links, $question, $seen );

		// Read the linked pages (one level deep).
		if ( ! empty( $link_rows ) ) {
			$link_responses = self::fetch_urls( wp_list_pluck( $link_rows, 'url' ), $settings, 30, $result['errors'] );

			foreach ( $link_rows as $i => $link_row ) {
				$url   = $link_row['url'];
				$label = $link_row['label'];
				$res   = isset( $link_responses[ $i ] ) ? $link_responses[ $i ] : array( 'ok' => false, 'error' => 'No reply.', 'text' => '' );
				$text  = '';
				$title = '';

				if ( ! empty( $res['ok'] ) ) {
					list( $raw_text, $title ) = self::extract_text( $res['text'] );
					$text                     = self::clean( $raw_text );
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

				$err  = ! empty( $res['error'] ) ? $res['error'] : 'no text was returned';
				$page = self::from_cache( $url, $label );
				if ( $page ) {
					$result['pages'][]  = $page;
					$result['errors'][] = $url . ': live read failed (' . $err . '), used a saved copy';
				} else {
					$result['errors'][] = $url . ': ' . $err;
				}
			}
		}

		return $result;
	}

	/**
	 * Read the given URLs live, one response per URL in the same order.
	 *
	 * With the "rotate" preset each URL goes to the next free service (Firecrawl,
	 * Geonode, You.com, Jina AI, Exa, Keenable). The starting service moves on with every
	 * question, so the services take turns and their free limits add up. A URL
	 * that fails on one service is tried again on the next service.
	 *
	 * @param string[] $urls     Page URLs in order.
	 * @param array    $settings Plugin settings.
	 * @param int      $timeout  Seconds per call.
	 * @param array    $errors   Error messages (changed in place).
	 * @return array[] Responses in the same order: {ok, error, text}
	 */
	private static function fetch_urls( $urls, $settings, $timeout, &$errors ) {
		$urls    = array_values( $urls );
		$none    = array( 'ok' => false, 'error' => 'No reply.', 'text' => '' );
		$results = array_fill( 0, count( $urls ), $none );
		if ( empty( $urls ) ) {
			return $results;
		}

		$mcp = LSC_Settings::effective_mcp( $settings );

		// One service for all URLs.
		if ( empty( $mcp['rotate'] ) ) {
			$client = new LSC_MCP_Client( $mcp['endpoint'], $mcp['headers'] );
			$init   = $client->initialize( 20 );
			if ( empty( $init['ok'] ) ) {
				$errors[] = 'MCP connection failed: ' . $init['error'];
			}
			$args_list = array();
			foreach ( $urls as $url ) {
				$args_list[] = self::build_args( $mcp['args'], $url );
			}
			$out = $client->call_tool_many( $mcp['tool'], $args_list, $timeout );
			foreach ( $urls as $i => $url ) {
				if ( isset( $out[ $i ] ) ) {
					$results[ $i ] = $out[ $i ];
				}
			}
			return $results;
		}

		// Rotation: the free services take turns.
		$services = LSC_Settings::rotation_services();
		$count    = count( $services );
		if ( $count < 1 ) {
			$errors[] = 'The scraping MCP server is not set up.';
			return $results;
		}
		$start = ( (int) get_option( 'lsc_rotate_pos', 0 ) ) % $count;
		update_option( 'lsc_rotate_pos', ( $start + count( $urls ) ) % $count, false );

		$clients  = array();
		$ready    = array();
		$assigned = array();
		foreach ( $urls as $i => $url ) {
			$assigned[ $i ] = ( $start + $i ) % $count;
		}

		// Round 1: first choice for each URL. Round 2: one more try on the next service.
		for ( $round = 0; $round < 2; $round++ ) {
			$groups = array();
			foreach ( $assigned as $i => $svc ) {
				if ( null !== $svc ) {
					$groups[ $svc ][] = $i;
				}
			}

			foreach ( $groups as $svc => $indexes ) {
				$s = $services[ $svc ];
				if ( ! isset( $clients[ $svc ] ) ) {
					$clients[ $svc ] = new LSC_MCP_Client( $s['endpoint'], $s['headers'] );
					$init            = $clients[ $svc ]->initialize( 20 );
					$ready[ $svc ]   = ! empty( $init['ok'] );
					if ( ! $ready[ $svc ] ) {
						$errors[] = 'MCP connection failed (' . $s['key'] . '): ' . $init['error'];
					}
				}
				if ( empty( $ready[ $svc ] ) ) {
					continue;
				}
				$args_list = array();
				foreach ( $indexes as $i ) {
					$args_list[] = self::build_args( $s['args'], $urls[ $i ] );
				}
				$out = $clients[ $svc ]->call_tool_many( $s['tool'], $args_list, $timeout );
				foreach ( $indexes as $k => $i ) {
					if ( isset( $out[ $k ] ) ) {
						$results[ $i ] = $out[ $k ];
					}
				}
			}

			if ( $round > 0 ) {
				break;
			}

			// URLs that failed get one more try on the next service.
			$retry = false;
			foreach ( $assigned as $i => $svc ) {
				if ( null === $svc ) {
					continue;
				}
				if ( empty( $results[ $i ]['ok'] ) ) {
					$assigned[ $i ] = ( $svc + 1 ) % $count;
					$retry          = true;
				} else {
					$assigned[ $i ] = null;
				}
			}
			if ( ! $retry ) {
				break;
			}
		}

		return $results;
	}

	/**
	 * Saved copy of a page, when there is one.
	 *
	 * @param string $url   Page URL.
	 * @param string $label Label from the settings or the link text.
	 * @return array|null
	 */
	private static function from_cache( $url, $label ) {
		$cached = get_transient( self::cache_key( $url ) );
		if ( ! is_array( $cached ) || empty( $cached['text'] ) ) {
			return null;
		}
		return array(
			'url'    => $url,
			'label'  => $label,
			'title'  => ! empty( $cached['title'] ) ? (string) $cached['title'] : ( '' !== $label ? $label : self::url_label( $url ) ),
			'text'   => (string) $cached['text'],
			'cached' => true,
		);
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
	 * Host name for link checks: lower case, without a leading "www.".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function host_key( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		return (string) preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Key to compare URLs and skip duplicates.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function url_key( $url ) {
		$parts = wp_parse_url( trim( (string) $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || '' === self::host_key( $url ) ) {
			return '';
		}
		$key = ( isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https' ) . '://' . self::host_key( $url );
		$key .= isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$key .= '?' . $parts['query'];
		}
		return $key;
	}

	/**
	 * True for links that must not be read (admin pages, files and so on).
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	private static function skip_link( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $path || '/' === $path ) {
			return true; // The site home page is not a linked content page.
		}
		if ( preg_match( '#/(wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|xmlrpc\.php|feed)(/|$)#i', $path ) ) {
			return true;
		}
		if ( preg_match( '/\.(jpe?g|png|gif|svg|webp|ico|bmp|pdf|zip|rar|7z|gz|docx?|xlsx?|pptx?|csv|mp[34]|mov|avi|wav|mp3|ogg|webm|css|js|json|xml|ics)$/i', $path ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Find links to the same site in page text (markdown or HTML).
	 *
	 * @param string $text     Page text.
	 * @param string $base_url Page URL.
	 * @return array List of {url, label}, in page order.
	 */
	private static function find_links( $text, $base_url ) {
		$out  = array();
		$text = (string) $text;
		$host = self::host_key( $base_url );
		if ( '' === $host ) {
			return $out;
		}

		$matches = array();
		// Markdown links: [text](url) or [text](url "title").
		if ( preg_match_all( '/\[([^\]\n]{1,200})\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$matches[] = array( 'url' => $hit[2], 'label' => $hit[1] );
			}
		}
		// HTML links: <a href="url">text</a>.
		if ( preg_match_all( '/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$matches[] = array( 'url' => $hit[1], 'label' => $hit[2] );
			}
		}

		foreach ( $matches as $hit ) {
			$href = trim( html_entity_decode( (string) $hit['url'], ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $href || '#' === $href[0] ) {
				continue;
			}
			if ( preg_match( '/^(mailto|tel|sms|fax|javascript|data):/i', $href ) ) {
				continue;
			}
			// Drop the part after #.
			$href = preg_replace( '/#.*$/', '', $href );
			if ( '' === $href ) {
				continue;
			}
			if ( ! preg_match( '#^https?://#i', $href ) ) {
				if ( ! class_exists( 'WP_Http' ) ) {
					continue;
				}
				$href = WP_Http::make_absolute_url( $href, $base_url );
			}
			$href = esc_url_raw( $href, array( 'http', 'https' ) );
			if ( '' === $href || self::host_key( $href ) !== $host || self::skip_link( $href ) ) {
				continue;
			}
			$label = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $hit['label'] ) ) );
			$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 80 ) : substr( $label, 0, 80 );
			$out[] = array( 'url' => $href, 'label' => $label );
		}

		return $out;
	}

	/**
	 * Pick the same-site links to read for one question.
	 *
	 * Each link label is scored against the question words with the same
	 * weights that the answer builder uses (LSC_Answer::coverage()). The best
	 * matches come first. Up to MAX_LINKS_PER_PAGE links are taken from one
	 * page, and up to MAX_LINKS_TOTAL links in all. Links that do not match
	 * the question are not read. When the question has no words to match (for
	 * example a direct scrape() call without a question), the first links in
	 * page order are used.
	 *
	 * @param array  $page_links Per page: list of {url, label}, in page order.
	 * @param string $question   Visitor question.
	 * @param array  $seen       URL keys already read (enabled pages); changed in place.
	 * @return array List of {url, label} to read.
	 */
	private static function pick_links( $page_links, $question, &$seen ) {
		$terms      = LSC_Answer::terms( (string) $question );
		$candidates = array();

		foreach ( $page_links as $pi => $links ) {
			foreach ( $links as $link ) {
				$candidates[] = array(
					'page'  => $pi,
					'url'   => $link['url'],
					'label' => $link['label'],
					'score' => LSC_Answer::coverage( $link['label'], $terms ),
				);
			}
		}

		// With question words: best match first, and links without a match are
		// not read. Equal scores stay in page order. Without question words:
		// the first links in page order.
		if ( $terms ) {
			$groups = array();
			foreach ( $candidates as $item ) {
				if ( $item['score'] > 0 ) {
					$groups[ (string) $item['score'] ][] = $item;
				}
			}
			krsort( $groups, SORT_NUMERIC );
			$candidates = array();
			foreach ( $groups as $group ) {
				$candidates = array_merge( $candidates, $group );
			}
		}

		$chosen   = array();
		$per_page = array();
		foreach ( $candidates as $item ) {
			$count = isset( $per_page[ $item['page'] ] ) ? $per_page[ $item['page'] ] : 0;
			if ( $count >= self::MAX_LINKS_PER_PAGE || count( $chosen ) >= self::MAX_LINKS_TOTAL ) {
				continue;
			}
			$key = self::url_key( $item['url'] );
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ]              = true;
			$per_page[ $item['page'] ] = $count + 1;
			$chosen[]                  = array(
				'url'   => $item['url'],
				'label' => $item['label'],
			);
		}

		return $chosen;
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
			$title = self::pick_string( $decoded, array( array( 'output', 'title' ), array( 'output', 'contents', 'metadata', 'title' ), array( 'metadata', 'title' ), array( 'meta', 'title' ), array( 'data', 'metadata', 'title' ), array( 'data', 'title' ), array( 'title' ) ) );
			$text  = self::pick_string(
				$decoded,
				array(
					array( 'output', 'contents', 'full_page', 'markdown' ),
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

		// Keenable Fetch text: "session_id: ...\nid: ...\n\nTitle: ...\nURL: ...\nPublished: ...\n\n<markdown>".
		if ( '' === trim( $text ) && preg_match( '/\Asession_id:[^\n]*\nid:[^\n]*\n\s*Title:\s*(.+?)\nURL:[^\n]*\n(?:(?:Published|Truncated):[^\n]*\n)*\n(.*)\z/s', $raw, $km ) ) {
			$title = trim( $km[1], " \t\"'" );
			$text  = (string) $km[2];
		}

		// Jina AI Reader text: "url: ...\ntitle: ...\nlinks:\n  - anchorText: ...\ncontent: >-\n  ...".
		if ( '' === trim( $text ) && preg_match( '/^\s*url:\s*\S+[^\n]*\n\s*title:\s*(.*?)\s*\n/', $raw, $jm ) ) {
			$title = trim( $jm[1], " \t\"'" );
			$body  = '';
			if ( preg_match( '/\ncontent:\s*(?:>-?|\|-?)?\s*\n(.*)\z/s', $raw, $cm ) ) {
				$body = (string) preg_replace( '/^  /m', '', $cm[1] );
			}
			// The same-site links come as a separate list; add them as markdown links.
			if ( preg_match_all( '/^\s*-\s*anchorText:\s*(.+?)\s*\n\s+url:\s*(\S+)\s*$/m', $raw, $lm, PREG_SET_ORDER ) ) {
				$md = array();
				foreach ( $lm as $link ) {
					$md[] = '[' . trim( $link[1] ) . '](' . trim( $link[2] ) . ')';
				}
				$body .= "\n\n" . implode( "\n", $md );
			}
			if ( '' !== trim( $body ) ) {
				$text = $body;
			}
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

		// Lines that hold only links are menus, breadcrumbs or link lists, not page text.
		$text = preg_replace_callback(
			'/^[ \t]*(?:[-*+•][ \t]+)?(?:\[[^\]\n]*\]\([^)\n]*\)[ \t]*)+$/m',
			function () {
				return '';
			},
			$text
		);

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

		// Keep only the main content: no menus or page labels.
		$text = self::main_content( $text );

		// Keep the text small enough to search quickly.
		$limit = self::MAX_TEXT;
		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) > $limit : strlen( $text ) > $limit ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
		}

		return $text;
	}

	/**
	 * Keep the main content of a page: drop the menu lines at the top and at
	 * the bottom (breadcrumbs, header and footer menus) and common page labels.
	 *
	 * A menu line is short, has no sentence end, and is not a numbered step or
	 * a list item with a sentence. A run of 3 or more such lines at the start
	 * or at the end of the page is a menu and is removed.
	 *
	 * @param string $text Plain page text.
	 * @return string
	 */
	private static function main_content( $text ) {
		$lines = explode( "\n", (string) $text );

		// Labels that are never part of an answer.
		$chrome = array( 'skip to main content', 'skip to content', 'you are here', 'you are here:', 'table of contents', 'toggle navigation', 'menu', 'search', 'share', 'print', 'email', 'home' );
		foreach ( $lines as $i => $line ) {
			if ( in_array( strtolower( trim( $line ) ), $chrome, true ) ) {
				$lines[ $i ] = '';
			}
		}

		// True for a menu line: short, no sentence end, not a step.
		$is_menu = function ( $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || strlen( $line ) > 50 ) {
				return false;
			}
			if ( preg_match( '/^\(?0?\d{1,2}[.)]\s+/', $line ) ) {
				return false; // A numbered step.
			}
			if ( preg_match( '/[.!?]$/', $line ) ) {
				return false; // The end of a sentence.
			}
			return str_word_count( $line ) <= 6;
		};

		// Drop the run of menu lines at the top and at the bottom.
		foreach ( array( false, true ) as $from_end ) {
			$order = $from_end ? array_reverse( array_keys( $lines ) ) : array_keys( $lines );
			$run   = array();
			foreach ( $order as $i ) {
				if ( '' === trim( $lines[ $i ] ) ) {
					continue;
				}
				if ( ! $is_menu( $lines[ $i ] ) ) {
					break;
				}
				$run[] = $i;
			}
			if ( count( $run ) >= 3 ) {
				foreach ( $run as $i ) {
					$lines[ $i ] = '';
				}
			}
		}

		$text = implode( "\n", $lines );
		$text = preg_replace( '/\n{3,}/', "\n\n", $text );
		return trim( (string) $text );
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
