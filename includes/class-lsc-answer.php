<?php
/**
 * Builds an answer from the live page text. It picks the best matching
 * passages, or the steps of the page whose title matches the question,
 * and returns them with links to the source pages.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Answer builder.
 */
class LSC_Answer {

	/**
	 * Words that do not help to find the right passage.
	 *
	 * @var array
	 */
	private static $stop_words = array(
		'the', 'and', 'for', 'you', 'your', 'yours', 'are', 'how', 'what', 'when', 'where', 'which', 'who', 'why',
		'can', 'could', 'would', 'should', 'does', 'did', 'with', 'from', 'that', 'this', 'these', 'those', 'have',
		'has', 'had', 'was', 'were', 'will', 'into', 'about', 'there', 'their', 'they', 'them', 'then', 'than',
		'not', 'but', 'all', 'any', 'our', 'out', 'get', 'got', 'set', 'use', 'using', 'need', 'needs', 'want',
		'please', 'tell', 'show', 'give', 'find', 'know', 'like', 'just', 'also', 'some', 'more', 'most', 'very',
		'much', 'many', 'one', 'two', 'its', 'my', 'me', 'we', 'us', 'do', 'is', 'be', 'to', 'of', 'in', 'on',
		'at', 'by', 'or', 'an', 'if', 'so', 'no', 'yes', 'as', 'up', 'it', 'he', 'she', 'his', 'her', 'am',
	);

	/**
	 * Make the answer.
	 *
	 * @param string $question Visitor question.
	 * @param array  $pages    Pages: {url, label, title, text, cached}.
	 * @param bool   $web      True when the pages come from a web search, not from this site.
	 * @return array {answer, sources: array[]}
	 */
	public static function build( $question, $pages, $web = false ) {
		$terms = self::terms( $question );
		$rank  = self::rank( $terms, $pages );

		if ( empty( $rank ) ) {
			return self::not_found( $pages );
		}

		$top_item  = $rank[0];
		$top_pi    = $top_item['page'];
		$top_title = isset( $top_item['title'] ) ? (float) $top_item['title'] : 0.0;
		$top_score = (float) $top_item['score'];

		// If the best page has a strong title match and has numbered steps, show its steps first.
		$steps_text  = ( $top_title >= 0.5 ) ? self::steps( $pages[ $top_pi ]['text'] ) : '';
		$steps_first = '' !== $steps_text;

		$chosen     = array();
		$per_page   = array();
		$seen_chunk = array();

		if ( $steps_first ) {
			$chosen[]   = array( 'page' => $top_pi, 'chunk' => $steps_text, 'full' => true );
			$per_page[ $top_pi ] = 2;
			$seen_chunk[ md5( $top_item['chunk'] ) ] = true;
		}

		foreach ( $rank as $item ) {
			if ( count( $chosen ) >= 3 ) {
				break;
			}
			$pi = $item['page'];

			// The steps already cover the title-matched page.
			if ( $steps_first && $pi === $top_pi ) {
				continue;
			}

			// Other pages need a solid match, or a page title that matches the question.
			$title_ok = isset( $item['title'] ) && $item['title'] >= 0.5;
			if ( $item['score'] < max( 0.05, $top_score * 0.3 ) && ! $title_ok ) {
				if ( ! $steps_first ) {
					break;
				}
				continue;
			}

			$hash  = md5( $item['chunk'] );
			$count = isset( $per_page[ $pi ] ) ? $per_page[ $pi ] : 0;
			if ( $count >= 2 || isset( $seen_chunk[ $hash ] ) ) {
				continue;
			}
			$per_page[ $pi ]     = $count + 1;
			$seen_chunk[ $hash ] = true;
			$chosen[]            = $item;
		}

		$lines   = array();
		$sources = array();
		$n       = 1;
		foreach ( $chosen as $item ) {
			$page    = $pages[ $item['page'] ];
			$snippet = ! empty( $item['full'] ) ? self::cut( $item['chunk'], 900 ) : self::snippet( $item['chunk'], $terms );
			if ( '' === $snippet ) {
				continue;
			}
			$lines[] = ( $steps_first && 1 === $n ) ? $snippet : ( $n . '. ' . $snippet );
			$n++;
			$key = $page['url'];
			if ( ! isset( $sources[ $key ] ) ) {
				$sources[ $key ] = array(
					'title'  => $page['title'],
					'url'    => $page['url'],
					'cached' => ! empty( $page['cached'] ),
				);
			}
		}

		if ( empty( $lines ) ) {
			return self::not_found( $pages );
		}

		$lead   = $web ? "I could not find this on the site pages, so I searched the web.\n\n" : '';
		$intro  = $steps_first
			? 'Here are the steps from ' . $pages[ $top_pi ]['title'] . ':'
			: ( $web ? 'Here is what I found on the web:' : 'Here is what I found in the pages I read:' );
		$answer = $lead . $intro . "\n\n" . implode( "\n\n", $lines );

		return array(
			'answer'  => $answer,
			'sources' => array_values( $sources ),
		);
	}

	/**
	 * Reply when no passage matched the question.
	 *
	 * @param array $pages Pages.
	 * @return array {answer, sources}
	 */
	private static function not_found( $pages ) {
		$n      = count( $pages );
		$titles = array();
		foreach ( array_slice( $pages, 0, 5 ) as $p ) {
			$titles[] = $p['title'];
		}
		$text  = 'I could not find an answer to that on the pages I checked (' . $n . ' ' . ( 1 === $n ? 'page' : 'pages' ) . ' read live). Please try other words';
		$text .= $titles ? ', or ask about a topic on these pages: ' . implode( ', ', $titles ) . '.' : '.';
		return array(
			'answer'  => $text,
			'sources' => array(),
		);
	}

	/**
	 * Find a run of numbered steps in a page.
	 *
	 * @param string $text Page text.
	 * @return string The steps, one per line. Empty when the page has no step list.
	 */
	private static function steps( $text ) {
		$blocks  = preg_split( '/\n\s*\n+/', (string) $text );
		$runs    = array();
		$current = array();

		foreach ( (array) $blocks as $block ) {
			$block = trim( preg_replace( '/\s+/', ' ', (string) $block ) );
			if ( '' === $block ) {
				continue;
			}
			if ( strlen( $block ) <= 500 && preg_match( '/^\(?0?\d{1,2}[.)]\s+\S/', $block ) ) {
				$current[] = $block;
			} else {
				if ( count( $current ) >= 2 ) {
					$runs[] = $current;
				}
				$current = array();
			}
		}
		if ( count( $current ) >= 2 ) {
			$runs[] = $current;
		}
		if ( empty( $runs ) ) {
			return '';
		}

		// Use the longest run of steps.
		usort(
			$runs,
			function ( $a, $b ) {
				return count( $b ) - count( $a );
			}
		);
		return implode( "\n", $runs[0] );
	}

	/**
	 * Pick question terms and their weights.
	 *
	 * @param string $question Question.
	 * @return array term => weight
	 */
	public static function terms( $question ) {
		$q     = strtolower( remove_accents( (string) $question ) );
		$q     = preg_replace( '/[^a-z0-9\s\-]/', ' ', $q );
		$parts = preg_split( '/\s+/', trim( (string) $q ) );
		$out   = array();

		foreach ( (array) $parts as $part ) {
			$part = trim( (string) $part, '-' );
			$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $part ) : strlen( $part );
			if ( '' === $part || $len < 2 || in_array( $part, self::$stop_words, true ) ) {
				continue;
			}
			$out[ $part ] = isset( $out[ $part ] ) ? $out[ $part ] + 1 : 1;
		}

		// If every word was a stop word, keep the words anyway.
		if ( empty( $out ) ) {
			foreach ( (array) $parts as $part ) {
				$part = trim( (string) $part, '-' );
				$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $part ) : strlen( $part );
				if ( $len >= 2 ) {
					$out[ $part ] = 1;
				}
			}
		}

		// Longer words are usually more important.
		foreach ( $out as $term => $count ) {
			$len          = function_exists( 'mb_strlen' ) ? mb_strlen( $term ) : strlen( $term );
			$out[ $term ] = $count * ( 1 + min( 1.2, $len / 12 ) );
		}

		return $out;
	}

	/**
	 * How much of the question the words of a text cover: 0 to 1.
	 *
	 * Used for page titles and for the link text of linked pages.
	 *
	 * @param string $text  Text to test.
	 * @param array  $terms Question terms and weights (from terms()).
	 * @return float 0 to 1: the share of the question weight found in the text.
	 */
	public static function coverage( $text, $terms ) {
		$total = array_sum( (array) $terms );
		$text  = trim( (string) $text );
		if ( $total <= 0 || '' === $text ) {
			return 0.0;
		}
		$hay  = ' ' . preg_replace( '/[^a-z0-9\s\-]/', ' ', strtolower( remove_accents( $text ) ) ) . ' ';
		$hits = 0.0;
		foreach ( (array) $terms as $term => $weight ) {
			if ( self::term_hits( $hay, $term ) > 0 ) {
				$hits += (float) $weight;
			}
		}
		return min( 1.0, $hits / $total );
	}

	/**
	 * Split a page into small passages.
	 *
	 * Menus and other lists of short lines are left out: they are not passages.
	 *
	 * @param string $text Page text.
	 * @return array
	 */
	private static function chunks( $text ) {
		$blocks = preg_split( '/\n\s*\n+/', (string) $text );
		$out    = array();
		foreach ( (array) $blocks as $block ) {
			if ( self::is_list( $block ) ) {
				continue;
			}
			$block = trim( preg_replace( '/\s+/', ' ', (string) $block ) );
			if ( strlen( $block ) < 25 ) {
				continue;
			}
			if ( strlen( $block ) <= 500 ) {
				$out[] = $block;
				continue;
			}
			$sentences = preg_split( '/(?<=[.!?])\s+/', $block );
			$buf       = '';
			foreach ( (array) $sentences as $sentence ) {
				if ( '' !== $buf && strlen( $buf ) + strlen( $sentence ) > 420 ) {
					$out[] = trim( $buf );
					$buf   = '';
				}
				$buf .= ( '' === $buf ? '' : ' ' ) . $sentence;
			}
			if ( strlen( trim( $buf ) ) >= 25 ) {
				$out[] = trim( $buf );
			}
		}
		return $out;
	}

	/**
	 * True when a block looks like a menu or a list of short lines, not prose.
	 *
	 * Numbered steps are content and do not count. A block of 3 or more short
	 * lines without a sentence end, and with at least 60% of its lines like
	 * that, is a list.
	 *
	 * @param string $block Block of page text (with line breaks).
	 * @return bool
	 */
	private static function is_list( $block ) {
		$lines = preg_split( '/\s*\n\s*/', trim( (string) $block ) );
		if ( ! is_array( $lines ) || count( $lines ) < 3 ) {
			return false;
		}
		$items = 0;
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || preg_match( '/^\(?0?\d{1,2}[.)]\s+/', $line ) ) {
				continue; // A numbered step.
			}
			$line = preg_replace( '/^[-*+•]\s+/', '', $line );
			if ( strlen( $line ) <= 60 && ! preg_match( '/[.!?]$/', $line ) ) {
				$items++;
			}
		}
		return $items >= 3 && $items * 10 >= count( $lines ) * 6;
	}

	/**
	 * Match a term against text, with simple stems for common endings.
	 *
	 * For example "schedule" also finds "scheduling" and "scheduled".
	 *
	 * @param string $hay  Lower-case text with a space at each end.
	 * @param string $term Question term.
	 * @return int Number of matches.
	 */
	private static function term_hits( $hay, $term ) {
		$needles = array( $term );
		$len     = strlen( $term );
		if ( $len >= 4 && 's' === substr( $term, -1 ) ) {
			$needles[] = substr( $term, 0, -1 );
		}
		if ( $len >= 6 && 'e' === substr( $term, -1 ) ) {
			$needles[] = substr( $term, 0, -1 );
		}
		if ( $len >= 6 && 'ing' === substr( $term, -3 ) ) {
			$needles[] = substr( $term, 0, -3 );
		}
		if ( $len >= 5 && 'ed' === substr( $term, -2 ) ) {
			$needles[] = substr( $term, 0, -2 );
		}
		$max = 0;
		foreach ( array_unique( $needles ) as $needle ) {
			if ( strlen( $needle ) >= 3 ) {
				$max = max( $max, substr_count( $hay, $needle ) );
			}
		}
		return $max;
	}

	/**
	 * Score every passage against the question, best first.
	 *
	 * Only passages that match most of the question's content words are
	 * scored. A loose passage (half or fewer of the words) is left out, so the
	 * answer is "I could not find an answer" when nothing matches well.
	 *
	 * @param array $terms Question terms and weights.
	 * @param array $pages Pages.
	 * @return array List of {page, chunk, score, title}
	 */
	private static function rank( $terms, $pages ) {
		$total  = array_sum( $terms );
		$scored = array();

		if ( $total <= 0 ) {
			return $scored;
		}

		// More than half of the question's content words must be in a passage.
		$needed = (int) floor( count( $terms ) / 2 ) + 1;

		foreach ( $pages as $pi => $page ) {
			// How much of the question the page title (or label) covers: 0 to 1.
			$title_match = self::coverage( $page['title'] . ' ' . ( isset( $page['label'] ) ? $page['label'] : '' ), $terms );

			foreach ( self::chunks( $page['text'] ) as $chunk ) {
				$hay       = ' ' . preg_replace( '/[^a-z0-9\s\-]/', ' ', strtolower( remove_accents( $chunk ) ) ) . ' ';
				$chunk_hits = 0;
				$matched    = 0;
				$extra      = 0;
				foreach ( $terms as $term => $weight ) {
					$count = self::term_hits( $hay, $term );
					if ( $count < 1 ) {
						continue;
					}
					$chunk_hits += $weight;
					$matched++;
					$extra      += $weight * ( 1 + log( 1 + min( $count, 4 ) ) );
				}
				// A loose match (half or fewer of the content words) is not an answer.
				if ( $matched < $needed ) {
					continue;
				}
				$score = ( ( $chunk_hits / $total ) * 2 ) + ( $extra / 10 ) + ( 2.0 * $title_match );

				// Short passages (headings, one-line tips) are weaker answers.
				$len = strlen( $chunk );
				if ( $len < 120 ) {
					$score *= 0.4;
				} elseif ( $len < 220 ) {
					$score *= 0.7;
				}

				$scored[] = array(
					'page'  => $pi,
					'chunk' => $chunk,
					'score' => $score,
					'title' => $title_match,
				);
			}
		}

		// Pages whose title matches the question come first, best title match first.
		// Inside one page (or between pages without a title match), the passage score decides.
		usort(
			$scored,
			function ( $a, $b ) {
				$pa = ( $a['title'] >= 0.5 ) ? $a['title'] : 0.0;
				$pb = ( $b['title'] >= 0.5 ) ? $b['title'] : 0.0;
				if ( $pa !== $pb ) {
					return ( $pa < $pb ) ? 1 : -1;
				}
				if ( $a['score'] === $b['score'] ) {
					return 0;
				}
				return ( $a['score'] < $b['score'] ) ? 1 : -1;
			}
		);

		return $scored;
	}

	/**
	 * Short readable excerpt around the best sentence of a passage.
	 *
	 * @param string $chunk Passage.
	 * @param array  $terms Question terms.
	 * @param int    $limit Max length.
	 * @return string
	 */
	private static function snippet( $chunk, $terms, $limit = 330 ) {
		$sentences = preg_split( '/(?<=[.!?])\s+/', trim( (string) $chunk ) );
		if ( ! is_array( $sentences ) || count( $sentences ) <= 1 ) {
			return self::cut( trim( (string) $chunk ), $limit );
		}

		$best       = 0;
		$best_score = -1;
		foreach ( $sentences as $i => $sentence ) {
			$score = self::coverage( $sentence, $terms );
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $i;
			}
		}

		$out = $sentences[ $best ];
		$i   = $best - 1;
		while ( $i >= 0 && strlen( $out ) + strlen( $sentences[ $i ] ) + 1 <= $limit ) {
			$out = $sentences[ $i ] . ' ' . $out;
			$i--;
		}
		$j = $best + 1;
		while ( $j < count( $sentences ) && strlen( $out ) + strlen( $sentences[ $j ] ) + 1 <= $limit ) {
			$out .= ' ' . $sentences[ $j ];
			$j++;
		}

		return self::cut( $out, $limit );
	}

	/**
	 * Cut text to a length, on a word boundary when possible.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max length.
	 * @return string
	 */
	private static function cut( $text, $limit ) {
		$text = trim( (string) $text );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( $len <= $limit ) {
			return $text;
		}
		$short = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit - 1 ) : substr( $text, 0, $limit - 1 );
		$space = strrpos( $short, ' ' );
		if ( false !== $space && $space > $limit * 0.6 ) {
			$short = substr( $short, 0, $space );
		}
		return rtrim( $short, " ,;:." ) . '…';
	}
}
