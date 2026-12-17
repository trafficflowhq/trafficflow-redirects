<?php
/**
 * WP-CLI: wp trafficflow-redirects list|export|import|check|fix|delete.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * List, export, import, check, fix and delete the redirect rules.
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
	 * The stored rules, each with the last day it redirected a visitor (empty for never).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function rules_with_use(): array {
		$rules = trafficflow_redirects_data()['rules'];
		$used  = trafficflow_redirects_used_shape( get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION ) );
		foreach ( $rules as $id => $rule ) {
			$rules[ $id ]['last_used'] = $used['rules'][ $id ] ?? '';
		}
		return $rules;
	}

	/**
	 * The number of days of --unused, or an error when it is not a whole number above 0.
	 *
	 * @param mixed $value Option value.
	 * @return int
	 */
	private static function unused_days( $value ): int {
		if ( ! is_scalar( $value ) || ! preg_match( '/^[1-9]\d*\z/', (string) $value ) ) {
			WP_CLI::error( __( '--unused needs a number of days, for example --unused=90.', 'trafficflow-redirects' ) );
		}
		return (int) $value;
	}

	/**
	 * Stop, or warn, when «Last used» has counted visits for fewer days than asked.
	 *
	 * @param int  $days Number of days.
	 * @param bool $stop Stop with an error instead of a warning.
	 * @return void
	 */
	private static function guard_counting( int $days, bool $stop ): void {
		$used    = get_option( TRAFFICFLOW_REDIRECTS_USED_OPTION );
		$counted = trafficflow_redirects_counted_days( $used, wp_date( 'Y-m-d' ) );
		if ( $counted >= $days ) {
			return;
		}
		$since   = trafficflow_redirects_used_shape( $used )['since'];
		$message = '' === $since
			/* translators: %d: number of days. */
			? sprintf( __( '«Last used» has not counted any visit yet, so every rule looks unused. Wait %d days.', 'trafficflow-redirects' ), $days )
			: sprintf(
				/* translators: 1: day counting started, 2: days counted, 3: days asked for. */
				_n(
					'«Last used» counts visits since %1$s, %2$d day ago. A rule used before then looks unused. Wait until it has counted %3$d days.',
					'«Last used» counts visits since %1$s, %2$d days ago. A rule used before then looks unused. Wait until it has counted %3$d days.',
					$counted,
					'trafficflow-redirects'
				),
				$since,
				$counted,
				$days
			);
		if ( $stop ) {
			WP_CLI::error( $message );
		}
		WP_CLI::warning( $message );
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
	 * [--unused=<days>]
	 * : Only rules that redirected no visitor for this many days. Rules added in that time are left out.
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
	 *     wp trafficflow-redirects list --unused=90
	 *
	 * @subcommand list
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$rules = self::rules_with_use();
		$query = trafficflow_redirects_list_args( array_intersect_key( $assoc_args, array_flip( [ 'view', 'status', 'type', 'orderby', 'order' ] ) ) );
		$text  = trafficflow_redirects_clean_input( (string) ( $assoc_args['search'] ?? '' ) );
		if ( '' !== $text ) {
			$query['s'] = $text;
		}
		if ( isset( $assoc_args['unused'] ) ) {
			$query['unused'] = self::unused_days( $assoc_args['unused'] );
			$query['today']  = wp_date( 'Y-m-d' );
			self::guard_counting( (int) $query['unused'], false );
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
		$plan = trafficflow_redirects_plan_import( (array) $rows, $data['rules'], (int) $data['next_id'], trafficflow_redirects_own_hosts(), wp_date( 'Y-m-d' ) );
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
	 * [--targets]
	 * : Also ask the site for the address each rule ends at: no page there (target missing), or WordPress sends it
	 * on (target redirects). One request per address, so it takes a while on a large site.
	 *
	 * [--problem=<problem>]
	 * : Only this kind: loop, chain, never matches, broken pattern, target missing or target redirects.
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
	 *     wp trafficflow-redirects check --targets --format=csv > problems.csv
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function check( $args, $assoc_args ) {
		$rules    = trafficflow_redirects_data()['rules'];
		$problems = trafficflow_redirects_audit( $rules );
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'targets', false ) ) {
			$targets = trafficflow_redirects_audit_targets( $rules, 'trafficflow_redirects_target_status' );
			if ( $targets['unchecked'] ) {
				WP_CLI::warning(
					sprintf(
						/* translators: 1: number of addresses, 2: path, 3: status code, 0 for no answer. */
						_n(
							'%1$d address could not be checked: %2$s (answer %3$d). Behind a login or basic auth, run the check on the live site.',
							'%1$d addresses could not be checked, for example %2$s (answer %3$d). Behind a login or basic auth, run the check on the live site.',
							count( $targets['unchecked'] ),
							'trafficflow-redirects'
						),
						count( $targets['unchecked'] ),
						(string) array_key_first( $targets['unchecked'] ),
						(int) reset( $targets['unchecked'] )
					)
				);
			}
			$problems = array_merge( $problems, $targets['problems'] );
			usort(
				$problems,
				static function ( array $a, array $b ): int {
					return $a['id'] <=> $b['id'];
				}
			);
		}//end if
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

	/**
	 * Repairs what needs no choice: a source with ? or # becomes its path, a chain points straight at its end.
	 * Shows what would change; saves only with --go.
	 *
	 * Nothing is deleted. Loops, chains that end in a 410, and a source whose path another rule redirects are
	 * listed as «skip»: choose a target or delete the rule by hand. A target keeps the parameters a visitor would
	 * arrive with. Redirects WordPress makes on its own are not followed: check them with check --targets.
	 *
	 * ## OPTIONS
	 *
	 * [--go]
	 * : Save the changes.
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
	 *     wp trafficflow-redirects fix
	 *     wp trafficflow-redirects fix --go
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function fix( $args, $assoc_args ) {
		$data = trafficflow_redirects_data();
		$plan = trafficflow_redirects_plan_fix( $data['rules'] );
		if ( ! $plan['report'] ) {
			/* translators: %d: number of rules. */
			WP_CLI::success( sprintf( __( 'Nothing to fix in %d rules.', 'trafficflow-redirects' ), count( $data['rules'] ) ) );
			return;
		}

		self::show( $assoc_args['format'] ?? 'table', $plan['report'], [ 'id', 'source', 'change', 'from', 'to', 'detail' ] );
		$skipped = count( $plan['report'] ) - $plan['changed'];
		if ( ! WP_CLI\Utils\get_flag_value( $assoc_args, 'go', false ) ) {
			/* translators: 1: changes, 2: rules to fix by hand. */
			WP_CLI::log( sprintf( __( 'Dry run, nothing saved: %1$d changes, %2$d to fix by hand. Run again with --go to save the changes.', 'trafficflow-redirects' ), $plan['changed'], $skipped ) );
			return;
		}
		if ( ! $plan['changed'] ) {
			/* translators: %d: rules to fix by hand. */
			WP_CLI::warning( sprintf( __( 'Nothing changed, %d to fix by hand.', 'trafficflow-redirects' ), $skipped ) );
			return;
		}

		$data['rules'] = $plan['rules'];
		trafficflow_redirects_save( $data );
		/* translators: 1: changes, 2: rules to fix by hand. */
		WP_CLI::success( sprintf( __( 'Saved %1$d changes, %2$d to fix by hand.', 'trafficflow-redirects' ), $plan['changed'], $skipped ) );
	}

	/**
	 * Deletes rules by ID, or the rules no visitor used for some days. Shows them first; deletes only with --go.
	 *
	 * Their source paths then answer like any other address of the site, often with «Page not found». Keep an
	 * export as a backup: wp trafficflow-redirects export > redirects.json
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : IDs of the rules to delete.
	 *
	 * [--unused=<days>]
	 * : Instead of IDs: the rules that redirected no visitor for this many days. Refused while «Last used» has
	 * counted for fewer days. Rules added in that time are kept.
	 *
	 * [--go]
	 * : Delete the rules.
	 *
	 * [--format=<format>]
	 * : Format of the list.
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
	 *     wp trafficflow-redirects delete 12 15
	 *     wp trafficflow-redirects delete --unused=90
	 *     wp trafficflow-redirects delete --unused=90 --go
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public function delete( $args, $assoc_args ) {
		$rules  = self::rules_with_use();
		$unused = isset( $assoc_args['unused'] );
		if ( $unused === (bool) $args ) {
			WP_CLI::error( __( 'Name the IDs of the rules to delete, or use --unused=<days>.', 'trafficflow-redirects' ) );
		}

		if ( $unused ) {
			$days = self::unused_days( $assoc_args['unused'] );
			self::guard_counting( $days, true );
			$query = [
				'unused' => $days,
				'today'  => wp_date( 'Y-m-d' ),
			];
			$ids   = array_map( 'intval', array_column( trafficflow_redirects_list_rules( $rules, $query ), 'id' ) );
			sort( $ids );
		} else {
			$ids     = trafficflow_redirects_bulk_ids( $args, $rules );
			$unknown = array_diff( $args, array_map( 'strval', $ids ) );
			if ( $unknown ) {
				/* translators: %s: IDs, such as 4, 9. */
				WP_CLI::warning( sprintf( __( 'No rule with ID %s.', 'trafficflow-redirects' ), implode( ', ', $unknown ) ) );
			}
		}

		if ( ! $ids ) {
			WP_CLI::success( __( 'No rule to delete.', 'trafficflow-redirects' ) );
			return;
		}

		$items = [];
		foreach ( $ids as $id ) {
			$items[] = [
				'id'        => $id,
				'source'    => $rules[ $id ]['source'],
				'target'    => '' === (string) $rules[ $id ]['target'] ? '—' : $rules[ $id ]['target'],
				'status'    => $rules[ $id ]['status'],
				'last_used' => '' === $rules[ $id ]['last_used'] ? 'never' : $rules[ $id ]['last_used'],
			];
		}
		self::show( $assoc_args['format'] ?? 'table', $items, [ 'id', 'source', 'target', 'status', 'last_used' ] );

		if ( ! WP_CLI\Utils\get_flag_value( $assoc_args, 'go', false ) ) {
			/* translators: %d: number of rules. */
			WP_CLI::log( sprintf( _n( 'Dry run, nothing deleted: %d rule. Run again with --go to delete it.', 'Dry run, nothing deleted: %d rules. Run again with --go to delete them.', count( $ids ), 'trafficflow-redirects' ), count( $ids ) ) );
			return;
		}

		$data          = trafficflow_redirects_data();
		$data['rules'] = trafficflow_redirects_bulk_apply( $data['rules'], $ids, 'delete' );
		trafficflow_redirects_save( $data );
		trafficflow_redirects_forget( $ids );
		/* translators: %d: number of rules. */
		WP_CLI::success( sprintf( _n( 'Deleted %d rule.', 'Deleted %d rules.', count( $ids ), 'trafficflow-redirects' ), count( $ids ) ) );
	}
}

WP_CLI::add_command( 'trafficflow-redirects', 'TrafficFlow_Redirects_CLI' );
