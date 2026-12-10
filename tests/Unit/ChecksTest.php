<?php

declare( strict_types=1 );

/**
 * A rule as the form sends it.
 *
 * @param string $source Source.
 * @param string $target Target.
 * @param int    $status Status.
 * @param bool   $regex  Regex.
 * @return array<string, mixed>
 */
function redirects_test_rule( string $source, string $target, int $status = 301, bool $regex = false ): array {
	return [
		'source'  => $source,
		'target'  => $target,
		'status'  => $status,
		'regex'   => $regex,
		'enabled' => true,
	];
}

/**
 * Stored rules keyed by ID, each with its ID.
 *
 * @param array<int, array<string, mixed>> $rules Rules keyed by ID.
 * @return array<int, array<string, mixed>>
 */
function redirects_test_store( array $rules ): array {
	foreach ( $rules as $id => $rule ) {
		$rules[ $id ]['id'] = $id;
	}
	return $rules;
}

dataset(
	'broken rules',
	[
		'empty source'                 => [ redirects_test_rule( '', '/neu/' ), 'Enter a source path.' ],
		'empty target with 301'        => [ redirects_test_rule( '/alt/', '' ), 'Enter a target, or choose 410 Gone.' ],
		'empty target with 302'        => [ redirects_test_rule( '/alt/', '', 302 ), 'Enter a target, or choose 410 Gone.' ],
		'empty target with 307'        => [ redirects_test_rule( '/alt/', '', 307 ), 'Enter a target, or choose 410 Gone.' ],
		'unknown status'               => [ redirects_test_rule( '/alt/', '/neu/', 200 ), 'Choose a status: 301, 302, 307 or 410.' ],
		'broken pattern'               => [ redirects_test_rule( '#^/alt/(.*$#', '/neu/$1', 301, true ), 'This pattern is not valid. Wrap it in # and check the brackets, for example #^/old/(.*)$#.' ],
		'pattern without delimiters'   => [ redirects_test_rule( '^/alt/.*$', '/neu/', 301, true ), 'This pattern is not valid. Wrap it in # and check the brackets, for example #^/old/(.*)$#.' ],
		'pattern without the tick'     => [ redirects_test_rule( '#^/alt/.*$#', '/neu/' ), 'This looks like a pattern. Tick Regex, or enter a plain path.' ],
		'homepage'                     => [ redirects_test_rule( '/', '/neu/' ), 'The homepage cannot be redirected.' ],
		'source is the target'         => [ redirects_test_rule( '/alt', '/alt/' ), 'Source and target are the same.' ],
		'pattern catches its target'   => [ redirects_test_rule( '#^/blog/(.*)$#', '/blog/neu/$1', 301, true ), 'The target matches this pattern again, so visitors would loop.' ],
	]
);

it(
	'refuses a rule that cannot work',
	fn( array $rule, string $message ) => expect( trafficflow_redirects_errors( $rule, [] ) )->toBe( [ $message ] )
)->with( 'broken rules' );

it(
	'saves a 410 without a target, and valid paths and patterns',
	function () {
		expect( trafficflow_redirects_errors( redirects_test_rule( '/weg/', '', 410 ), [] ) )->toBe( [] )
			->and( trafficflow_redirects_errors( redirects_test_rule( '/alt/', '/neu/' ), [] ) )->toBe( [] )
			->and( trafficflow_redirects_errors( redirects_test_rule( '#^/blog/(.*)$#', '/ratgeber/$1', 301, true ), [] ) )->toBe( [] )
			->and( trafficflow_redirects_errors( redirects_test_rule( '/alt/', 'https://example.org/alt/' ), [] ) )->toBe( [] );
	}
);

it(
	'refuses a second rule for the same path, with or without trailing slash, but not the rule itself',
	function () {
		$rules = redirects_test_store( [ 7 => redirects_test_rule( '/alt', '/neu/' ) ] );

		expect( trafficflow_redirects_errors( redirects_test_rule( '/alt/', '/anders/' ), $rules ) )->toBe( [ 'Rule #7 already redirects this path.' ] )
			->and( trafficflow_redirects_errors( redirects_test_rule( '/alt/', '/anders/' ), $rules, 7 ) )->toBe( [] );
	}
);

it(
	'refuses the same pattern twice',
	function () {
		$rules = redirects_test_store( [ 3 => redirects_test_rule( '#^/tag/.*$#', '/ratgeber/', 301, true ) ] );

		expect( trafficflow_redirects_errors( redirects_test_rule( '#^/tag/.*$#', '/blog/', 301, true ), $rules ) )->toBe( [ 'Rule #3 already redirects this path.' ] );
	}
);

it(
	'refuses a loop of two rules and of three rules',
	function () {
		$two   = redirects_test_store( [ 4 => redirects_test_rule( '/b/', '/a/' ) ] );
		$three = redirects_test_store(
			[
				4 => redirects_test_rule( '/b/', '/c/' ),
				5 => redirects_test_rule( '/c/', '/a/' ),
			]
		);

		expect( trafficflow_redirects_errors( redirects_test_rule( '/a/', '/b/' ), $two ) )->toBe( [ 'Loop: rule #4 sends visitors back to this path.' ] )
			->and( trafficflow_redirects_errors( redirects_test_rule( '/a/', '/b/' ), $three ) )->toBe( [ 'Loop: rule #5 sends visitors back to this path.' ] );
	}
);

it(
	'refuses a loop through a pattern rule',
	function () {
		$rules = redirects_test_store( [ 9 => redirects_test_rule( '#^/b/(.*)$#', '/a/$1', 301, true ) ] );

		expect( trafficflow_redirects_errors( redirects_test_rule( '/a/x', '/b/x' ), $rules ) )->toBe( [ 'Loop: rule #9 sends visitors back to this path.' ] );
	}
);

it(
	'refuses a target that ends in a loop of other rules',
	function () {
		$rules = redirects_test_store(
			[
				1 => redirects_test_rule( '/x/', '/y/' ),
				2 => redirects_test_rule( '/y/', '/x/' ),
			]
		);

		expect( trafficflow_redirects_errors( redirects_test_rule( '/a/', '/x/' ), $rules ) )->toBe( [ 'The target ends in a redirect loop between rules #1, #2. Fix those rules first.' ] );
	}
);

it(
	'allows a chain and a target that a 410 rule ends',
	function () {
		$rules = redirects_test_store(
			[
				1 => redirects_test_rule( '/b/', '/c/' ),
				2 => redirects_test_rule( '/c/', '', 410 ),
			]
		);

		expect( trafficflow_redirects_errors( redirects_test_rule( '/a/', '/b/' ), $rules ) )->toBe( [] );
	}
);

it(
	'matches exact paths before patterns, fills in $1 and never the homepage',
	function () {
		$compiled = trafficflow_redirects_compile(
			redirects_test_store(
				[
					1 => redirects_test_rule( '#^/blog/(.*)$#', '/ratgeber/$1', 301, true ),
					2 => redirects_test_rule( '/blog/spezial/', '/aktion/', 302 ),
					3 => redirects_test_rule( '#^/.*$#', '/alles/', 301, true ),
				]
			)
		);

		expect( trafficflow_redirects_match( '/blog/spezial', $compiled ) )->toBe(
			[
				'id'     => 2,
				'target' => '/aktion/',
				'status' => 302,
			]
		)->and( trafficflow_redirects_match( '/blog/hund/', $compiled ) )->toBe(
			[
				'id'     => 1,
				'target' => '/ratgeber/hund/',
				'status' => 301,
			]
		)->and( trafficflow_redirects_match( '/', $compiled ) )->toBeNull();
	}
);

it(
	'leaves a broken stored pattern out of the lookup',
	function () {
		$compiled = trafficflow_redirects_compile( redirects_test_store( [ 1 => redirects_test_rule( '#^/alt/(.*$#', '/neu/', 301, true ) ] ) );

		expect( $compiled['regex'] )->toBe( [] )
			->and( trafficflow_redirects_match( '/alt/x', $compiled ) )->toBeNull();
	}
);

it(
	'follows a chain to its end and stops at external targets',
	function () {
		$compiled = trafficflow_redirects_compile(
			redirects_test_store(
				[
					1 => redirects_test_rule( '/a/', '/b/' ),
					2 => redirects_test_rule( '/b/', 'https://example.org/' ),
				]
			)
		);

		$path = trafficflow_redirects_follow( '/a', $compiled );

		expect( array_column( $path['hops'], 'id' ) )->toBe( [ 1, 2 ] )
			->and( $path['loop'] )->toBeFalse();
	}
);
