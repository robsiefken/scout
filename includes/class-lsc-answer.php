<?php
/**
 * Builds an answer from the question and the live page texts.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds the sentences that best match the question in the scraped pages.
 * No AI model is needed: the answer is made of lines from the pages.
 */
class LSC_Answer {

	/**
	 * Common words that should not drive the match.
	 *
	 * @var string[]
	 */
	private static $stop = array(
		'a', 'an', 'the', 'and', 'or', 'but', 'if', 'then', 'than', 'so', 'of', 'to', 'in', 'on', 'at', 'by', 'for', 'with', 'from', 'as', 'is', 'are', 'was', 'were', 'be', 'been', 'being', 'am', 'do', 'does', 'did', 'done', 'have', 'has', 'had', 'can', 'could', 'will', 'would', 'shall', 'should', 'may', 'might', 'must', 'i', 'me', 'my', 'we', 'our', 'you', 'your', 'he', 'she', 'it', 'its', 'they', 'them', 'their', 'this', 'that', 'these', 'those', 'there', 'here', 'what', 'which', 'who', 'whom', 'whose', 'when', 'where', 'why', 'how', 'about', 'into', 'over', 'after', 'before', 'between', 'under', 'above', 'also', 'just', 'very', 'more', 'most', 'some', 'any', 'all', 'not', 'no', 'yes', 'please', 'tell', 'know', 'need', 'want', 'like', 'get', 'got', 'make', 'made', 'take', 'give', 'find', 'show', 'explain', 'describe', 'mean', 'means', 'meaning', 'much', 'many', 'long', 'often', 'use', 'using', 'used', 'one', 'two', 'three', 'first', 'second', 'next', 'last', 'other', 'another', 'same', 'such', 'only', 'own', 'too', 'both', 'each', 'few', 'through', 'during', 'without', 'within', 'upon', 'per', 'via', 'etc',
	);

	/**
	 * Build the answer.
	 *
	 * @param string $question Visitor question.
	 * @param array  $pages    Pages: {url, label, title, text, cached}.
	 * @return array {answer: string, sources: array[]}
	 */
	public static function build( $question, $pages ) {
		$terms = self::terms( $question );
		$items = array();

		foreach ( $pages as $page ) {
			$page_terms = array_flip( self::terms( $page['title'] . ' ' . $page['label'] ) );
			$text       = (string) $page['text'];
			$paragraphs = preg_split( '/\n\s*\n/', $text );
			$pos        = 0;

			foreach ( $paragraphs as $paragraph ) {
				$paragraph = trim( $paragraph );
				if ( '' === $paragraph ) {
					$pos++;
					continue;
				}
				$sentences = self::sentences( $paragraph );
				foreach ( $sentences as $sentence ) {
					$sentence = trim( $sentence );
					if ( '' === $sentence ) {
						$pos++;
						continue;
					}
					$len = function_exists( 'mb_strlen' ) ? mb_strlen( $sentence ) : strlen( $sentence );
					if ( $len < 25 || $len > 600 ) {
						$pos++;
						continue;
					}
					$s_words = array_flip( self::words( $sentence ) );
					$hits    = array();
					$score   = 0.0;
					foreach ( $terms as $term => $weight ) {
						if ( isset( $s_words[ $term ] ) ) {
							$hits[] = $term;
							$score += $weight;
						} elseif ( strlen( $term ) >= 5 && false !== strpos( $sentence, $term ) ) {
							$hits[] = $term;
							$score += $weight * 0.6;
						}
					}
					if ( ! $hits ) {
						$pos++;
						continue;
					}
					$title_hits = array();
					foreach ( $terms as $term => $weight ) {
						if ( isset( $page_terms[ $term ] ) ) {
							$title_hits[] = $term;
						}
					}
					$need    = count( $terms ) > 1 ? min( 3, max( 2, (int) ceil( count( $terms ) * 0.4 ) ) ) : 1;
					$matched = count( $hits ) + 0.5 * count( array_intersect( $hits, $title_hits ) );
					if ( count( $terms ) > 1 && $matched >= 2.5 ) {
						$score *= 1.25; // Reward a match on more than one question word.
					}
					if ( count( $hits ) >= $need && $score >= 4.2 ) {
						$items[] = array(
							'url'     => $page['url'],
							'title'   => $page['title'],
							'label'   => $page['label'],
							'text'    => $sentence,
							'score'   => $score,
							'pos'     => $pos,
							'cached'  => ! empty( $page['cached'] ),
							'page'    => md5( $page['url'] ),
						);
					}
					$pos++;
				}
			}
		}

		usort(
			$items,
			function ( $a, $b ) {
				if ( $a['score'] === $b['score'] ) {
					return $a['pos'] - $b['pos'];
				}
				return ( $a['score'] < $b['score'] ) ? 1 : -1;
			}
		);

		$top = array_slice( $items, 0, 3 );

		// A quick guide question that did not match: show the first lines of the page.
		if ( empty( $top ) && in_array( 'guide', $terms, true ) ) {
			foreach ( $pages as $page ) {
				$first = self::first_sentences( $page['text'], 2 );
				if ( $first ) {
					$top = array(
						array(
							'url'    => $page['url'],
							'title'  => $page['title'],
							'label'  => $page['label'],
							'text'   => $first,
							'score'  => 1,
							'pos'    => 0,
							'cached' => ! empty( $page['cached'] ),
							'page'   => md5( $page['url'] ),
						),
					);
					break;
				}
			}
		}

		if ( empty( $top ) ) {
			return array(
				'answer'  => 'I could not find this on the pages I can read. Try other words, or ask about one of these pages: ' . implode( ', ', wp_list_pluck( $pages, 'title' ) ) . '.',
				'sources' => array(),
			);
		}

		$parts   = array();
		$sources = array();
		$lines   = 0;

		foreach ( $top as $item ) {
			$text = $item['text'];
			if ( $lines >= 2 ) {
				break;
			}
			$parts[] = $text;
			$lines++;
			$sources[] = array(
				'title'  => $item['title'],
				'label'  => $item['label'],
				'url'    => $item['url'],
				'cached' => $item['cached'],
			);
		}

		$answer = implode( "\n\n", array_unique( $parts ) );
		return array(
			'answer'  => $answer,
			'sources' => array_values( self::unique_sources( $sources ) ),
		);
	}

	/**
	 * Remove duplicate sources (same URL), keeping the first.
	 *
	 * @param array $sources Sources.
	 * @return array
	 */
	private static function unique_sources( $sources ) {
		$out = array();
		foreach ( $sources as $source ) {
			$key = $source['url'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'title'  => $source['title'],
					'label'  => $source['label'],
					'url'    => $source['url'],
					'cached' => $source['cached'],
				);
			}
		}
		return $out;
	}

	/**
	 * First sentences of a page for the guide fallback.
	 *
	 * @param string $text Page text.
	 * @param int    $max  Max sentences.
	 * @return string
	 */
	private static function first_sentences( $text, $max ) {
		$paragraphs = preg_split( '/\n\s*\n/', (string) $text );
		$out        = array();
		foreach ( $paragraphs as $paragraph ) {
			foreach ( self::sentences( $paragraph ) as $sentence ) {
				$sentence = trim( $sentence );
				$len      = function_exists( 'mb_strlen' ) ? mb_strlen( $sentence ) : strlen( $sentence );
				if ( $len < 40 || $len > 400 ) {
					continue;
				}
				$out[] = $sentence;
				if ( count( $out ) >= $max ) {
					break 2;
				}
			}
		}
		return implode( ' ', $out );
	}

	/**
	 * Split a paragraph into sentences.
	 *
	 * @param string $text Paragraph.
	 * @return string[]
	 */
	private static function sentences( $text ) {
		$text  = trim( (string) $text );
		$lines = preg_split( '/\n/', $text );
		$out   = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/^[-*\x{2022}]\s+/u', $line ) || preg_match( '/^\d+[.)]\s+/', $line ) ) {
				$out[] = $line; // A list item is already one thought.
				continue;
			}
			$parts = preg_split( '/(?<=[.!?])\s+(?=[A-Z0-9\x{201C}"\x{2018}\'\x{2014}])/u', $line );
			foreach ( $parts as $part ) {
				$out[] = trim( $part );
			}
		}
		return array_values( array_filter( $out, 'strlen' ) );
	}

	/**
	 * Question terms with weights (rarer words in the site get more weight).
	 *
	 * @param string $question Question.
	 * @return array term => weight
	 */
	private static function terms( $question ) {
		$out = array();
		foreach ( self::words( $question ) as $word ) {
			if ( isset( $out[ $word ] ) ) {
				continue;
			}
			$w = 2.4;
			if ( 'guide' === $word ) {
				$w = 1.2;
			}
			$out[ $word ] = $w;
		}
		return $out;
	}

	/**
	 * Words of a text: lower case, no stop words, short words dropped.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function words( $text ) {
		$text  = function_exists( 'mb_strtolower' ) ? mb_strtolower( wp_strip_all_tags( (string) $text ), 'UTF-8' ) : strtolower( (string) $text );
		$text  = preg_replace( '/[^\p{L}\p{N}\- ]+/u', ' ', $text );
		$parts = preg_split( '/\s+/', (string) $text );
		$out   = array();
		foreach ( (array) $parts as $word ) {
			$word = trim( (string) $word, '-' );
			if ( '' === $word || isset( self::$stop[0] ) && in_array( $word, self::$stop, true ) ) {
				continue;
			}
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word );
			if ( $len < 3 ) {
				continue;
			}
			$out[] = $word;
		}
		return $out;
	}
}
