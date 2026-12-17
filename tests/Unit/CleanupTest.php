<?php

declare( strict_types=1 );

/**
 * Stored 301 path rules keyed by ID, from source => target pairs, with extra fields per ID.
 *
 * @param array<int, array{0: string, 1: string}> $pairs Source and target per ID.
 * @param array<int, array<string, mixed>>        $extra Fields that replace the defaults, per ID.
 * @return array<int, array<string, mixed>>
 */
function redirects_test_rules( array $pairs, array $extra = [] ): array {
	$rules = [];
	foreach ( $pairs as $id => $pair ) {
		$rules[ $id ] = array_merge(
			[
				'source'  => $pair[0],
				'target'  => $pair[1],
				'status'  => 301,
				'regex'   => false,
				'enabled' => true,
				'id'      => $id,
			],
			$extra[ $id ] ?? []
		);
	}
	return $rules;
}

/**
 * The report of a fix plan as «id change from → to» lines.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules.
 * @return string[]
 */
function redirects_test_fix( array $rules ): array {
	return array_map(
		static fn( array $row ): string => $row['id'] . ' ' . $row['change'] . ' ' . $row['from'] . ' → ' . $row['to'],
		trafficflow_redirects_plan_fix( $rules )['report']
	);
}

it(
	'cuts a source at ? or #',
	function () {
		expect( trafficflow_redirects_source_path( '/alt/?Itemid=5' ) )->toBe( '/alt/' )
			->and( trafficflow_redirects_source_path( '/alt#top' ) )->toBe( '/alt' )
			->and( trafficflow_redirects_source_path( '/alt/' ) )->toBe( '/alt/' );
	}
);

it(
	'finds the switched-on rules that redirect to a source, also with a query string or without the slash',
	function () {
		$rules = redirects_test_rules(
			[
				1 => [ '/a/', '/neu' ],
				2 => [ '/b/', '/neu/?utm=x' ],
				3 => [ '/c/', '/neu/' ],
				4 => [ '/d/', '/neu/' ],
				5 => [ '#^/e/(.*)$#', '/neu/' ],
				6 => [ '#^/f/(.*)$#', '/neu/$1' ],
				7 => [ '/g/', '/anders/' ],
				8 => [ '/neu/', '/alt/' ],
			],
			[
				3 => [ 'enabled' => false ],
				4 => [ 'status' => 410 ],
				5 => [ 'regex' => true ],
				6 => [ 'regex' => true ],
			]
		);
		$rule  = $rules[8];

		expect( trafficflow_redirects_inbound( $rule, $rules, 8 ) )->toBe( [ 1, 2, 5 ] )
			->and( trafficflow_redirects_inbound( array_merge( $rule, [ 'status' => 410 ] ), $rules, 8 ) )->toBe( [] )
			->and( trafficflow_redirects_inbound( array_merge( $rule, [ 'regex' => true ] ), $rules, 8 ) )->toBe( [] );
	}
);

it(
	'points rules at a new target, keeps their query string, and leaves a rule that would point at itself',
	function () {
		$rules  = redirects_test_rules(
			[
				1 => [ '/a/', '/neu/' ],
				2 => [ '/b/', '/neu/?utm=x' ],
				3 => [ '/ende/', '/neu/' ],
			]
		);
		$result = trafficflow_redirects_retarget( $rules, [ 1, 2, 3 ], '/ende/' );

		expect( $result['updated'] )->toBe( [ 1, 2 ] )
			->and( $result['rules'][1]['target'] )->toBe( '/ende/' )
			->and( $result['rules'][2]['target'] )->toBe( '/ende/?utm=x' )
			->and( $result['rules'][3]['target'] )->toBe( '/neu/' );
	}
);

it(
	'warns that other rules become chains',
	function () {
		$rules = redirects_test_rules(
			[
				1 => [ '/a/', '/neu/' ],
				2 => [ '/b/', '/neu/' ],
			]
		);
		$rule  = redirects_test_rule( '/neu/', '/ende/' );

		expect( trafficflow_redirects_warnings( $rule, $rules, 0, fn( $path ) => [ 'code' => 200, 'location' => '' ], fn( $path ) => false ) )
			->toBe( [ '2 rules (#1, #2) redirect to /neu/, so they become chains. «Save and update» points them straight to /ende/.' ] );
	}
);

it(
	'counts whole days between two days',
	function () {
		expect( trafficflow_redirects_days_between( '2026-12-17', '2027-03-17' ) )->toBe( 90 )
			->and( trafficflow_redirects_days_between( '2026-12-17', '2026-12-17' ) )->toBe( 0 )
			->and( trafficflow_redirects_days_between( 'never', '2026-12-17' ) )->toBeNull();
	}
);

dataset(
	'unused',
	[
		'never used'                  => [ [], true ],
		'used 90 days ago'            => [ [ 'last_used' => '2026-12-17' ], true ],
		'used 89 days ago'            => [ [ 'last_used' => '2026-12-18' ], false ],
		'never used, added long ago'  => [ [ 'created' => '2026-01-01' ], true ],
		'never used, added this week' => [ [ 'created' => '2027-03-10' ], false ],
		'a broken day counts as used' => [ [ 'last_used' => 'gestern' ], false ],
	]
);

it(
	'finds rules no visitor used for some days, but not rules added in that time',
	fn( array $fields, bool $unused ) => expect( trafficflow_redirects_is_unused( $fields, 90, '2027-03-17' ) )->toBe( $unused )
)->with( 'unused' );

it(
	'counts the days «Last used» has counted',
	function () {
		expect( trafficflow_redirects_counted_days( [ 'since' => '2026-12-17' ], '2027-03-17' ) )->toBe( 90 )
			->and( trafficflow_redirects_counted_days( false, '2027-03-17' ) )->toBe( 0 )
			->and( trafficflow_redirects_counted_days( [ 'since' => '2027-04-01' ], '2027-03-17' ) )->toBe( 0 );
	}
);

it(
	'lists only rules with a problem, or only unused rules',
	function () {
		$rules = redirects_test_rules(
			[
				1 => [ '/a/', '/x/' ],
				2 => [ '/b/', '/x/' ],
				3 => [ '/c/', '/x/' ],
			],
			[
				1 => [
					'problem'   => 'Chain: …',
					'last_used' => '2027-03-16',
				],
				2 => [ 'last_used' => '2026-11-01' ],
				3 => [ 'last_used' => '' ],
			]
		);
		$ids   = fn( array $args ): array => array_column( trafficflow_redirects_list_rules( $rules, $args ), 'id' );

		expect( $ids( [ 'view' => 'problems' ] ) )->toBe( [ 1 ] )
			->and(
				$ids(
					[
						'unused' => 90,
						'today'  => '2027-03-17',
					]
				)
			)->toBe( [ 3, 2 ] );
	}
);

it(
	'tells what to do with a source that holds ? or #',
	function () {
		$rules  = redirects_test_rules(
			[
				1 => [ '/alt/?Itemid=5', '/x/' ],
				2 => [ '/frei/?a=1', '/x/' ],
				3 => [ '/?page_id=3', '/x/' ],
				4 => [ '/alt/', '/y/' ],
			]
		);
		$detail = array_column( trafficflow_redirects_audit( $rules ), 'detail', 'id' );

		expect( $detail[1] )->toBe( 'The source contains ? or #, a request path never does. Rule #4 already redirects /alt/. Delete this rule.' )
			->and( $detail[2] )->toBe( 'The source contains ? or #, a request path never does. Save the source as /frei/. Parameters in the visitor\'s link are passed on automatically.' )
			->and( $detail[3] )->toBe( 'The source contains ? or #, a request path never does. The homepage is never redirected. Delete this rule.' );
	}
);

it(
	'finds chains and loops that start at a pattern, but not where the target uses $1',
	function () {
		$rules = redirects_test_rules(
			[
				1 => [ '#^/tag/.*$#', '/blog/' ],
				2 => [ '/blog/', '/ratgeber/' ],
				3 => [ '#^/kat/(.*)$#', '/blog/$1' ],
				4 => [ '#^/schleife/.*$#', '/kreis/' ],
				5 => [ '/kreis/', '/schleife/x/' ],
			],
			[
				1 => [ 'regex' => true ],
				3 => [ 'regex' => true ],
				4 => [ 'regex' => true ],
			]
		);
		$found = array_map( static fn( array $p ): string => $p['id'] . ' ' . $p['problem'], trafficflow_redirects_audit( $rules ) );

		expect( $found )->toBe( [ '1 chain', '4 loop', '5 loop' ] );
	}
);

it(
	'asks the site once per end of a chain, reports missing and moved targets, and lists answers that say nothing',
	function () {
		$rules   = redirects_test_rules(
			[
				1 => [ '/a/', '/weg/' ],
				2 => [ '/b/', '/c/' ],
				3 => [ '/c/', '/weg/' ],
				4 => [ '/d/', '/umgezogen/' ],
				5 => [ '/e/', 'https://example.org/weg/' ],
				6 => [ '/f/', '/ok/' ],
				7 => [ '/g/', '' ],
				8 => [ '/h/', '/weg/' ],
				9 => [ '/i/', '/geschuetzt/' ],
			],
			[
				7 => [ 'status' => 410 ],
				8 => [ 'enabled' => false ],
			]
		);
		$asked   = [];
		$answers = [
			'/weg/'      => [
				'code'     => 404,
				'location' => '',
			],
			'/umgezogen/' => [
				'code'     => 301,
				'location' => '/neu/',
			],
			'/geschuetzt/' => [
				'code'     => 401,
				'location' => '',
			],
		];
		$found   = trafficflow_redirects_audit_targets(
			$rules,
			function ( string $path ) use ( &$asked, $answers ) {
				$asked[] = $path;
				return $answers[ $path ] ?? [
					'code'     => 200,
					'location' => '',
				];
			}
		);

		expect( array_map( static fn( array $p ): string => $p['id'] . ' ' . $p['problem'], $found['problems'] ) )->toBe( [ '1 target missing', '2 target missing', '3 target missing', '4 target redirects' ] )
			->and( $found['problems'][3]['detail'] )->toBe( 'The site redirects /umgezogen/ to /neu/. Check that page, then point this rule at it.' )
			->and( $found['unchecked'] )->toBe( [ '/geschuetzt/' => 401 ] )
			->and( $asked )->toBe( [ '/weg/', '/umgezogen/', '/ok/', '/geschuetzt/' ] );
	}
);

it(
	'points chains at their end and keeps the query string a visitor arrives with',
	function () {
		$rules = redirects_test_rules(
			[
				1 => [ '/a/', '/b/?ref=alt' ],
				2 => [ '/b/', '/c/' ],
				3 => [ '/c/', '/ende/' ],
				4 => [ '/x/', '/c/' ],
			]
		);
		$plan  = trafficflow_redirects_plan_fix( $rules );

		expect( redirects_test_fix( $rules ) )->toBe( [ '1 target /b/?ref=alt → /ende/?ref=alt', '2 target /c/ → /ende/', '4 target /c/ → /ende/' ] )
			->and( $plan['changed'] )->toBe( 3 )
			->and( trafficflow_redirects_audit( $plan['rules'] ) )->toBe( [] );
	}
);

it(
	'saves a ? source as its path, then repairs the chain that makes, and leaves the rest to a person',
	function () {
		$rules = redirects_test_rules(
			[
				1 => [ '/alt/?Itemid=5', '/mitte/' ],
				2 => [ '/mitte/', '/ende/' ],
				3 => [ '/doppelt/?a=1', '/x/' ],
				4 => [ '/doppelt/', '/y/' ],
				5 => [ '/l1/', '/l2/' ],
				6 => [ '/l2/', '/l1/' ],
				7 => [ '/vor-gone/', '/gone/' ],
				8 => [ '/gone/', '' ],
				9 => [ '/aus/', '/mitte/' ],
			],
			[
				8 => [ 'status' => 410 ],
				9 => [ 'enabled' => false ],
			]
		);
		$plan  = trafficflow_redirects_plan_fix( $rules );

		expect( redirects_test_fix( $rules ) )->toBe(
			[
				'1 source /alt/?Itemid=5 → /alt/',
				'3 skip /doppelt/?a=1 → ',
				'1 target /mitte/ → /ende/',
				'5 skip /l2/ → ',
				'6 skip /l1/ → ',
				'7 skip /gone/ → ',
			]
		)
			->and( count( $plan['rules'] ) )->toBe( 9 )
			->and( $plan['rules'][9]['target'] )->toBe( '/mitte/' )
			->and( $plan['rules'][3]['source'] )->toBe( '/doppelt/?a=1' );
	}
);

it(
	'saves the day an imported rule was created',
	function () {
		$plan = trafficflow_redirects_plan_import( [ [ 'source' => '/neu-importiert/', 'target' => '/x/' ] ], [], 1, [], '2026-12-17' );

		expect( $plan['rules'][1]['created'] )->toBe( '2026-12-17' );
	}
);
