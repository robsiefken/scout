<?php
/**
 * Minimal MCP (Model Context Protocol) client over HTTP.
 *
 * @package LiveScraperChatbot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to a remote MCP server with JSON-RPC 2.0 over HTTP.
 *
 * Some servers answer with plain JSON and some with a one-event SSE stream.
 * Both are read here. A session id given by the server is sent back on later calls.
 */
class LSC_MCP_Client {

	/**
	 * Server endpoint URL.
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
	 * Session id from the server, when it gives one.
	 *
	 * @var string
	 */
	private $session = '';

	/**
	 * Set up the client.
	 *
	 * @param string $endpoint MCP endpoint URL.
	 * @param array  $headers  Extra headers.
	 */
	public function __construct( $endpoint, $headers = array() ) {
		$this->endpoint = (string) $endpoint;
		$this->headers  = is_array( $headers ) ? $headers : array();
	}

	/**
	 * Start a session: initialize, then notifications/initialized.
	 *
	 * @param int $timeout Seconds.
	 * @return array {ok: bool, error: string, init: array}
	 */
	public function initialize( $timeout = 20 ) {
		$res = $this->rpc(
			'initialize',
			array(
				'protocolVersion' => '2025-03-26',
				'capabilities'    => new stdClass(),
				'clientInfo'      => array(
					'name'    => 'Scout',
					'version' => defined( 'LSC_VERSION' ) ? LSC_VERSION : '1.0.0',
				),
			),
			$timeout
		);

		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'error' => $res['error'], 'init' => array() );
		}

		// Tell the server the session is ready. A failure here is not fatal.
		$this->notify( 'notifications/initialized', new stdClass(), min( 10, $timeout ) );

		return array( 'ok' => true, 'error' => '', 'init' => $res['result'] );
	}

	/**
	 * Call a tool once.
	 *
	 * @param string $tool    Tool name.
	 * @param array  $args    Tool arguments.
	 * @param int    $timeout Seconds.
	 * @return array {ok: bool, error: string, text: string}
	 */
	public function call_tool( $tool, $args, $timeout = 30 ) {
		$res = $this->rpc(
			'tools/call',
			array(
				'name'      => (string) $tool,
				'arguments' => is_array( $args ) ? $args : new stdClass(),
			),
			$timeout
		);

		if ( ! $res['ok'] ) {
			return array( 'ok' => false, 'error' => $res['error'], 'text' => '' );
		}

		$result = $res['result'];
		$text   = $this->result_text( $result );
		if ( '' === $text ) {
			return array( 'ok' => false, 'error' => 'The tool returned no text.', 'text' => '' );
		}
		return array( 'ok' => true, 'error' => '', 'text' => $text );
	}

	/**
	 * Call a tool for several argument sets at the same time.
	 *
	 * @param string $tool    Tool name.
	 * @param array  $args_list List of argument arrays.
	 * @param int    $timeout Seconds per call.
	 * @return array Results in the same order as $args_list.
	 */
	public function call_tool_many( $tool, $args_list, $timeout = 30 ) {
		$args_list = array_values( $args_list );
		$n         = count( $args_list );
		if ( $n < 2 || ! function_exists( 'curl_multi_init' ) ) {
			$out = array();
			foreach ( $args_list as $args ) {
				$out[] = $this->call_tool( $tool, $args, $timeout );
			}
			return $out;
		}

		$mh      = curl_multi_init();
		$handles = array();
		foreach ( $args_list as $i => $args ) {
			$payload = array(
				'jsonrpc' => '2.0',
				'id'      => self::next_id(),
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => (string) $tool,
					'arguments' => is_array( $args ) ? $args : array(),
				),
			);
			$ch = $this->make_handle( $payload, $timeout );
			curl_multi_add_handle( $mh, $ch );
			$handles[ $i ] = $ch;
		}

		$deadline = microtime( true ) + $timeout + 5;
		do {
			$status = curl_multi_exec( $mh, $running );
			if ( $running ) {
				curl_multi_select( $mh, 1.0 );
			}
		} while ( $running && microtime( true ) < $deadline && CURLM_OK === $status );

		$out = array();
		foreach ( $handles as $i => $ch ) {
			$body   = (string) curl_multi_getcontent( $ch );
			$errno  = curl_errno( $ch );
			$err    = curl_error( $ch );
			$code   = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			$sid    = (string) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
			$raw    = (string) curl_multi_getcontent( $ch );
			$header = substr( $raw, 0, $sid );
			curl_multi_remove_handle( $mh, $ch );
			curl_close( $ch );

			if ( '' !== $this->session && false === strpos( $header, $this->session ) ) {
				$header = substr( $body, 0, $sid );
			}
			$out[ $i ] = $this->parse_result( $body, $errno, $err, $code );
		}
		curl_multi_close( $mh );

		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Send a JSON-RPC request and read the reply.
	 *
	 * @param string $method  Method.
	 * @param mixed  $params  Parameters.
	 * @param int    $timeout Seconds.
	 * @return array {ok: bool, error: string, result: mixed}
	 */
	private function rpc( $method, $params, $timeout ) {
		$payload = array(
			'jsonrpc' => '2.0',
			'id'      => self::next_id(),
			'method'  => $method,
			'params'  => $params,
		);
		$res = wp_remote_post(
			$this->endpoint,
			array(
				'timeout'     => $timeout,
				'redirection' => 3,
				'headers'     => $this->request_headers(),
				'body'        => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return array( 'ok' => false, 'error' => $res->get_error_message(), 'result' => null );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );

		// Keep the session id the server gives us.
		$headers = wp_remote_retrieve_header( $res, 'mcp-session-id' );
		if ( is_array( $headers ) ) {
			$headers = end( $headers );
		}
		if ( $headers ) {
			$this->session = (string) $headers;
		} elseif ( preg_match( '/^mcp-session-id:\s*(\S+)/mi', $body, $m ) ) {
			$this->session = $m[1];
		}

		return $this->parse_result( $body, 0, '', $code );
	}

	/**
	 * Send a notification (no reply needed).
	 *
	 * @param string $method  Method.
	 * @param mixed  $params  Parameters.
	 * @param int    $timeout Seconds.
	 */
	private function notify( $method, $params, $timeout ) {
		wp_remote_post(
			$this->endpoint,
			array(
				'timeout'     => $timeout,
				'redirection' => 2,
				'headers'     => $this->request_headers(),
				'body'        => wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'method'  => $method,
						'params'  => $params,
					)
				),
			)
		);
	}

	/**
	 * HTTP headers for a request.
	 *
	 * @return array
	 */
	private function request_headers() {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json, text/event-stream',
		);
		foreach ( $this->headers as $name => $value ) {
			if ( is_string( $name ) && '' !== $name && is_scalar( $value ) && '' !== (string) $value ) {
				$headers[ $name ] = (string) $value;
			}
		}
		if ( '' !== $this->session ) {
			$headers['Mcp-Session-Id'] = $this->session;
		}
		return $headers;
	}

	/**
	 * Build a curl handle for a JSON-RPC request.
	 *
	 * @param array $payload Payload.
	 * @param int   $timeout Seconds.
	 * @return resource|CurlHandle
	 */
	private function make_handle( $payload, $timeout ) {
		$headers = array();
		foreach ( $this->request_headers() as $name => $value ) {
			$headers[] = $name . ': ' . $value;
		}
		$ch = curl_init( $this->endpoint );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => wp_json_encode( $payload ),
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => $timeout,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS      => 3,
			)
		);
		return $ch;
	}

	/**
	 * Read the JSON-RPC reply from a plain JSON or SSE body.
	 *
	 * @param string $body    Response body.
	 * @param int    $errno   Curl error number.
	 * @param string $err     Curl error text.
	 * @param int    $code    HTTP status code.
	 * @return array {ok: bool, error: string, result: mixed}
	 */
	private function parse_result( $body, $errno, $err, $code ) {
		if ( $errno ) {
			return array( 'ok' => false, 'error' => 'HTTP error: ' . $err, 'result' => null );
		}

		$messages = array();
		$trimmed  = ltrim( (string) $body );
		if ( '' !== $trimmed && '{' === $trimmed[0] ) {
			$messages[] = $trimmed;
		} else {
			// SSE: collect the data lines of each event.
			$data = array();
			foreach ( preg_split( '/\r?\n/', (string) $body ) as $line ) {
				$line = rtrim( $line, "\r" );
				if ( '' === $line ) {
					if ( $data ) {
						$messages[] = implode( "\n", $data );
						$data       = array();
					}
					continue;
				}
				if ( 0 === strpos( $line, 'data:' ) ) {
					$data[] = ltrim( substr( $line, 5 ) );
				}
			}
			if ( $data ) {
				$messages[] = implode( "\n", $data );
			}
		}

		foreach ( $messages as $message ) {
			$json = json_decode( $message, true );
			if ( ! is_array( $json ) ) {
				continue;
			}
			if ( isset( $json['error'] ) && ! isset( $json['result'] ) ) {
				$msg = isset( $json['error']['message'] ) ? (string) $json['error']['message'] : 'The MCP server returned an error.';
				return array( 'ok' => false, 'error' => $msg, 'result' => null );
			}
			if ( array_key_exists( 'result', $json ) && ! isset( $json['method'] ) ) {
				return array( 'ok' => true, 'error' => '', 'result' => $json['result'] );
			}
		}

		if ( $code >= 400 ) {
			return array( 'ok' => false, 'error' => 'HTTP ' . $code . '. ' . self::snippet( $body ), 'result' => null );
		}
		return array( 'ok' => false, 'error' => 'The MCP server returned an empty reply.', 'result' => null );
	}

	/**
	 * Join the text parts of a tools/call result.
	 *
	 * @param mixed $result Result.
	 * @return string
	 */
	private function result_text( $result ) {
		if ( is_string( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			return '';
		}
		$parts = array();
		if ( isset( $result['content'] ) && is_array( $result['content'] ) ) {
			foreach ( $result['content'] as $item ) {
				if ( is_array( $item ) && isset( $item['type'], $item['text'] ) && 'text' === $item['type'] ) {
					$parts[] = (string) $item['text'];
				}
			}
		}
		if ( ! $parts && isset( $result['structuredContent'] ) ) {
			$parts[] = wp_json_encode( $result['structuredContent'] );
		}
		if ( ! $parts ) {
			return '';
		}
		return implode( "\n", $parts );
	}

	/**
	 * Next JSON-RPC id.
	 *
	 * @return int
	 */
	private static function next_id() {
		static $id = 0;
		$id++;
		return $id;
	}

	/**
	 * Short clean text from a response body.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private static function snippet( $body ) {
		$text = trim( wp_strip_all_tags( (string) $body ) );
		if ( strlen( $text ) > 200 ) {
			$text = substr( $text, 0, 200 ) . '…';
		}
		return $text;
	}
}
