<?php
/**
 * Tools → Redirects: actions before output, the page, the add and edit panel.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * Query arguments of the list that survive an action: search, filters, sorting and page.
 */
const TRAFFICFLOW_REDIRECTS_LIST_ARGS = [ 's', 'paged', 'orderby', 'order', 'view', 'status', 'type' ];

/**
 * Query argument that names the notice to show after an action.
 */
const TRAFFICFLOW_REDIRECTS_NOTICE_ARG = 'trafficflow_redirects_notice';

/**
 * Query argument that names the rule an action saved, so the notice can show how it was saved.
 */
const TRAFFICFLOW_REDIRECTS_RULE_ARG = 'trafficflow_redirects_rule';

/**
 * Query argument that says how many rules a bulk action changed.
 */
const TRAFFICFLOW_REDIRECTS_COUNT_ARG = 'trafficflow_redirects_count';

add_action( 'admin_menu', 'trafficflow_redirects_admin_menu' );
add_action( 'admin_enqueue_scripts', 'trafficflow_redirects_enqueue' );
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
	$args[] = TRAFFICFLOW_REDIRECTS_COUNT_ARG;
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
		trafficflow_redirects_delete_state( $result['delete'] );
		return;
	}

	$args = [ TRAFFICFLOW_REDIRECTS_NOTICE_ARG => $result['notice'] ];
	if ( $result['rule'] ) {
		$args[ TRAFFICFLOW_REDIRECTS_RULE_ARG ] = $result['rule'];
	}
	if ( $result['count'] ) {
		$args[ TRAFFICFLOW_REDIRECTS_COUNT_ARG ] = $result['count'];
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
	$args = [];
	foreach ( TRAFFICFLOW_REDIRECTS_LIST_ARGS as $name ) {
		if ( ! isset( $query[ $name ] ) || ! is_scalar( $query[ $name ] ) ) {
			continue;
		}
		$raw = wp_unslash( (string) $query[ $name ] );
		if ( 'paged' === $name ) {
			$value = absint( $raw );
			$value = $value > 1 ? $value : '';
		} elseif ( 's' === $name ) {
			$value = trafficflow_redirects_clean_input( $raw );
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
 * @param array<string, string|int|false> $extra More query arguments; false removes one.
 * @return string
 */
function trafficflow_redirects_list_url( $extra = [] ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list state, sanitized in trafficflow_redirects_list_args().
	$args = array_merge( [ 'page' => 'trafficflow-redirects' ], trafficflow_redirects_list_args( $_GET ), $extra );
	$args = array_map(
		static function ( $value ) {
			return is_string( $value ) ? rawurlencode( $value ) : $value;
		},
		$args
	);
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
 * The rules chosen for bulk delete, for the confirm screen of this request only.
 *
 * @param list<int>|null $ids IDs to keep; null reads them.
 * @return list<int>
 */
function trafficflow_redirects_delete_state( $ids = null ) {
	static $state = [];
	if ( null !== $ids ) {
		$state = $ids;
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
	$hosts = [ (string) wp_parse_url( home_url(), PHP_URL_HOST ) ];

	/**
	 * Filters the hosts whose full URLs the redirect form saves as paths.
	 *
	 * @param string[] $hosts Hosts, such as example.ch and example.de.
	 */
	$hosts = (array) apply_filters( 'trafficflow_redirects_own_hosts', $hosts );

	$clean = [];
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
		return [
			'code'     => 200,
			'location' => '',
		];
	}

	$response = wp_safe_remote_head(
		$url,
		[
			'redirection' => 0,
			'timeout'     => 5,
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter for requests to the own site.
		]
	);
	if ( is_wp_error( $response ) ) {
		return null;
	}

	$location = (string) wp_remote_retrieve_header( $response, 'location' );
	return [
		'code'     => (int) wp_remote_retrieve_response_code( $response ),
		'location' => '' === $location ? '' : trafficflow_redirects_clean_path( $location, trafficflow_redirects_own_hosts(), false ),
	];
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
 * @param string $code  added, updated, deleted, enabled, disabled, a bulk_ code, or a reason nothing happened.
 * @param int    $count Rules a bulk action changed.
 * @return string Empty for an unknown code.
 */
function trafficflow_redirects_notice_text( $code, $count = 0 ) {
	$one   = 1 === $count;
	$texts = [
		'added'         => 'Redirect added.',
		'updated'       => 'Redirect updated.',
		'deleted'       => 'Redirect deleted.',
		'enabled'       => 'Redirect switched on.',
		'disabled'      => 'Redirect switched off.',
		'bulk_enabled'  => sprintf( $one ? '%d redirect switched on.' : '%d redirects switched on.', $count ),
		'bulk_disabled' => sprintf( $one ? '%d redirect switched off.' : '%d redirects switched off.', $count ),
		'bulk_deleted'  => sprintf( $one ? '%d redirect deleted.' : '%d redirects deleted.', $count ),
		'none_selected' => 'No redirects selected. Tick the redirects to change first.',
		'no_action'     => 'No bulk action chosen. Choose Enable, Disable or Delete first.',
	];
	return $texts[ $code ] ?? '';
}

/**
 * Load the stylesheet on Tools → Redirects only.
 *
 * @param string $hook_suffix Hook suffix of the admin page.
 * @return void
 */
function trafficflow_redirects_enqueue( $hook_suffix ) {
	if ( 'tools_page_trafficflow-redirects' !== $hook_suffix ) {
		return;
	}

	$file = dirname( __DIR__ ) . '/assets/css/admin.css';
	wp_enqueue_style(
		'trafficflow-redirects-admin',
		plugins_url( 'assets/css/admin.css', TRAFFICFLOW_REDIRECTS_FILE ),
		[],
		(string) filemtime( $file )
	);
}

/**
 * A query argument of the current request, as plain text.
 *
 * @param string $name Argument name.
 * @return string Empty when it is missing.
 */
function trafficflow_redirects_query_var( $name ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page state.
	return isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) ) : '';
}

/**
 * Tools → Redirects: the title with «Add redirect», the add or edit panel on demand, and the list of rules.
 *
 * @return void
 */
function trafficflow_redirects_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$data  = trafficflow_redirects_data();
	$rules = $data['rules'];
	$used  = trafficflow_redirects_used_shape( get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION ) );
	foreach ( $rules as $id => $rule ) {
		$rules[ $id ]['last_used'] = $used['rules'][ $id ] ?? '';
	}
	$form  = trafficflow_redirects_form_state();
	$saved = $rules[ absint( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_RULE_ARG ) ) ] ?? null;

	$edit_id = 0;
	if ( is_array( $form ) ) {
		$edit_id = (int) $form['id'];
	} elseif ( isset( $rules[ absint( trafficflow_redirects_query_var( 'edit' ) ) ] ) ) {
		$edit_id = absint( trafficflow_redirects_query_var( 'edit' ) );
	}
	$open = is_array( $form ) || $edit_id || 'add' === trafficflow_redirects_query_var( 'panel' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only; cleaned by trafficflow_redirects_test_input(), which keeps %xx.
	$test = isset( $_GET['test'] ) && is_scalar( $_GET['test'] ) ? (string) wp_unslash( $_GET['test'] ) : null;
	$test = ! $open && ( null !== $test || 'test' === trafficflow_redirects_query_var( 'panel' ) ) ? (string) $test : null;

	if ( ! class_exists( 'WP_List_Table' ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
	}
	require_once __DIR__ . '/class-trafficflow-redirects-list-table.php';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list state, sanitized in trafficflow_redirects_list_args().
	$args  = trafficflow_redirects_list_args( $_GET );
	$table = new TrafficFlow_Redirects_List_Table(
		trafficflow_redirects_list_rules( $rules, $args ),
		$edit_id ? $edit_id : (int) ( $saved['id'] ?? 0 ),
		$args,
		trafficflow_redirects_list_counts( $rules )
	);
	$table->prepare_items();

	echo '<div class="wrap trafficflow-redirects">';
	echo '<h1 class="wp-heading-inline">Redirects</h1> ';
	printf(
		'<a href="%s" class="page-title-action"%s>%s</a>',
		esc_url( trafficflow_redirects_list_url( [ 'panel' => 'add' ] ) ),
		$open && ! $edit_id ? ' aria-current="true"' : '',
		esc_html( 'Add redirect' )
	);
	printf(
		' <a href="%s" class="page-title-action"%s>%s</a>',
		esc_url( trafficflow_redirects_list_url( [ 'panel' => 'test' ] ) ),
		null !== $test ? ' aria-current="true"' : '',
		esc_html( 'Test a URL' )
	);
	echo '<hr class="wp-header-end">';

	$code   = sanitize_key( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_NOTICE_ARG ) );
	$notice = trafficflow_redirects_notice_text( $code, absint( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_COUNT_ARG ) ) );
	if ( '' !== $notice ) {
		$text = esc_html( $notice );
		if ( $saved && in_array( $code, [ 'enabled', 'disabled' ], true ) ) {
			$text .= sprintf( ' <code>%s</code>', esc_html( $saved['source'] ) );
		} elseif ( $saved ) {
			$text .= sprintf(
				' Saved as <code>%s</code> → <code>%s</code> (%d).',
				esc_html( $saved['source'] ),
				esc_html( '' === $saved['target'] ? '—' : $saved['target'] ),
				(int) $saved['status']
			);
		}
		$type = in_array( $code, [ 'none_selected', 'no_action' ], true ) ? 'warning' : 'success';
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), wp_kses( $text, [ 'code' => [] ] ) );
	}

	$delete = trafficflow_redirects_delete_state();
	if ( $delete ) {
		trafficflow_redirects_render_delete_confirm( $delete, $rules );
		echo '</div>';
		return;
	}

	if ( $open ) {
		trafficflow_redirects_render_panel( $form, $edit_id ? $rules[ $edit_id ] ?? null : null, $edit_id );
	} elseif ( null !== $test ) {
		trafficflow_redirects_render_test( $test, $rules, $args );
	}

	echo '<form method="get">';
	echo '<input type="hidden" name="page" value="trafficflow-redirects">';
	$table->views();
	foreach ( $args as $name => $value ) {
		if ( in_array( $name, [ 'orderby', 'order', 'view' ], true ) ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}
	$table->search_box( 'Search redirects', 'trafficflow-redirects-search' );
	$table->display();
	echo '</form>';
	printf(
		'<p class="description">%s</p>',
		esc_html(
			'' === $used['since']
				? '«Last used» counts the visits a rule redirects from now on. Visits a page cache answers are not counted.'
				: sprintf( '«Last used» counts the visits a rule redirected since %s. Visits a page cache answers are not counted.', wp_date( get_option( 'date_format' ), (int) strtotime( $used['since'] . ' 12:00' ) ) )
		)
	);

	// The switches and the Enable/Disable row actions send this form; it sits outside the search form above.
	printf( '<form id="trafficflow-redirects-toggle" method="post" action="%s">', esc_url( trafficflow_redirects_list_url() ) );
	wp_nonce_field( 'trafficflow_redirects_toggle', '_wpnonce_toggle' );
	echo '<input type="hidden" name="trafficflow_redirects_action" value="toggle">';
	echo '</form>';
	echo '</div>';
}

/**
 * The add or edit panel: source, target and status in one row, options and buttons below.
 *
 * @param array<string, mixed>|null $form    Values and messages after a form error or warning.
 * @param array<string, mixed>|null $rule    The stored rule being edited.
 * @param int                       $edit_id ID of the rule being edited; 0 for a new rule.
 * @return void
 */
function trafficflow_redirects_render_panel( $form, $rule, $edit_id ) {
	$values   = is_array( $form ) ? $form : ( $rule ?? [] );
	$errors   = is_array( $form ) ? (array) ( $form['errors'] ?? [] ) : [];
	$warnings = is_array( $form ) ? (array) ( $form['warnings'] ?? [] ) : [];
	$status   = (int) ( $values['status'] ?? 301 );
	$enabled  = ! isset( $values['enabled'] ) || ! empty( $values['enabled'] );
	$messages = $errors || $warnings ? ' aria-describedby="trafficflow-redirects-messages"' : '';
	$invalid  = $errors ? ' aria-invalid="true"' : '';

	echo '<div class="trafficflow-redirects-panel" id="trafficflow-redirects-panel">';
	printf( '<form method="post" action="%s">', esc_url( trafficflow_redirects_list_url() ) );
	wp_nonce_field( 'trafficflow_redirects_save' );
	echo '<input type="hidden" name="trafficflow_redirects_action" value="save">';
	printf( '<input type="hidden" name="id" value="%d">', (int) $edit_id );

	echo '<div class="trafficflow-redirects-panel-head">';
	printf( '<h2>%s</h2>', esc_html( $edit_id ? 'Edit redirect' : 'Add redirect' ) );
	printf(
		'<p class="description">%s</p>',
		esc_html( $edit_id ? sprintf( 'Rule #%d, highlighted in the list below.', $edit_id ) : 'A rule matches the path on every domain of this site.' )
	);
	echo '</div>';

	echo '<div class="trafficflow-redirects-fields">';
	printf(
		'<p class="trafficflow-redirects-field"><label for="trafficflow-redirects-source">Source path</label><input type="text" id="trafficflow-redirects-source" name="source" class="code" value="%s" placeholder="/old-url/ or #^/pattern$#" required autofocus%s%s></p>',
		esc_attr( (string) ( $values['source'] ?? '' ) ),
		$messages, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
		$invalid // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
	);
	echo '<span class="trafficflow-redirects-arrow" aria-hidden="true">→</span>';
	printf(
		'<p class="trafficflow-redirects-field"><label for="trafficflow-redirects-target">Target</label><input type="text" id="trafficflow-redirects-target" name="target" class="code" value="%s" placeholder="/new-url/ (empty for 410)"%s></p>',
		esc_attr( (string) ( $values['target'] ?? '' ) ),
		$messages // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
	);
	echo '<p class="trafficflow-redirects-field"><label for="trafficflow-redirects-status">Status</label><select id="trafficflow-redirects-status" name="status">';
	foreach ( trafficflow_redirects_status_labels() as $code => $label ) {
		printf( '<option value="%d"%s>%s</option>', (int) $code, selected( $status, $code, false ), esc_html( $code . ' ' . $label ) );
	}
	echo '</select></p>';
	echo '</div>';

	if ( $errors || $warnings ) {
		echo '<div id="trafficflow-redirects-messages">';
		trafficflow_redirects_render_messages( $errors, 'error', 'Nothing was saved.' );
		trafficflow_redirects_render_messages( $warnings, 'warning', 'Check before saving. The rule is not saved yet: change it, or choose «Save anyway».' );
		echo '</div>';
	}

	echo '<div class="trafficflow-redirects-panel-foot">';
	printf(
		'<label><input type="checkbox" name="regex" value="1"%s> Regex <span class="description">(PCRE, the target may use <code>$1</code>)</span></label>',
		checked( ! empty( $values['regex'] ), true, false )
	);
	printf( '<label><input type="checkbox" name="enabled" value="1"%s> Active</label>', checked( $enabled, true, false ) );
	printf( '<a class="trafficflow-redirects-cancel" href="%s">Cancel</a>', esc_url( trafficflow_redirects_list_url() ) );
	// The primary button comes first: the first submit button is the one Enter presses, never «Save anyway».
	printf( '<button type="submit" class="button button-primary">%s</button>', esc_html( $edit_id ? 'Update redirect' : 'Add redirect' ) );
	if ( $warnings ) {
		printf(
			'<button type="submit" class="button" name="confirm" value="%s">Save anyway</button>',
			esc_attr( (string) $form['fingerprint'] )
		);
	}
	echo '</div>';

	echo '</form></div>';
}

/**
 * The confirm screen of a bulk delete: the chosen rules, Delete and Cancel.
 *
 * @param list<int>                        $ids   IDs of the chosen rules, all stored.
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @return void
 */
function trafficflow_redirects_render_delete_confirm( $ids, $rules ) {
	$count = count( $ids );

	echo '<div class="trafficflow-redirects-confirm">';
	printf( '<h2>%s</h2>', esc_html( sprintf( 1 === $count ? 'Delete %d redirect?' : 'Delete %d redirects?', $count ) ) );
	echo '<p>' . esc_html( 'These rules will be deleted. Their source paths then answer like any other address of the site, often with «Page not found».' ) . '</p>';
	echo '<ul class="trafficflow-redirects-confirm-list">';
	foreach ( $ids as $id ) {
		$rule = $rules[ $id ];
		printf(
			'<li><code>%s</code> → <code>%s</code> (%d)</li>',
			esc_html( (string) $rule['source'] ),
			esc_html( '' === (string) $rule['target'] ? '—' : (string) $rule['target'] ),
			(int) $rule['status']
		);
	}
	echo '</ul>';

	printf( '<form method="post" action="%s">', esc_url( trafficflow_redirects_list_url() ) );
	wp_nonce_field( 'trafficflow_redirects_bulk_delete' );
	echo '<input type="hidden" name="trafficflow_redirects_action" value="bulk_delete">';
	foreach ( $ids as $id ) {
		printf( '<input type="hidden" name="id[]" value="%d">', (int) $id );
	}
	printf( '<p class="submit"><button type="submit" class="button button-primary">%s</button> ', esc_html( 1 === $count ? 'Delete redirect' : 'Delete redirects' ) );
	printf( '<a class="button" href="%s">Cancel</a></p>', esc_url( trafficflow_redirects_list_url() ) );
	echo '</form></div>';
}

/**
 * The «Test a URL» panel: an address, and the rules a visitor of it goes through, as on the site.
 *
 * @param string                           $raw   The typed address, unslashed; empty before the first test.
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @param array<string, string|int>        $args  List state, kept in the form.
 * @return void
 */
function trafficflow_redirects_render_test( $raw, $rules, $args ) {
	echo '<div class="trafficflow-redirects-panel" id="trafficflow-redirects-test">';
	echo '<form method="get">';
	echo '<input type="hidden" name="page" value="trafficflow-redirects"><input type="hidden" name="panel" value="test">';
	foreach ( $args as $name => $value ) {
		printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( (string) $value ) );
	}
	echo '<div class="trafficflow-redirects-panel-head"><h2>Test a URL</h2>';
	echo '<p class="description">' . esc_html( 'Shows the redirects a visitor of this address goes through. Switched-off rules are skipped, as on the site.' ) . '</p></div>';
	printf(
		'<p class="trafficflow-redirects-test-field"><label for="trafficflow-redirects-test-input">URL or path</label><input type="text" id="trafficflow-redirects-test-input" name="test" class="code" value="%s" placeholder="/old-url/ or https://…"%s> <button type="submit" class="button">Test</button></p>',
		esc_attr( $raw ),
		'' === $raw ? ' autofocus' : ''
	);
	echo '</form>';

	if ( '' !== $raw ) {
		trafficflow_redirects_render_test_result( trafficflow_redirects_test_input( $raw, trafficflow_redirects_own_hosts() ), $rules );
	}
	echo '</div>';
}

/**
 * The result of «Test a URL»: one line per redirect, then where the visitor ends up.
 *
 * @param array{path: string, query: string, error: string} $input From trafficflow_redirects_test_input().
 * @param array<int, array<string, mixed>>                  $rules Stored rules, keyed by ID.
 * @return void
 */
function trafficflow_redirects_render_test_result( $input, $rules ) {
	$errors = [
		'empty'        => 'Enter a URL or a path of this site.',
		'pattern'      => 'Enter an address, not a pattern: for example /produkt/old/.',
		'other_domain' => 'This address is on another domain. Rules only catch addresses of this site.',
	];
	if ( '' !== $input['error'] ) {
		trafficflow_redirects_render_messages( [ $errors[ $input['error'] ] ?? '' ], 'warning', 'Nothing to test.' );
		return;
	}

	$code  = static function ( $text ) {
		return '<code>' . esc_html( $text ) . '</code>';
	};
	$query = $input['query'];
	$trace = trafficflow_redirects_follow( $input['path'], trafficflow_redirects_compile( $rules ) );
	$from  = '' === $query ? $input['path'] : $input['path'] . '?' . $query;
	$path  = $input['path'];

	echo '<div class="trafficflow-redirects-test-result"><h3>Result</h3>';
	if ( $trace['hops'] ) {
		echo '<ol>';
		foreach ( $trace['hops'] as $hop ) {
			$to = 410 === $hop['status'] ? '' : trafficflow_redirects_with_query( $hop['target'], $query );
			printf(
				'<li>%1$s → <a href="%2$s">rule #%3$d</a> (%4$d) → %5$s</li>',
				$code( $from ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $code.
				esc_url( trafficflow_redirects_list_url( [ 'edit' => $hop['id'] ] ) ),
				(int) $hop['id'],
				(int) $hop['status'],
				'' === $to ? esc_html( 'Gone' ) : $code( $to ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $code.
			);
			$from = $to;
			// A target with its own query string passes that one on, as on the site.
			if ( false !== strpos( $to, '?' ) ) {
				$query = (string) wp_parse_url( $to, PHP_URL_QUERY );
			}
			$path = (string) trafficflow_redirects_target_path( $hop['target'] );
		}
		echo '</ol>';
	}//end if

	$last  = end( $trace['hops'] );
	$count = count( $trace['hops'] );
	if ( $trace['loop'] ) {
		$end = esc_html( 'Loop or too many redirects in a row: browsers stop with an error. Fix one of the rules above.' );
	} elseif ( false !== $last && 410 === $last['status'] ) {
		$end = esc_html( 'Ends with 410 Gone.' );
	} elseif ( false !== $last && '' === $path ) {
		$end = sprintf( 'Leaves this site for %s.', $code( $last['target'] ) );
	} elseif ( ! $count ) {
		$end = esc_html( '/' === trafficflow_redirects_path_key( $path ) ? 'The homepage is never redirected.' : 'No rule matches. WordPress answers this address itself.' );
	} else {
		$end = sprintf( 'Ends at %s, where no rule matches.', $code( $from ) );
	}
	if ( $count > 1 && ! $trace['loop'] ) {
		$end .= ' ' . esc_html( sprintf( 'A chain of %d redirects: point the first rule straight at the end, so visitors and search engines save a step.', $count ) );
	}
	if ( ! $trace['loop'] && ( false === $last || 410 !== $last['status'] ) && '' !== $path ) {
		$off = trafficflow_redirects_match( $path, trafficflow_redirects_compile( $rules, false ) );
		if ( null !== $off ) {
			$end .= ' ' . sprintf(
				'<a href="%s">%s</a>',
				esc_url( trafficflow_redirects_list_url( [ 'edit' => $off['id'] ] ) ),
				esc_html( sprintf( 'Rule #%d would catch it, but it is switched off.', $off['id'] ) )
			);
		}
	}
	$allowed = [
		'code' => [],
		'a'    => [ 'href' => [] ],
	];
	echo '<p><strong>' . wp_kses( $end, $allowed ) . '</strong></p></div>';
}

/**
 * A list of form messages with a heading, as an inline notice.
 *
 * @param string[] $messages Messages.
 * @param string   $type     error or warning.
 * @param string   $heading  First line, in bold.
 * @return void
 */
function trafficflow_redirects_render_messages( $messages, $type, $heading ) {
	if ( ! $messages ) {
		return;
	}

	printf( '<div class="notice notice-%s inline" role="alert"><p><strong>%s</strong></p><ul>', esc_attr( $type ), esc_html( $heading ) );
	foreach ( $messages as $message ) {
		echo '<li>' . esc_html( $message ) . '</li>';
	}
	echo '</ul></div>';
}

/**
 * Names of the status codes, for the form and the list.
 *
 * @return array<int, string>
 */
function trafficflow_redirects_status_labels() {
	return [
		301 => 'Moved Permanently',
		302 => 'Found',
		307 => 'Temporary Redirect',
		410 => 'Gone',
	];
}

/**
 * Handle add/update/delete POST + GET actions.
 *
 * @return array{notice:string,rule:int,count:int,form:array<string,mixed>|null,delete:list<int>} The notice code, the saved rule's ID and
 *     the number of rules a bulk action changed; or an empty code with the typed values after a form error, or with the rules to confirm
 *     for a bulk delete.
 */
function trafficflow_redirects_handle_actions() {
	$none = [
		'notice' => '',
		'rule'   => 0,
		'count'  => 0,
		'form'   => null,
		'delete' => [],
	];

	$bulk = trafficflow_redirects_handle_bulk();
	if ( null !== $bulk ) {
		return $bulk + $none;
	}

	$action = isset( $_REQUEST['trafficflow_redirects_action'] ) ? sanitize_key( $_REQUEST['trafficflow_redirects_action'] ) : '';
	if ( '' === $action ) {
		return $none;
	}

	if ( 'bulk_delete' === $action && check_admin_referer( 'trafficflow_redirects_bulk_delete' ) ) {
		$data   = trafficflow_redirects_data();
		$ids    = trafficflow_redirects_bulk_ids( wp_unslash( $_POST['id'] ?? [] ), $data['rules'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only whole numbers of stored rules pass.
		$notice = $ids ? 'bulk_deleted' : 'none_selected';
		if ( $ids ) {
			$data['rules'] = trafficflow_redirects_bulk_apply( $data['rules'], $ids, 'delete' );
			trafficflow_redirects_save( $data );
			trafficflow_redirects_forget( $ids );
		}
		return [
			'notice' => $notice,
			'count'  => count( $ids ),
		] + $none;
	}

	if ( 'save' === $action && check_admin_referer( 'trafficflow_redirects_save' ) ) {
		$data  = trafficflow_redirects_data();
		$id    = (int) ( $_POST['id'] ?? 0 );
		$regex = ! empty( $_POST['regex'] );
		$hosts = trafficflow_redirects_own_hosts();
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by trafficflow_redirects_clean_input(), which keeps patterns intact.
		$source = trafficflow_redirects_clean_input( (string) wp_unslash( $_POST['source'] ?? '' ) );
		$target = trafficflow_redirects_clean_input( (string) wp_unslash( $_POST['target'] ?? '' ) );
		// phpcs:enable
		$rule = [
			'source'  => $regex ? $source : trafficflow_redirects_clean_path( $source, $hosts ),
			'target'  => trafficflow_redirects_clean_path( $target, $hosts, ! $regex ),
			'status'  => (int) ( $_POST['status'] ?? 301 ),
			'regex'   => $regex,
			'enabled' => ! empty( $_POST['enabled'] ),
		];
		if ( 410 === $rule['status'] ) {
			$rule['target'] = '';
		}
		$id     = isset( $data['rules'][ $id ] ) ? $id : 0;
		$errors = trafficflow_redirects_errors( $rule, $data['rules'], $id );
		if ( $errors ) {
			return [
				'form' => $rule + [
					'id'     => $id,
					'errors' => $errors,
				],
			] + $none;
		}
		$confirmed = isset( $_POST['confirm'] ) && hash_equals( trafficflow_redirects_fingerprint( $rule ), sanitize_key( wp_unslash( $_POST['confirm'] ) ) );
		if ( ! $confirmed ) {
			$warnings = trafficflow_redirects_warnings( $rule, $data['rules'], $id, 'trafficflow_redirects_target_status', 'trafficflow_redirects_has_content' );
			if ( $warnings ) {
				return [
					'form' => $rule + [
						'id'          => $id,
						'warnings'    => $warnings,
						'fingerprint' => trafficflow_redirects_fingerprint( $rule ),
					],
				] + $none;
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
		return [
			'notice' => $code,
			'rule'   => (int) $rule['id'],
		] + $none;
	}//end if

	if ( 'toggle' === $action && check_admin_referer( 'trafficflow_redirects_toggle', '_wpnonce_toggle' ) ) {
		$data = trafficflow_redirects_data();
		$id   = absint( $_POST['id'] ?? 0 );
		if ( isset( $data['rules'][ $id ] ) ) {
			$on                              = isset( $data['rules'][ $id ]['enabled'] ) && ! $data['rules'][ $id ]['enabled'];
			$data['rules'][ $id ]['enabled'] = $on;
			trafficflow_redirects_save( $data );
			return [
				'notice' => $on ? 'enabled' : 'disabled',
				'rule'   => $id,
			] + $none;
		}
	}

	if ( 'delete' === $action ) {
		$id = (int) ( $_GET['id'] ?? 0 );
		if ( $id && check_admin_referer( 'trafficflow_redirects_delete_' . $id ) ) {
			$data = trafficflow_redirects_data();
			unset( $data['rules'][ $id ] );
			trafficflow_redirects_save( $data );
			trafficflow_redirects_forget( [ $id ] );
			return [ 'notice' => 'deleted' ] + $none;
		}
	}

	return $none;
}

/**
 * A bulk action from the list: Enable and Disable at once, Delete after the confirm screen.
 *
 * The list is a GET form, like core's lists. Only a press on Apply counts, see
 * TrafficFlow_Redirects_List_Table::bulk_actions().
 *
 * @return array{notice:string,count?:int,delete?:list<int>}|null Null when the request is no bulk action.
 */
function trafficflow_redirects_handle_bulk() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is checked before anything changes.
	$which = isset( $_GET['bulk_apply'] ) && is_scalar( $_GET['bulk_apply'] ) ? sanitize_key( wp_unslash( $_GET['bulk_apply'] ) ) : '';
	if ( ! in_array( $which, [ 'top', 'bottom' ], true ) ) {
		return null;
	}
	check_admin_referer( 'bulk-redirects' );

	$field  = 'top' === $which ? 'action' : 'action2';
	$action = isset( $_GET[ $field ] ) && is_scalar( $_GET[ $field ] ) ? sanitize_key( wp_unslash( $_GET[ $field ] ) ) : '';
	$data   = trafficflow_redirects_data();
	$ids    = trafficflow_redirects_bulk_ids( wp_unslash( $_GET['id'] ?? [] ), $data['rules'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only whole numbers of stored rules pass.
	// phpcs:enable

	if ( ! in_array( $action, [ 'enable', 'disable', 'delete' ], true ) ) {
		return [ 'notice' => 'no_action' ];
	}
	if ( ! $ids ) {
		return [ 'notice' => 'none_selected' ];
	}
	if ( 'delete' === $action ) {
		return [
			'notice' => '',
			'delete' => $ids,
		];
	}

	$data['rules'] = trafficflow_redirects_bulk_apply( $data['rules'], $ids, $action );
	trafficflow_redirects_save( $data );
	return [
		'notice' => 'enable' === $action ? 'bulk_enabled' : 'bulk_disabled',
		'count'  => count( $ids ),
	];
}

/**
 * Drop the last used days of deleted rules.
 *
 * @param int[] $ids IDs of the deleted rules.
 * @return void
 */
function trafficflow_redirects_forget( $ids ) {
	$used = get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION );
	if ( false !== $used ) {
		update_option( TRAFFICFLOW_REDIRECTS_USED_OPTION, trafficflow_redirects_forget_used( $used, $ids ), false );
	}
}
