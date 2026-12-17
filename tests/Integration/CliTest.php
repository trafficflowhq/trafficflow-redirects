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
		$list = tfi_json( 'trafficflow-redirects', 'list', '--format=json' );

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
		$export = tfi_json( 'trafficflow-redirects', 'export' );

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

it(
	'fixes chains only with --go, and then finds no problem',
	function () {
		$dry = tfi_wp( 'trafficflow-redirects', 'fix' );
		expect( $dry['out'] )->toContain( 'Dry run, nothing saved: 2 changes, 0 to fix by hand.' )
			->and( tfi_stored()[2]['target'] )->toBe( '/b/' );

		$go = tfi_wp( 'trafficflow-redirects', 'fix', '--go' );
		expect( $go['out'] )->toContain( 'Success: Saved 2 changes, 0 to fix by hand.' )
			->and( tfi_stored()[2]['target'] )->toBe( '/kontakt/' )
			->and( tfi_stored()[3]['target'] )->toBe( '/kontakt/' )
			->and( tfi_wp( 'trafficflow-redirects', 'check' )['code'] )->toBe( 0 );
	}
);

it(
	'saves a source with a query string as its path, and leaves a path another rule redirects',
	function () {
		tfi_rules(
			[
				[ 'source' => '/zz-joomla/?Itemid=5', 'target' => '/kontakt/' ],
				[ 'source' => '/alt/?Itemid=6', 'target' => '/kontakt/' ],
				[ 'source' => '/alt/', 'target' => '/kontakt/' ],
			]
		);

		$go = tfi_wp( 'trafficflow-redirects', 'fix', '--go', '--format=json' );
		expect( $go['out'] )->toContain( 'Rule #3 already redirects /alt/. Delete this rule.' )
			->and( tfi_stored()[1]['source'] )->toBe( '/zz-joomla/' )
			->and( tfi_stored()[2]['source'] )->toBe( '/alt/?Itemid=6' )
			->and( tfi_request( TFI_SITE . '/zz-joomla/?Itemid=5' )['headers']['location'] ?? '' )->toBe( TFI_SITE . '/kontakt/?Itemid=5' );
	}
);

it(
	'deletes rules by ID only with --go, and names an unknown ID',
	function () {
		$dry = tfi_wp( 'trafficflow-redirects', 'delete', '2', '9' );
		expect( $dry['err'] )->toContain( 'No rule with ID 9.' )
			->and( $dry['out'] )->toContain( 'Dry run, nothing deleted: 1 rule.' )
			->and( tfi_stored() )->toHaveCount( 4 );

		$go = tfi_wp( 'trafficflow-redirects', 'delete', '2', '--go' );
		expect( $go['out'] )->toContain( 'Success: Deleted 1 rule.' )
			->and( array_keys( tfi_stored() ) )->toBe( [ 1, 3, 4 ] );
	}
);

it(
	'refuses to delete unused rules while «Last used» has counted too few days',
	function () {
		$refused = tfi_wp( 'trafficflow-redirects', 'delete', '--unused=90', '--go' );
		expect( $refused['code'] )->not->toBe( 0 )
			->and( $refused['err'] )->toContain( '«Last used» has not counted any visit yet' )
			->and( tfi_stored() )->toHaveCount( 4 );

		tfi_wp( 'option', 'update', 'trafficflow_redirects_last_used', json_encode( [ 'since' => gmdate( 'Y-m-d', strtotime( '-10 days' ) ), 'rules' => [] ] ), '--format=json' );
		$young = tfi_wp( 'trafficflow-redirects', 'delete', '--unused=90', '--go' );
		expect( $young['code'] )->not->toBe( 0 )
			->and( $young['err'] )->toContain( 'Wait until it has counted 90 days.' )
			->and( tfi_stored() )->toHaveCount( 4 );
	}
);

it(
	'lists and deletes the rules no visitor used for 90 days',
	function () {
		$used = [
			'since' => gmdate( 'Y-m-d', strtotime( '-100 days' ) ),
			'rules' => [ 1 => gmdate( 'Y-m-d', strtotime( '-1 day' ) ) ],
		];
		tfi_wp( 'option', 'update', 'trafficflow_redirects_last_used', json_encode( $used ), '--format=json' );

		expect( tfi_wp( 'trafficflow-redirects', 'list', '--unused=90', '--format=ids' )['out'] )->toBe( '4 3 2' );

		$dry = tfi_wp( 'trafficflow-redirects', 'delete', '--unused=90' );
		expect( $dry['out'] )->toContain( 'Dry run, nothing deleted: 3 rules.' )
			->and( tfi_stored() )->toHaveCount( 4 );

		$go = tfi_wp( 'trafficflow-redirects', 'delete', '--unused=90', '--go' );
		expect( $go['out'] )->toContain( 'Success: Deleted 3 rules.' )
			->and( array_keys( tfi_stored() ) )->toBe( [ 1 ] );
	}
);

it(
	'asks the site for each target with --targets and names a missing page',
	function () {
		tfi_rules(
			[
				[ 'source' => '/alt/', 'target' => '/kontakt/' ],
				[ 'source' => '/zz-weg/', 'target' => '/gibt-es-nicht/' ],
			]
		);

		$check = tfi_wp( 'trafficflow-redirects', 'check', '--targets', '--format=json' );
		expect( $check['code'] )->not->toBe( 0 )
			->and( json_decode( $check['out'], true ) )->toBe(
				[
					[
						'id'      => 2,
						'source'  => '/zz-weg/',
						'problem' => 'target missing',
						'detail'  => 'No published page found at /gibt-es-nicht/ (the site answers 404).',
					],
				]
			)
			->and( tfi_wp( 'trafficflow-redirects', 'check' )['code'] )->toBe( 0 );
	}
);
