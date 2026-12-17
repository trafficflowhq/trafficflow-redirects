<?php
/**
 * The list of rules on Tools → Redirects.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rules one line each, as many per page as Screen Options say (20 by default), with Edit and Delete under the source.
 */
class TrafficFlow_Redirects_List_Table extends WP_List_Table {

	/**
	 * The rules to show, already searched and in order.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $rules;

	/**
	 * ID of the rule to highlight: the one being edited or just saved.
	 *
	 * @var int
	 */
	private int $current;

	/**
	 * Search, filters, sorting and page of the request.
	 *
	 * @var array<string, string|int>
	 */
	private array $args;

	/**
	 * Rules per view, status and type, from trafficflow_redirects_list_counts().
	 *
	 * @var array{view: array<string, int>, status: array<int, int>, type: array<string, int>}
	 */
	private array $counts;

	/**
	 * For how many days «Last used» has counted visits.
	 *
	 * @var int
	 */
	private int $counted;

	/**
	 * A table of rules.
	 *
	 * @param list<array<string, mixed>>                                                         $rules   The rules to show, each with its ID.
	 * @param int                                                                                $current ID of the rule to highlight; 0 for none.
	 * @param array<string, string|int>                                                          $args    List state.
	 * @param array{view: array<string, int>, status: array<int, int>, type: array<string, int>} $counts  Rules per view, status and type.
	 * @param int                                                                                $counted For how many days «Last used» has counted visits.
	 */
	public function __construct( array $rules, int $current, array $args, array $counts, int $counted = 0 ) {
		parent::__construct(
			[
				'singular' => 'redirect',
				'plural'   => 'redirects',
				'ajax'     => false,
			]
		);

		$this->rules   = $rules;
		$this->current = $current;
		$this->args    = $args;
		$this->counts  = $counts;
		$this->counted = $counted;
	}

	/**
	 * Whether a view, status, type or search narrows the list.
	 *
	 * @return bool
	 */
	private function filtered(): bool {
		return [] !== array_intersect_key( $this->args, array_flip( [ 's', 'view', 'status', 'type', 'unused' ] ) );
	}

	/**
	 * URL of the list without filters and search; sorting stays.
	 *
	 * @return string
	 */
	private function clear_url(): string {
		return trafficflow_redirects_list_url( array_fill_keys( [ 's', 'view', 'status', 'type', 'unused', 'paged' ], false ) );
	}

	/**
	 * All | Active | Disabled | Problems, each with its count.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$current = (string) ( $this->args['view'] ?? 'all' );
		$labels  = [
			'all'      => _x( 'All', 'redirects', 'trafficflow-redirects' ),
			'active'   => __( 'Active', 'trafficflow-redirects' ),
			'disabled' => __( 'Disabled', 'trafficflow-redirects' ),
			'problems' => __( 'Problems', 'trafficflow-redirects' ),
		];

		$links = [];
		foreach ( $labels as $key => $label ) {
			$links[ $key ] = [
				'url'     => trafficflow_redirects_list_url(
					[
						'view'  => 'all' === $key ? false : $key,
						'paged' => false,
					]
				),
				'label'   => sprintf( '%s <span class="count">(%d)</span>', esc_html( $label ), (int) $this->counts['view'][ $key ] ),
				'current' => $current === $key,
			];
		}
		return $this->get_views_links( $links );
	}

	/**
	 * Status, type and «Not used for» filters, «Clear filters» and «X of Y», above the list.
	 *
	 * @param string $which top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$status = (string) ( $this->args['status'] ?? '' );
		$type   = (string) ( $this->args['type'] ?? '' );
		$unused = (int) ( $this->args['unused'] ?? 0 );

		echo '<div class="alignleft actions">';
		echo '<label for="trafficflow-redirects-filter-status" class="screen-reader-text">' . esc_html__( 'Filter by status', 'trafficflow-redirects' ) . '</label>';
		echo '<select name="status" id="trafficflow-redirects-filter-status"><option value="">' . esc_html__( 'All statuses', 'trafficflow-redirects' ) . '</option>';
		foreach ( trafficflow_redirects_status_labels() as $code => $label ) {
			printf( '<option value="%1$d"%2$s>%1$d %3$s (%4$d)</option>', (int) $code, selected( $status, (string) $code, false ), esc_html( $label ), (int) $this->counts['status'][ $code ] );
		}
		echo '</select>';
		echo '<label for="trafficflow-redirects-filter-type" class="screen-reader-text">' . esc_html__( 'Filter by type', 'trafficflow-redirects' ) . '</label>';
		echo '<select name="type" id="trafficflow-redirects-filter-type"><option value="">' . esc_html__( 'All types', 'trafficflow-redirects' ) . '</option>';
		foreach ( [
			'path'  => __( 'Path', 'trafficflow-redirects' ),
			'regex' => __( 'Regex', 'trafficflow-redirects' ),
		] as $key => $label ) {
			printf( '<option value="%s"%s>%s (%d)</option>', esc_attr( $key ), selected( $type, $key, false ), esc_html( $label ), (int) $this->counts['type'][ $key ] );
		}
		echo '</select>';
		echo '<label for="trafficflow-redirects-filter-unused" class="screen-reader-text">' . esc_html__( 'Filter by last use', 'trafficflow-redirects' ) . '</label>';
		echo '<select name="unused" id="trafficflow-redirects-filter-unused"><option value="">' . esc_html__( 'Any last use', 'trafficflow-redirects' ) . '</option>';
		foreach ( trafficflow_redirects_unused_periods() as $days ) {
			/* translators: %d: number of days. */
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $days, selected( $unused, $days, false ), esc_html( sprintf( __( 'Not used for %d days', 'trafficflow-redirects' ), $days ) ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'trafficflow-redirects' ), '', 'filter_action', false, [ 'id' => 'trafficflow-redirects-filter-submit' ] );
		if ( $this->filtered() ) {
			printf( ' <a class="trafficflow-redirects-clear" href="%s">%s</a>', esc_url( $this->clear_url() ), esc_html__( 'Clear filters', 'trafficflow-redirects' ) );
		}
		echo '</div>';

		if ( $this->filtered() ) {
			$shown = sprintf(
				/* translators: 1: redirects shown, 2: all redirects. */
				__( '%1$d of %2$d redirects', 'trafficflow-redirects' ),
				count( $this->rules ),
				(int) $this->counts['view']['all']
			);
			if ( $unused && 0 === $this->counted ) {
				$shown .= ' ' . __( '«Last used» has not counted any visit yet: some of these rules may still be in use.', 'trafficflow-redirects' );
			} elseif ( $unused > $this->counted ) {
				$shown .= ' ' . sprintf(
					/* translators: 1: days counted, 2: days of the filter. */
					_n(
						'«Last used» has counted visits for %1$d day only, not %2$d: some of these rules may still be in use.',
						'«Last used» has counted visits for %1$d days only, not %2$d: some of these rules may still be in use.',
						$this->counted,
						'trafficflow-redirects'
					),
					$this->counted,
					$unused
				);
			}
			printf( '<p class="trafficflow-redirects-shown">%s</p>', esc_html( $shown ) );
		}//end if
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return trafficflow_redirects_column_labels();
	}

	/**
	 * The bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return [
			'enable'  => __( 'Enable', 'trafficflow-redirects' ),
			'disable' => __( 'Disable', 'trafficflow-redirects' ),
			'delete'  => __( 'Delete', 'trafficflow-redirects' ),
		];
	}

	/**
	 * The bulk actions menu and its Apply button.
	 *
	 * Unlike core, Apply has a name: the handler acts only when Apply was pressed, not when Enter in the search
	 * field sends the form with a bulk action still chosen. Its value says which of the two menus to read.
	 *
	 * @param string $which top or bottom.
	 * @return void
	 */
	protected function bulk_actions( $which = '' ) {
		$which = 'bottom' === $which ? 'bottom' : 'top';
		printf(
			'<label for="bulk-action-selector-%1$s" class="screen-reader-text">%3$s</label><select name="%2$s" id="bulk-action-selector-%1$s"><option value="-1">%4$s</option>',
			esc_attr( $which ),
			'top' === $which ? 'action' : 'action2',
			esc_html__( 'Select bulk action', 'trafficflow-redirects' ),
			esc_html__( 'Bulk actions', 'trafficflow-redirects' )
		);
		foreach ( $this->get_bulk_actions() as $key => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</select>';
		printf( '<button type="submit" name="bulk_apply" value="%s" class="button action">%s</button>', esc_attr( $which ), esc_html__( 'Apply', 'trafficflow-redirects' ) );
	}

	/**
	 * The sortable columns: A → Z on the first click.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string, 3: string}>
	 */
	protected function get_sortable_columns() {
		$columns = [];
		foreach ( array_intersect_key( $this->get_columns(), trafficflow_redirects_sort_keys() ) as $key => $label ) {
			$columns[ $key ] = [ $key, false, $label, /* translators: %s: column name. */ sprintf( __( 'Table ordered by %s.', 'trafficflow-redirects' ), $label ) ];
		}
		return $columns;
	}

	/**
	 * The column that holds the row actions.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'source';
	}

	/**
	 * The rules of the current page.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = [ $this->get_columns(), trafficflow_redirects_hidden_columns( get_hidden_columns( $this->screen ) ), $this->get_sortable_columns(), 'source' ];

		$per_page = $this->get_items_per_page( TRAFFICFLOW_REDIRECTS_PER_PAGE_OPTION, TRAFFICFLOW_REDIRECTS_PER_PAGE );
		$total    = count( $this->rules );
		$this->set_pagination_args(
			[
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			]
		);

		$this->items = array_slice( $this->rules, ( $this->get_pagenum() - 1 ) * $per_page, $per_page );
	}

	/**
	 * The text of an empty list.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( ! $this->filtered() ) {
			echo esc_html__( 'No redirects yet.', 'trafficflow-redirects' );
			return;
		}
		printf( '%s <a href="%s">%s</a>', esc_html__( 'No redirects match.', 'trafficflow-redirects' ), esc_url( $this->clear_url() ), esc_html__( 'Clear filters', 'trafficflow-redirects' ) );
	}

	/**
	 * One row, highlighted when it is the rule being edited or just saved.
	 *
	 * @param array<string, mixed> $item The rule.
	 * @return void
	 */
	public function single_row( $item ) {
		$class = (int) $item['id'] === $this->current ? ' class="trafficflow-redirects-current"' : '';
		echo '<tr' . $class . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute.
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * A path on one line; the whole path shows on hover.
	 *
	 * @param string $path Path or URL.
	 * @return string
	 */
	private function path( string $path ): string {
		return sprintf( '<span class="trafficflow-redirects-path" title="%1$s">%1$s</span>', esc_attr( $path ) );
	}

	/**
	 * The checkbox of a row.
	 *
	 * @param array<string, mixed> $item The rule.
	 * @return string
	 */
	protected function column_cb( $item ) {
		$id = (int) $item['id'];
		return sprintf(
			'<input id="cb-select-%1$d" type="checkbox" name="id[]" value="%1$d"><label for="cb-select-%1$d"><span class="screen-reader-text">%2$s</span></label>',
			$id,
			/* translators: %s: source path. */
			esc_html( sprintf( __( 'Select %s', 'trafficflow-redirects' ), (string) $item['source'] ) )
		);
	}

	/**
	 * The source, the problem the check finds, and for the highlighted row a hint for screen readers.
	 *
	 * @param array<string, mixed> $item The rule.
	 * @return string
	 */
	protected function column_source( $item ) {
		$hint    = (int) $item['id'] === $this->current ? '<span class="screen-reader-text"> ' . esc_html__( '(highlighted)', 'trafficflow-redirects' ) . '</span>' : '';
		$problem = (string) ( $item['problem'] ?? '' );
		$problem = '' === $problem ? '' : ' <span class="trafficflow-redirects-problem">' . esc_html( $problem ) . '</span>';
		return $this->path( (string) $item['source'] ) . $hint . $problem;
	}

	/**
	 * Edit and Delete under the source.
	 *
	 * @param array<string, mixed> $item        The rule.
	 * @param string               $column_name Column key.
	 * @param string               $primary     Key of the primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $primary !== $column_name ) {
			return '';
		}

		$id     = (int) $item['id'];
		$source = (string) $item['source'];
		$delete = wp_nonce_url(
			trafficflow_redirects_list_url(
				[
					'trafficflow_redirects_action' => 'delete',
					'id'                           => $id,
				]
			),
			'trafficflow_redirects_delete_' . $id
		);

		return $this->row_actions(
			[
				'edit'   => sprintf(
					'<a href="%s" aria-label="%s">%s</a>',
					esc_url( trafficflow_redirects_list_url( [ 'edit' => $id ] ) ),
					/* translators: %s: source path. */
					esc_attr( sprintf( __( 'Edit redirect %s', 'trafficflow-redirects' ), $source ) ),
					esc_html__( 'Edit', 'trafficflow-redirects' )
				),
				'toggle' => sprintf(
					'<button type="submit" form="trafficflow-redirects-toggle" name="id" value="%d" class="button-link" aria-label="%s">%s</button>',
					$id,
					esc_attr(
						sprintf(
							/* translators: %s: source path. */
							$this->active( $item ) ? __( 'Disable redirect %s', 'trafficflow-redirects' ) : __( 'Enable redirect %s', 'trafficflow-redirects' ),
							$source
						)
					),
					esc_html( $this->active( $item ) ? __( 'Disable', 'trafficflow-redirects' ) : __( 'Enable', 'trafficflow-redirects' ) )
				),
				'delete' => sprintf(
					'<a href="%s" class="submitdelete" aria-label="%s" onclick="return confirm( this.dataset.confirm );" data-confirm="%s">%s</a>',
					esc_url( $delete ),
					/* translators: %s: source path. */
					esc_attr( sprintf( __( 'Delete redirect %s', 'trafficflow-redirects' ), $source ) ),
					/* translators: %s: source path. */
					esc_attr( sprintf( __( 'Delete the redirect %s?', 'trafficflow-redirects' ), $source ) ),
					esc_html__( 'Delete', 'trafficflow-redirects' )
				),
			]
		);
	}

	/**
	 * Whether a rule is switched on; rules stored without the flag are.
	 *
	 * @param array<string, mixed> $item The rule.
	 * @return bool
	 */
	private function active( array $item ): bool {
		return ! isset( $item['enabled'] ) || (bool) $item['enabled'];
	}

	/**
	 * The on/off switch: a button that sends the toggle form below the list, so it works without JavaScript.
	 *
	 * The word On or Off comes from CSS: aria-pressed tells the state, and the accessible name «Active: /path/» then
	 * holds all the button's text (WCAG 2.5.3 Label in Name).
	 *
	 * @param array<string, mixed> $item The rule.
	 * @return string
	 */
	private function switch_button( array $item ): string {
		$active = $this->active( $item );
		return sprintf(
			'<button type="submit" form="trafficflow-redirects-toggle" name="id" value="%1$d" class="trafficflow-redirects-switch" aria-pressed="%2$s" aria-label="%3$s"><span class="trafficflow-redirects-switch-track" aria-hidden="true"></span><span class="trafficflow-redirects-switch-text" data-text="%4$s" aria-hidden="true"></span></button>',
			(int) $item['id'],
			$active ? 'true' : 'false',
			/* translators: %s: source path. */
			esc_attr( sprintf( __( 'Active: %s', 'trafficflow-redirects' ), (string) $item['source'] ) ),
			esc_attr( $active ? __( 'On', 'trafficflow-redirects' ) : __( 'Off', 'trafficflow-redirects' ) )
		);
	}

	/**
	 * The other cells.
	 *
	 * @param array<string, mixed> $item        The rule.
	 * @param string               $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		$status = (int) $item['status'];

		switch ( $column_name ) {
			case 'target':
				return 410 === $status ? '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'No target', 'trafficflow-redirects' ) . '</span>' : $this->path( (string) $item['target'] );
			case 'status':
				return sprintf( '<abbr title="%s">%d</abbr>', esc_attr( trafficflow_redirects_status_labels()[ $status ] ?? '' ), $status );
			case 'type':
				return empty( $item['regex'] )
					? '<span class="trafficflow-redirects-type">' . esc_html__( 'Path', 'trafficflow-redirects' ) . '</span>'
					: '<span class="trafficflow-redirects-type is-regex">' . esc_html__( 'Regex', 'trafficflow-redirects' ) . '</span>';
			case 'last_used':
				$day = (string) ( $item['last_used'] ?? '' );
				$age = trafficflow_redirects_age_label( $day, wp_date( 'Y-m-d' ) );
				return '' === $day ? esc_html( $age ) : sprintf( '<time datetime="%s">%s</time>', esc_attr( $day ), esc_html( $age ) );
			case 'active':
				return $this->switch_button( $item );
		}

		return '';
	}
}
