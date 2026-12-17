<?php
/**
 * Rules without WordPress state: matching a path, following a chain, and the checks before a rule is saved.
 *
 * The front end, the admin form and (later) the URL test and the CLI all use these functions, so they always agree.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * Status codes a rule may use.
 */
const TRAFFICFLOW_REDIRECTS_STATUSES = [ 301, 302, 307, 410 ];

/**
 * Most redirects followed in a row before the chain counts as a loop.
 */
const TRAFFICFLOW_REDIRECTS_MAX_HOPS = 10;

/**
 * The lookup key of a path: decoded, without trailing slashes, "/" for the homepage.
 *
 * Browsers send /produkt/emu-%C3%B6l for a rule saved as /produkt/emu-öl, and either form may be stored, so both
 * sides are decoded before they are compared.
 *
 * @param string $path Request path or rule source.
 * @return string
 */
function trafficflow_redirects_path_key( string $path ): string {
	$key = rtrim( rawurldecode( $path ), '/' );
	return '' === $key ? '/' : $key;
}

/**
 * Text from a form field without control characters, invalid UTF-8 or surrounding white space.
 *
 * Unlike sanitize_text_field(), it keeps %xx sequences and < in patterns such as (?<name>…). Output is escaped where
 * it is printed.
 *
 * @param string $value Raw field value, unslashed.
 * @return string
 */
function trafficflow_redirects_clean_input( string $value ): string {
	if ( ! preg_match( '//u', $value ) ) {
		return '';
	}
	return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $value ) );
}

/**
 * A source or target as a path on this site: without the own domain, with a leading slash, without double slashes,
 * and with a trailing slash unless the last part looks like a file.
 *
 * Patterns (starting with #) and addresses on other domains stay as they are. In a pattern target only the own
 * domain and double slashes go, so $1 at the end keeps its meaning.
 *
 * @param string   $value      Cleaned field value.
 * @param string[] $own_hosts  Hosts of this site, lower case, without www.
 * @param bool     $add_slash  Add the trailing slash.
 * @return string
 */
function trafficflow_redirects_clean_path( string $value, array $own_hosts, bool $add_slash = true ): string {
	if ( '' === $value || '#' === $value[0] ) {
		return $value;
	}

	if ( preg_match( '#^(?:https?:)?//([^/?\#:]+)(?::\d+)?(.*)$#i', $value, $url ) ) {
		if ( ! in_array( (string) preg_replace( '/^www\./', '', strtolower( $url[1] ) ), $own_hosts, true ) ) {
			return $value;
		}
		$value = '' === $url[2] ? '/' : $url[2];
	} elseif ( preg_match( '#^([^/?\#]+)(.*)$#', $value, $url ) ) {
		// Pasted without https://, such as www.example.ch/old-page. An own host counts also without a dot, such as localhost.
		$own = in_array( (string) preg_replace( '/^www\.|:\d+$/', '', strtolower( $url[1] ) ), $own_hosts, true );
		if ( $own ) {
			$value = '' === $url[2] ? '/' : $url[2];
		} elseif ( trafficflow_redirects_is_domain( $url[1] ) ) {
			return 'https://' . $value;
		}
	}

	$rest  = '';
	$split = strcspn( $value, '?#' );
	if ( $split < strlen( $value ) ) {
		$rest  = substr( $value, $split );
		$value = substr( $value, 0, $split );
	}

	$path = (string) preg_replace( '#/{2,}#', '/', '/' . ltrim( $value, '/' ) );
	$last = substr( $path, strrpos( $path, '/' ) + 1 );
	if ( $add_slash && '' !== $last && false === strpos( $last, '.' ) ) {
		$path .= '/';
	}

	return $path . $rest;
}

/**
 * Whether the first part of a typed address is a domain, such as example.de or www.example.ch:8080.
 *
 * File names such as index.php or old.html are not: their ending is a file type, not a top-level domain.
 *
 * @param string $part Text before the first slash.
 * @return bool
 */
function trafficflow_redirects_is_domain( string $part ): bool {
	if ( ! preg_match( '/^(?:[a-z0-9-]+\.)+([a-z]{2,})(?::\d+)?$/i', $part, $match ) ) {
		return false;
	}
	return ! in_array( strtolower( $match[1] ), [ 'php', 'html', 'htm', 'shtml', 'asp', 'aspx', 'jsp', 'cgi', 'pl', 'pdf', 'xml', 'txt' ], true );
}

/**
 * A path as a browser sends it: characters outside printable ASCII percent-encoded, %xx sequences kept.
 *
 * The site matches patterns against the request as sent, so checks and «Test a URL» compare the same form.
 *
 * @param string $path Path, typed or from a rule.
 * @return string
 */
function trafficflow_redirects_request_path( string $path ): string {
	return (string) preg_replace_callback(
		'/[^\x21-\x7E]/',
		static function ( array $char ): string {
			return rawurlencode( $char[0] );
		},
		$path
	);
}

/**
 * Whether a string is a PCRE pattern PHP accepts.
 *
 * @param string $pattern Pattern with delimiters, such as #^/old/(.*)$#.
 * @return bool
 */
function trafficflow_redirects_is_pattern( string $pattern ): bool {
	if ( '' === $pattern ) {
		return false;
	}

	// A broken pattern makes preg_match() warn; the warning is the answer here, so it is caught instead of logged.
	set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		static function () {
			return true;
		}
	);
	$valid = false !== preg_match( $pattern, '' );
	restore_error_handler();

	return $valid;
}

/**
 * The path of a target on this site, or null for an external target.
 *
 * @param string $target Rule target.
 * @return string|null
 */
function trafficflow_redirects_target_path( string $target ): ?string {
	if ( '' === $target || '/' !== $target[0] || 0 === strpos( $target, '//' ) ) {
		return null;
	}

	$path = wp_parse_url( $target, PHP_URL_PATH );
	return is_string( $path ) && '' !== $path ? $path : null;
}

/**
 * Compile rules into lookup structures: exact paths by key, patterns in their stored order.
 *
 * A later rule with the same path wins, as before. A broken pattern is left out, so it never runs on a request.
 *
 * @param array<int, array<string, mixed>> $rules        Stored rules, keyed by ID.
 * @param bool                             $enabled_only Leave out switched-off rules.
 * @return array{exact: array<string, array{0: string, 1: int, 2: int}>, regex: list<array{0: string, 1: string, 2: int, 3: int}>}
 */
function trafficflow_redirects_compile( array $rules, bool $enabled_only = true ): array {
	$exact = [];
	$regex = [];
	foreach ( $rules as $id => $rule ) {
		if ( $enabled_only && isset( $rule['enabled'] ) && ! $rule['enabled'] ) {
			continue;
		}
		$entry = [ (string) $rule['target'], (int) $rule['status'], (int) ( $rule['id'] ?? $id ) ];
		if ( ! empty( $rule['regex'] ) ) {
			if ( trafficflow_redirects_is_pattern( (string) $rule['source'] ) ) {
				$regex[] = array_merge( [ (string) $rule['source'] ], $entry );
			}
			continue;
		}
		$exact[ trafficflow_redirects_path_key( (string) $rule['source'] ) ] = $entry;
	}

	return [
		'exact' => $exact,
		'regex' => $regex,
	];
}

/**
 * The rule that catches a path: exact paths first, then patterns in order. The homepage is never redirected.
 *
 * @param string                                                 $path     Request path, without query string.
 * @param array{exact: array<string, array>, regex: list<array>} $compiled Rules from trafficflow_redirects_compile().
 * @return array{id: int, target: string, status: int}|null The rule's ID, its target with $1 … filled in, and its status.
 */
function trafficflow_redirects_match( string $path, array $compiled ): ?array {
	$key = trafficflow_redirects_path_key( $path );
	if ( '/' === $key ) {
		return null;
	}

	if ( isset( $compiled['exact'][ $key ] ) ) {
		list( $target, $status, $id ) = $compiled['exact'][ $key ];
		return [
			'id'     => $id,
			'target' => $target,
			'status' => $status,
		];
	}

	foreach ( $compiled['regex'] as $rule ) {
		list( $pattern, $target, $status, $id ) = $rule;
		if ( 1 === preg_match( $pattern, $path ) ) {
			return [
				'id'     => $id,
				'target' => (string) preg_replace( $pattern, $target, $path ),
				'status' => $status,
			];
		}
	}

	return null;
}

/**
 * The redirects a visitor goes through from a path, until no rule catches the path, the target is external, the rule
 * is a 410, or a path comes back.
 *
 * @param string                                                 $path     Path to start from.
 * @param array{exact: array<string, array>, regex: list<array>} $compiled Rules from trafficflow_redirects_compile().
 * @return array{hops: list<array{id: int, target: string, status: int}>, loop: bool}
 */
function trafficflow_redirects_follow( string $path, array $compiled ): array {
	$hops = [];
	$seen = [ trafficflow_redirects_path_key( $path ) => true ];

	for ( $step = 0; $step < TRAFFICFLOW_REDIRECTS_MAX_HOPS; $step++ ) {
		$hit = trafficflow_redirects_match( trafficflow_redirects_request_path( $path ), $compiled );
		if ( null === $hit ) {
			return [
				'hops' => $hops,
				'loop' => false,
			];
		}
		$hops[] = $hit;
		$next   = 410 === $hit['status'] ? null : trafficflow_redirects_target_path( $hit['target'] );
		if ( null === $next ) {
			return [
				'hops' => $hops,
				'loop' => false,
			];
		}
		$key = trafficflow_redirects_path_key( $next );
		if ( isset( $seen[ $key ] ) ) {
			return [
				'hops' => $hops,
				'loop' => true,
			];
		}
		$seen[ $key ] = true;
		$path         = $next;
	}//end for

	return [
		'hops' => $hops,
		'loop' => true,
	];
}

/**
 * Why a rule cannot work. Nothing is saved while this list is not empty.
 *
 * @param array<string, mixed>             $rule  The rule to save: source, target, status, regex, enabled.
 * @param array<int, array<string, mixed>> $rules The stored rules, keyed by ID.
 * @param int                              $id    ID of the rule being edited; 0 for a new rule.
 * @return string[] Messages for the form.
 */
function trafficflow_redirects_errors( array $rule, array $rules, int $id = 0 ): array {
	$source = (string) $rule['source'];
	$target = (string) $rule['target'];
	$status = (int) $rule['status'];
	$regex  = ! empty( $rule['regex'] );
	$errors = [];

	if ( '' === $source ) {
		$errors[] = __( 'Enter a source path.', 'trafficflow-redirects' );
	}
	if ( ! in_array( $status, TRAFFICFLOW_REDIRECTS_STATUSES, true ) ) {
		$errors[] = __( 'Choose a status: 301, 302, 307 or 410.', 'trafficflow-redirects' );
	} elseif ( 410 !== $status && '' === $target ) {
		$errors[] = __( 'Enter a target, or choose 410 Gone.', 'trafficflow-redirects' );
	}
	if ( '' === $source ) {
		return $errors;
	}

	if ( $regex && ! trafficflow_redirects_is_pattern( $source ) ) {
		$errors[] = __( 'This pattern is not valid. Wrap it in # and check the brackets, for example #^/old/(.*)$#.', 'trafficflow-redirects' );
		return $errors;
	}
	if ( ! $regex && '#' === $source[0] ) {
		$errors[] = __( 'This looks like a pattern. Tick Regex, or enter a plain path.', 'trafficflow-redirects' );
		return $errors;
	}
	if ( ! $regex && ( '/' !== $source[0] || 0 === strpos( $source, '//' ) ) ) {
		$errors[] = __( 'This address is on another domain. A rule matches paths on this site, on every domain it serves.', 'trafficflow-redirects' );
		return $errors;
	}
	if ( ! $regex && strcspn( $source, '?#' ) < strlen( $source ) ) {
		$errors[] = __( 'A source matches the path only. Remove everything from the ? or # on. Parameters in the visitor\'s link, such as utm_source, are passed on automatically.', 'trafficflow-redirects' );
		return $errors;
	}
	if ( ! $regex && '/' === trafficflow_redirects_path_key( $source ) ) {
		$errors[] = __( 'The homepage cannot be redirected.', 'trafficflow-redirects' );
		return $errors;
	}

	$others = $rules;
	unset( $others[ $id ] );
	foreach ( $others as $other_id => $other ) {
		if ( ! empty( $other['regex'] ) !== $regex ) {
			continue;
		}
		$same = $regex
			? (string) $other['source'] === $source
			: trafficflow_redirects_path_key( (string) $other['source'] ) === trafficflow_redirects_path_key( $source );
		if ( $same ) {
			$errors[] = sprintf( /* translators: %d: rule ID. */ __( 'Rule #%d already redirects this path.', 'trafficflow-redirects' ), (int) $other_id );
			return $errors;
		}
	}

	$target_path = 410 === $status ? null : trafficflow_redirects_target_path( $target );
	if ( null === $target_path ) {
		return $errors;
	}

	if ( $regex ) {
		// A target that the pattern catches again sends the visitor round in circles. $1 … stand for any text.
		if ( 1 === preg_match( $source, (string) preg_replace( '/\$\{?\d+\}?/', 'x', $target_path ) ) ) {
			$errors[] = __( 'The target matches this pattern again, so visitors would loop.', 'trafficflow-redirects' );
		}
		return $errors;
	}

	$source_key = trafficflow_redirects_path_key( $source );
	if ( trafficflow_redirects_path_key( $target_path ) === $source_key ) {
		$errors[] = __( 'Source and target are the same.', 'trafficflow-redirects' );
		return $errors;
	}

	$candidate = array_merge( $rule, [ 'enabled' => true ] );
	$all       = $others + [ $id => $candidate ];
	$path      = trafficflow_redirects_follow( $target_path, trafficflow_redirects_compile( $all, false ) );
	if ( ! $path['loop'] ) {
		return $errors;
	}

	foreach ( $path['hops'] as $hop ) {
		$hop_path = trafficflow_redirects_target_path( $hop['target'] );
		if ( null !== $hop_path && trafficflow_redirects_path_key( $hop_path ) === $source_key ) {
			$errors[] = sprintf( /* translators: %d: rule ID. */ __( 'Loop: rule #%d sends visitors back to this path.', 'trafficflow-redirects' ), $hop['id'] );
			return $errors;
		}
	}

	$ids      = array_unique( array_map( 'intval', array_column( $path['hops'], 'id' ) ) );
	$errors[] = sprintf( /* translators: %s: rule IDs, such as 4, #9. */ __( 'The target ends in a redirect loop between rules #%s. Fix those rules first.', 'trafficflow-redirects' ), implode( ', #', $ids ) );

	return $errors;
}

/**
 * What makes a rule risky without breaking it: a chain, a target that is no page, a page the source would hide.
 *
 * The user can still save such a rule. The page lookups are passed in, so this function needs no WordPress state.
 *
 * @param array<string, mixed>             $rule          The rule to save, already checked by trafficflow_redirects_errors().
 * @param array<int, array<string, mixed>> $rules         The stored rules, keyed by ID.
 * @param int                              $id            ID of the rule being edited; 0 for a new rule.
 * @param callable                         $target_status Gets a path, returns array{code: int, location: string}
 *                                                        for the answer of this site, or null when unknown.
 * @param callable                         $has_content   Gets a path, returns whether published content lives there.
 * @return string[] Messages for the form.
 */
function trafficflow_redirects_warnings( array $rule, array $rules, int $id, callable $target_status, callable $has_content ): array {
	$source   = (string) $rule['source'];
	$target   = (string) $rule['target'];
	$regex    = ! empty( $rule['regex'] );
	$warnings = [];

	if ( ! $regex && $has_content( $source ) ) {
		$warnings[] = sprintf( /* translators: %s: path. */ __( 'A published page lives at %s. The redirect will hide it.', 'trafficflow-redirects' ), $source );
	}

	$inbound = trafficflow_redirects_inbound( $rule, $rules, $id );
	if ( $inbound ) {
		$warnings[] = sprintf(
			/* translators: 1: number of rules, 2: rule IDs, such as 4, #9, 3: source path, 4: target. */
			_n(
				'%1$d rule (#%2$s) redirects to %3$s, so it becomes a chain. «Save and update» points it straight to %4$s.',
				'%1$d rules (#%2$s) redirect to %3$s, so they become chains. «Save and update» points them straight to %4$s.',
				count( $inbound ),
				'trafficflow-redirects'
			),
			count( $inbound ),
			implode( ', #', $inbound ),
			$source,
			$target
		);
	}

	$target_path = 410 === (int) $rule['status'] ? null : trafficflow_redirects_target_path( $target );
	if ( null === $target_path || ( $regex && false !== strpos( $target, '$' ) ) ) {
		return $warnings;
	}

	$others = $rules;
	unset( $others[ $id ] );
	$chain = trafficflow_redirects_follow( $target_path, trafficflow_redirects_compile( $others ) );
	if ( $chain['hops'] ) {
		$first = $chain['hops'][0];
		$last  = $chain['hops'][ count( $chain['hops'] ) - 1 ];
		if ( 410 === $last['status'] ) {
			$warnings[] = sprintf( /* translators: 1: rule ID, 2: path. */ __( 'Rule #%1$d answers %2$s with 410 Gone. Choose 410 here too, or another target.', 'trafficflow-redirects' ), $last['id'], $target );
		} else {
			$warnings[] = sprintf( /* translators: 1: rule ID, 2: path, 3: path at the end of the chain. */ __( 'Chain: rule #%1$d redirects %2$s again to %3$s. Point straight to %3$s.', 'trafficflow-redirects' ), $first['id'], $target, $last['target'] );
		}
		return $warnings;
	}

	$answer = $target_status( $target_path );
	if ( ! is_array( $answer ) ) {
		return $warnings;
	}
	$code = (int) $answer['code'];
	if ( 404 === $code || 410 === $code ) {
		$warnings[] = sprintf( /* translators: 1: path, 2: HTTP status code. */ __( 'No published page found at %1$s (the site answers %2$d).', 'trafficflow-redirects' ), $target, $code );
	} elseif ( $code >= 300 && $code < 400 && '' !== (string) $answer['location'] ) {
		$warnings[] = sprintf( /* translators: 1: path, 2: path the site redirects to. */ __( 'The site redirects %1$s to %2$s. Point straight to %2$s.', 'trafficflow-redirects' ), $target, (string) $answer['location'] );
	}

	return $warnings;
}

/**
 * The path part of a source: everything before a ? or #. A request path never contains them.
 *
 * @param string $source Rule source.
 * @return string
 */
function trafficflow_redirects_source_path( string $source ): string {
	return substr( $source, 0, strcspn( $source, '?#' ) );
}

/**
 * The switched-on rules that redirect to the source of a rule, so they would become chains when it is saved.
 *
 * Only for a path rule that redirects: a pattern can catch many paths, and a 410 needs a new target chosen by hand.
 *
 * @param array<string, mixed>             $rule  The rule to save.
 * @param array<int, array<string, mixed>> $rules The stored rules, keyed by ID.
 * @param int                              $id    ID of the rule being edited; 0 for a new rule.
 * @return list<int> IDs, lowest first.
 */
function trafficflow_redirects_inbound( array $rule, array $rules, int $id ): array {
	if ( ! empty( $rule['regex'] ) || 410 === (int) $rule['status'] ) {
		return [];
	}

	$key = trafficflow_redirects_path_key( (string) $rule['source'] );
	$ids = [];
	foreach ( $rules as $other_id => $other ) {
		if ( (int) $other_id === $id || ( isset( $other['enabled'] ) && ! $other['enabled'] ) || 410 === (int) $other['status'] ) {
			continue;
		}
		$target = (string) $other['target'];
		if ( ! empty( $other['regex'] ) && false !== strpos( $target, '$' ) ) {
			continue;
		}
		$path = trafficflow_redirects_target_path( $target );
		if ( null !== $path && trafficflow_redirects_path_key( $path ) === $key ) {
			$ids[] = (int) $other_id;
		}
	}
	sort( $ids );
	return $ids;
}

/**
 * Point rules straight at a new target, each keeping the query string of its old target.
 *
 * A rule is left as it is when the new target would make it fail a check, for example a loop back to its own source.
 *
 * @param array<int, array<string, mixed>> $rules  Stored rules, keyed by ID.
 * @param int[]                            $ids    IDs from trafficflow_redirects_inbound().
 * @param string                           $target The new target.
 * @return array{rules: array<int, array<string, mixed>>, updated: list<int>}
 */
function trafficflow_redirects_retarget( array $rules, array $ids, string $target ): array {
	$updated = [];
	foreach ( $ids as $id ) {
		if ( ! isset( $rules[ $id ] ) ) {
			continue;
		}
		$rule           = $rules[ $id ];
		$rule['target'] = trafficflow_redirects_with_query( $target, (string) wp_parse_url( (string) $rule['target'], PHP_URL_QUERY ) );
		if ( $rule['target'] === $rules[ $id ]['target'] || trafficflow_redirects_errors( $rule, $rules, (int) $id ) ) {
			continue;
		}
		$rules[ $id ] = $rule;
		$updated[]    = (int) $id;
	}
	return [
		'rules'   => $rules,
		'updated' => $updated,
	];
}

/**
 * Whole days from one day to another, both as Y-m-d.
 *
 * @param string $from The earlier day.
 * @param string $to   The later day.
 * @return int|null Null when a day is not valid.
 */
function trafficflow_redirects_days_between( string $from, string $to ): ?int {
	$utc  = new DateTimeZone( 'UTC' );
	$then = DateTimeImmutable::createFromFormat( '!Y-m-d', $from, $utc );
	$now  = DateTimeImmutable::createFromFormat( '!Y-m-d', $to, $utc );
	if ( false === $then || false === $now ) {
		return null;
	}
	return (int) floor( ( $now->getTimestamp() - $then->getTimestamp() ) / 86400 );
}

/**
 * Whether a rule redirected no visitor for some days: never used, or last used that many days ago or longer.
 *
 * A rule added in that time is never unused: it may simply have had no visitor yet.
 *
 * @param array<string, mixed> $rule  A stored rule with last_used (Y-m-d or empty) and, since 2.4.0, created.
 * @param int                  $days  Number of days.
 * @param string               $today Today, as Y-m-d.
 * @return bool
 */
function trafficflow_redirects_is_unused( array $rule, int $days, string $today ): bool {
	$created = (string) ( $rule['created'] ?? '' );
	if ( '' !== $created ) {
		$age = trafficflow_redirects_days_between( $created, $today );
		if ( null === $age || $age < $days ) {
			return false;
		}
	}

	$last = (string) ( $rule['last_used'] ?? '' );
	if ( '' === $last ) {
		return true;
	}
	$idle = trafficflow_redirects_days_between( $last, $today );
	return null !== $idle && $idle >= $days;
}

/**
 * For how many days «Last used» has counted visits.
 *
 * @param mixed  $used  The stored option.
 * @param string $today Today, as Y-m-d.
 * @return int 0 when it has not started.
 */
function trafficflow_redirects_counted_days( $used, string $today ): int {
	$since = trafficflow_redirects_used_shape( $used )['since'];
	$days  = '' === $since ? null : trafficflow_redirects_days_between( $since, $today );
	return null === $days ? 0 : max( 0, $days );
}

/**
 * The «Not used for» periods of the list filter and the CLI, in days.
 *
 * @return list<int>
 */
function trafficflow_redirects_unused_periods(): array {
	return [ 30, 90, 180, 365 ];
}

/**
 * A fingerprint of a rule, so «Save anyway» confirms exactly the rule the warnings were about.
 *
 * @param array<string, mixed> $rule Source, target, status, regex, enabled.
 * @return string
 */
function trafficflow_redirects_fingerprint( array $rule ): string {
	return md5( (string) wp_json_encode( [ (string) $rule['source'], (string) $rule['target'], (int) $rule['status'], ! empty( $rule['regex'] ) ] ) );
}

/**
 * Rules per page a user typed in Screen Options: a whole number from 1 to 999, as in WordPress's own lists.
 *
 * @param mixed $value Typed value.
 * @return int|null The number, or null to keep the saved one.
 */
function trafficflow_redirects_per_page( $value ): ?int {
	if ( ! is_scalar( $value ) || ! preg_match( '/^\s*\d+\s*$/', (string) $value ) ) {
		return null;
	}
	$number = (int) $value;
	if ( $number < 1 || $number > 999 ) {
		return null;
	}
	return $number;
}

/**
 * Columns Screen Options can hide. The checkbox and Source always show: Source holds the row actions.
 *
 * @return list<string>
 */
function trafficflow_redirects_optional_columns(): array {
	return [ 'target', 'status', 'type', 'last_used', 'active' ];
}

/**
 * The hidden columns WordPress stored for a user, limited to the columns that may be hidden.
 *
 * @param mixed $hidden Stored column keys.
 * @return list<string>
 */
function trafficflow_redirects_hidden_columns( $hidden ): array {
	if ( ! is_array( $hidden ) ) {
		return [];
	}
	return array_values( array_intersect( trafficflow_redirects_optional_columns(), $hidden ) );
}

/**
 * Columns the list can be sorted by, with the value each rule is sorted on.
 *
 * @return array<string, callable> Column key → function that gets a rule and returns a string or number.
 */
function trafficflow_redirects_sort_keys(): array {
	return [
		'source'    => static function ( array $rule ): string {
			return strtolower( (string) $rule['source'] );
		},
		'target'    => static function ( array $rule ): string {
			return strtolower( (string) $rule['target'] );
		},
		'status'    => static function ( array $rule ): int {
			return (int) $rule['status'];
		},
		'type'      => static function ( array $rule ): int {
			return empty( $rule['regex'] ) ? 0 : 1;
		},
		'active'    => static function ( array $rule ): int {
			return ! isset( $rule['enabled'] ) || $rule['enabled'] ? 0 : 1;
		},
		'last_used' => static function ( array $rule ): string {
			return (string) ( $rule['last_used'] ?? '' );
		},
	];
}

/**
 * Whether a rule passes the filters of the list: view (active, disabled, problems), status (301 …), type (path,
 * regex), not used for some days, and the search text in source or target.
 *
 * @param array<string, mixed>      $rule A stored rule, with problem (empty for none), last_used and created.
 * @param array<string, string|int> $args List state from trafficflow_redirects_list_args(), with today (Y-m-d) for
 *                                        the unused filter.
 * @return bool
 */
function trafficflow_redirects_list_keeps( array $rule, array $args ): bool {
	$active = ! isset( $rule['enabled'] ) || (bool) $rule['enabled'];
	$view   = (string) ( $args['view'] ?? '' );
	$status = (string) ( $args['status'] ?? '' );
	$type   = (string) ( $args['type'] ?? '' );
	$search = (string) ( $args['s'] ?? '' );

	if ( ( 'active' === $view && ! $active ) || ( 'disabled' === $view && $active ) || ( 'problems' === $view && empty( $rule['problem'] ) ) ) {
		return false;
	}
	$unused = (int) ( $args['unused'] ?? 0 );
	if ( $unused > 0 && ! trafficflow_redirects_is_unused( $rule, $unused, (string) ( $args['today'] ?? gmdate( 'Y-m-d' ) ) ) ) {
		return false;
	}
	if ( '' !== $status && (int) $status !== (int) $rule['status'] ) {
		return false;
	}
	if ( ( 'path' === $type && ! empty( $rule['regex'] ) ) || ( 'regex' === $type && empty( $rule['regex'] ) ) ) {
		return false;
	}

	return '' === $search || false !== stripos( (string) $rule['source'], $search ) || false !== stripos( (string) $rule['target'], $search );
}

/**
 * How many rules each view, status and type has, for the links and dropdowns above the list.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules, with problem (empty for none).
 * @return array{view: array<string, int>, status: array<int, int>, type: array<string, int>}
 */
function trafficflow_redirects_list_counts( array $rules ): array {
	$counts = [
		'view'   => [
			'all'      => count( $rules ),
			'active'   => 0,
			'disabled' => 0,
			'problems' => 0,
		],
		'status' => array_fill_keys( TRAFFICFLOW_REDIRECTS_STATUSES, 0 ),
		'type'   => [
			'path'  => 0,
			'regex' => 0,
		],
	];
	foreach ( $rules as $rule ) {
		++$counts['view'][ ! isset( $rule['enabled'] ) || $rule['enabled'] ? 'active' : 'disabled' ];
		if ( ! empty( $rule['problem'] ) ) {
			++$counts['view']['problems'];
		}
		++$counts['type'][ empty( $rule['regex'] ) ? 'path' : 'regex' ];
		if ( isset( $counts['status'][ (int) $rule['status'] ] ) ) {
			++$counts['status'][ (int) $rule['status'] ];
		}
	}
	return $counts;
}

/**
 * The rules for the list: those that pass the filters and the search, sorted by the chosen column (A → Z by
 * default, Z → A with order=desc), newest first without a choice and among equal values.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @param array<string, string|int>        $args  List state from trafficflow_redirects_list_args().
 * @return list<array<string, mixed>> Rules, each with its ID.
 */
function trafficflow_redirects_list_rules( array $rules, array $args ): array {
	$list = [];
	foreach ( $rules as $id => $rule ) {
		$rule['id'] = (int) ( $rule['id'] ?? $id );
		if ( trafficflow_redirects_list_keeps( $rule, $args ) ) {
			$list[] = $rule;
		}
	}

	$keys = trafficflow_redirects_sort_keys();
	$key  = $keys[ (string) ( $args['orderby'] ?? '' ) ] ?? null;
	$dir  = 'desc' === ( $args['order'] ?? '' ) ? -1 : 1;

	usort(
		$list,
		static function ( array $a, array $b ) use ( $key, $dir ): int {
			$by = null === $key ? 0 : $dir * ( $key( $a ) <=> $key( $b ) );
			return 0 !== $by ? $by : $b['id'] <=> $a['id'];
		}
	);

	return $list;
}

/**
 * The rule IDs of a bulk request: whole numbers of stored rules, each once, in the order sent.
 *
 * @param mixed                            $raw   The id[] values of the request.
 * @param array<int, array<string, mixed>> $rules Stored rules, keyed by ID.
 * @return list<int>
 */
function trafficflow_redirects_bulk_ids( $raw, array $rules ): array {
	if ( ! is_array( $raw ) ) {
		return [];
	}

	$ids = [];
	foreach ( $raw as $value ) {
		if ( ! is_scalar( $value ) || ! preg_match( '/^[1-9]\d*\z/', (string) $value ) ) {
			continue;
		}
		$id = (int) $value;
		if ( isset( $rules[ $id ] ) ) {
			$ids[ $id ] = $id;
		}
	}
	return array_values( $ids );
}

/**
 * Switch on, switch off or delete the given rules.
 *
 * @param array<int, array<string, mixed>> $rules  Stored rules, keyed by ID.
 * @param int[]                            $ids    IDs from trafficflow_redirects_bulk_ids().
 * @param string                           $action enable, disable or delete.
 * @return array<int, array<string, mixed>> The rules after the change; unchanged for another action.
 */
function trafficflow_redirects_bulk_apply( array $rules, array $ids, string $action ): array {
	foreach ( $ids as $id ) {
		if ( ! isset( $rules[ $id ] ) ) {
			continue;
		}
		if ( 'delete' === $action ) {
			unset( $rules[ $id ] );
		} elseif ( 'enable' === $action || 'disable' === $action ) {
			$rules[ $id ]['enabled'] = 'enable' === $action;
		}
	}
	return $rules;
}

/**
 * Note that a rule redirected a visitor today.
 *
 * @param mixed  $used  The stored option: since (first day counted) and rules (ID => last day used), as Y-m-d.
 * @param int    $id    ID of the rule that matched.
 * @param string $today Today in the site's time zone, as Y-m-d.
 * @return array{since: string, rules: array<int, string>}|null The option to store, or null when today is noted already.
 */
function trafficflow_redirects_mark_used( $used, int $id, string $today ): ?array {
	$used = trafficflow_redirects_used_shape( $used );
	if ( ( $used['rules'][ $id ] ?? '' ) === $today ) {
		return null;
	}
	if ( '' === $used['since'] ) {
		$used['since'] = $today;
	}
	$used['rules'][ $id ] = $today;
	return $used;
}

/**
 * Drop the days of deleted rules.
 *
 * @param mixed $used The stored option.
 * @param int[] $ids  IDs of the deleted rules.
 * @return array{since: string, rules: array<int, string>}
 */
function trafficflow_redirects_forget_used( $used, array $ids ): array {
	$used = trafficflow_redirects_used_shape( $used );
	foreach ( $ids as $id ) {
		unset( $used['rules'][ $id ] );
	}
	return $used;
}

/**
 * The stored option in its expected shape, whatever was stored.
 *
 * @param mixed $used The stored option.
 * @return array{since: string, rules: array<int, string>}
 */
function trafficflow_redirects_used_shape( $used ): array {
	$used  = is_array( $used ) ? $used : [];
	$rules = [];
	foreach ( (array) ( $used['rules'] ?? [] ) as $id => $day ) {
		if ( is_int( $id ) && is_string( $day ) ) {
			$rules[ $id ] = $day;
		}
	}
	return [
		'since' => is_string( $used['since'] ?? null ) ? $used['since'] : '',
		'rules' => $rules,
	];
}

/**
 * How long ago a day was, in words: Today, Yesterday, 5 days ago, 3 weeks ago, 4 months ago, 2 years ago or Never.
 *
 * @param string $day   The day, as Y-m-d; empty for never.
 * @param string $today Today, as Y-m-d.
 * @return string
 */
function trafficflow_redirects_age_label( string $day, string $today ): string {
	$then = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new DateTimeZone( 'UTC' ) );
	$now  = DateTimeImmutable::createFromFormat( '!Y-m-d', $today, new DateTimeZone( 'UTC' ) );
	if ( false === $then || false === $now ) {
		return __( 'Never', 'trafficflow-redirects' );
	}

	$days = (int) floor( ( $now->getTimestamp() - $then->getTimestamp() ) / 86400 );
	if ( $days <= 0 ) {
		return __( 'Today', 'trafficflow-redirects' );
	}
	if ( 1 === $days ) {
		return __( 'Yesterday', 'trafficflow-redirects' );
	}
	if ( $days < 14 ) {
		return sprintf( /* translators: %d: number of days. */ _n( '%d day ago', '%d days ago', $days, 'trafficflow-redirects' ), $days );
	}
	if ( $days < 63 ) {
		return sprintf( /* translators: %d: number of weeks. */ _n( '%d week ago', '%d weeks ago', intdiv( $days, 7 ), 'trafficflow-redirects' ), intdiv( $days, 7 ) );
	}
	if ( $days < 730 ) {
		return sprintf( /* translators: %d: number of months. */ _n( '%d month ago', '%d months ago', intdiv( $days, 30 ), 'trafficflow-redirects' ), intdiv( $days, 30 ) );
	}
	return sprintf( /* translators: %d: number of years. */ _n( '%d year ago', '%d years ago', intdiv( $days, 365 ), 'trafficflow-redirects' ), intdiv( $days, 365 ) );
}

/**
 * The path and query string of an address typed into «Test a URL».
 *
 * @param string   $value     Raw field value, unslashed.
 * @param string[] $own_hosts Hosts of this site, lower case, without www.
 * @return array{path: string, query: string, error: string} Error: empty, pattern or other_domain; empty when the
 *     address can be tested.
 */
function trafficflow_redirects_test_input( string $value, array $own_hosts ): array {
	$result = [
		'path'  => '',
		'query' => '',
		'error' => '',
	];

	$value = trafficflow_redirects_clean_input( $value );
	if ( '' === $value ) {
		$result['error'] = 'empty';
		return $result;
	}
	if ( '#' === $value[0] ) {
		$result['error'] = 'pattern';
		return $result;
	}

	$value = trafficflow_redirects_clean_path( $value, $own_hosts, false );
	if ( '/' !== $value[0] || 0 === strpos( $value, '//' ) ) {
		$result['error'] = 'other_domain';
		return $result;
	}

	$result['path']  = (string) wp_parse_url( $value, PHP_URL_PATH );
	$result['query'] = (string) wp_parse_url( $value, PHP_URL_QUERY );
	if ( '' === $result['path'] ) {
		$result['path'] = '/';
	}
	return $result;
}
