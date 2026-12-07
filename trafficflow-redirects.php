<?php
/**
 * Plugin Name: TrafficFlow Redirects
 * Description: Lightweight, path-based 301/302/410 redirect manager with an admin UI. Host-agnostic — rules match on the request path, so they apply to every domain served by this install. Keeps the query string of the request, such as campaign parameters. Includes a one-time importer for legacy Yoast redirects.
 * Version: 2.0.0
 * Author: TrafficFlow
 * License: GPL-2.0-or-later
 * Update URI: false
 *
 * @package TrafficFlowRedirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TRAFFICFLOW_REDIRECTS_OPTION   = 'trafficflow_redirects';
const TRAFFICFLOW_REDIRECTS_PER_PAGE = 50;

/**
 * Option of versions 1.x, read once to move its rules into TRAFFICFLOW_REDIRECTS_OPTION.
 */
const TRAFFICFLOW_REDIRECTS_LEGACY_OPTION = 'kn_redirects';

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
 * Compile the editable rules into fast lookup structures.
 *
 * @param bool $reset Force rebuild.
 * @return array{exact:array,regex:array}
 */
function trafficflow_redirects_compiled( $reset = false ) {
	static $c = null;
	if ( null !== $c && ! $reset ) {
		return $c;
	}
	$exact = array();
	$regex = array();
	foreach ( trafficflow_redirects_data()['rules'] as $r ) {
		if ( isset( $r['enabled'] ) && ! $r['enabled'] ) {
			continue;
		}
		if ( ! empty( $r['regex'] ) ) {
			$regex[] = array( $r['source'], $r['target'], (int) $r['status'] );
			continue;
		}
		$src = rtrim( $r['source'], '/' );
		if ( '' === $src ) {
			$src = '/';
		}
		$exact[ $src ] = array( $r['target'], (int) $r['status'] );
	}
	$c = array(
		'exact' => $exact,
		'regex' => $regex,
	);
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
	$key = rtrim( $path, '/' );
	if ( '' === $key ) {
		return; // Never redirect the homepage.
	}

	$compiled = trafficflow_redirects_compiled();

	if ( isset( $compiled['exact'][ $key ] ) ) {
		list( $target, $status ) = $compiled['exact'][ $key ];
		trafficflow_redirects_do( $target, $status );
	}

	foreach ( $compiled['regex'] as $rule ) {
		list( $pattern, $target, $status ) = $rule;
		if ( preg_match( $pattern, $path ) ) {
			trafficflow_redirects_do( preg_replace( $pattern, $target, $path ), $status );
		}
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

/* ============================================================
 * Path normalisation + Yoast import
 * ============================================================ */

/**
 * @param string $host Host name.
 * @return bool
 */
function trafficflow_redirects_is_own_host( $host ) {
	$host = strtolower( $host );
	foreach ( trafficflow_redirects_own_domains() as $domain ) {
		if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
			return true;
		}
	}
	return false;
}

/**
 * Domains of this site: the host of the home URL without "www.", plus the
 * domains added through the filter trafficflow_redirects_own_domains, such as alias
 * domains of the same install.
 *
 * @return string[]
 */
function trafficflow_redirects_own_domains() {
	$domains = array();
	$host    = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( is_string( $host ) && '' !== $host ) {
		$domains[] = preg_replace( '#^www\.#', '', strtolower( $host ) );
	}

	return array_map( 'strtolower', (array) apply_filters( 'trafficflow_redirects_own_domains', $domains ) );
}

/**
 * @param string $value Raw path/URL.
 * @return string
 */
function trafficflow_redirects_normalize_path( $value ) {
	$value = trim( (string) $value );
	$value = preg_replace( '#^https?://[^/]+#', '', $value );
	if ( '' === $value ) {
		return '/';
	}
	if ( '/' !== $value[0] ) {
		$value = '/' . $value;
	}
	$value = preg_replace( '#/{2,}#', '/', $value );
	return '' === $value ? '/' : $value;
}

/**
 * @param string $path Target path.
 * @return string
 */
function trafficflow_redirects_add_slash( $path ) {
	if ( '' === $path || '/' === $path ) {
		return '/';
	}
	if ( false !== strpbrk( $path, '?#$' ) ) {
		return $path;
	}
	$segments = explode( '/', rtrim( $path, '/' ) );
	$last     = end( $segments );
	if ( false !== strpos( $last, '.' ) ) {
		return $path;
	}
	return rtrim( $path, '/' ) . '/';
}

/**
 * Import legacy redirects from Yoast (redirect manager + per-post) currently in
 * the database. Merges: existing rules with the same source are left untouched.
 *
 * @return array{imported:int,skipped:int}
 */
function trafficflow_redirects_import_from_yoast() {
	global $wpdb;

	$records = array();
	$base    = get_option( 'wpseo-premium-redirects-base' );
	if ( is_array( $base ) ) {
		foreach ( $base as $record ) {
			if ( is_array( $record ) && ! empty( $record['origin'] ) ) {
				$records[] = $record;
			}
		}
	}
	$per_post = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_yoast_post_redirect_info'" );
	foreach ( $per_post as $raw ) {
		$record = maybe_unserialize( $raw );
		if ( is_array( $record ) && ! empty( $record['origin'] ) ) {
			$records[] = $record;
		}
	}

	$data     = trafficflow_redirects_data();
	$existing = array();
	foreach ( $data['rules'] as $r ) {
		$existing[ rtrim( $r['source'], '/' ) . ( empty( $r['regex'] ) ? '' : '|rx' ) ] = true;
	}

	$imported = 0;
	$skipped  = 0;

	foreach ( $records as $record ) {
		$origin = $record['origin'];
		$type   = isset( $record['type'] ) ? (int) $record['type'] : 301;
		$format = isset( $record['format'] ) ? $record['format'] : 'plain';
		$target = isset( $record['url'] ) ? $record['url'] : ( isset( $record['target'] ) ? $record['target'] : '' );

		if ( preg_match( '#^https?://([^/]+)#', $origin, $m ) && ! trafficflow_redirects_is_own_host( $m[1] ) ) {
			continue;
		}

		if ( 'regex' === $format ) {
			$pattern = preg_replace( '#^https?://[^/]+#', '', $origin );
			if ( '' === $pattern || '/' !== $pattern[0] ) {
				$pattern = '/' . ltrim( $pattern, '/' );
			}
			$rule = array(
				'source' => '#^' . $pattern . '$#',
				'target' => trafficflow_redirects_normalize_path( $target ),
				'status' => $type,
				'regex'  => true,
			);
			$dedupe = $rule['source'] . '|rx';
		} else {
			$source = rtrim( trafficflow_redirects_normalize_path( $origin ), '/' );
			if ( '' === $source || '/' === $source ) {
				continue;
			}
			if ( 410 === $type ) {
				$rule = array(
					'source' => $source,
					'target' => '',
					'status' => 410,
					'regex'  => false,
				);
			} else {
				$dest = trafficflow_redirects_normalize_path( $target );
				if ( rtrim( $dest, '/' ) === $source ) {
					continue;
				}
				$rule = array(
					'source' => $source,
					'target' => trafficflow_redirects_add_slash( $dest ),
					'status' => $type,
					'regex'  => false,
				);
			}
			$dedupe = $source;
		}

		if ( isset( $existing[ $dedupe ] ) ) {
			++$skipped;
			continue;
		}
		$existing[ $dedupe ] = true;
		$rule['enabled']     = true;
		$rule['id']          = $data['next_id'];
		$data['rules'][ $data['next_id'] ] = $rule;
		++$data['next_id'];
		++$imported;
	}

	trafficflow_redirects_save( $data );

	return array(
		'imported' => $imported,
		'skipped'  => $skipped,
	);
}

/* ============================================================
 * Admin UI
 * ============================================================ */

add_action(
	'admin_menu',
	function () {
		add_management_page( 'Redirects', 'Redirects', 'manage_options', 'trafficflow-redirects', 'trafficflow_redirects_admin_page' );
	}
);

/**
 * @return void
 */
function trafficflow_redirects_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$notice = trafficflow_redirects_handle_actions();
	$data   = trafficflow_redirects_data();
	$rules  = $data['rules'];

	$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
	if ( '' !== $search ) {
		$rules = array_filter(
			$rules,
			function ( $r ) use ( $search ) {
				return false !== stripos( $r['source'], $search ) || false !== stripos( $r['target'], $search );
			}
		);
	}
	$rules  = array_reverse( $rules, true );
	$total  = count( $rules );
	$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 );
	$offset = ( $paged - 1 ) * TRAFFICFLOW_REDIRECTS_PER_PAGE;
	$page   = array_slice( $rules, $offset, TRAFFICFLOW_REDIRECTS_PER_PAGE, true );
	$pages  = (int) ceil( $total / TRAFFICFLOW_REDIRECTS_PER_PAGE );

	$edit = null;
	if ( isset( $_GET['edit'] ) && isset( $data['rules'][ (int) $_GET['edit'] ] ) ) {
		$edit = $data['rules'][ (int) $_GET['edit'] ];
	}

	echo '<div class="wrap"><h1>TrafficFlow Redirects <span style="font-size:13px;color:#666">(' . (int) count( $data['rules'] ) . ' rules)</span></h1>';
	if ( $notice ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
	}

	// Add / edit form.
	echo '<h2>' . ( $edit ? 'Edit redirect' : 'Add redirect' ) . '</h2>';
	echo '<form method="post" style="background:#fff;border:1px solid #ccd0d4;padding:12px;max-width:900px">';
	wp_nonce_field( 'trafficflow_redirects_save' );
	echo '<input type="hidden" name="trafficflow_redirects_action" value="save">';
	echo '<input type="hidden" name="id" value="' . ( $edit ? (int) $edit['id'] : 0 ) . '">';
	echo '<table class="form-table"><tbody>';
	printf(
		'<tr><th><label>Source path</label></th><td><input type="text" name="source" class="regular-text code" style="width:100%%" placeholder="/old-url or #^/pattern$#" value="%s" required></td></tr>',
		esc_attr( $edit['source'] ?? '' )
	);
	printf(
		'<tr><th><label>Target</label></th><td><input type="text" name="target" class="regular-text code" style="width:100%%" placeholder="/new-url (leave blank for 410)" value="%s"></td></tr>',
		esc_attr( $edit['target'] ?? '' )
	);
	echo '<tr><th><label>Status</label></th><td><select name="status">';
	foreach ( array( 301 => '301 Moved Permanently', 302 => '302 Found', 307 => '307 Temporary', 410 => '410 Gone' ) as $code => $label ) {
		printf( '<option value="%d"%s>%s</option>', $code, selected( (int) ( $edit['status'] ?? 301 ), $code, false ), esc_html( $label ) );
	}
	echo '</select></td></tr>';
	printf(
		'<tr><th><label>Regex</label></th><td><label><input type="checkbox" name="regex" value="1"%s> source is a PCRE pattern (e.g. <code>#^/x/(.*)$#</code>, target may use <code>$1</code>)</label></td></tr>',
		checked( ! empty( $edit['regex'] ), true, false )
	);
	printf(
		'<tr><th><label>Enabled</label></th><td><label><input type="checkbox" name="enabled" value="1"%s> active</label></td></tr>',
		checked( ! $edit || ! empty( $edit['enabled'] ), true, false )
	);
	echo '</tbody></table>';
	submit_button( $edit ? 'Update redirect' : 'Add redirect' );
	echo '</form>';

	// Import + search.
	echo '<hr><form method="post" style="display:inline-block;margin-right:20px">';
	wp_nonce_field( 'trafficflow_redirects_import' );
	echo '<input type="hidden" name="trafficflow_redirects_action" value="import">';
	submit_button( 'Import legacy Yoast redirects', 'secondary', 'submit', false );
	echo ' <span style="color:#666">merges rules still in the Yoast DB</span></form>';

	echo '<form method="get" style="display:inline-block"><input type="hidden" name="page" value="trafficflow-redirects">';
	printf( '<input type="search" name="s" value="%s" placeholder="Search source/target"> ', esc_attr( $search ) );
	submit_button( 'Search', 'secondary', '', false );
	echo '</form>';

	// Table.
	echo '<table class="wp-list-table widefat fixed striped" style="margin-top:12px"><thead><tr>';
	echo '<th>Source</th><th>Target</th><th style="width:70px">Status</th><th style="width:60px">Type</th><th style="width:70px">Enabled</th><th style="width:120px">Actions</th></tr></thead><tbody>';
	if ( ! $page ) {
		echo '<tr><td colspan="6">No redirects.</td></tr>';
	}
	foreach ( $page as $id => $r ) {
		$del = wp_nonce_url( admin_url( 'tools.php?page=trafficflow-redirects&trafficflow_redirects_action=delete&id=' . (int) $id ), 'trafficflow_redirects_delete_' . (int) $id );
		$ed  = admin_url( 'tools.php?page=trafficflow-redirects&edit=' . (int) $id );
		printf(
			'<tr><td class="code">%s</td><td class="code">%s</td><td>%d</td><td>%s</td><td>%s</td><td><a href="%s">Edit</a> | <a href="%s" onclick="return confirm(\'Delete this redirect?\')" style="color:#b32d2e">Delete</a></td></tr>',
			esc_html( $r['source'] ),
			esc_html( $r['target'] ),
			(int) $r['status'],
			! empty( $r['regex'] ) ? 'regex' : 'path',
			empty( $r['enabled'] ) ? '—' : '✓',
			esc_url( $ed ),
			esc_url( $del )
		);
	}
	echo '</tbody></table>';

	if ( $pages > 1 ) {
		echo '<div class="tablenav"><div class="tablenav-pages">';
		for ( $i = 1; $i <= $pages; $i++ ) {
			$url = add_query_arg(
				array(
					'page'  => 'trafficflow-redirects',
					's'     => $search,
					'paged' => $i,
				),
				admin_url( 'tools.php' )
			);
			printf(
				'%s ',
				$i === $paged
					? '<span class="tablenav-pages-navspan button disabled">' . $i . '</span>'
					: '<a class="button" href="' . esc_url( $url ) . '">' . $i . '</a>'
			);
		}
		echo '</div></div>';
	}
	echo '</div>';
}

/**
 * Handle add/update/delete/import POST + GET actions.
 *
 * @return string Notice message.
 */
function trafficflow_redirects_handle_actions() {
	$action = isset( $_REQUEST['trafficflow_redirects_action'] ) ? sanitize_key( $_REQUEST['trafficflow_redirects_action'] ) : '';
	if ( '' === $action ) {
		return '';
	}

	if ( 'save' === $action && check_admin_referer( 'trafficflow_redirects_save' ) ) {
		$data   = trafficflow_redirects_data();
		$id     = (int) ( $_POST['id'] ?? 0 );
		$source = sanitize_text_field( wp_unslash( $_POST['source'] ?? '' ) );
		$rule   = array(
			'source'  => $source,
			'target'  => sanitize_text_field( wp_unslash( $_POST['target'] ?? '' ) ),
			'status'  => (int) ( $_POST['status'] ?? 301 ),
			'regex'   => ! empty( $_POST['regex'] ),
			'enabled' => ! empty( $_POST['enabled'] ),
		);
		if ( '' === $source ) {
			return 'Source is required.';
		}
		if ( $id && isset( $data['rules'][ $id ] ) ) {
			$rule['id']           = $id;
			$data['rules'][ $id ] = $rule;
			$msg                  = 'Redirect updated.';
		} else {
			$rule['id']                        = $data['next_id'];
			$data['rules'][ $data['next_id'] ] = $rule;
			++$data['next_id'];
			$msg = 'Redirect added.';
		}
		trafficflow_redirects_save( $data );
		return $msg;
	}

	if ( 'delete' === $action ) {
		$id = (int) ( $_GET['id'] ?? 0 );
		if ( $id && check_admin_referer( 'trafficflow_redirects_delete_' . $id ) ) {
			$data = trafficflow_redirects_data();
			unset( $data['rules'][ $id ] );
			trafficflow_redirects_save( $data );
			return 'Redirect deleted.';
		}
	}

	if ( 'import' === $action && check_admin_referer( 'trafficflow_redirects_import' ) ) {
		$r = trafficflow_redirects_import_from_yoast();
		return sprintf( 'Imported %d Yoast redirects (%d already present).', $r['imported'], $r['skipped'] );
	}

	return '';
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'trafficflow redirects',
		/**
		 * Manages the path-based redirect rules.
		 *
		 * ## EXAMPLES
		 *
		 *     # Import the legacy Yoast redirects
		 *     $ wp trafficflow redirects import
		 */
		new class() {
			/**
			 * Import legacy Yoast redirects, skipping those already present.
			 *
			 * ## EXAMPLES
			 *
			 *     wp trafficflow redirects import
			 */
			public function import() {
				$r = trafficflow_redirects_import_from_yoast();
				WP_CLI::success( sprintf( 'Imported %d (%d already present). Total: %d.', $r['imported'], $r['skipped'], count( trafficflow_redirects_data()['rules'] ) ) );
			}
		}
	);
}
