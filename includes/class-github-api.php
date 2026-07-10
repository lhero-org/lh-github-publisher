<?php
/**
 * LH_GHP_Github_Api
 *
 * Thin wrapper around wp_remote_request() for talking to the GitHub REST
 * API (v2022-11-28). Centralises auth headers, error normalisation, and
 * the authenticated-user lookup used to default the "fork owner".
 *
 * Every method returns a normalised array:
 *   [ 'success' => bool, 'code' => int, 'body' => array|string, 'message' => string ]
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Github_Api {

	use LH_GHP_Identity;

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Perform a request against the GitHub API.
	 *
	 * @param string $method GET|POST|PATCH|PUT|DELETE
	 * @param string $path   Either a full URL, or a path relative to
	 *                       https://api.github.com (e.g. "repos/{owner}/{repo}").
	 * @param array  $args   {
	 *     @type array  $body    Associative array, JSON-encoded automatically.
	 *     @type array  $query   Query args appended via add_query_arg().
	 *     @type int    $timeout Request timeout in seconds. Default 15.
	 * }
	 * @return array{ success: bool, code: int, body: mixed, message: string }
	 */
	public function request( string $method, string $path, array $args = [] ): array {
		$pat = LH_GHP_Settings::get_instance()->get_pat();

		if ( ! $pat ) {
			return [
				'success' => false,
				'code'    => 0,
				'body'    => null,
				'message' => 'GitHub credentials not configured. Visit Network Admin → Settings → GitHub Publisher to set them up.',
			];
		}

		$url = str_starts_with( $path, 'https://' ) ? $path : 'https://api.github.com/' . ltrim( $path, '/' );

		if ( ! empty( $args['query'] ) ) {
			$url = add_query_arg( $args['query'], $url );
		}

		$headers = [
			'Authorization'        => 'Bearer ' . $pat,
			'Accept'               => 'application/vnd.github+json',
			'User-Agent'           => self::return_plugin_namespace() . '/' . self::plugin_version(),
			'X-GitHub-Api-Version' => '2022-11-28',
		];

		$request_args = [
			'method'  => strtoupper( $method ),
			'headers' => $headers,
			'timeout' => $args['timeout'] ?? 15,
		];

		if ( isset( $args['body'] ) ) {
			$request_args['headers']['Content-Type'] = 'application/json';
			// A bare PHP [] is indistinguishable from an empty list, so it encodes
			// to "[]" — several GitHub endpoints (e.g. POST .../forks with no
			// org) require "{}" for an empty object body instead.
			$request_args['body'] = is_array( $args['body'] ) && empty( $args['body'] )
				? '{}'
				: wp_json_encode( $args['body'] );
		}

		$response = wp_remote_request( $url, $request_args );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'code'    => 0,
				'body'    => null,
				'message' => 'HTTP error: ' . $response->get_error_message(),
			];
		}

		$code = wp_remote_retrieve_response_code( $response );
		$raw  = wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );

		if ( $code >= 200 && $code < 300 ) {
			return [ 'success' => true, 'code' => $code, 'body' => $body, 'message' => '' ];
		}

		$message = is_array( $body ) && isset( $body['message'] )
			? $body['message']
			: "GitHub API returned HTTP {$code}.";

		return [ 'success' => false, 'code' => $code, 'body' => $body, 'message' => $message ];
	}

	/**
	 * Return the authenticated user's login (owner of forks), cached for an hour.
	 */
	public function get_authenticated_login(): string {
		$cached = get_transient( 'lh_ghp_auth_login' );
		if ( false !== $cached ) {
			return (string) $cached;
		}

		$result = $this->request( 'GET', 'user' );
		$login  = ( $result['success'] && isset( $result['body']['login'] ) ) ? $result['body']['login'] : '';

		if ( $login ) {
			set_transient( 'lh_ghp_auth_login', $login, HOUR_IN_SECONDS );
		}

		return $login;
	}

	/**
	 * Decode a GitHub Contents API base64 payload.
	 */
	public static function decode_contents( string $base64 ): string {
		$decoded = base64_decode( str_replace( "\n", '', $base64 ), true );
		return false === $decoded ? '' : $decoded;
	}
}
