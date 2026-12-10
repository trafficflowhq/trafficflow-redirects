<?php
/**
 * Helpers of the integration tests: requests to the wp-env site and WP-CLI in its container.
 *
 * The site runs at http://localhost:8888 (first domain) and http://127.0.0.1:8888 (second domain), see
 * tests/wp-env/mu-plugins/shop.php. Start and seed it first, see tests/README.md.
 *
 * @package TrafficFlowRedirects
 */

declare( strict_types=1 );

const TFI_SITE  = 'http://localhost:8888';
const TFI_OTHER = 'http://127.0.0.1:8888';
const TFI_PAGE  = TFI_SITE . '/wp-admin/tools.php?page=trafficflow-redirects';

/**
 * Run WP-CLI in the wp-env container and return its output.
 *
 * Arguments go to the container one by one, without a shell, so they need no quoting.
 *
 * @param string ...$args Command and arguments after wp.
 * @return array{out: string, err: string, code: int}
 */
function tfi_wp( string ...$args ): array {
	$bin     = dirname( __DIR__, 2 ) . '/node_modules/.bin/wp-env';
	$process = proc_open(
		array_merge( [ $bin, 'run', 'cli', '--', 'wp' ], $args ),
		[
			1 => [ 'pipe', 'w' ],
			2 => [ 'pipe', 'w' ],
		],
		$pipes,
		dirname( __DIR__, 2 )
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Cannot start wp-env.' );
	}
	$out  = (string) stream_get_contents( $pipes[1] );
	$err  = (string) stream_get_contents( $pipes[2] );
	$code = proc_close( $process );

	// wp-env adds its own lines («ℹ Starting …», «✔ Ran …») to stderr; keep only what WP-CLI wrote there.
	$err = implode( "\n", preg_grep( '/^(?!\s*[ℹ✔✖])/u', explode( "\n", $err ) ) ?: [] );

	return [
		'out'  => trim( $out ),
		'err'  => trim( $err ),
		'code' => $code,
	];
}

/**
 * Run WP-CLI and decode its JSON output.
 *
 * @param string ...$args Command and arguments after wp, with --format=json or a command that prints JSON.
 * @return array<mixed>
 */
function tfi_json( string ...$args ): array {
	$result = tfi_wp( ...$args );
	$data   = json_decode( $result['out'], true );
	if ( ! is_array( $data ) ) {
		throw new RuntimeException( 'No JSON from wp ' . implode( ' ', $args ) . ": \n" . $result['out'] . "\n" . $result['err'] );
	}
	return $data;
}

/**
 * Run PHP in the site through wp eval and return what it echoes.
 *
 * @param string $php PHP code without the opening tag.
 * @return string
 */
function tfi_eval( string $php ): string {
	$result = tfi_wp( 'eval', $php );
	if ( 0 !== $result['code'] ) {
		throw new RuntimeException( 'wp eval failed: ' . $result['err'] . ' ' . $result['out'] );
	}
	return $result['out'];
}

/**
 * Store the given rules as the only rules, with IDs from 1, and forget when rules were last used.
 *
 * @param array<int, array<string, mixed>> $rules Rules: source, target, status?, regex?, enabled? (null: no flag).
 * @return void
 */
function tfi_rules( array $rules ): void {
	tfi_eval( 'tf_test_set_rules( json_decode( ' . var_export( json_encode( $rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), true ) . ', true ) );' );
}

/**
 * The stored rules, keyed by ID.
 *
 * @return array<int, array<string, mixed>>
 */
function tfi_stored(): array {
	return (array) json_decode( tfi_eval( 'echo wp_json_encode( trafficflow_redirects_data()["rules"] ), PHP_EOL;' ), true );
}

/**
 * Send a request without following redirects.
 *
 * @param string                $url     Address.
 * @param array<string, mixed>  $options method (GET), form (POST fields), cookies (jar file), headers.
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function tfi_request( string $url, array $options = [] ): array {
	$headers = [];
	$curl    = curl_init( $url );
	curl_setopt_array(
		$curl,
		[
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_HTTPHEADER     => (array) ( $options['headers'] ?? [] ),
			CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$headers ): int {
				$parts = explode( ':', $line, 2 );
				if ( 2 === count( $parts ) ) {
					$headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
				}
				return strlen( $line );
			},
		]
	);
	if ( isset( $options['cookies'] ) ) {
		curl_setopt( $curl, CURLOPT_COOKIEFILE, $options['cookies'] );
		curl_setopt( $curl, CURLOPT_COOKIEJAR, $options['cookies'] );
	}
	if ( isset( $options['form'] ) ) {
		curl_setopt( $curl, CURLOPT_POST, true );
		curl_setopt( $curl, CURLOPT_POSTFIELDS, http_build_query( $options['form'] ) );
	}
	$body = curl_exec( $curl );
	if ( false === $body ) {
		throw new RuntimeException( 'Request failed: ' . curl_error( $curl ) . ' (' . $url . ')' );
	}
	$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	curl_close( $curl );

	return [
		'status'  => $status,
		'headers' => $headers,
		'body'    => (string) $body,
	];
}

/**
 * Log a user in and return the cookie jar for later requests.
 *
 * @param string $user Login; the password of every test user is «password».
 * @return string Path of the cookie jar.
 */
function tfi_login( string $user = 'admin' ): string {
	static $jars = [];
	if ( isset( $jars[ $user ] ) ) {
		return $jars[ $user ];
	}
	$jar = (string) tempnam( sys_get_temp_dir(), 'tfi' );
	tfi_request( TFI_SITE . '/wp-login.php', [ 'cookies' => $jar ] );
	$login = tfi_request(
		TFI_SITE . '/wp-login.php',
		[
			'cookies' => $jar,
			'headers' => [ 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' ],
			'form'    => [
				'log'        => $user,
				'pwd'        => 'password',
				'rememberme' => 'forever',
				'testcookie' => '1',
				'redirect_to' => TFI_SITE . '/wp-admin/',
			],
		]
	);
	$admin = tfi_request( TFI_SITE . '/wp-admin/', [ 'cookies' => $jar ] );
	if ( 302 !== $login['status'] || 200 !== $admin['status'] ) {
		throw new RuntimeException(
			sprintf(
				'Login of %s failed: login %d to %s, admin %d to %s. Cookies: %s',
				$user,
				$login['status'],
				$login['headers']['location'] ?? '-',
				$admin['status'],
				$admin['headers']['location'] ?? '-',
				(string) file_get_contents( $jar )
			)
		);
	}
	$jars[ $user ] = $jar;
	return $jar;
}

/**
 * Open a page of the admin as a logged-in user.
 *
 * @param string               $query Query string after page=trafficflow-redirects, such as «&panel=add».
 * @param array<string, mixed> $form  POST fields; empty for a GET.
 * @param string               $user  Login.
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function tfi_admin( string $query = '', array $form = [], string $user = 'admin' ): array {
	$options = [ 'cookies' => tfi_login( $user ) ];
	if ( $form ) {
		$options['form'] = $form;
	}
	return tfi_request( TFI_PAGE . $query, $options );
}

/**
 * Follow the redirect after an admin action and return the page it leads to.
 *
 * @param array{status: int, headers: array<string, string>, body: string} $response Response with a Location header.
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function tfi_follow( array $response ): array {
	return tfi_request( $response['headers']['location'], [ 'cookies' => tfi_login() ] );
}

/**
 * The value of a form field in a page, such as the nonce of a form.
 *
 * @param string $html Page.
 * @param string $name Field name.
 * @return string
 */
function tfi_field( string $html, string $name ): string {
	if ( ! preg_match( '/<input[^>]+name="' . preg_quote( $name, '/' ) . '"[^>]+value="([^"]*)"/', $html, $match ) ) {
		throw new RuntimeException( 'No field ' . $name . ' in the page.' );
	}
	return html_entity_decode( $match[1], ENT_QUOTES );
}

/**
 * The visible text of a piece of HTML, with runs of white space as one space.
 *
 * @param string $html HTML.
 * @return string
 */
function tfi_text( string $html ): string {
	return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( tfi_strip( $html ), ENT_QUOTES ) ) );
}

/**
 * Tags removed, scripts and styles with their content.
 *
 * @param string $html HTML.
 * @return string
 */
function tfi_strip( string $html ): string {
	return strip_tags( (string) preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $html ) );
}
