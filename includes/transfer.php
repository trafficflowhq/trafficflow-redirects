<?php
/**
 * Export, import and check of the rules, without WordPress output: the CLI commands call these.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * The rules as rows for an export, in ID order.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @return list<array{id: int, source: string, target: string, status: int, regex: bool, enabled: bool}>
 */
function trafficflow_redirects_export_rows( array $rules ): array {
	ksort( $rules );
	$rows = [];
	foreach ( $rules as $id => $rule ) {
		$rows[] = [
			'id'      => (int) $id,
			'source'  => (string) $rule['source'],
			'target'  => (string) $rule['target'],
			'status'  => (int) $rule['status'],
			'regex'   => ! empty( $rule['regex'] ),
			'enabled' => ! isset( $rule['enabled'] ) || (bool) $rule['enabled'],
		];
	}
	return $rows;
}

/**
 * The rows of an import file: the JSON of an export, or CSV with a header row that names at least «source».
 *
 * @param string $content File content.
 * @return list<mixed>|null Null when the content is neither.
 */
function trafficflow_redirects_parse_rows( string $content ): ?array {
	$content = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $content );
	$trimmed = ltrim( $content );
	if ( '' === $trimmed ) {
		return null;
	}

	if ( '[' === $trimmed[0] ) {
		$rows = json_decode( $trimmed, true );
		return is_array( $rows ) && array_values( $rows ) === $rows ? $rows : null;
	}

	$lines = preg_split( '/\r\n|\r|\n/', trim( $content ) );
	if ( false === $lines ) {
		return null;
	}
	$first     = (string) array_shift( $lines );
	$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
	$header    = array_map( 'strtolower', array_map( 'trim', str_getcsv( $first, $delimiter, '"', '\\' ) ) );
	if ( ! in_array( 'source', $header, true ) ) {
		return null;
	}

	$rows = [];
	foreach ( $lines as $line ) {
		if ( '' === trim( $line ) ) {
			continue;
		}
		$cells  = array_pad( str_getcsv( $line, $delimiter, '"', '\\' ), count( $header ), '' );
		$rows[] = array_combine( $header, array_slice( $cells, 0, count( $header ) ) );
	}
	return $rows;
}

/**
 * A yes or no from an import cell: 1, true, yes and on are yes.
 *
 * @param mixed $value Cell value.
 * @param bool  $fallback Result for an empty or missing cell.
 * @return bool
 */
function trafficflow_redirects_import_flag( $value, bool $fallback ): bool {
	if ( is_bool( $value ) ) {
		return $value;
	}
	$value = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
	return '' === $value ? $fallback : in_array( $value, [ '1', 'true', 'yes', 'on' ], true );
}

/**
 * What an import would do: each row cleaned and checked like the form does, then added or skipped.
 *
 * A row whose path a rule already redirects is skipped, so an import never changes a stored rule. Rows are checked
 * against the stored rules and the rows added before them.
 *
 * @param mixed[]                          $rows      Rows from trafficflow_redirects_parse_rows().
 * @param array<int, array<string, mixed>> $rules     Stored rules, keyed by ID.
 * @param int                              $next_id   ID of the next new rule.
 * @param string[]                         $own_hosts Hosts of this site, lower case, without www.
 * @return array{rules: array<int, array<string, mixed>>, next_id: int, added: int, report: list<array{row: int, source: string, result: string, detail: string}>}
 */
function trafficflow_redirects_plan_import( array $rows, array $rules, int $next_id, array $own_hosts ): array {
	$report = [];
	$added  = 0;
	foreach ( $rows as $index => $row ) {
		$line = $index + 1;
		if ( ! is_array( $row ) ) {
			$report[] = [
				'row'    => $line,
				'source' => '',
				'result' => 'skip',
				'detail' => __( 'Not a rule.', 'trafficflow-redirects' ),
			];
			continue;
		}

		$regex  = trafficflow_redirects_import_flag( $row['regex'] ?? '', false );
		$source = trafficflow_redirects_clean_input( is_scalar( $row['source'] ?? null ) ? (string) $row['source'] : '' );
		$target = trafficflow_redirects_clean_input( is_scalar( $row['target'] ?? null ) ? (string) $row['target'] : '' );
		$status = is_scalar( $row['status'] ?? null ) && '' !== trim( (string) $row['status'] ) ? (int) $row['status'] : 301;
		$rule   = [
			'source'  => $regex ? $source : trafficflow_redirects_clean_path( $source, $own_hosts ),
			'target'  => 410 === $status ? '' : trafficflow_redirects_clean_path( $target, $own_hosts, ! $regex ),
			'status'  => $status,
			'regex'   => $regex,
			'enabled' => trafficflow_redirects_import_flag( $row['enabled'] ?? '', true ),
		];

		$errors = trafficflow_redirects_errors( $rule, $rules );
		if ( $errors ) {
			$report[] = [
				'row'    => $line,
				'source' => $rule['source'],
				'result' => 'skip',
				'detail' => implode( ' ', $errors ),
			];
			continue;
		}

		$rule['id']        = $next_id;
		$rules[ $next_id ] = $rule;
		++$next_id;
		++$added;
		$report[] = [
			'row'    => $line,
			'source' => $rule['source'],
			'result' => 'add',
			'detail' => sprintf( '→ %s (%d)', '' === $rule['target'] ? '—' : $rule['target'], $status ),
		];
	}//end foreach

	return [
		'rules'   => $rules,
		'next_id' => $next_id,
		'added'   => $added,
		'report'  => $report,
	];
}

/**
 * Rules that cannot work as meant: loops, chains, rules that never match and broken patterns.
 *
 * Only switched-on rules count for loops, chains and shadowed paths, as on the site.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @return list<array{id: int, source: string, problem: string, detail: string}>
 */
function trafficflow_redirects_audit( array $rules ): array {
	$compiled = trafficflow_redirects_compile( $rules );
	$problems = [];
	$add      = static function ( int $id, array $rule, string $problem, string $detail ) use ( &$problems ): void {
		$problems[] = [
			'id'      => $id,
			'source'  => (string) $rule['source'],
			'problem' => $problem,
			'detail'  => $detail,
		];
	};

	ksort( $rules );
	foreach ( $rules as $id => $rule ) {
		$id     = (int) $id;
		$source = (string) $rule['source'];

		if ( ! empty( $rule['regex'] ) ) {
			if ( ! trafficflow_redirects_is_pattern( $source ) ) {
				$add( $id, $rule, 'broken pattern', __( 'The pattern is not valid, so the rule never runs.', 'trafficflow-redirects' ) );
			}
			continue;
		}
		if ( strcspn( $source, '?#' ) < strlen( $source ) ) {
			$add( $id, $rule, 'never matches', __( 'The source contains ? or #, a request path never does. Remove everything from the ? or # on.', 'trafficflow-redirects' ) );
			continue;
		}
		if ( '/' === trafficflow_redirects_path_key( $source ) ) {
			$add( $id, $rule, 'never matches', __( 'The homepage is never redirected.', 'trafficflow-redirects' ) );
			continue;
		}
		if ( isset( $rule['enabled'] ) && ! $rule['enabled'] ) {
			continue;
		}

		$winner = (int) ( $compiled['exact'][ trafficflow_redirects_path_key( $source ) ][2] ?? $id );
		if ( $winner !== $id ) {
			$add( $id, $rule, 'never matches', sprintf( /* translators: %d: rule ID. */ __( 'Rule #%d redirects the same path and wins.', 'trafficflow-redirects' ), $winner ) );
			continue;
		}

		$trace = trafficflow_redirects_follow( $source, $compiled );
		$ids   = implode( ' → ', array_map( static fn( array $hop ): string => '#' . $hop['id'], $trace['hops'] ) );
		if ( $trace['loop'] ) {
			$add( $id, $rule, 'loop', sprintf( /* translators: %s: rule IDs, such as #4 → #9. */ __( 'Visitors go round in circles: %s.', 'trafficflow-redirects' ), $ids ) );
		} elseif ( count( $trace['hops'] ) > 1 ) {
			$last = end( $trace['hops'] );
			$add(
				$id,
				$rule,
				'chain',
				sprintf(
					/* translators: 1: number of redirects, 2: rule IDs, such as #4 → #9, 3: path at the end, or advice for a 410 at the end. */
					__( '%1$d redirects in a row (%2$s). Point this rule at %3$s.', 'trafficflow-redirects' ),
					count( $trace['hops'] ),
					$ids,
					410 === $last['status'] ? __( 'a target, or make it 410 Gone', 'trafficflow-redirects' ) : $last['target']
				)
			);
		}
	}//end foreach

	return $problems;
}
