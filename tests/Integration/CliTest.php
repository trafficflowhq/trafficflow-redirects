<?php
/**
 * wp trafficflow-redirects list, export, import and check on the wp-env site.
 *
 * @package TrafficFlowRedirects
 */

declare( strict_types=1 );

const TFI_IMPORT = 'wp-content/mu-plugins/trafficflow-redirects/tests/Integration/fixtures/import.csv';

beforeEach(
	function () {
		tfi_rules(
			[
				[ 'source' => '/alt/', 'target' => '/kontakt/', 'status' => 301 ],
				[ 'source' => '/produkt/emu-%C3%B6l', 'target' => '/b/', 'status' => 301 ],
				[ 'source' => '/b/', 'target' => '/alt/', 'status' => 301 ],
				[ 'source' => '/back\\slash/', 'target' => '/kontakt/', 'status' => 301, 'enabled' => false ],
			]
		);
	}
);

it(
	'lists the rules newest first, and counts them',
	function () {
		$list = json_decode( tfi_wp( 'trafficflow-redirects', 'list', '--format=json' )['out'], true );

		expect( array_column( $list, 'id' ) )->toBe( [ 4, 3, 2, 1 ] )
			->and( $list[0] )->toMatchArray(
				[
					'source'    => '/back\\slash/',
					'active'    => 'no',
					'last_used' => 'never',
				]
			)
			->and( tfi_wp( 'trafficflow-redirects', 'list', '--format=count' )['out'] )->toBe( '4' );
	}
);

it(
	'filters and searches as the admin list does, the search text as typed',
	function ( array $options, string $ids ) {
		expect( tfi_wp( 'trafficflow-redirects', 'list', ...array_merge( $options, [ '--format=ids' ] ) )['out'] )->toBe( $ids );
	}
)->with(
	[
		'encoded characters' => [ [ '--search=%C3%B6' ], '2' ],
		'backslash'          => [ [ '--search=back\\slash' ], '4' ],
		'switched off'       => [ [ '--view=disabled' ], '4' ],
		'sorted by source'   => [ [ '--orderby=source', '--order=asc' ], '1 3 4 2' ],
	]
);

it(
	'exports every field of every rule as JSON',
	function () {
		$export = json_decode( tfi_wp( 'trafficflow-redirects', 'export' )['out'], true );

		expect( $export )->toHaveCount( 4 )
			->and( $export[3] )->toBe(
				[
					'id'      => 4,
					'source'  => '/back\\slash/',
					'target'  => '/kontakt/',
					'status'  => 301,
					'regex'   => false,
					'enabled' => false,
				]
			);
	}
);

it(
	'imports only with --go, and skips a path a rule already redirects',
	function () {
		$dry = tfi_wp( 'trafficflow-redirects', 'import', TFI_IMPORT );
		expect( $dry['out'] )->toContain( 'Dry run, nothing saved: 2 to add, 1 to skip.' )
			->and( $dry['out'] )->toContain( 'Rule #1 already redirects this path.' )
			->and( tfi_stored() )->toHaveCount( 4 );

		$go = tfi_wp( 'trafficflow-redirects', 'import', TFI_IMPORT, '--go' );
		expect( $go['out'] )->toContain( 'Success: Added 2 rules, skipped 1.' );

		$rules = tfi_stored();
		expect( $rules )->toHaveCount( 6 )
			->and( $rules[6] )->toMatchArray(
				[
					'source' => '/zz-import-b/',
					'target' => '',
					'status' => 410,
				]
			);
	}
);

it(
	'names chains and fails, so a script notices',
	function () {
		$check = tfi_wp( 'trafficflow-redirects', 'check', '--format=json' );

		expect( $check['code'] )->not->toBe( 0 )
			->and( $check['err'] )->toContain( 'Warning: 2 problems in 4 rules.' )
			->and( json_decode( $check['out'], true ) )->toBe(
				[
					[
						'id'      => 2,
						'source'  => '/produkt/emu-%C3%B6l',
						'problem' => 'chain',
						'detail'  => '3 redirects in a row (#2 → #3 → #1). Point this rule at /kontakt/.',
					],
					[
						'id'      => 3,
						'source'  => '/b/',
						'problem' => 'chain',
						'detail'  => '2 redirects in a row (#3 → #1). Point this rule at /kontakt/.',
					],
				]
			);
	}
);

it(
	'reports no problems for clean rules',
	function () {
		tfi_rules( [ [ 'source' => '/alt/', 'target' => '/kontakt/', 'status' => 301 ] ] );

		$check = tfi_wp( 'trafficflow-redirects', 'check' );
		expect( $check['code'] )->toBe( 0 )
			->and( $check['out'] )->toContain( 'Success: No problems in 1 rules.' );
	}
);
