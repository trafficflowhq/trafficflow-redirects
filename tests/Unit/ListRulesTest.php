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
