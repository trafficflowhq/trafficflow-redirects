<?php

declare( strict_types=1 );

/**
 * Rules for the bulk tests.
 *
 * @return array<int, array<string, mixed>>
 */
function redirects_test_bulk(): array {
	return [
		3 => [
			'source'  => '/a/',
			'target'  => '/b/',
			'status'  => 301,
			'regex'   => false,
			'enabled' => true,
		],
		5 => [
			'source'  => '/c/',
			'target'  => '',
			'status'  => 410,
			'regex'   => false,
			'enabled' => false,
		],
		8 => [
			'source' => '/d/',
			'target' => '/e/',
			'status' => 302,
			'regex'  => false,
		],
	];
}

it( 'keeps only IDs of stored rules, each once, in the order sent', function () {
	expect( trafficflow_redirects_bulk_ids( [ '8', '3', '8', '4' ], redirects_test_bulk() ) )->toBe( [ 8, 3 ] );
} );

it( 'refuses IDs that are not whole numbers', function () {
	expect( trafficflow_redirects_bulk_ids( [ '3abc', '-5', '05', ' 5', [ 3 ], "5\n", '' ], redirects_test_bulk() ) )->toBe( [] );
} );

it( 'gives no IDs when the request has none', function () {
	expect( trafficflow_redirects_bulk_ids( null, redirects_test_bulk() ) )->toBe( [] );
	expect( trafficflow_redirects_bulk_ids( '3', redirects_test_bulk() ) )->toBe( [] );
} );

it( 'switches the chosen rules on and leaves the others', function () {
	$rules = trafficflow_redirects_bulk_apply( redirects_test_bulk(), [ 5 ], 'enable' );
	expect( $rules[5]['enabled'] )->toBeTrue();
	expect( $rules[3]['enabled'] )->toBeTrue();
	expect( $rules[8] )->not->toHaveKey( 'enabled' );
} );

it( 'switches the chosen rules off, also rules stored without the flag', function () {
	$rules = trafficflow_redirects_bulk_apply( redirects_test_bulk(), [ 3, 8 ], 'disable' );
	expect( $rules[3]['enabled'] )->toBeFalse();
	expect( $rules[8]['enabled'] )->toBeFalse();
	expect( $rules[5]['enabled'] )->toBeFalse();
} );

it( 'deletes exactly the chosen rules', function () {
	expect( array_keys( trafficflow_redirects_bulk_apply( redirects_test_bulk(), [ 3, 8 ], 'delete' ) ) )->toBe( [ 5 ] );
} );

it( 'changes nothing for an unknown action or a missing ID', function () {
	expect( trafficflow_redirects_bulk_apply( redirects_test_bulk(), [ 3 ], 'publish' ) )->toBe( redirects_test_bulk() );
	expect( trafficflow_redirects_bulk_apply( redirects_test_bulk(), [ 4 ], 'delete' ) )->toBe( redirects_test_bulk() );
} );
