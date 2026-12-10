<?php

declare( strict_types=1 );

it( 'notes the first use and the day counting began', function () {
	expect( trafficflow_redirects_mark_used( false, 7, '2026-12-10' ) )->toBe(
		[
			'since' => '2026-12-10',
			'rules' => [ 7 => '2026-12-10' ],
		]
	);
} );

it( 'writes at most once a day per rule', function () {
	$used = trafficflow_redirects_mark_used( false, 7, '2026-12-10' );
	expect( trafficflow_redirects_mark_used( $used, 7, '2026-12-10' ) )->toBeNull();
	expect( trafficflow_redirects_mark_used( $used, 8, '2026-12-10' )['rules'] )->toBe( [ 7 => '2026-12-10', 8 => '2026-12-10' ] );
	expect( trafficflow_redirects_mark_used( $used, 7, '2026-12-11' ) )->toBe(
		[
			'since' => '2026-12-10',
			'rules' => [ 7 => '2026-12-11' ],
		]
	);
} );

it( 'forgets deleted rules and keeps the others', function () {
	$used = [
		'since' => '2026-12-01',
		'rules' => [
			3 => '2026-12-02',
			5 => '2026-12-03',
		],
	];
	expect( trafficflow_redirects_forget_used( $used, [ 3, 9 ] ) )->toBe(
		[
			'since' => '2026-12-01',
			'rules' => [ 5 => '2026-12-03' ],
		]
	);
} );

it( 'repairs a damaged option', function () {
	expect( trafficflow_redirects_used_shape( [ 'rules' => [ 'x' => '2026-12-01', 4 => [] ], 'since' => 5 ] ) )->toBe(
		[
			'since' => '',
			'rules' => [],
		]
	);
} );

it( 'says how long ago a rule was used', function ( string $day, string $label ) {
	expect( trafficflow_redirects_age_label( $day, '2026-12-10' ) )->toBe( $label );
} )->with(
	[
		[ '', 'Never' ],
		[ 'nonsense', 'Never' ],
		[ '2026-12-11', 'Today' ],
		[ '2026-12-10', 'Today' ],
		[ '2026-12-09', 'Yesterday' ],
		[ '2026-12-01', '9 days ago' ],
		[ '2026-11-26', '2 weeks ago' ],
		[ '2026-10-09', '8 weeks ago' ],
		[ '2026-10-08', '2 months ago' ],
		[ '2024-12-11', '24 months ago' ],
		[ '2024-12-10', '2 years ago' ],
	]
);

it( 'sorts never used rules first, then the oldest', function () {
	$rules = [
		1 => [ 'source' => '/a/', 'target' => '/b/', 'status' => 301, 'last_used' => '2026-12-09' ],
		2 => [ 'source' => '/c/', 'target' => '/d/', 'status' => 301, 'last_used' => '' ],
		3 => [ 'source' => '/e/', 'target' => '/f/', 'status' => 301, 'last_used' => '2026-01-01' ],
	];
	expect( array_column( trafficflow_redirects_list_rules( $rules, [ 'orderby' => 'last_used' ] ), 'id' ) )->toBe( [ 2, 3, 1 ] );
} );
