<?php
/**
 * WP-CLI: wp trafficflow-redirects list|export|import|check.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * List, export, import and check the redirect rules.
 */
class TrafficFlow_Redirects_CLI {

	/**
	 * Write data straight to standard output, ending with a line break.
	 *
	 * Plain echo can sit in an output buffer that a plugin opened and appear after the messages, so the data is
	 * caught and written in order. Unlike WP_CLI::log(), --quiet does not hide it.
	 *
	 * @param string $text The data.
	 * @return void
	 */
	private static function write( string $text ): void {
		fwrite( STDOUT, rtrim( $text, "\n" ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI output.
	}

	/**
	 * Items as a table, CSV, JSON or YAML, or their number.
	 *
	 * @param string                           $format Output format.
	 * @param array<int, array<string, mixed>> $items  Rows.
	 * @param string[]                         $fields Columns.
	 * @return void
	 */
	private static function show( string $format, array $items, array $fields ): void {
		if ( 'count' === $format ) {
			self::write( (string) count( $items ) );
			return;
		}
		ob_start();
		WP_CLI\Utils\format_items( $format, $items, $fields );
		$output = (string) ob_get_clean();
		if ( '' !== $output ) {
			self::write( $output );
		}
	}

	/**
	 * Lists the rules.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Only rules whose source or target contains the text.
	 *
	 * [--view=<view>]
	 * : Only switched-on or switched-off rules.
	 * ---
	 * options:
	 *   - active
	 *   - disabled
	 * ---
	 *
	 * [--status=<status>]
	 * : Only rules with this status: 301, 302, 307 or 410.
	 *
	 * [--type=<type>]
	 * : Only paths or only patterns.
	 * ---
	 * options:
	 *   - path
	 *   - regex
	 * ---
	 *
	 * [--orderby=<column>]
	 * : Sort by source, target, status, type, active or last_used. Newest first without it.
	 *
	 * [--order=<order>]
	 * : asc or desc.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp trafficflow-redirects list --status=410
	 *     wp trafficflow-redirects list --orderby=last_used --format=csv
	 *
	 * @subcommand list
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$rules = trafficflow_redirects_data()['rules'];
		$used  = trafficflow_redirects_used_shape( get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION ) );
		foreach ( $rules as $id => $rule ) {
			$rules[ $id ]['last_used'] = $used['rules'][ $id ] ?? '';
		}

		$query = trafficflow_redirects_list_args( array_intersect_key( $assoc_args, array_flip( [ 'view', 'status', 'type', 'orderby', 'order' ] ) ) );
		$text  = trafficflow_redirects_clean_input( (string) ( $assoc_args['search'] ?? '' ) );
		if ( '' !== $text ) {
			$query['s'] = $text;
		}
		$list  = trafficflow_redirects_list_rules( $rules, $query );
		$items = [];
		foreach ( $list as $rule ) {
			$items[] = [
				'id'        => $rule['id'],
				'source'    => $rule['source'],
				'target'    => '' === (string) $rule['target'] ? '—' : $rule['target'],
				'status'    => $rule['status'],
				'type'      => empty( $rule['regex'] ) ? 'path' : 'regex',
				'active'    => ! isset( $rule['enabled'] ) || $rule['enabled'] ? 'yes' : 'no',
				'last_used' => '' === $rule['last_used'] ? 'never' : $rule['last_used'],
			];
		}

		$format = $assoc_args['format'] ?? 'table';
		if ( 'ids' === $format ) {
			self::write( implode( ' ', array_column( $items, 'id' ) ) );
			return;
		}
		self::show( $format, $items, [ 'id', 'source', 'target', 'status', 'type', 'active', 'last_used' ] );
	}

	/**
	 * Writes all rules to standard output, for a backup or for import on another site.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : JSON keeps every detail; CSV opens in a spreadsheet. Both can be imported.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp trafficflow-redirects export > redirects.json
	 *     wp trafficflow-redirects export --format=csv > redirects.csv
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function export( $args, $assoc_args ) {
		$rows = trafficflow_redirects_export_rows( trafficflow_redirects_data()['rules'] );
		if ( 'csv' === ( $assoc_args['format'] ?? 'json' ) ) {
			foreach ( $rows as $index => $row ) {
				$rows[ $index ]['regex']   = $row['regex'] ? 1 : 0;
				$rows[ $index ]['enabled'] = $row['enabled'] ? 1 : 0;
			}
			self::show( 'csv', $rows, [ 'id', 'source', 'target', 'status', 'regex', 'enabled' ] );
			return;
		}
		self::write( (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Adds rules from a file. Shows what would happen; saves only with --go.
	 *
	 * Every row is cleaned and checked like the form on Tools → Redirects. A row whose path a rule already redirects
	 * is skipped: an import never changes or replaces a stored rule. The column id of an export is ignored; new
	 * rules get new IDs.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : JSON from export, or CSV with a header row: source, target, status (default 301), regex (default 0),
	 * enabled (default 1). Use - for standard input.
	 *
	 * [--go]
	 * : Save the rules marked «add».
	 *
	 * [--format=<format>]
	 * : Format of the report.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp trafficflow-redirects import redirects.csv
	 *     wp trafficflow-redirects import redirects.csv --go
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function import( $args, $assoc_args ) {
		$file    = (string) $args[0];
		$content = '-' === $file ? stream_get_contents( STDIN ) : ( is_readable( $file ) ? file_get_contents( $file ) : false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file named on the command line.
		if ( false === $content ) {
			/* translators: %s: file name. */
			WP_CLI::error( sprintf( __( 'Cannot read %s.', 'trafficflow-redirects' ), $file ) );
		}

		$rows = trafficflow_redirects_parse_rows( (string) $content );
		if ( null === $rows ) {
			WP_CLI::error( __( 'Expected the JSON of an export, or CSV with a header row that names source.', 'trafficflow-redirects' ) );
		}

		$data = trafficflow_redirects_data();
		$plan = trafficflow_redirects_plan_import( (array) $rows, $data['rules'], (int) $data['next_id'], trafficflow_redirects_own_hosts() );
		if ( $plan['report'] ) {
			self::show( $assoc_args['format'] ?? 'table', $plan['report'], [ 'row', 'source', 'result', 'detail' ] );
		}

		$skipped = count( $plan['report'] ) - $plan['added'];
		if ( ! WP_CLI\Utils\get_flag_value( $assoc_args, 'go', false ) ) {
			/* translators: 1: rules to add, 2: rows to skip. */
			WP_CLI::log( sprintf( __( 'Dry run, nothing saved: %1$d to add, %2$d to skip. Run again with --go to add them.', 'trafficflow-redirects' ), $plan['added'], $skipped ) );
			return;
		}
		if ( ! $plan['added'] ) {
			/* translators: %d: rows skipped. */
			WP_CLI::warning( sprintf( __( 'Nothing to add, %d skipped.', 'trafficflow-redirects' ), $skipped ) );
			return;
		}

		$data['rules']   = $plan['rules'];
		$data['next_id'] = $plan['next_id'];
		trafficflow_redirects_save( $data );
		/* translators: 1: rules added, 2: rows skipped. */
		WP_CLI::success( sprintf( __( 'Added %1$d rules, skipped %2$d.', 'trafficflow-redirects' ), $plan['added'], $skipped ) );
	}

	/**
	 * Finds rules that cannot work as meant: loops, chains, rules that never match and broken patterns.
	 *
	 * Exits with 1 when it finds a problem, so a script can react.
	 *
	 * ## OPTIONS
	 *
	 * [--problem=<problem>]
	 * : Only this kind: loop, chain, never matches or broken pattern.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp trafficflow-redirects check
	 *     wp trafficflow-redirects check --problem=loop
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function check( $args, $assoc_args ) {
		$rules    = trafficflow_redirects_data()['rules'];
		$problems = trafficflow_redirects_audit( $rules );
		if ( isset( $assoc_args['problem'] ) ) {
			$problems = array_values( wp_list_filter( $problems, [ 'problem' => $assoc_args['problem'] ] ) );
		}

		if ( 'count' === ( $assoc_args['format'] ?? '' ) ) {
			self::show( 'count', $problems, [] );
			if ( $problems ) {
				WP_CLI::halt( 1 );
			}
			return;
		}

		if ( ! $problems ) {
			/* translators: %d: number of rules. */
			WP_CLI::success( sprintf( __( 'No problems in %d rules.', 'trafficflow-redirects' ), count( $rules ) ) );
			return;
		}

		self::show( $assoc_args['format'] ?? 'table', $problems, [ 'id', 'source', 'problem', 'detail' ] );
		/* translators: 1: problems found, 2: number of rules. */
		WP_CLI::warning( sprintf( __( '%1$d problems in %2$d rules.', 'trafficflow-redirects' ), count( $problems ), count( $rules ) ) );
		WP_CLI::halt( 1 );
	}
}

WP_CLI::add_command( 'trafficflow-redirects', 'TrafficFlow_Redirects_CLI' );
