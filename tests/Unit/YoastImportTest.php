<?php

declare( strict_types=1 );

/**
 * Run the Yoast import against the given Yoast data and stored rules.
 *
 * @param array<int, array<string, mixed>> $base     Records of the Yoast redirect manager.
 * @param array<int, array<string, mixed>> $per_post Records stored on posts.
 * @param array<int, array<string, mixed>> $rules    Rules already stored.
 * @return array{result: array{imported: int, skipped: int}, saved: array}
 */
function redirects_test_import( array $base, array $per_post = [], array $rules = [] ): array {
	$GLOBALS['wpdb'] = new class( array_map( 'serialize', $per_post ) ) {
		public string $postmeta = 'wp_postmeta';

		public function __construct( private array $values ) {}

		public function get_col( string $query ): array {
			return $this->values;
		}
	};

	$GLOBALS['redirects_test']['options'] = [
		'wpseo-premium-redirects-base' => $base,
		'trafficflow_redirects'                 => [
			'next_id' => count( $rules ) + 1,
			'rules'   => $rules,
		],
	];

	$result = trafficflow_redirects_import_from_yoast();

	return [
		'result' => $result,
		'saved'  => $GLOBALS['redirects_test']['options']['trafficflow_redirects'],
	];
}

it(
	'imports plain redirects with a trailing slash on the target',
	function () {
		$run = redirects_test_import(
			[
				[
					'origin' => 'alt/seite',
					'url'    => 'neu/seite',
					'type'   => 301,
					'format' => 'plain',
				],
			]
		);

		expect( $run['result'] )->toBe(
			[
				'imported' => 1,
				'skipped'  => 0,
			]
		)->and( $run['saved']['rules'][1] )->toBe(
			[
				'source'  => '/alt/seite',
				'target'  => '/neu/seite/',
				'status'  => 301,
				'regex'   => false,
				'enabled' => true,
				'id'      => 1,
			]
		)->and( $run['saved']['next_id'] )->toBe( 2 );
	}
);

it(
	'imports a 410 without a target and a regex as an anchored pattern',
	function () {
		$run = redirects_test_import(
			[
				[
					'origin' => '/weg',
					'url'    => '',
					'type'   => 410,
				],
				[
					'origin' => 'blog/(.*)',
					'url'    => '/ratgeber/$1',
					'type'   => 301,
					'format' => 'regex',
				],
			]
		);

		expect( $run['saved']['rules'][1] )->toMatchArray(
			[
				'source' => '/weg',
				'target' => '',
				'status' => 410,
			]
		)->and( $run['saved']['rules'][2] )->toMatchArray(
			[
				'source' => '#^/blog/(.*)$#',
				'target' => '/ratgeber/$1',
				'regex'  => true,
			]
		);
	}
);

it(
	'also imports the redirects Yoast stored on posts',
	function () {
		$run = redirects_test_import(
			[],
			[
				[
					'origin' => '/produkt-alt',
					'target' => '/produkt-neu',
					'type'   => 302,
				],
			]
		);

		expect( $run['saved']['rules'][1] )->toMatchArray(
			[
				'source' => '/produkt-alt',
				'target' => '/produkt-neu/',
				'status' => 302,
			]
		);
	}
);

it(
	'skips sources that already have a rule, foreign hosts, the home page and loops',
	function () {
		$run = redirects_test_import(
			[
				[
					'origin' => '/alt/',
					'url'    => '/anders/',
				],
				[
					'origin' => 'https://example.com/fremd',
					'url'    => '/x/',
				],
				[
					'origin' => '/',
					'url'    => '/x/',
				],
				[
					'origin' => '/schleife',
					'url'    => '/schleife/',
				],
				[
					'origin' => 'https://www.example.ch/eigen',
					'url'    => '/x/',
				],
			],
			[],
			[
				1 => [
					'source'  => '/alt',
					'target'  => '/neu/',
					'status'  => 301,
					'regex'   => false,
					'enabled' => true,
					'id'      => 1,
				],
			]
		);

		expect( $run['result'] )->toBe(
			[
				'imported' => 1,
				'skipped'  => 1,
			]
		)->and( array_column( $run['saved']['rules'], 'source' ) )->toBe( [ '/alt', '/eigen' ] );
	}
);
