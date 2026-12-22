<?php
/**
 * Small MCP client for Streamable HTTP servers.
 *
 * It does the minimum that the chatbot needs: initialize a session, then call
 * one tool with several argument sets (in parallel when cURL is available).
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * MCP client.
 */
class LSC_MCP_Client {

	/**
	 * MCP endpoint URL.
	 *
	 * @var string
	 */
	private $endpoint;

	/**
	 * Extra HTTP headers (for example Authorization).
	 *
	 * @var array
	 */
	private $headers;

	/**
	 * Session ID from the server, when it sends one.
	 *
	 * @var string
	 */
	private $session_id = '';

	/**
	 * JSON-RPC message ID counter.
	 *
	 * @var int
	 */
	private $next_id = 1;

	/**
	 * Constructor.
	 *
	 * @param string $endpoint MCP endpoint URL.
	 * @param array  $headers  Extra headers.
	 */
	public function __construct( $endpoint, $headers = array() ) {
		$this->endpoint = (string) $endpoint;
		$this->headers  = is_array( $headers ) ? $headers : array();
	}

	/**
	 * Send initialize and notifications/initialized.
	 *
	 * @param int $timeout Timeout in seconds.
	 * @return array {ok, error}
	 */
	public function initialize( $timeout = 20 ) {
		$id      = $this->next_id++;
		$payload = array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => 'initialize',
			'params'  => array(
				'protocolVersion' => '2025-11-25',
				'capabilities'    => (object) array(),
				'clientInfo'      => array(
					'name'    => 'scout',
					'version' => defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0',
				),
			),
		);

		$res = $this->post( $this->endpoint, $this->base_headers(), wp_json_encode( $payload ), $timeout );
		if ( empty( $res['ok'] ) ) {
			return array( 'ok' => false, 'error' => $res['error'] );
		}

		$sid = self::header_value( $res['headers'], 'mcp-session-id' );
		if ( '' !== $sid ) {
			$this->session_id = $sid;
		}

		$msg = self::parse_rpc( $res['body'], $id );
		if ( is_array( $msg ) && isset( $msg['error'] ) ) {
			return array( 'ok' => false, 'error' => self::rpc_error_text( $msg['error'] ) );
		}
		if ( ! is_array( $msg ) ) {
			return array( 'ok' => false, 'error' => 'Unexpected reply from the MCP server: ' . self::snippet( $res['body'] ) );
		}

		// Tell the server that we are ready. No reply is needed.
		$note = wp_json_encode( array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ) );
		$this->post( $this->endpoint, $this->base_headers(), $note, min( 10, max( 3, $timeout ) ) );

		return array( 'ok' => true, 'error' => '' );
	}

	/**
	 * Call one tool many times. Returns one result per argument set, in order.
	 *
	 * @param string $tool     Tool name.
	 * @param array  $args_list List of argument arrays.
	 * @param int    $timeout  Timeout in seconds for each call.
	 * @return array[] Each: {ok, error, text}
	 */
	public function call_tool_many( $tool, $args_list, $timeout = 30 ) {
		$args_list = array_values( $args_list );
		$requests  = array();
		foreach ( $args_list as $i => $args ) {
			$id = $this->next_id++;
			$requests[ $i ] = array(
				'id'   => $id,
				'body' => wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => $id,
						'method'  => 'tools/call',
						'params'  => array(
							'name'      => (string) $tool,
							'arguments' => empty( $args ) ? (object) array() : $args,
						),
					)
				),
			);
		}

		$results = array();
		if ( count( $requests ) <= 1 || ! function_exists( 'curl_multi_init' ) ) {
			foreach ( $requests as $i => $req ) {
				$res         = $this->post( $this->endpoint, $this->base_headers(), $req['body'], $timeout );
				$results[ $i ] = $this->interpret( $res, $req['id'] );
			}
			return $results;
		}

		$mh      = curl_multi_init();
		$handles = array();
		foreach ( $requests as $i => $req ) {
			$ch = curl_init( $this->endpoint );
			if ( false === $ch ) {
				$results[ $i ] = array( 'ok' => false, 'error' => 'cURL could not start.', 'text' => '' );
				continue;
			}
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_POST           => true,
					CURLOPT_POSTFIELDS     => $req['body'],
					CURLOPT_HTTPHEADER     => self::header_lines( $this->base_headers() ),
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_HEADER         => true,
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_CONNECTTIMEOUT => 10,
					CURLOPT_TIMEOUT        => $timeout,
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_SSL_VERIFYHOST => 2,
					CURLOPT_USERAGENT      => 'Scout/' . ( defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0' ),
				)
			);
			curl_multi_add_handle( $mh, $ch );
			$handles[ $i ] = array( 'ch' => $ch, 'id' => $req['id'] );
		}

		$deadline = microtime( true ) + $timeout + 5;
		do {
			$status = curl_multi_exec( $mh, $active );
			if ( $active ) {
				curl_multi_select( $mh, 1.0 );
			}
		} while ( $active && CURLM_OK === $status && microtime( true ) < $deadline );

		foreach ( $handles as $i => $h ) {
			$raw    = curl_multi_getcontent( $h['ch'] );
			$errno  = curl_errno( $h['ch'] );
			$err    = curl_error( $h['ch'] );
			$code   = (int) curl_getinfo( $h['ch'], CURLINFO_RESPONSE_CODE );
			$hsize  = (int) curl_getinfo( $h['ch'], CURLINFO_HEADER_SIZE );
			curl_multi_remove_handle( $mh, $h['ch'] );

			if ( $errno || false === $raw || null === $raw ) {
				$results[ $i ] = array( 'ok' => false, 'error' => 'Connection failed: ' . ( '' !== $err ? $err : 'no reply' ), 'text' => '' );
				continue;
			}

			$body = substr( $raw, $hsize );
			$res  = array(
				'ok'    => ( $code >= 200 && $code < 300 ),
				'body'  => $body,
				'error' => ( $code >= 200 && $code < 300 ) ? '' : trim( 'HTTP ' . $code . ' ' . self::snippet( $body ) ),
			);
			$results[ $i ] = $this->interpret( $res, $h['id'] );
		}
		curl_multi_close( $mh );

		// Keep the order of the input list.
		ksort( $results );
		return $results;
	}

	/**
	 * Base request headers.
	 *
	 * @return array
	 */
	private function base_headers() {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json, text/event-stream',
		);
		foreach ( $this->headers as $name => $value ) {
			$headers[ $name ] = $value;
		}
		if ( '' !== $this->session_id ) {
			$headers['Mcp-Session-Id'] = $this->session_id;
		}
		return $headers;
	}

	/**
	 * POST a JSON body. Uses the WordPress HTTP API.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Headers.
	 * @param string $body    JSON body.
	 * @param int    $timeout Timeout in seconds.
	 * @return array {ok, status, headers, body, error}
	 */
	private function post( $url, $headers, $body, $timeout ) {
		$res = wp_remote_post(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $body,
				'data_format' => 'body',
				'user-agent'  => 'Scout/' . ( defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0' ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'status' => 0, 'headers' => array(), 'body' => '', 'error' => $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = wp_remote_retrieve_headers( $res );
		$hdrs = array();
		if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
			$hdrs = $raw->getAll();
		} elseif ( is_array( $raw ) ) {
			$hdrs = $raw;
		} elseif ( $raw instanceof Traversable ) {
			$hdrs = iterator_to_array( $raw );
		}
		$text = (string) wp_remote_retrieve_body( $res );

		return array(
			'ok'      => ( $code >= 200 && $code < 300 ),
			'status'  => $code,
			'headers' => $hdrs,
			'body'    => $text,
			'error'   => ( $code >= 200 && $code < 300 ) ? '' : trim( 'HTTP ' . $code . ' ' . self::snippet( $text ) ),
		);
	}

	/**
	 * Turn an HTTP reply into {ok, error, text}.
	 *
	 * @param array $res HTTP result.
	 * @param int   $id  JSON-RPC request ID.
	 * @return array
	 */
	private function interpret( $res, $id ) {
		$out = array( 'ok' => false, 'error' => '', 'text' => '' );
		if ( empty( $res['ok'] ) ) {
			$out['error'] = isset( $res['error'] ) && '' !== $res['error'] ? $res['error'] : 'The scraping service did not answer.';
			return $out;
		}

		$msg = self::parse_rpc( $res['body'], $id );
		if ( ! is_array( $msg ) ) {
			$out['error'] = 'Unexpected reply from the MCP server: ' . self::snippet( $res['body'] );
			return $out;
		}
		if ( isset( $msg['error'] ) ) {
			$out['error'] = self::rpc_error_text( $msg['error'] );
			return $out;
		}

		$result = isset( $msg['result'] ) && is_array( $msg['result'] ) ? $msg['result'] : array();
		$text   = self::collect_text( $result );

		if ( ! empty( $result['isError'] ) ) {
			$out['error'] = self::tool_error_text( $text );
			return $out;
		}
		if ( '' === trim( $text ) ) {
			$out['error'] = 'The scraping tool returned no text.';
			return $out;
		}

		$out['ok']   = true;
		$out['text'] = $text;
		return $out;
	}

	/**
	 * Join all text parts of a tool result.
	 *
	 * @param array $result Tool result object.
	 * @return string
	 */
	private static function collect_text( $result ) {
		$parts = array();
		if ( isset( $result['content'] ) && is_array( $result['content'] ) ) {
			foreach ( $result['content'] as $item ) {
				if ( is_array( $item ) && isset( $item['type'], $item['text'] ) && 'text' === $item['type'] && is_string( $item['text'] ) ) {
					$parts[] = $item['text'];
				}
			}
		}
		if ( empty( $parts ) && isset( $result['structuredContent'] ) ) {
			$parts[] = wp_json_encode( $result['structuredContent'] );
		}
		return implode( "\n", $parts );
	}

	/**
	 * Find the JSON-RPC message with the given ID in a JSON or SSE body.
	 *
	 * @param string $body Response body.
	 * @param int    $id   Request ID.
	 * @return array|null
	 */
	private static function parse_rpc( $body, $id ) {
		$body     = (string) $body;
		$trim     = ltrim( $body );
		$messages = array();

		if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) ) {
			$decoded = json_decode( $trim, true );
			if ( is_array( $decoded ) ) {
				$messages = ( isset( $decoded[0] ) && is_array( $decoded[0] ) ) ? $decoded : array( $decoded );
			}
		} else {
			foreach ( preg_split( '/\r\n|\r|\n/', $body ) as $line ) {
				if ( 0 !== strpos( $line, 'data:' ) ) {
					continue;
				}
				$data = trim( substr( $line, 5 ) );
				if ( '' === $data || '[DONE]' === $data ) {
					continue;
				}
				$decoded = json_decode( $data, true );
				if ( is_array( $decoded ) ) {
					$messages[] = $decoded;
				}
			}
		}

		$fallback = null;
		foreach ( $messages as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			if ( isset( $m['id'] ) && (string) $m['id'] === (string) $id ) {
				return $m;
			}
			if ( null === $fallback && ( isset( $m['result'] ) || isset( $m['error'] ) ) ) {
				$fallback = $m;
			}
		}
		return $fallback;
	}

	/**
	 * Error text from a JSON-RPC error object.
	 *
	 * @param mixed $error Error value.
	 * @return string
	 */
	private static function rpc_error_text( $error ) {
		if ( is_array( $error ) && isset( $error['message'] ) ) {
			return (string) $error['message'];
		}
		return is_string( $error ) ? $error : 'The MCP server returned an error.';
	}

	/**
	 * Short message from a tool error payload.
	 *
	 * @param string $text Tool error text.
	 * @return string
	 */
	private static function tool_error_text( $text ) {
		$decoded = json_decode( $text, true );
		if ( is_array( $decoded ) ) {
			foreach ( array( 'message', 'error', 'detail', 'error_message' ) as $key ) {
				if ( isset( $decoded[ $key ] ) && is_string( $decoded[ $key ] ) && '' !== $decoded[ $key ] ) {
					return $decoded[ $key ];
				}
			}
		}
		$text = trim( wp_strip_all_tags( (string) $text ) );
		return '' !== $text ? self::snippet( $text ) : 'The scraping tool returned an error.';
	}

	/**
	 * Make a plain-text snippet from a body.
	 *
	 * @param string $body Text.
	 * @return string
	 */
	private static function snippet( $body ) {
		$body = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $body ) ) );
		if ( '' === $body ) {
			return '';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 200 ) : substr( $body, 0, 200 );
	}

	/**
	 * Read one header value.
	 *
	 * @param array  $headers Headers.
	 * @param string $name    Header name (lower case).
	 * @return string
	 */
	private static function header_value( $headers, $name ) {
		foreach ( $headers as $k => $v ) {
			if ( strtolower( (string) $k ) === $name ) {
				return is_array( $v ) ? (string) reset( $v ) : (string) $v;
			}
		}
		return '';
	}

	/**
	 * Convert headers to "Name: value" lines for cURL.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	private static function header_lines( $headers ) {
		$lines = array();
		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}
		return $lines;
	}

}
