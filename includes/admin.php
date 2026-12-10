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

	$args = [ TRAFFICFLOW_REDIRECTS_NOTICE_ARG => $result['notice'] ];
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
 * @param string $code added, updated or deleted.
 * @return string Empty for an unknown code.
 */
function trafficflow_redirects_notice_text( $code ) {
	$texts = [
		'added'    => 'Redirect added.',
		'updated'  => 'Redirect updated.',
		'deleted'  => 'Redirect deleted.',
		'enabled'  => 'Redirect switched on.',
		'disabled' => 'Redirect switched off.',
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
	$form  = trafficflow_redirects_form_state();
	$saved = $rules[ absint( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_RULE_ARG ) ) ] ?? null;

	$edit_id = 0;
	if ( is_array( $form ) ) {
		$edit_id = (int) $form['id'];
	} elseif ( isset( $rules[ absint( trafficflow_redirects_query_var( 'edit' ) ) ] ) ) {
		$edit_id = absint( trafficflow_redirects_query_var( 'edit' ) );
	}
	$open = is_array( $form ) || $edit_id || 'add' === trafficflow_redirects_query_var( 'panel' );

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
	echo '<hr class="wp-header-end">';

	$code   = sanitize_key( trafficflow_redirects_query_var( TRAFFICFLOW_REDIRECTS_NOTICE_ARG ) );
	$notice = trafficflow_redirects_notice_text( $code );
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
		echo '<div class="notice notice-success is-dismissible"><p>' . wp_kses( $text, [ 'code' => [] ] ) . '</p></div>';
	}

	if ( $open ) {
		trafficflow_redirects_render_panel( $form, $edit_id ? $rules[ $edit_id ] ?? null : null, $edit_id );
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
 * @return array{notice:string,rule:int,form:array<string,mixed>|null} The notice code and the saved rule's ID after a change (added, updated,
 *     deleted), or an empty code and the typed values with an error when nothing was saved.
 */
function trafficflow_redirects_handle_actions() {
	$none   = [
		'notice' => '',
		'rule'   => 0,
		'form'   => null,
	];
	$action = isset( $_REQUEST['trafficflow_redirects_action'] ) ? sanitize_key( $_REQUEST['trafficflow_redirects_action'] ) : '';
	if ( '' === $action ) {
		return $none;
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
				'notice' => '',
				'rule'   => 0,
				'form'   => $rule + [
					'id'     => $id,
					'errors' => $errors,
				],
			];
		}
		$confirmed = isset( $_POST['confirm'] ) && hash_equals( trafficflow_redirects_fingerprint( $rule ), sanitize_key( wp_unslash( $_POST['confirm'] ) ) );
		if ( ! $confirmed ) {
			$warnings = trafficflow_redirects_warnings( $rule, $data['rules'], $id, 'trafficflow_redirects_target_status', 'trafficflow_redirects_has_content' );
			if ( $warnings ) {
				return [
					'notice' => '',
					'rule'   => 0,
					'form'   => $rule + [
						'id'          => $id,
						'warnings'    => $warnings,
						'fingerprint' => trafficflow_redirects_fingerprint( $rule ),
					],
				];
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
			'form'   => null,
		];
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
				'form'   => null,
			];
		}
	}

	if ( 'delete' === $action ) {
		$id = (int) ( $_GET['id'] ?? 0 );
		if ( $id && check_admin_referer( 'trafficflow_redirects_delete_' . $id ) ) {
			$data = trafficflow_redirects_data();
			unset( $data['rules'][ $id ] );
			trafficflow_redirects_save( $data );
			return [
				'notice' => 'deleted',
				'rule'   => 0,
				'form'   => null,
			];
		}
	}

	return $none;
}
