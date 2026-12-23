<?php
/**
 * Search step: finds pages for a question with Exa search (on this site) or
 * with a Google search (web fallback when the site pages have no answer).
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds pages about a question with a search API: Exa (this site only) or
 * Google through Serper (web fallback).
 *
 * The pages it finds are read with the normal scraper (LSC_Scraper::scrape()).
 * When a search is off, has no API key, or fails, it returns an empty array
 * and the caller uses the enabled page list instead.
 */
class LSC_Search {

	/**
	 * Exa search endpoint.
	 */
	const EXA_URL = 'https://api.exa.ai/search';

	/**
	 * Serper search endpoint: Google results as JSON.
	 */
	const SERPER_URL = 'https://google.serper.dev/search';

	/**
	 * Web pages read for one question when the site pages have no answer.
	 */
	const WEB_RESULTS = 3;

	/**
	 * Seconds to wait for a search reply.
	 */
	const TIMEOUT = 15;

	/**
	 * Find rows for a question with Exa search.
	 *
	 * The search is limited to the hosts of the enabled pages (and the site
	 * home), so the results are pages of this site. Results on other hosts are
	 * dropped too, in case the search returns them.
	 *
	 * @param string $question Visitor question.
	 * @param array  $settings Plugin settings.
	 * @return array Rows to read: {url, label, keywords}. Empty when there is no search or no result.
	 */
	public static function exa_rows( $question, $settings ) {
		$question = trim( (string) $question );
		$key      = isset( $settings['exa_api_key'] ) ? trim( (string) $settings['exa_api_key'] ) : '';
		if ( '' === $question || empty( $settings['exa_search'] ) || '' === $key ) {
			return array();
		}

		$limit   = max( 1, min( 20, isset( $settings['max_urls'] ) ? (int) $settings['max_urls'] : 8 ) );
		$body    = array(
			'query'      => $question,
			'type'       => 'auto',
			'numResults' => $limit,
		);
		$domains = self::site_domains( $settings );
		if ( ! empty( $domains ) ) {
			$body['includeDomains'] = $domains;
		}

		$data = self::post_json( self::EXA_URL, array( 'x-api-key' => $key ), $body );
		if ( empty( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return array();
		}
		return self::result_rows( $data['results'], 'url', $limit, $domains );
	}

	/**
	 * True when the Google search fallback is on and has an API key.
	 *
	 * @param array $settings Plugin settings.
	 * @return bool
	 */
	public static function google_enabled( $settings ) {
		return ! empty( $settings['google_search'] ) && '' !== self::serper_key( $settings );
	}

	/**
	 * Serper API key.
	 *
	 * @param array $settings Plugin settings.
	 * @return string
	 */
	private static function serper_key( $settings ) {
		return isset( $settings['serper_api_key'] ) ? trim( (string) $settings['serper_api_key'] ) : '';
	}

	/**
	 * Find rows for a question with a Google search (through Serper).
	 *
	 * Serper returns Google results as JSON. Google's own Custom Search JSON
	 * API is closed to new customers, so Scout uses Serper. The top results
	 * are read live with the normal scraper.
	 *
	 * @param string $question Visitor question.
	 * @param array  $settings Plugin settings.
	 * @return array Rows to read: {url, label, keywords}. Empty when the search is off or fails.
	 */
	public static function google_rows( $question, $settings ) {
		$question = trim( (string) $question );
		if ( '' === $question || ! self::google_enabled( $settings ) ) {
			return array();
		}

		$body = array(
			'q'   => $question,
			'num' => self::WEB_RESULTS,
			'gl'  => 'us',
			'hl'  => 'en',
		);
		$data = self::post_json( self::SERPER_URL, array( 'X-API-KEY' => self::serper_key( $settings ) ), $body );
		if ( empty( $data['organic'] ) || ! is_array( $data['organic'] ) ) {
			return array();
		}
		return self::result_rows( $data['organic'], 'link', self::WEB_RESULTS, array() );
	}

	/**
	 * POST a JSON body to a search API and return the decoded reply.
	 *
	 * @param string $url     API endpoint.
	 * @param array  $headers Extra request headers.
	 * @param array  $body    Request body.
	 * @return array|null Decoded reply, or null when the call fails.
	 */
	private static function post_json( $url, $headers, $body ) {
		$res = wp_remote_post(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
				'body'        => wp_json_encode( $body ),
				'data_format' => 'body',
				'user-agent'  => 'Scout/' . ( defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0' ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Turn search hits into rows to read.
	 *
	 * @param array    $hits    Search hits.
	 * @param string   $url_key Hit field that holds the URL.
	 * @param int      $limit   Most rows to return.
	 * @param string[] $domains Only allow URLs on these domains, when not empty.
	 * @return array Rows: {url, label, keywords}.
	 */
	private static function result_rows( $hits, $url_key, $limit, $domains ) {
		$rows = array();
		$seen = array();
		foreach ( $hits as $hit ) {
			if ( count( $rows ) >= $limit ) {
				break;
			}
			if ( ! is_array( $hit ) || empty( $hit[ $url_key ] ) || ! is_string( $hit[ $url_key ] ) ) {
				continue;
			}
			$url = esc_url_raw( trim( $hit[ $url_key ] ), array( 'http', 'https' ) );
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			if ( ! empty( $domains ) && ! self::on_domains( $url, $domains ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$label        = isset( $hit['title'] ) && is_string( $hit['title'] ) ? trim( wp_strip_all_tags( $hit['title'] ) ) : '';
			$rows[]       = array(
				'url'      => $url,
				'label'    => function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 80 ) : substr( $label, 0, 80 ),
				'keywords' => '',
			);
		}
		return $rows;
	}

	/**
	 * Domains to search in: hosts of the enabled pages, and the site home.
	 *
	 * @param array $settings Plugin settings.
	 * @return string[]
	 */
	private static function site_domains( $settings ) {
		$domains = array();
		if ( ! empty( $settings['urls'] ) && is_array( $settings['urls'] ) ) {
			foreach ( $settings['urls'] as $row ) {
				if ( empty( $row['enabled'] ) || empty( $row['url'] ) ) {
					continue;
				}
				$host = self::domain( $row['url'] );
				if ( '' !== $host ) {
					$domains[ $host ] = true;
				}
			}
		}
		if ( function_exists( 'home_url' ) ) {
			$host = self::domain( home_url( '/' ) );
			if ( '' !== $host ) {
				$domains[ $host ] = true;
			}
		}
		return array_keys( $domains );
	}

	/**
	 * True when the URL host is one of the domains, or a subdomain of one.
	 *
	 * @param string   $url     URL.
	 * @param string[] $domains Domains.
	 * @return bool
	 */
	private static function on_domains( $url, $domains ) {
		$host = self::domain( $url );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $domains as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Host name of a URL, lower case and without a leading "www.".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function domain( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		return (string) preg_replace( '/^www\./', '', $host );
	}
}
