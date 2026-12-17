<?php
/**
 * Plugin Name: TrafficFlow Redirects
 * Description: Lightweight, path-based 301/302/410 redirect manager with an admin UI. Host-agnostic — rules match on the request path, so they apply to every domain served by this install. Keeps the query string of the request, such as campaign parameters.
 * Version: 2.3.0
 * Author: TrafficFlow GmbH
 * Author URI: https://trafficflow.ch/
 * License: GPL-2.0-or-later
 * Update URI: false
 *
 * @package TrafficFlowRedirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TRAFFICFLOW_REDIRECTS_OPTION   = 'trafficflow_redirects';
const TRAFFICFLOW_REDIRECTS_PER_PAGE = 20;

/**
 * User option with the rules per page a user chose in Screen Options.
 */
const TRAFFICFLOW_REDIRECTS_PER_PAGE_OPTION = 'trafficflow_redirects_per_page';

/**
 * Option with the last day each rule redirected a visitor; apart from the rules, so a visit never rewrites them.
 */
const TRAFFICFLOW_REDIRECTS_USED_OPTION = 'trafficflow_redirects_last_used';

/**
 * Option of versions 1.x, read once to move its rules into TRAFFICFLOW_REDIRECTS_OPTION.
 */
const TRAFFICFLOW_REDIRECTS_LEGACY_OPTION = 'kn_redirects';

/**
 * Path of this file, for asset URLs.
 */
const TRAFFICFLOW_REDIRECTS_FILE = __FILE__;

require_once __DIR__ . '/includes/rules.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/transfer.php';

add_action( 'init', 'trafficflow_redirects_load_textdomain', 0 );

/**
 * Load the bundled translations, whether the plugin runs as a normal or a must-use plugin.
 *
 * @return void
 */
function trafficflow_redirects_load_textdomain() {
	load_textdomain(
		'trafficflow-redirects',
		__DIR__ . '/languages/trafficflow-redirects-' . determine_locale() . '.mo'
	);
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	if ( ! class_exists( 'TrafficFlow_CLI_Namespace' ) ) {
		require_once __DIR__ . '/includes/class-trafficflow-cli-namespace.php';
		WP_CLI::add_command( 'tf', 'TrafficFlow_CLI_Namespace' );
	}
	require_once __DIR__ . '/includes/class-trafficflow-redirects-cli.php';
}

/* ============================================================
 * Data access
 * ============================================================ */

/**
 * @return array{next_id:int,rules:array<int,array>}
 */
function trafficflow_redirects_data() {
	$data = get_option( TRAFFICFLOW_REDIRECTS_OPTION );
	if ( false === $data ) {
		$data = trafficflow_redirects_take_legacy();
	}
	if ( ! is_array( $data ) || ! isset( $data['rules'] ) ) {
		$data = array(
			'next_id' => 1,
			'rules'   => array(),
		);
	}
	return $data;
}

/**
 * Move the rules of versions 1.x into the option of this version, once.
 *
 * The old option stays, so the site can go back to 1.x with its rules.
 *
 * @return mixed The rules of 1.x, or false when there are none.
 */
function trafficflow_redirects_take_legacy() {
	$legacy = get_option( TRAFFICFLOW_REDIRECTS_LEGACY_OPTION );
	if ( ! is_array( $legacy ) || ! isset( $legacy['rules'] ) ) {
		return false;
	}

	update_option( TRAFFICFLOW_REDIRECTS_OPTION, $legacy, false );

	return $legacy;
}

/**
 * @param array $data Data structure.
 * @return void
 */
function trafficflow_redirects_save( $data ) {
	update_option( TRAFFICFLOW_REDIRECTS_OPTION, $data, false );
	trafficflow_redirects_compiled( true );
}

/**
 * The switched-on rules as lookup structures, built once per request.
 *
 * @param bool $reset Force rebuild.
 * @return array{exact: array<string, array{0: string, 1: int, 2: int}>, regex: list<array{0: string, 1: string, 2: int, 3: int}>}
 */
function trafficflow_redirects_compiled( $reset = false ) {
	static $c = null;
	if ( null !== $c && ! $reset ) {
		return $c;
	}
	$c = trafficflow_redirects_compile( trafficflow_redirects_data()['rules'] );
	return $c;
}

/* ============================================================
 * Front-end redirect handler
 * ============================================================ */

add_action( 'template_redirect', 'trafficflow_redirects_handle', 1 );

/**
 * @return void
 */
function trafficflow_redirects_handle() {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return;
	}

	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
	$path = wp_parse_url( $uri, PHP_URL_PATH );
	if ( ! is_string( $path ) || '' === $path ) {
		return;
	}
	$hit = trafficflow_redirects_match( $path, trafficflow_redirects_compiled() );
	if ( null !== $hit ) {
		trafficflow_redirects_note_use( $hit['id'] );
		trafficflow_redirects_do( $hit['target'], $hit['status'] );
	}
}

/**
 * Note the day a rule redirected a visitor: at most one write per rule and day.
 *
 * Two visits in the same moment may both write; one day is then lost, and the next visit notes it again.
 *
 * @param int $id ID of the rule that matched.
 * @return void
 */
function trafficflow_redirects_note_use( $id ) {
	$used = trafficflow_redirects_mark_used( get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION ), (int) $id, wp_date( 'Y-m-d' ) );
	if ( null !== $used ) {
		update_option( TRAFFICFLOW_REDIRECTS_USED_OPTION, $used, false );
	}
}

/**
 * @param string $target Destination.
 * @param int    $status HTTP status.
 * @return void
 */
function trafficflow_redirects_do( $target, $status ) {
	if ( 410 === (int) $status ) {
		header( 'X-TrafficFlow-Redirect: gone' );
		status_header( 410 );
		nocache_headers();
		exit;
	}
	header( 'X-TrafficFlow-Redirect: redirect' );
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	wp_redirect( trafficflow_redirects_with_query( $target, (string) wp_parse_url( $uri, PHP_URL_QUERY ) ), (int) $status );
	exit;
}

/**
 * Add the query string of the request to a redirect target, before a fragment.
 *
 * The target stays unchanged when the request has no query string, when the
 * target has a query string of its own, or when the filter
 * trafficflow_redirects_keep_query returns false.
 *
 * @param string $target Redirect target.
 * @param string $query  Query string of the request, without "?".
 * @return string
 */
function trafficflow_redirects_with_query( $target, $query ) {
	if ( '' === $query || false !== strpos( $target, '?' ) ) {
		return $target;
	}

	if ( ! apply_filters( 'trafficflow_redirects_keep_query', true, $target, $query ) ) {
		return $target;
	}

	$hash = strpos( $target, '#' );
	if ( false === $hash ) {
		return $target . '?' . $query;
	}

	return substr( $target, 0, $hash ) . '?' . $query . substr( $target, $hash );
}

/**
 * The capability that opens Tools → Redirects. A site lets another role manage redirects with the filter
 * trafficflow_redirects_capability; an empty or invalid value keeps manage_options.
 *
 * @return string
 */
function trafficflow_redirects_capability() {
	$capability = apply_filters( 'trafficflow_redirects_capability', 'manage_options' );

	return is_string( $capability ) && '' !== $capability ? $capability : 'manage_options';
}
