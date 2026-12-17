<?php
/**
 * WP-CLI: the wp tf namespace that every TrafficFlow plugin adds its commands to.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages the TrafficFlow plugins: wp tf <plugin> <command>.
 */
class TrafficFlow_CLI_Namespace extends WP_CLI\Dispatcher\CommandNamespace {} // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- one name for every TrafficFlow plugin.
