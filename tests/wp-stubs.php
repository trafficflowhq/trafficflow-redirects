<?php
/**
 * The WordPress functions the plugin calls, as plain stubs. Tests set values in
 * $GLOBALS['redirects_test'] and tests/Pest.php resets them after each test.
 *
 * @package Redirects\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {
		return true;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default_value = false ) {
		return $GLOBALS['redirects_test']['options'][ $name ] ?? $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['redirects_test']['options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook_name, $value, ...$args ) {
		$callback = $GLOBALS['redirects_test']['filters'][ $hook_name ] ?? null;
		return null === $callback ? $value : $callback( $value, ...$args );
	}
}
