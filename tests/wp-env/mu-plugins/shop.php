<?php
/**
 * Test shop for wp-env, set up like kingnature and Lenn & Lucy: one install, two domains.
 *
 * Host localhost:8888 stands for the first domain (kingnature.ch, lennlucy.ch), host 127.0.0.1:8888 for the second
 * (kingnature.de, lennlucy.eu). As in the shops, the site address follows the request host.
 *
 * @package TrafficFlowRedirects
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * The hosts of the test shop, with port.
 *
 * @return string[]
 */
function tf_test_hosts(): array {
	return [ 'localhost:8888', '127.0.0.1:8888' ];
}

/**
 * The site address for the host of the request, as the shops set WP_HOME from the request.
 *
 * @param mixed $url Stored address.
 * @return mixed
 */
function tf_test_home( $url ) {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : '';

	return in_array( $host, tf_test_hosts(), true ) ? 'http://' . $host : $url;
}
add_filter( 'option_home', 'tf_test_home' );
add_filter( 'option_siteurl', 'tf_test_home' );

/**
 * Both domains count as the site's own, as the shops name theirs.
 *
 * @param string[] $hosts Hosts.
 * @return string[]
 */
function tf_test_own_hosts( array $hosts ): array {
	return array_merge( $hosts, [ 'localhost', '127.0.0.1' ] );
}
add_filter( 'trafficflow_redirects_own_hosts', 'tf_test_own_hosts' );

/**
 * Send requests to the own site to the web server container.
 *
 * Inside the containers, port 8888 belongs to the host machine. The target check of the redirect form asks the site
 * itself, so it reaches it under the container name with the original host.
 *
 * @param false|array<string, mixed>|WP_Error $response Response, false to send the request.
 * @param array<string, mixed>                $args     Request arguments.
 * @param string                              $url      Address.
 * @return false|array<string, mixed>|WP_Error
 */
function tf_test_own_requests( $response, array $args, string $url ) {
	$parts = wp_parse_url( $url );
	$host  = ( $parts['host'] ?? '' ) . ':' . ( $parts['port'] ?? '' );
	if ( false !== $response || ! in_array( $host, tf_test_hosts(), true ) ) {
		return $response;
	}

	$args['headers']         = array_merge( (array) ( $args['headers'] ?? [] ), [ 'Host' => $host ] );
	$args['reject_unsafe_urls'] = false;
	$path                    = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

	return wp_remote_request( 'http://wordpress' . $path, $args );
}
add_filter( 'pre_http_request', 'tf_test_own_requests', 10, 3 );

/**
 * Routes for the browser tests: replace all rules in one call.
 *
 * @return void
 */
function tf_test_routes(): void {
	register_rest_route(
		'tf-test/v1',
		'/rules',
		[
			'methods'             => 'PUT',
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' );
			},
			'callback'            => 'tf_test_put_rules',
		]
	);
}
add_action( 'rest_api_init', 'tf_test_routes' );

/**
 * REST: store the given rules as the only rules.
 *
 * @param WP_REST_Request $request Body: { rules: [ { source, target, status, regex?, enabled? } ] }.
 * @return array{ids: int[]}
 */
function tf_test_put_rules( WP_REST_Request $request ): array {
	return tf_test_set_rules( (array) $request->get_param( 'rules' ) );
}

/**
 * Store the given rules as the only rules, with IDs from 1, and forget when rules were last used.
 *
 * The integration tests call it through wp eval, the browser tests through the REST route.
 *
 * @param array<int, array<string, mixed>> $list Rules: source, target, status, regex?, enabled?. With enabled null the rule is
 *                                               stored without the flag, as rules of older versions are.
 * @return array{ids: int[]}
 */
function tf_test_set_rules( array $list ): array {
	$rules = [];
	$id    = 1;
	foreach ( $list as $rule ) {
		$rules[ $id ] = [
			'id'      => $id,
			'source'  => (string) ( $rule['source'] ?? '' ),
			'target'  => (string) ( $rule['target'] ?? '' ),
			'status'  => (int) ( $rule['status'] ?? 301 ),
			'regex'   => ! empty( $rule['regex'] ),
			'enabled' => ! isset( $rule['enabled'] ) || (bool) $rule['enabled'],
		];
		if ( array_key_exists( 'enabled', $rule ) && null === $rule['enabled'] ) {
			unset( $rules[ $id ]['enabled'] );
		}
		++$id;
	}
	trafficflow_redirects_save(
		[
			'next_id' => $id,
			'rules'   => $rules,
		]
	);
	delete_option( TRAFFICFLOW_REDIRECTS_USED_OPTION );

	return [ 'ids' => array_keys( $rules ) ];
}

/**
 * The capability the integration tests give Tools → Redirects, stored in the option tf_test_redirects_capability.
 *
 * @param string $capability Capability of the plugin.
 * @return string
 */
function tf_test_redirects_capability( string $capability ): string {
	$stored = get_option( 'tf_test_redirects_capability' );

	return is_string( $stored ) && '' !== $stored ? $stored : $capability;
}
add_filter( 'trafficflow_redirects_capability', 'tf_test_redirects_capability' );
