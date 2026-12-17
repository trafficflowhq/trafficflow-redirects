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
 * @param string                           $today     Today as Y-m-d, saved as the day each new rule was created.
 * @return array{rules: array<int, array<string, mixed>>, next_id: int, added: int, report: list<array{row: int, source: string, result: string, detail: string}>}
 */
function trafficflow_redirects_plan_import( array $rows, array $rules, int $next_id, array $own_hosts, string $today = '' ): array {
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

		$rule['id'] = $next_id;
		if ( '' !== $today ) {
			$rule['created'] = $today;
		}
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
 * Why a source with ? or # never matches, and what to do with it.
 *
 * @param int                              $id    ID of the rule.
 * @param string                           $path  Its source without ? or #.
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @return array{owner: int, advice: string} The rule that already redirects the path (0 for none), and the advice.
 */
function trafficflow_redirects_query_source_advice( int $id, string $path, array $rules ): array {
	$key = trafficflow_redirects_path_key( $path );
	if ( '/' === $key ) {
		return [
			'owner'  => 0,
			'advice' => __( 'The homepage is never redirected. Delete this rule.', 'trafficflow-redirects' ),
		];
	}

	foreach ( $rules as $other_id => $other ) {
		$source = (string) $other['source'];
		if ( (int) $other_id === $id || ! empty( $other['regex'] ) || strcspn( $source, '?#' ) < strlen( $source ) ) {
			continue;
		}
		if ( trafficflow_redirects_path_key( $source ) === $key ) {
			return [
				'owner'  => (int) $other_id,
				/* translators: 1: rule ID, 2: path. */
				'advice' => sprintf( __( 'Rule #%1$d already redirects %2$s. Delete this rule.', 'trafficflow-redirects' ), (int) $other_id, $path ),
			];
		}
	}

	return [
		'owner'  => 0,
		/* translators: %s: path. */
		'advice' => sprintf( __( 'Save the source as %s. Parameters in the visitor\'s link are passed on automatically.', 'trafficflow-redirects' ), $path ),
	];
}

/**
 * The redirects a visitor of a rule goes through: the rule itself, then the rules that catch its target.
 *
 * @param int                                                    $id       ID of the rule.
 * @param array<string, mixed>                                   $rule     The rule.
 * @param array{exact: array<string, array>, regex: list<array>} $compiled Rules from trafficflow_redirects_compile().
 * @return array{hops: list<array{id: int, target: string, status: int}>, loop: bool}|null Null for a pattern whose
 *     target depends on the path ($1 …).
 */
function trafficflow_redirects_trace_rule( int $id, array $rule, array $compiled ): ?array {
	$target = (string) $rule['target'];
	if ( ! empty( $rule['regex'] ) && false !== strpos( $target, '$' ) ) {
		return null;
	}

	$first = [
		'id'     => $id,
		'target' => $target,
		'status' => (int) $rule['status'],
	];
	$path  = 410 === $first['status'] ? null : trafficflow_redirects_target_path( $target );
	if ( null === $path ) {
		return [
			'hops' => [ $first ],
			'loop' => false,
		];
	}

	$rest = trafficflow_redirects_follow( $path, $compiled );
	return [
		'hops' => array_merge( [ $first ], $rest['hops'] ),
		'loop' => $rest['loop'],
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
		$regex  = ! empty( $rule['regex'] );

		if ( $regex && ! trafficflow_redirects_is_pattern( $source ) ) {
			$add( $id, $rule, 'broken pattern', __( 'The pattern is not valid, so the rule never runs.', 'trafficflow-redirects' ) );
			continue;
		}
		if ( ! $regex && strcspn( $source, '?#' ) < strlen( $source ) ) {
			$advice = trafficflow_redirects_query_source_advice( $id, trafficflow_redirects_source_path( $source ), $rules );
			/* translators: %s: what to do. */
			$add( $id, $rule, 'never matches', sprintf( __( 'The source contains ? or #, a request path never does. %s', 'trafficflow-redirects' ), $advice['advice'] ) );
			continue;
		}
		if ( ! $regex && '/' === trafficflow_redirects_path_key( $source ) ) {
			$add( $id, $rule, 'never matches', __( 'The homepage is never redirected.', 'trafficflow-redirects' ) );
			continue;
		}
		if ( isset( $rule['enabled'] ) && ! $rule['enabled'] ) {
			continue;
		}

		$winner = $regex ? $id : (int) ( $compiled['exact'][ trafficflow_redirects_path_key( $source ) ][2] ?? $id );
		if ( $winner !== $id ) {
			$add( $id, $rule, 'never matches', sprintf( /* translators: %d: rule ID. */ __( 'Rule #%d redirects the same path and wins.', 'trafficflow-redirects' ), $winner ) );
			continue;
		}

		$trace = trafficflow_redirects_trace_rule( $id, $rule, $compiled );
		if ( null === $trace ) {
			continue;
		}
		$ids = implode( ' → ', array_map( static fn( array $hop ): string => '#' . $hop['id'], $trace['hops'] ) );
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

/**
 * Rules whose visitors end on an address of this site that is no page, or that WordPress itself redirects.
 *
 * Each rule is followed through the other rules first, so a chain is checked at its end. Each end is asked once.
 * An answer that says nothing about the page, such as 401 behind a login or no answer at all, is listed apart.
 *
 * @param array<int, array<string, mixed>> $rules         Stored rules, keyed by ID.
 * @param callable                         $target_status Gets a path, returns array{code: int, location: string}
 *                                                        for the answer of this site, or null when unknown.
 * @return array{problems: list<array{id: int, source: string, problem: string, detail: string}>, unchecked: array<string, int>}
 *     Unchecked: path => status code, 0 for no answer.
 */
function trafficflow_redirects_audit_targets( array $rules, callable $target_status ): array {
	$compiled  = trafficflow_redirects_compile( $rules );
	$answers   = [];
	$problems  = [];
	$unchecked = [];

	ksort( $rules );
	foreach ( $rules as $id => $rule ) {
		if ( ( isset( $rule['enabled'] ) && ! $rule['enabled'] ) || 410 === (int) $rule['status'] ) {
			continue;
		}
		$trace = trafficflow_redirects_trace_rule( (int) $id, $rule, $compiled );
		if ( null === $trace || $trace['loop'] ) {
			continue;
		}
		$last = end( $trace['hops'] );
		$path = 410 === $last['status'] ? null : trafficflow_redirects_target_path( $last['target'] );
		if ( null === $path ) {
			continue;
		}

		$key = trafficflow_redirects_path_key( $path );
		if ( ! array_key_exists( $key, $answers ) ) {
			$answers[ $key ] = $target_status( $path );
		}
		$answer   = $answers[ $key ];
		$code     = is_array( $answer ) ? (int) $answer['code'] : 0;
		$location = is_array( $answer ) ? (string) $answer['location'] : '';
		if ( $code >= 200 && $code < 300 ) {
			continue;
		}
		if ( 404 === $code || 410 === $code ) {
			$problem = 'target missing';
			/* translators: 1: path, 2: HTTP status code. */
			$detail = sprintf( __( 'No published page found at %1$s (the site answers %2$d).', 'trafficflow-redirects' ), $path, $code );
		} elseif ( $code >= 300 && $code < 400 && '' !== $location ) {
			$problem = 'target redirects';
			/* translators: 1: path, 2: path the site redirects to. */
			$detail = sprintf( __( 'The site redirects %1$s to %2$s. Check that page, then point this rule at it.', 'trafficflow-redirects' ), $path, $location );
		} else {
			$unchecked[ $path ] = $code;
			continue;
		}

		$problems[] = [
			'id'      => (int) $id,
			'source'  => (string) $rule['source'],
			'problem' => $problem,
			'detail'  => $detail,
		];
	}//end foreach

	return [
		'problems'  => $problems,
		'unchecked' => $unchecked,
	];
}

/**
 * What «fix» would change: sources with ? or # saved as their path, and chains pointed straight at their end.
 *
 * Nothing is deleted. A loop, a chain that ends in a 410, and a source whose path another rule redirects stay as
 * they are and are reported, because a person has to choose. A target keeps the query string a visitor would arrive
 * with. Redirects WordPress makes on its own are not followed: they can guess the wrong page.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @return array{rules: array<int, array<string, mixed>>, changed: int, report: list<array{id: int, source: string, change: string, from: string, to: string, detail: string}>}
 */
function trafficflow_redirects_plan_fix( array $rules ): array {
	ksort( $rules );
	$report  = [];
	$changed = 0;
	$row     = static function ( int $id, string $source, string $change, string $from, string $to, string $detail ) use ( &$report, &$changed ): void {
		$report[] = [
			'id'     => $id,
			'source' => $source,
			'change' => $change,
			'from'   => $from,
			'to'     => $to,
			'detail' => $detail,
		];
		if ( 'skip' !== $change ) {
			++$changed;
		}
	};

	foreach ( $rules as $id => $rule ) {
		$source = (string) $rule['source'];
		if ( ! empty( $rule['regex'] ) || strcspn( $source, '?#' ) === strlen( $source ) ) {
			continue;
		}
		$path   = trafficflow_redirects_source_path( $source );
		$advice = trafficflow_redirects_query_source_advice( (int) $id, $path, $rules );
		if ( $advice['owner'] || '/' === trafficflow_redirects_path_key( $path ) ) {
			$row( (int) $id, $source, 'skip', $source, '', $advice['advice'] );
			continue;
		}
		$rules[ $id ]['source'] = $path;
		$row( (int) $id, $source, 'source', $source, $path, __( 'A source matches the path only.', 'trafficflow-redirects' ) );
	}

	$compiled = trafficflow_redirects_compile( $rules );
	foreach ( $rules as $id => $rule ) {
		if ( ( isset( $rule['enabled'] ) && ! $rule['enabled'] ) || 410 === (int) $rule['status'] ) {
			continue;
		}
		$trace = trafficflow_redirects_trace_rule( (int) $id, $rule, $compiled );
		if ( null === $trace || count( $trace['hops'] ) < 2 ) {
			continue;
		}

		$source = (string) $rule['source'];
		$ids    = implode( ' → ', array_map( static fn( array $hop ): string => '#' . $hop['id'], $trace['hops'] ) );
		if ( $trace['loop'] ) {
			/* translators: %s: rule IDs, such as #4 → #9. */
			$row( (int) $id, $source, 'skip', (string) $rule['target'], '', sprintf( __( 'Visitors go round in circles: %s. Fix one of these rules by hand.', 'trafficflow-redirects' ), $ids ) );
			continue;
		}
		$last = end( $trace['hops'] );
		if ( 410 === $last['status'] ) {
			/* translators: 1: rule ID, 2: rule IDs, such as #4 → #9. */
			$row( (int) $id, $source, 'skip', (string) $rule['target'], '', sprintf( __( 'Rule #%1$d at the end answers 410 Gone (%2$s). Choose a new target, or make this rule 410 Gone.', 'trafficflow-redirects' ), $last['id'], $ids ) );
			continue;
		}

		$to = '';
		foreach ( $trace['hops'] as $hop ) {
			$to = trafficflow_redirects_with_query( $hop['target'], (string) wp_parse_url( $to, PHP_URL_QUERY ) );
		}
		$candidate           = $rule;
		$candidate['target'] = $to;
		$errors              = trafficflow_redirects_errors( $candidate, $rules, (int) $id );
		if ( $errors ) {
			$row( (int) $id, $source, 'skip', (string) $rule['target'], $to, implode( ' ', $errors ) );
			continue;
		}
		$rules[ $id ] = $candidate;
		/* translators: 1: number of redirects, 2: rule IDs, such as #4 → #9. */
		$row( (int) $id, $source, 'target', (string) $rule['target'], $to, sprintf( __( '%1$d redirects in a row (%2$s).', 'trafficflow-redirects' ), count( $trace['hops'] ), $ids ) );
	}//end foreach

	return [
		'rules'   => $rules,
		'changed' => $changed,
		'report'  => $report,
	];
}
