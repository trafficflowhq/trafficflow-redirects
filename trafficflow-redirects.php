<?php
/**
 * Plugin Name: TrafficFlow Redirects
 * Description: Lightweight, path-based 301/302/410 redirect manager with an admin UI. Host-agnostic — rules match on the request path, so they apply to every domain served by this install. Keeps the query string of the request, such as campaign parameters.
 * Version: 2.0.1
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
const TRAFFICFLOW_REDIRECTS_PER_PAGE = 50;

/**
 * Option of versions 1.x, read once to move its rules into TRAFFICFLOW_REDIRECTS_OPTION.
 */
const TRAFFICFLOW_REDIRECTS_LEGACY_OPTION = 'kn_redirects';

require_once __DIR__ . '/includes/rules.php';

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
		trafficflow_redirects_do( $hit['target'], $hit['status'] );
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
 * Admin UI
 * ============================================================ */

/**
 * Query arguments of the list that survive an action: search, filters, sorting and page.
 */
const TRAFFICFLOW_REDIRECTS_LIST_ARGS = array( 's', 'paged', 'orderby', 'order', 'view', 'status', 'type' );

/**
 * Query argument that names the notice to show after an action.
 */
const TRAFFICFLOW_REDIRECTS_NOTICE_ARG = 'trafficflow_redirects_notice';

/**
 * Query argument that names the rule an action saved, so the notice can show how it was saved.
 */
const TRAFFICFLOW_REDIRECTS_RULE_ARG = 'trafficflow_redirects_rule';

add_action( 'admin_menu', 'trafficflow_redirects_admin_menu' );
add_filter( 'removable_query_args', 'trafficflow_redirects_removable_query_args' );

/**
 * Add Tools → Redirects and handle its actions before the page is drawn.
 *
 * @return void
 */
function trafficflow_redirects_admin_menu() {
	$hook = add_management_page( 'Redirects', 'Redirects', 'manage_options', 'trafficflow-redirects', 'trafficflow_redirects_admin_page' );
	if ( $hook ) {
		add_action( 'load-' . $hook, 'trafficflow_redirects_load_page' );
	}
}

/**
 * Let WordPress remove the notice argument from the address bar once the notice is shown.
 *
 * @param string[] $args Query arguments WordPress removes.
 * @return string[]
 */
function trafficflow_redirects_removable_query_args( $args ) {
	$args[] = TRAFFICFLOW_REDIRECTS_NOTICE_ARG;
	$args[] = TRAFFICFLOW_REDIRECTS_RULE_ARG;
	return $args;
}

/**
 * Run an add, update or delete, then send the browser to the list, so a refresh cannot send it again.
 *
 * A form error does not redirect: the page shows the error with the values the user typed.
 *
 * @return void
 */
function trafficflow_redirects_load_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$result = trafficflow_redirects_handle_actions();
	if ( '' === $result['notice'] ) {
		trafficflow_redirects_form_state( $result['form'] );
		return;
	}

	$args = array( TRAFFICFLOW_REDIRECTS_NOTICE_ARG => $result['notice'] );
	if ( $result['rule'] ) {
		$args[ TRAFFICFLOW_REDIRECTS_RULE_ARG ] = $result['rule'];
	}
	wp_safe_redirect( trafficflow_redirects_list_url( $args ) );
	exit;
}

/**
 * The search, filter, sort and page arguments of the current list request, sanitized.
 *
 * @param array<string, mixed> $query Raw query arguments, such as $_GET.
 * @return array<string, string|int> Only the arguments that are set.
 */
function trafficflow_redirects_list_args( $query ) {
	$args = array();
	foreach ( TRAFFICFLOW_REDIRECTS_LIST_ARGS as $name ) {
		if ( ! isset( $query[ $name ] ) || ! is_scalar( $query[ $name ] ) ) {
			continue;
		}
		$raw = wp_unslash( (string) $query[ $name ] );
		if ( 'paged' === $name ) {
			$value = absint( $raw );
			$value = $value > 1 ? $value : '';
		} elseif ( 's' === $name ) {
			$value = sanitize_text_field( $raw );
		} else {
			$value = sanitize_key( $raw );
		}
		if ( '' !== $value ) {
			$args[ $name ] = $value;
		}
	}
	return $args;
}

/**
 * URL of the list with the current search, filters, sorting and page.
 *
 * @param array<string, string|int> $extra More query arguments.
 * @return string
 */
function trafficflow_redirects_list_url( $extra = array() ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list state, sanitized in trafficflow_redirects_list_args().
	$args = array_merge( array( 'page' => 'trafficflow-redirects' ), trafficflow_redirects_list_args( $_GET ), $extra );
	return add_query_arg( $args, admin_url( 'tools.php' ) );
}

/**
 * The form values to show again after a form error, for this request only.
 *
 * @param array<string, mixed>|null $form Values to keep; null reads them.
 * @return array<string, mixed>|null
 */
function trafficflow_redirects_form_state( $form = null ) {
	static $state = null;
	if ( null !== $form ) {
		$state = $form;
	}
	return $state;
}

/**
 * Hosts of this site, lower case and without www., so a pasted full URL of any of them becomes a path.
 *
 * Both shops serve two domains from one install with WP_HOME set from the request, so only the current host is
 * known here. A shop names its other domains with the filter trafficflow_redirects_own_hosts.
 *
 * @return string[]
 */
function trafficflow_redirects_own_hosts() {
	$hosts = array( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

	/**
	 * Filters the hosts whose full URLs the redirect form saves as paths.
	 *
	 * @param string[] $hosts Hosts, such as example.ch and example.de.
	 */
	$hosts = (array) apply_filters( 'trafficflow_redirects_own_hosts', $hosts );

	$clean = array();
	foreach ( $hosts as $host ) {
		$host = (string) preg_replace( '/^www\./', '', strtolower( trim( (string) $host ) ) );
		if ( '' !== $host ) {
			$clean[ $host ] = $host;
		}
	}
	return array_values( $clean );
}

/**
 * How this site answers a path: 200 for published content, else the status of a HEAD request to the site.
 *
 * The post lookup finds posts, pages and products but no archives, so the site itself answers for the rest.
 *
 * @param string $path Path on this site.
 * @return array{code:int,location:string}|null Null when the site cannot be asked, for example behind a login.
 */
function trafficflow_redirects_target_status( $path ) {
	$url     = home_url( $path );
	$post_id = url_to_postid( $url );
	if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
		return array(
			'code'     => 200,
			'location' => '',
		);
	}

	$response = wp_safe_remote_head(
		$url,
		array(
			'redirection' => 0,
			'timeout'     => 5,
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter for requests to the own site.
		)
	);
	if ( is_wp_error( $response ) ) {
		return null;
	}

	$location = (string) wp_remote_retrieve_header( $response, 'location' );
	return array(
		'code'     => (int) wp_remote_retrieve_response_code( $response ),
		'location' => '' === $location ? '' : trafficflow_redirects_clean_path( $location, trafficflow_redirects_own_hosts(), false ),
	);
}

/**
 * Whether published content lives at a path.
 *
 * @param string $path Path on this site.
 * @return bool
 */
function trafficflow_redirects_has_content( $path ) {
	$post_id = url_to_postid( home_url( $path ) );
	return $post_id && 'publish' === get_post_status( $post_id );
}

/**
 * Text of a notice named in the URL after an action.
 *
 * @param string $code added, updated or deleted.
 * @return string Empty for an unknown code.
 */
function trafficflow_redirects_notice_text( $code ) {
	$texts = array(
		'added'   => 'Redirect added.',
		'updated' => 'Redirect updated.',
		'deleted' => 'Redirect deleted.',
	);
	return $texts[ $code ] ?? '';
}

/**
 * @return void
 */
function trafficflow_redirects_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$form   = trafficflow_redirects_form_state();
	$errors   = is_array( $form ) ? (array) ( $form['errors'] ?? array() ) : array();
	$warnings = is_array( $form ) ? (array) ( $form['warnings'] ?? array() ) : array();
	$notice = isset( $_GET[ TRAFFICFLOW_REDIRECTS_NOTICE_ARG ] ) ? trafficflow_redirects_notice_text( sanitize_key( wp_unslash( $_GET[ TRAFFICFLOW_REDIRECTS_NOTICE_ARG ] ) ) ) : '';
	$data   = trafficflow_redirects_data();
	$rules  = $data['rules'];
	$saved  = isset( $_GET[ TRAFFICFLOW_REDIRECTS_RULE_ARG ] ) ? ( $rules[ absint( $_GET[ TRAFFICFLOW_REDIRECTS_RULE_ARG ] ) ] ?? null ) : null;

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
	$pages  = (int) ceil( $total / TRAFFICFLOW_REDIRECTS_PER_PAGE );
	$paged  = min( max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ), max( 1, $pages ) );
	$offset = ( $paged - 1 ) * TRAFFICFLOW_REDIRECTS_PER_PAGE;
	$page   = array_slice( $rules, $offset, TRAFFICFLOW_REDIRECTS_PER_PAGE, true );

	$edit = null;
	if ( is_array( $form ) ) {
		$edit = isset( $data['rules'][ (int) $form['id'] ] ) ? $form : null;
	} elseif ( isset( $_GET['edit'] ) && isset( $data['rules'][ (int) $_GET['edit'] ] ) ) {
		$edit = $data['rules'][ (int) $_GET['edit'] ];
	}
	$values = is_array( $form ) ? $form : $edit;

	echo '<div class="wrap"><h1>TrafficFlow Redirects <span style="font-size:13px;color:#666">(' . (int) count( $data['rules'] ) . ' rules)</span></h1>';
	if ( $notice ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice );
		if ( $saved ) {
			printf(
				' Saved as <code>%s</code> → <code>%s</code> (%d).',
				esc_html( $saved['source'] ),
				esc_html( '' === $saved['target'] ? '—' : $saved['target'] ),
				(int) $saved['status']
			);
		}
		echo '</p></div>';
	}
	if ( $errors ) {
		echo '<div class="notice notice-error" role="alert"><p><strong>Nothing was saved.</strong></p>';
		foreach ( $errors as $message ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}
		echo '</div>';
	}
	if ( $warnings ) {
		echo '<div class="notice notice-warning" role="alert"><p><strong>Check before saving.</strong> The rule is not saved yet. Change it, or choose «Save anyway».</p>';
		foreach ( $warnings as $message ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}
		echo '</div>';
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
		esc_attr( $values['source'] ?? '' )
	);
	printf(
		'<tr><th><label>Target</label></th><td><input type="text" name="target" class="regular-text code" style="width:100%%" placeholder="/new-url (leave blank for 410)" value="%s"></td></tr>',
		esc_attr( $values['target'] ?? '' )
	);
	echo '<tr><th><label>Status</label></th><td><select name="status">';
	foreach ( array( 301 => '301 Moved Permanently', 302 => '302 Found', 307 => '307 Temporary', 410 => '410 Gone' ) as $code => $label ) {
		printf( '<option value="%d"%s>%s</option>', $code, selected( (int) ( $values['status'] ?? 301 ), $code, false ), esc_html( $label ) );
	}
	echo '</select></td></tr>';
	printf(
		'<tr><th><label>Regex</label></th><td><label><input type="checkbox" name="regex" value="1"%s> source is a PCRE pattern (e.g. <code>#^/x/(.*)$#</code>, target may use <code>$1</code>)</label></td></tr>',
		checked( ! empty( $values['regex'] ), true, false )
	);
	printf(
		'<tr><th><label>Enabled</label></th><td><label><input type="checkbox" name="enabled" value="1"%s> active</label></td></tr>',
		checked( ! $values || ! empty( $values['enabled'] ), true, false )
	);
	echo '</tbody></table>';
	echo '<p class="submit">';
	submit_button( $edit ? 'Update redirect' : 'Add redirect', 'primary', 'submit', false );
	if ( $warnings ) {
		printf(
			' <button type="submit" class="button" name="confirm" value="%s">Save anyway</button>',
			esc_attr( (string) $form['fingerprint'] )
		);
	}
	echo '</p></form>';

	// Search.
	echo '<hr><form method="get" style="display:inline-block"><input type="hidden" name="page" value="trafficflow-redirects">';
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
		$del = wp_nonce_url(
			trafficflow_redirects_list_url(
				array(
					'trafficflow_redirects_action' => 'delete',
					'id'                           => (int) $id,
				)
			),
			'trafficflow_redirects_delete_' . (int) $id
		);
		$ed  = trafficflow_redirects_list_url( array( 'edit' => (int) $id ) );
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
			$url = trafficflow_redirects_list_url( array( 'paged' => $i ) );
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
 * Handle add/update/delete POST + GET actions.
 *
 * @return array{notice:string,rule:int,form:array<string,mixed>|null} The notice code and the saved rule's ID after a change (added, updated,
 *     deleted), or an empty code and the typed values with an error when nothing was saved.
 */
function trafficflow_redirects_handle_actions() {
	$none   = array(
		'notice' => '',
		'rule'   => 0,
		'form'   => null,
	);
	$action = isset( $_REQUEST['trafficflow_redirects_action'] ) ? sanitize_key( $_REQUEST['trafficflow_redirects_action'] ) : '';
	if ( '' === $action ) {
		return $none;
	}

	if ( 'save' === $action && check_admin_referer( 'trafficflow_redirects_save' ) ) {
		$data   = trafficflow_redirects_data();
		$id     = (int) ( $_POST['id'] ?? 0 );
		$regex  = ! empty( $_POST['regex'] );
		$hosts  = trafficflow_redirects_own_hosts();
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by trafficflow_redirects_clean_input(), which keeps patterns intact.
		$source = trafficflow_redirects_clean_input( (string) wp_unslash( $_POST['source'] ?? '' ) );
		$target = trafficflow_redirects_clean_input( (string) wp_unslash( $_POST['target'] ?? '' ) );
		// phpcs:enable
		$rule = array(
			'source'  => $regex ? $source : trafficflow_redirects_clean_path( $source, $hosts ),
			'target'  => trafficflow_redirects_clean_path( $target, $hosts, ! $regex ),
			'status'  => (int) ( $_POST['status'] ?? 301 ),
			'regex'   => $regex,
			'enabled' => ! empty( $_POST['enabled'] ),
		);
		if ( 410 === $rule['status'] ) {
			$rule['target'] = '';
		}
		$id     = isset( $data['rules'][ $id ] ) ? $id : 0;
		$errors = trafficflow_redirects_errors( $rule, $data['rules'], $id );
		if ( $errors ) {
			return array(
				'notice' => '',
				'rule'   => 0,
				'form'   => $rule + array(
					'id'     => $id,
					'errors' => $errors,
				),
			);
		}
		$confirmed = isset( $_POST['confirm'] ) && hash_equals( trafficflow_redirects_fingerprint( $rule ), sanitize_key( wp_unslash( $_POST['confirm'] ) ) );
		if ( ! $confirmed ) {
			$warnings = trafficflow_redirects_warnings( $rule, $data['rules'], $id, 'trafficflow_redirects_target_status', 'trafficflow_redirects_has_content' );
			if ( $warnings ) {
				return array(
					'notice' => '',
					'rule'   => 0,
					'form'   => $rule + array(
						'id'          => $id,
						'warnings'    => $warnings,
						'fingerprint' => trafficflow_redirects_fingerprint( $rule ),
					),
				);
			}
		}
		if ( $id ) {
			$rule['id']           = $id;
			$data['rules'][ $id ] = $rule;
			$code                 = 'updated';
		} else {
			$rule['id']                        = $data['next_id'];
			$data['rules'][ $data['next_id'] ] = $rule;
			++$data['next_id'];
			$code = 'added';
		}
		trafficflow_redirects_save( $data );
		return array(
			'notice' => $code,
			'rule'   => (int) $rule['id'],
			'form'   => null,
		);
	}

	if ( 'delete' === $action ) {
		$id = (int) ( $_GET['id'] ?? 0 );
		if ( $id && check_admin_referer( 'trafficflow_redirects_delete_' . $id ) ) {
			$data = trafficflow_redirects_data();
			unset( $data['rules'][ $id ] );
			trafficflow_redirects_save( $data );
			return array(
				'notice' => 'deleted',
				'rule'   => 0,
				'form'   => null,
			);
		}
	}

	return $none;
}
