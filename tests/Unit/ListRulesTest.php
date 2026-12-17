<?php

declare( strict_types=1 );

/**
 * Rules for the list tests.
 *
 * @return array<int, array<string, mixed>>
 */
function redirects_test_list(): array {
	return [
		1 => [
			'source'  => '/b',
			'target'  => '/z/',
			'status'  => 410,
			'regex'   => false,
			'enabled' => true,
		],
		2 => [
			'source'  => '/A',
			'target'  => '/y/',
			'status'  => 301,
			'regex'   => true,
			'enabled' => false,
		],
		3 => [
			'source'  => '/c',
			'target'  => '/y/',
			'status'  => 301,
			'regex'   => false,
			'enabled' => true,
		],
	];
}

/**
 * IDs of the listed rules, in order.
 *
 * @param array<string, string|int> $args List state.
 * @return int[]
 */
function redirects_test_list_ids( array $args ): array {
	return array_column( trafficflow_redirects_list_rules( redirects_test_list(), $args ), 'id' );
}

dataset(
	'sorting',
	[
		'newest first without a choice' => [ [], [ 3, 2, 1 ] ],
		'source A to Z, case ignored'   => [ [ 'orderby' => 'source' ], [ 2, 1, 3 ] ],
		'source Z to A'                 => [
			[
				'orderby' => 'source',
				'order'   => 'desc',
			],
			[ 3, 1, 2 ],
		],
		'target, newest first on a tie' => [ [ 'orderby' => 'target' ], [ 3, 2, 1 ] ],
		'status'                        => [ [ 'orderby' => 'status' ], [ 3, 2, 1 ] ],
		'type: paths before patterns'   => [ [ 'orderby' => 'type' ], [ 3, 1, 2 ] ],
		'active: on before off'         => [ [ 'orderby' => 'active' ], [ 3, 1, 2 ] ],
		'unknown column'                => [ [ 'orderby' => 'id' ], [ 3, 2, 1 ] ],
	]
);

it( 'sorts the list by the chosen column', fn( array $args, array $ids ) => expect( redirects_test_list_ids( $args ) )->toBe( $ids ) )->with( 'sorting' );

it(
	'searches source and target, then sorts',
	function () {
		expect(
			redirects_test_list_ids(
				[
					's'       => 'Y/',
					'orderby' => 'source',
				]
			)
		)->toBe( [ 2, 3 ] );
	}
);

dataset(
	'filters',
	[
		'active view'           => [ [ 'view' => 'active' ], [ 3, 1 ] ],
		'disabled view'         => [ [ 'view' => 'disabled' ], [ 2 ] ],
		'status 410'            => [ [ 'status' => '410' ], [ 1 ] ],
		'regex type'            => [ [ 'type' => 'regex' ], [ 2 ] ],
		'path type and 301'     => [
			[
				'type'   => 'path',
				'status' => '301',
			],
			[ 3 ],
		],
		'filter, search, order' => [
			[
				'status'  => '301',
				's'       => 'y',
				'orderby' => 'source',
			],
			[ 2, 3 ],
		],
		'nothing matches'       => [
			[
				'view' => 'disabled',
				'type' => 'path',
			],
			[],
		],
	]
);

it( 'filters the list by view, status and type, together with search', fn( array $args, array $ids ) => expect( redirects_test_list_ids( $args ) )->toBe( $ids ) )->with( 'filters' );

it(
	'counts rules per view, status and type',
	function () {
		$rules                   = redirects_test_list();
		$rules[3]['problem']     = 'Chain: 2 redirects in a row.';
		expect( trafficflow_redirects_list_counts( $rules ) )->toBe(
			[
				'view'   => [
					'all'      => 3,
					'active'   => 2,
					'disabled' => 1,
					'problems' => 1,
				],
				'status' => [
					301 => 2,
					302 => 0,
					307 => 0,
					410 => 1,
				],
				'type'   => [
					'path'  => 2,
					'regex' => 1,
				],
			]
		);
	}
);
