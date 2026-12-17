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
const TRAFFICFLOW_REDIRECTS_LIST_ARGS = [ 's', 'paged', 'orderby', 'order', 'view', 'status', 'type', 'unused' ];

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
add_filter( 'set_screen_option_' . TRAFFICFLOW_REDIRECTS_PER_PAGE_OPTION, 'trafficflow_redirects_save_per_page', 10, 3 );

/**
 * Add Tools → Redirects and handle its actions before the page is drawn.
 *
 * @return void
 */
function trafficflow_redirects_admin_menu() {
	$hook = add_management_page( __( 'Redirects', 'trafficflow-redirects' ), __( 'Redirects', 'trafficflow-redirects' ), trafficflow_redirects_capability(), 'trafficflow-redirects', 'trafficflow_redirects_admin_page' );
	if ( $hook ) {
		add_action( 'load-' . $hook, 'trafficflow_redirects_load_page' );
	}
}

/**
 * The column names of the list.
 *
 * @return array<string, string>
 */
function trafficflow_redirects_column_labels(): array {
	return [
		'cb'        => '<input type="checkbox">',
		'source'    => __( 'Source', 'trafficflow-redirects' ),
		'target'    => __( 'Target', 'trafficflow-redirects' ),
		'status'    => __( 'Status', 'trafficflow-redirects' ),
		'type'      => __( 'Type', 'trafficflow-redirects' ),
		'last_used' => __( 'Last used', 'trafficflow-redirects' ),
		'active'    => __( 'Active', 'trafficflow-redirects' ),
	];
}

/**
 * The columns Screen Options lists to show or hide.
 *
 * @return array<string, string>
 */
function trafficflow_redirects_screen_columns(): array {
	return array_intersect_key( trafficflow_redirects_column_labels(), array_flip( trafficflow_redirects_optional_columns() ) );
}

/**
 * Screen Options of Tools → Redirects: the columns to show and the rules per page.
 *
 * @return void
 */
function trafficflow_redirects_screen_options(): void {
	add_screen_option(
		'per_page',
		[
			'label'   => __( 'Redirects per page', 'trafficflow-redirects' ),
			'default' => TRAFFICFLOW_REDIRECTS_PER_PAGE,
			'option'  => TRAFFICFLOW_REDIRECTS_PER_PAGE_OPTION,
		]
	);

	$screen = get_current_screen();
	if ( $screen ) {
		add_filter( 'manage_' . $screen->id . '_columns', 'trafficflow_redirects_screen_columns' );
	}
}

/**
 * Save the rules per page from Screen Options, or keep the saved number when the typed one is not valid.
 *
 * @param mixed  $keep   What WordPress saves without this filter: false, so nothing.
 * @param string $option Name of the user option.
 * @param mixed  $value  Typed value.
 * @return mixed
 */
function trafficflow_redirects_save_per_page( $keep, $option, $value ) {
	$number = trafficflow_redirects_per_page( $value );
	return null === $number ? $keep : $number;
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
	if ( ! current_user_can( trafficflow_redirects_capability() ) ) {
		return;
	}

	trafficflow_redirects_screen_options();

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
		} elseif ( 'unused' === $name ) {
			$value = in_array( absint( $raw ), trafficflow_redirects_unused_periods(), true ) ? absint( $raw ) : '';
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
 * @param int    $count Rules a bulk action changed, or after added and updated the other rules pointed at the new
 *                      target.
 * @return string Empty for an unknown code.
 */
function trafficflow_redirects_notice_text( $code, $count = 0 ) {
	$retargeted = $count
		/* translators: %d: number of redirects. */
		? ' ' . sprintf( _n( '%d other redirect now points straight to its target.', '%d other redirects now point straight to its target.', $count, 'trafficflow-redirects' ), $count )
		: '';
	$texts = [
		'added'         => __( 'Redirect added.', 'trafficflow-redirects' ) . $retargeted,
		'updated'       => __( 'Redirect updated.', 'trafficflow-redirects' ) . $retargeted,
		'deleted'       => __( 'Redirect deleted.', 'trafficflow-redirects' ),
		'enabled'       => __( 'Redirect switched on.', 'trafficflow-redirects' ),
		'disabled'      => __( 'Redirect switched off.', 'trafficflow-redirects' ),
		'bulk_enabled'  => sprintf( /* translators: %d: number of redirects. */ _n( '%d redirect switched on.', '%d redirects switched on.', $count, 'trafficflow-redirects' ), $count ),
		'bulk_disabled' => sprintf( /* translators: %d: number of redirects. */ _n( '%d redirect switched off.', '%d redirects switched off.', $count, 'trafficflow-redirects' ), $count ),
		'bulk_deleted'  => sprintf( /* translators: %d: number of redirects. */ _n( '%d redirect deleted.', '%d redirects deleted.', $count, 'trafficflow-redirects' ), $count ),
		'none_selected' => __( 'No redirects selected. Tick the redirects to change first.', 'trafficflow-redirects' ),
		'no_action'     => __( 'No bulk action chosen. Choose Enable, Disable or Delete first.', 'trafficflow-redirects' ),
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
	if ( ! current_user_can( trafficflow_redirects_capability() ) ) {
		return;
	}

	$data  = trafficflow_redirects_data();
	$used  = trafficflow_redirects_used_shape( get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION ) );
	$rules = trafficflow_redirects_annotate( $data['rules'], $used );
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
	$today = wp_date( 'Y-m-d' );
	$table = new TrafficFlow_Redirects_List_Table(
		trafficflow_redirects_list_rules( $rules, $args + [ 'today' => $today ] ),
		$edit_id ? $edit_id : (int) ( $saved['id'] ?? 0 ),
		$args,
		trafficflow_redirects_list_counts( $rules ),
		trafficflow_redirects_counted_days( $used, $today )
	);
	$table->prepare_items();

	echo '<div class="wrap trafficflow-redirects">';
	echo '<h1 class="wp-heading-inline">' . esc_html__( 'Redirects', 'trafficflow-redirects' ) . '</h1> ';
	printf(
		'<a href="%s" class="page-title-action"%s>%s</a>',
		esc_url( trafficflow_redirects_list_url( [ 'panel' => 'add' ] ) ),
		$open && ! $edit_id ? ' aria-current="true"' : '',
		esc_html__( 'Add redirect', 'trafficflow-redirects' )
	);
	printf(
		' <a href="%s" class="page-title-action"%s>%s</a>',
		esc_url( trafficflow_redirects_list_url( [ 'panel' => 'test' ] ) ),
		null !== $test ? ' aria-current="true"' : '',
		esc_html__( 'Test a URL', 'trafficflow-redirects' )
	);
	echo '<hr class="wp-header-end">';

	$code   = sanitize_key( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_NOTICE_ARG ) );
	$notice = trafficflow_redirects_notice_text( $code, absint( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_COUNT_ARG ) ) );
	if ( '' !== $notice ) {
		$text = esc_html( $notice );
		if ( $saved && in_array( $code, [ 'enabled', 'disabled' ], true ) ) {
			$text .= sprintf( ' <code>%s</code>', esc_html( $saved['source'] ) );
		} elseif ( $saved ) {
			$text .= ' ' . sprintf(
				/* translators: 1: source path, 2: target, 3: status code. */
				esc_html__( 'Saved as %1$s → %2$s (%3$d).', 'trafficflow-redirects' ),
				'<code>' . esc_html( $saved['source'] ) . '</code>',
				'<code>' . esc_html( '' === $saved['target'] ? '—' : $saved['target'] ) . '</code>',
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
	$table->search_box( __( 'Search redirects', 'trafficflow-redirects' ), 'trafficflow-redirects-search' );
	$table->display();
	echo '</form>';
	printf(
		'<p class="description">%s</p>',
		esc_html(
			'' === $used['since']
				? __( '«Last used» counts the visits a rule redirects from now on. Visits a page cache answers are not counted.', 'trafficflow-redirects' )
				/* translators: %s: date. */
				: sprintf( __( '«Last used» counts the visits a rule redirected since %s. Visits a page cache answers are not counted.', 'trafficflow-redirects' ), wp_date( get_option( 'date_format' ), (int) strtotime( $used['since'] . ' 12:00' ) ) )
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
	printf( '<h2>%s</h2>', esc_html( $edit_id ? __( 'Edit redirect', 'trafficflow-redirects' ) : __( 'Add redirect', 'trafficflow-redirects' ) ) );
	printf(
		'<p class="description">%s</p>',
		esc_html(
			$edit_id
				/* translators: %d: rule ID. */
				? sprintf( __( 'Rule #%d, highlighted in the list below.', 'trafficflow-redirects' ), $edit_id )
				: __( 'A rule matches the path on every domain of this site.', 'trafficflow-redirects' )
		)
	);
	echo '</div>';

	echo '<div class="trafficflow-redirects-fields">';
	printf(
		'<p class="trafficflow-redirects-field"><label for="trafficflow-redirects-source">%s</label><input type="text" id="trafficflow-redirects-source" name="source" class="code" value="%s" placeholder="%s" required autofocus%s%s></p>',
		esc_html__( 'Source path', 'trafficflow-redirects' ),
		esc_attr( (string) ( $values['source'] ?? '' ) ),
		esc_attr__( '/old-url/ or #^/pattern$#', 'trafficflow-redirects' ),
		$messages, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
		$invalid // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
	);
	echo '<span class="trafficflow-redirects-arrow" aria-hidden="true">→</span>';
	printf(
		'<p class="trafficflow-redirects-field"><label for="trafficflow-redirects-target">%s</label><input type="text" id="trafficflow-redirects-target" name="target" class="code" value="%s" placeholder="%s"%s></p>',
		esc_html__( 'Target', 'trafficflow-redirects' ),
		esc_attr( (string) ( $values['target'] ?? '' ) ),
		esc_attr__( '/new-url/ (empty for 410)', 'trafficflow-redirects' ),
		$messages // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
	);
	echo '<p class="trafficflow-redirects-field"><label for="trafficflow-redirects-status">' . esc_html__( 'Status', 'trafficflow-redirects' ) . '</label><select id="trafficflow-redirects-status" name="status">';
	foreach ( trafficflow_redirects_status_labels() as $code => $label ) {
		printf( '<option value="%d"%s>%s</option>', (int) $code, selected( $status, $code, false ), esc_html( $code . ' ' . $label ) );
	}
	echo '</select></p>';
	echo '</div>';

	if ( $errors || $warnings ) {
		echo '<div id="trafficflow-redirects-messages">';
		trafficflow_redirects_render_messages( $errors, 'error', __( 'Nothing was saved.', 'trafficflow-redirects' ) );
		trafficflow_redirects_render_messages(
			$warnings,
			'warning',
			is_array( $form ) && ! empty( $form['inbound'] )
				? __( 'Check before saving. The rule is not saved yet: change it, or choose «Save and update» or «Save anyway».', 'trafficflow-redirects' )
				: __( 'Check before saving. The rule is not saved yet: change it, or choose «Save anyway».', 'trafficflow-redirects' )
		);
		echo '</div>';
	}

	echo '<div class="trafficflow-redirects-panel-foot">';
	printf(
		'<label><input type="checkbox" name="regex" value="1"%s> %s <span class="description">%s</span></label>',
		checked( ! empty( $values['regex'] ), true, false ),
		esc_html__( 'Regex', 'trafficflow-redirects' ),
		/* translators: %s: $1. */
		sprintf( esc_html__( '(PCRE, the target may use %s)', 'trafficflow-redirects' ), '<code>$1</code>' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped text, fixed code.
	);
	printf( '<label><input type="checkbox" name="enabled" value="1"%s> %s</label>', checked( $enabled, true, false ), esc_html__( 'Active', 'trafficflow-redirects' ) );
	printf( '<a class="trafficflow-redirects-cancel" href="%s">%s</a>', esc_url( trafficflow_redirects_list_url() ), esc_html__( 'Cancel', 'trafficflow-redirects' ) );
	// The primary button comes first: the first submit button is the one Enter presses, never «Save anyway».
	printf( '<button type="submit" class="button button-primary">%s</button>', esc_html( $edit_id ? __( 'Update redirect', 'trafficflow-redirects' ) : __( 'Add redirect', 'trafficflow-redirects' ) ) );
	$inbound = is_array( $form ) ? (int) ( $form['inbound'] ?? 0 ) : 0;
	if ( $warnings && $inbound ) {
		printf(
			'<button type="submit" class="button" name="update_inbound" value="%s">%s</button>',
			esc_attr( (string) $form['fingerprint'] ),
			/* translators: %d: number of other rules. */
			esc_html( sprintf( _n( 'Save and update %d rule', 'Save and update %d rules', $inbound, 'trafficflow-redirects' ), $inbound ) )
		);
	}
	if ( $warnings ) {
		printf(
			'<button type="submit" class="button" name="confirm" value="%s">%s</button>',
			esc_attr( (string) $form['fingerprint'] ),
			esc_html__( 'Save anyway', 'trafficflow-redirects' )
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
	/* translators: %d: number of redirects. */
	printf( '<h2>%s</h2>', esc_html( sprintf( _n( 'Delete %d redirect?', 'Delete %d redirects?', $count, 'trafficflow-redirects' ), $count ) ) );
	echo '<p>' . esc_html__( 'These rules will be deleted. Their source paths then answer like any other address of the site, often with «Page not found».', 'trafficflow-redirects' ) . '</p>';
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
	printf( '<p class="submit"><button type="submit" class="button button-primary">%s</button> ', esc_html( _n( 'Delete redirect', 'Delete redirects', $count, 'trafficflow-redirects' ) ) );
	printf( '<a class="button" href="%s">%s</a></p>', esc_url( trafficflow_redirects_list_url() ), esc_html__( 'Cancel', 'trafficflow-redirects' ) );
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
	echo '<div class="trafficflow-redirects-panel-head"><h2>' . esc_html__( 'Test a URL', 'trafficflow-redirects' ) . '</h2>';
	echo '<p class="description">' . esc_html__( 'Shows the redirects a visitor of this address goes through. Switched-off rules are skipped, as on the site.', 'trafficflow-redirects' ) . '</p></div>';
	printf(
		'<p class="trafficflow-redirects-test-field"><label for="trafficflow-redirects-test-input">%1$s</label><input type="text" id="trafficflow-redirects-test-input" name="test" class="code" value="%2$s" placeholder="%3$s"%4$s> <button type="submit" class="button">%5$s</button></p>',
		esc_html__( 'URL or path', 'trafficflow-redirects' ),
		esc_attr( $raw ),
		esc_attr__( '/old-url/ or https://…', 'trafficflow-redirects' ),
		'' === $raw ? ' autofocus' : '',
		esc_html__( 'Test', 'trafficflow-redirects' )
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
		'empty'        => __( 'Enter a URL or a path of this site.', 'trafficflow-redirects' ),
		'pattern'      => __( 'Enter an address, not a pattern: for example /produkt/old/.', 'trafficflow-redirects' ),
		'other_domain' => __( 'This address is on another domain. Rules only catch addresses of this site.', 'trafficflow-redirects' ),
	];
	if ( '' !== $input['error'] ) {
		trafficflow_redirects_render_messages( [ $errors[ $input['error'] ] ?? '' ], 'warning', __( 'Nothing to test.', 'trafficflow-redirects' ) );
		return;
	}

	$code  = static function ( $text ) {
		return '<code>' . esc_html( $text ) . '</code>';
	};
	$query = $input['query'];
	$trace = trafficflow_redirects_follow( $input['path'], trafficflow_redirects_compile( $rules ) );
	$from  = '' === $query ? $input['path'] : $input['path'] . '?' . $query;
	$path  = $input['path'];

	echo '<div class="trafficflow-redirects-test-result"><h3>' . esc_html__( 'Result', 'trafficflow-redirects' ) . '</h3>';
	if ( $trace['hops'] ) {
		echo '<ol>';
		foreach ( $trace['hops'] as $hop ) {
			$to = 410 === $hop['status'] ? '' : trafficflow_redirects_with_query( $hop['target'], $query );
			printf(
				'<li>%1$s → <a href="%2$s">%3$s</a> (%4$d) → %5$s</li>',
				$code( $from ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $code.
				esc_url( trafficflow_redirects_list_url( [ 'edit' => $hop['id'] ] ) ),
				/* translators: %d: rule ID. */
				esc_html( sprintf( __( 'rule #%d', 'trafficflow-redirects' ), (int) $hop['id'] ) ),
				(int) $hop['status'],
				'' === $to ? esc_html__( 'Gone', 'trafficflow-redirects' ) : $code( $to ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $code.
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
		$end = esc_html__( 'Loop or too many redirects in a row: browsers stop with an error. Fix one of the rules above.', 'trafficflow-redirects' );
	} elseif ( false !== $last && 410 === $last['status'] ) {
		$end = esc_html__( 'Ends with 410 Gone.', 'trafficflow-redirects' );
	} elseif ( false !== $last && '' === $path ) {
		/* translators: %s: address on another site. */
		$end = sprintf( esc_html__( 'Leaves this site for %s.', 'trafficflow-redirects' ), $code( $last['target'] ) );
	} elseif ( ! $count ) {
		$end = esc_html( '/' === trafficflow_redirects_path_key( $path ) ? __( 'The homepage is never redirected.', 'trafficflow-redirects' ) : __( 'No rule matches. WordPress answers this address itself.', 'trafficflow-redirects' ) );
	} else {
		/* translators: %s: path. */
		$end = sprintf( esc_html__( 'Ends at %s, where no rule matches.', 'trafficflow-redirects' ), $code( $from ) );
	}
	if ( $count > 1 && ! $trace['loop'] ) {
		$end .= ' ' . esc_html(
			sprintf(
				/* translators: %d: number of redirects, 2 or more. */
				_n( 'A chain of %d redirects: point the first rule straight at the end, so visitors and search engines save a step.', 'A chain of %d redirects: point the first rule straight at the end, so visitors and search engines save a step.', $count, 'trafficflow-redirects' ),
				$count
			)
		);
	}
	if ( ! $trace['loop'] && ( false === $last || 410 !== $last['status'] ) && '' !== $path ) {
		$off = trafficflow_redirects_match( $path, trafficflow_redirects_compile( $rules, false ) );
		if ( null !== $off ) {
			$end .= ' ' . sprintf(
				'<a href="%s">%s</a>',
				esc_url( trafficflow_redirects_list_url( [ 'edit' => $off['id'] ] ) ),
				/* translators: %d: rule ID. */
				esc_html( sprintf( __( 'Rule #%d would catch it, but it is switched off.', 'trafficflow-redirects' ), $off['id'] ) )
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
		301 => __( 'Moved Permanently', 'trafficflow-redirects' ),
		302 => __( 'Found', 'trafficflow-redirects' ),
		307 => __( 'Temporary Redirect', 'trafficflow-redirects' ),
		410 => __( 'Gone', 'trafficflow-redirects' ),
	];
}

/**
 * Names of the problems the check finds, for the list.
 *
 * @return array<string, string>
 */
function trafficflow_redirects_problem_labels() {
	return [
		'loop'           => __( 'Loop', 'trafficflow-redirects' ),
		'chain'          => __( 'Chain', 'trafficflow-redirects' ),
		'never matches'  => __( 'Never matches', 'trafficflow-redirects' ),
		'broken pattern' => __( 'Broken pattern', 'trafficflow-redirects' ),
	];
}

/**
 * The stored rules with their last used day and the problem the check finds, for the list.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @param mixed                            $used  The stored last used option.
 * @return array<int, array<string, mixed>>
 */
function trafficflow_redirects_annotate( $rules, $used ) {
	$used   = trafficflow_redirects_used_shape( $used );
	$labels = trafficflow_redirects_problem_labels();
	foreach ( $rules as $id => $rule ) {
		$rules[ $id ]['last_used'] = $used['rules'][ $id ] ?? '';
		$rules[ $id ]['problem']   = '';
	}
	foreach ( trafficflow_redirects_audit( $rules ) as $problem ) {
		$rules[ $problem['id'] ]['problem'] = ( $labels[ $problem['problem'] ] ?? $problem['problem'] ) . ': ' . $problem['detail'];
	}
	return $rules;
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
		$fingerprint = trafficflow_redirects_fingerprint( $rule );
		$retarget    = isset( $_POST['update_inbound'] ) && hash_equals( $fingerprint, sanitize_key( wp_unslash( $_POST['update_inbound'] ) ) );
		$confirmed   = $retarget || ( isset( $_POST['confirm'] ) && hash_equals( $fingerprint, sanitize_key( wp_unslash( $_POST['confirm'] ) ) ) );
		if ( ! $confirmed ) {
			$warnings = trafficflow_redirects_warnings( $rule, $data['rules'], $id, 'trafficflow_redirects_target_status', 'trafficflow_redirects_has_content' );
			if ( $warnings ) {
				return [
					'form' => $rule + [
						'id'          => $id,
						'warnings'    => $warnings,
						'fingerprint' => $fingerprint,
						'inbound'     => count( trafficflow_redirects_inbound( $rule, $data['rules'], $id ) ),
					],
				] + $none;
			}
		}
		$inbound = $retarget ? trafficflow_redirects_inbound( $rule, $data['rules'], $id ) : [];
		if ( $id ) {
			$rule['id'] = $id;
			if ( isset( $data['rules'][ $id ]['created'] ) ) {
				$rule['created'] = $data['rules'][ $id ]['created'];
			}
			$data['rules'][ $id ] = $rule;
			$code                 = 'updated';
		} else {
			$rule['id']                        = $data['next_id'];
			$rule['created']                   = wp_date( 'Y-m-d' );
			$data['rules'][ $data['next_id'] ] = $rule;
			++$data['next_id'];
			$code = 'added';
		}
		$updated = [];
		if ( $inbound ) {
			$result        = trafficflow_redirects_retarget( $data['rules'], $inbound, $rule['target'] );
			$data['rules'] = $result['rules'];
			$updated       = $result['updated'];
		}
		trafficflow_redirects_save( $data );
		return [
			'notice' => $code,
			'rule'   => (int) $rule['id'],
			'count'  => count( $updated ),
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
