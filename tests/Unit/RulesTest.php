<?php

declare( strict_types=1 );

/**
 * Compile the given rules as if they were stored in the option.
 *
 * @param array<int, array<string, mixed>> $rules Stored rules.
 * @return array{exact: array, regex: array}
 */
function redirects_test_compile( array $rules ): array {
	$GLOBALS['redirects_test']['options']['trafficflow_redirects'] = [
		'next_id' => count( $rules ) + 1,
		'rules'   => $rules,
	];

	return trafficflow_redirects_compiled( true );
}

it(
	'compiles plain rules by path without trailing slash, and regex rules in order',
	function () {
		$compiled = redirects_test_compile(
			[
				1 => [
					'source'  => '/alt/',
					'target'  => '/neu/',
					'status'  => 301,
					'regex'   => false,
					'enabled' => true,
				],
				2 => [
					'source'  => '#^/blog/(.*)$#',
					'target'  => '/ratgeber/$1',
					'status'  => '302',
					'regex'   => true,
					'enabled' => true,
				],
				3 => [
					'source'  => '/weg',
					'target'  => '',
					'status'  => 410,
					'regex'   => false,
					'enabled' => true,
				],
			]
		);

		expect( $compiled['exact'] )->toBe(
			[
				'/alt' => [ '/neu/', 301, 1 ],
				'/weg' => [ '', 410, 3 ],
			]
		)->and( $compiled['regex'] )->toBe( [ [ '#^/blog/(.*)$#', '/ratgeber/$1', 302, 2 ] ] );
	}
);

it(
	'skips disabled rules but keeps rules stored without the enabled flag',
	function () {
		$compiled = redirects_test_compile(
			[
				1 => [
					'source'  => '/aus',
					'target'  => '/x/',
					'status'  => 301,
					'enabled' => false,
				],
				2 => [
					'source' => '/alt',
					'target' => '/neu/',
					'status' => 301,
				],
			]
		);

		expect( array_keys( $compiled['exact'] ) )->toBe( [ '/alt' ] );
	}
);

it(
	'starts empty when the option is missing or damaged',
	function () {
		$GLOBALS['redirects_test']['options']['trafficflow_redirects'] = 'kaputt';

		expect( trafficflow_redirects_data() )->toBe(
			[
				'next_id' => 1,
				'rules'   => [],
			]
		);
	}
);

it(
	'moves the rules of version 1.x once and keeps the old option',
	function () {
		$rules = [
			'next_id' => 2,
			'rules'   => [
				1 => [
					'source' => '/alt',
					'target' => '/neu/',
					'status' => 301,
				],
			],
		];
		$GLOBALS['redirects_test']['options']['kn_redirects'] = $rules;

		expect( trafficflow_redirects_data() )->toBe( $rules )
			->and( $GLOBALS['redirects_test']['options']['trafficflow_redirects'] )->toBe( $rules )
			->and( $GLOBALS['redirects_test']['options']['kn_redirects'] )->toBe( $rules );
	}
);

it(
	'ignores the old option once the new one exists',
	function () {
		$GLOBALS['redirects_test']['options']['kn_redirects']          = [
			'next_id' => 9,
			'rules'   => [],
		];
		$GLOBALS['redirects_test']['options']['trafficflow_redirects'] = [
			'next_id' => 1,
			'rules'   => [],
		];

		expect( trafficflow_redirects_data()['next_id'] )->toBe( 1 );
	}
);
