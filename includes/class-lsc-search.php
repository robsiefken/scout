<?php
/**
 * Search step: finds the top pages for a question with Exa search.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds pages about a question on this site through the Exa search API.
 *
 * The pages it finds are read with the normal scraper (LSC_Scraper::scrape()).
 * When the search is off, has no API key, or fails, it returns an empty array
 * and the enabled page list is used instead.
 */
class LSC_Search {

	/**
	 * Exa search endpoint.
	 */
	const EXA_URL = 'https://api.exa.ai/search';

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

		$limit = max( 1, min( 20, isset( $settings['max_urls'] ) ? (int) $settings['max_urls'] : 8 ) );
		$body  = array(
			'query'      => $question,
			'type'       => 'auto',
			'numResults' => $limit,
		);
		$domains = self::site_domains( $settings );
		if ( ! empty( $domains ) ) {
			$body['includeDomains'] = $domains;
		}

		$res = wp_remote_post(
			self::EXA_URL,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'x-api-key'    => $key,
				),
				'body'        => wp_json_encode( $body ),
				'data_format' => 'body',
				'user-agent'  => 'Scout/' . ( defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array();
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array();
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) || empty( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return array();
		}

		$rows = array();
		$seen = array();
		foreach ( $data['results'] as $hit ) {
			if ( ! is_array( $hit ) || empty( $hit['url'] ) || ! is_string( $hit['url'] ) ) {
				continue;
			}
			$url = esc_url_raw( trim( $hit['url'] ), array( 'http', 'https' ) );
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			if ( ! empty( $domains ) && ! self::on_domains( $url, $domains ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$label        = isset( $hit['title'] ) && is_string( $hit['title'] ) ? trim( wp_strip_all_tags( $hit['title'] ) ) : '';
			$label        = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 80 ) : substr( $label, 0, 80 );
			$rows[]       = array(
				'url'      => $url,
				'label'    => $label,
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
