<?php

declare( strict_types=1 );

/**
 * Stored rules for the transfer tests.
 *
 * @return array<int, array<string, mixed>>
 */
function redirects_test_stored(): array {
	return [
		2 => [ 'source' => '/b/', 'target' => '/c/', 'status' => 301, 'regex' => false ],
		1 => [ 'source' => '/a/', 'target' => '/b/', 'status' => 302, 'regex' => false, 'enabled' => true ],
		3 => [ 'source' => '#^/x/(.*)$#', 'target' => '/y/$1', 'status' => 301, 'regex' => true, 'enabled' => false ],
	];
}

it( 'exports the rules in ID order with every field', function () {
	expect( trafficflow_redirects_export_rows( redirects_test_stored() ) )->toBe(
		[
			[ 'id' => 1, 'source' => '/a/', 'target' => '/b/', 'status' => 302, 'regex' => false, 'enabled' => true ],
			[ 'id' => 2, 'source' => '/b/', 'target' => '/c/', 'status' => 301, 'regex' => false, 'enabled' => true ],
			[ 'id' => 3, 'source' => '#^/x/(.*)$#', 'target' => '/y/$1', 'status' => 301, 'regex' => true, 'enabled' => false ],
		]
	);
} );

it( 'reads the JSON of an export', function () {
	$json = (string) json_encode( trafficflow_redirects_export_rows( redirects_test_stored() ) );
	expect( trafficflow_redirects_parse_rows( "\xEF\xBB\xBF\n" . $json ) )->toHaveCount( 3 );
} );

it( 'reads CSV with a header row, also with semicolons and quotes', function () {
	expect( trafficflow_redirects_parse_rows( "Source;Target;Status\r\n/a/;/b/;302\r\n\r\n\"/c;d/\";/e/;\r\n" ) )->toBe(
		[
			[ 'source' => '/a/', 'target' => '/b/', 'status' => '302' ],
			[ 'source' => '/c;d/', 'target' => '/e/', 'status' => '' ],
		]
	);
} );

it( 'refuses content that is neither', function ( string $content ) {
	expect( trafficflow_redirects_parse_rows( $content ) )->toBeNull();
} )->with( [ '', "  \n", 'from,to', '{"source":"/a/"}', '[broken' ] );

it( 'plans an import: adds new rules, skips paths that exist and invalid rows', function () {
	$rows = [
		[ 'source' => 'https://kingnature.ch/neu', 'target' => '/ziel', 'status' => '' ],
		[ 'source' => '/a', 'target' => '/z/', 'status' => '301' ],
		[ 'source' => '/neu/', 'target' => '/anders/' ],
		[ 'source' => '/weg/', 'target' => '/egal/', 'status' => '410', 'enabled' => 'no' ],
		[ 'source' => '/kaputt/', 'target' => '', 'status' => '301' ],
		'text',
	];
	$plan = trafficflow_redirects_plan_import( $rows, redirects_test_stored(), 4, [ 'kingnature.ch' ] );

	expect( array_column( $plan['report'], 'result' ) )->toBe( [ 'add', 'skip', 'skip', 'add', 'skip', 'skip' ] );
	expect( $plan['report'][1]['detail'] )->toBe( 'Rule #1 already redirects this path.' );
	expect( $plan['report'][2]['detail'] )->toBe( 'Rule #4 already redirects this path.' );
	expect( $plan['added'] )->toBe( 2 );
	expect( $plan['next_id'] )->toBe( 6 );
	expect( $plan['rules'][1] )->toBe( redirects_test_stored()[1] );
	expect( $plan['rules'][4] )->toBe( [ 'source' => '/neu/', 'target' => '/ziel/', 'status' => 301, 'regex' => false, 'enabled' => true, 'id' => 4 ] );
	expect( $plan['rules'][5] )->toBe( [ 'source' => '/weg/', 'target' => '', 'status' => 410, 'regex' => false, 'enabled' => false, 'id' => 5 ] );
} );

it( 'skips every row when the export of the same site comes back', function () {
	$plan = trafficflow_redirects_plan_import( trafficflow_redirects_export_rows( redirects_test_stored() ), redirects_test_stored(), 4, [] );
	expect( $plan['added'] )->toBe( 0 );
	expect( $plan['rules'] )->toBe( redirects_test_stored() );
} );

it( 'reads yes and no from import cells', function () {
	expect( trafficflow_redirects_import_flag( 'Yes', false ) )->toBeTrue();
	expect( trafficflow_redirects_import_flag( '0', true ) )->toBeFalse();
	expect( trafficflow_redirects_import_flag( ' ', true ) )->toBeTrue();
	expect( trafficflow_redirects_import_flag( null, false ) )->toBeFalse();
	expect( trafficflow_redirects_import_flag( true, false ) )->toBeTrue();
} );

it( 'finds loops, chains, rules that never match and broken patterns', function () {
	$rules = [
		1 => [ 'source' => '/l1/', 'target' => '/l2/', 'status' => 301, 'regex' => false ],
		2 => [ 'source' => '/l2/', 'target' => '/l1/', 'status' => 301, 'regex' => false ],
		3 => [ 'source' => '/c1/', 'target' => '/c2/', 'status' => 301, 'regex' => false ],
		4 => [ 'source' => '/c2/', 'target' => '/end/', 'status' => 301, 'regex' => false ],
		5 => [ 'source' => '/c1', 'target' => '/c2/', 'status' => 301, 'regex' => false ],
		6 => [ 'source' => '/alt/?Itemid=5', 'target' => '/x/', 'status' => 301, 'regex' => false ],
		7 => [ 'source' => '#^/(broken$#', 'target' => '/x/', 'status' => 301, 'regex' => true ],
		8 => [ 'source' => '/off/', 'target' => '/l1/', 'status' => 301, 'regex' => false, 'enabled' => false ],
		9 => [ 'source' => '/ok/', 'target' => '/fine/', 'status' => 301, 'regex' => false ],
	];
	$found = array_map(
		static fn( array $p ): string => $p['id'] . ' ' . $p['problem'],
		trafficflow_redirects_audit( $rules )
	);
	expect( $found )->toBe( [ '1 loop', '2 loop', '3 never matches', '5 chain', '6 never matches', '7 broken pattern' ] );
} );

it( 'names the end of a chain', function () {
	$rules = [
		1 => [ 'source' => '/a/', 'target' => '/b/', 'status' => 301, 'regex' => false ],
		2 => [ 'source' => '/b/', 'target' => '/c/', 'status' => 301, 'regex' => false ],
	];
	expect( trafficflow_redirects_audit( $rules )[0]['detail'] )->toBe( '2 redirects in a row (#1 → #2). Point this rule at /c/.' );
} );
