<?php
/**
 * Redirects on the front end of the wp-env site, on both domains, with WooCommerce and Polylang.
 *
 * @package TrafficFlowRedirects
 */

declare( strict_types=1 );

beforeAll(
	function () {
		tfi_rules(
			[
				[ 'source' => '/alt/', 'target' => '/product/emu-oel/', 'status' => 301 ],
				[ 'source' => '/weg/', 'target' => '', 'status' => 410 ],
				[ 'source' => '#^/kategorie/(.*)$#', 'target' => '/neu/$1', 'status' => 301, 'regex' => true ],
				[ 'source' => '/aus/', 'target' => '/kontakt/', 'status' => 301, 'enabled' => false ],
				[ 'source' => '/produkt/emu-öl', 'target' => '/product/emu-oel/', 'status' => 301 ],
				[ 'source' => '/mit-query/', 'target' => '/kontakt/?ref=a', 'status' => 301 ],
				[ 'source' => '/extern/', 'target' => 'https://example.com/', 'status' => 307 ],
				[ 'source' => '/ohne-flag/', 'target' => '/kontakt/', 'status' => 302, 'enabled' => null ],
				[ 'source' => '/en/old-oil/', 'target' => '/en/product/emu-oil/', 'status' => 301 ],
				[ 'source' => '/lexikon/%ef%bb%bfbeerenwachs', 'target' => '/kontakt/', 'status' => 301 ],
			]
		);
	}
);

it(
	'redirects a path with its status and the plugin header, on both domains',
	function ( string $site ) {
		$response = tfi_request( $site . '/alt/' );

		expect( $response['status'] )->toBe( 301 )
			->and( $response['headers']['location'] )->toBe( '/product/emu-oel/' )
			->and( $response['headers']['x-trafficflow-redirect'] )->toBe( 'redirect' );
	}
)->with( [ 'first domain' => TFI_SITE, 'second domain' => TFI_OTHER ] );

it(
	'matches with or without the trailing slash',
	function () {
		expect( tfi_request( TFI_SITE . '/alt' )['headers']['location'] ?? '' )->toBe( '/product/emu-oel/' );
	}
);

it(
	'keeps the visitor\'s query string, such as utm_source',
	function () {
		expect( tfi_request( TFI_SITE . '/alt/?utm_source=x&gclid=1' )['headers']['location'] ?? '' )->toBe( '/product/emu-oel/?utm_source=x&gclid=1' );
	}
);

it(
	'keeps the target\'s own query string instead of the visitor\'s',
	function () {
		expect( tfi_request( TFI_SITE . '/mit-query/?utm_source=x' )['headers']['location'] ?? '' )->toBe( '/kontakt/?ref=a' );
	}
);

it(
	'answers 410 Gone for a rule without target',
	function () {
		$response = tfi_request( TFI_SITE . '/weg/' );

		expect( $response['status'] )->toBe( 410 )
			->and( $response['headers']['x-trafficflow-redirect'] )->toBe( 'gone' )
			->and( $response['headers'] )->not->toHaveKey( 'location' );
	}
);

it(
	'fills in $1 of a pattern',
	function () {
		expect( tfi_request( TFI_SITE . '/kategorie/a/b' )['headers']['location'] ?? '' )->toBe( '/neu/a/b' );
	}
);

it(
	'sends 302 and 307 as stored, also to another domain',
	function () {
		expect( tfi_request( TFI_SITE . '/ohne-flag/' )['status'] )->toBe( 302 );

		$external = tfi_request( TFI_SITE . '/extern/' );
		expect( $external['status'] )->toBe( 307 )
			->and( $external['headers']['location'] )->toBe( 'https://example.com/' );
	}
);

it(
	'leaves a switched-off rule alone',
	function () {
		$response = tfi_request( TFI_SITE . '/aus/' );

		expect( $response['status'] )->toBe( 404 )
			->and( $response['headers'] )->not->toHaveKey( 'x-trafficflow-redirect' );
	}
);

it(
	'treats a rule stored without the enabled flag as active',
	function () {
		expect( tfi_request( TFI_SITE . '/ohne-flag/' )['headers']['x-trafficflow-redirect'] ?? '' )->toBe( 'redirect' );
	}
);

it(
	'matches the encoded request to a rule saved with umlauts or encoded characters',
	function ( string $path ) {
		expect( tfi_request( TFI_SITE . $path )['status'] )->toBe( 301 );
	}
)->with(
	[
		'umlaut'          => '/produkt/emu-%C3%B6l',
		'umlaut, slash'   => '/produkt/emu-%C3%B6l/',
		'encoded, upper'  => '/lexikon/%EF%BB%BFbeerenwachs/',
	]
);

it(
	'never redirects the homepage',
	function () {
		$response = tfi_request( TFI_SITE . '/' );

		expect( $response['status'] )->toBe( 200 )
			->and( $response['headers'] )->not->toHaveKey( 'x-trafficflow-redirect' );
	}
);

it(
	'leads to the WooCommerce product, in either language of Polylang',
	function ( string $from, string $to ) {
		$response = tfi_request( TFI_SITE . $from );
		expect( $response['headers']['location'] ?? '' )->toBe( $to );

		$page = tfi_request( TFI_SITE . $to );
		expect( $page['status'] )->toBe( 200 )
			->and( $page['body'] )->toContain( 'single-product' );
	}
)->with(
	[
		'German product'  => [ '/alt/', '/product/emu-oel/' ],
		'English product' => [ '/en/old-oil/', '/en/product/emu-oil/' ],
	]
);

it(
	'notes the day a rule redirected, and stores both options without autoload',
	function () {
		tfi_request( TFI_SITE . '/alt/' );
		tfi_request( TFI_SITE . '/alt/' );

		$used = json_decode( tfi_eval( 'echo wp_json_encode( get_option( "trafficflow_redirects_last_used" ) ), PHP_EOL;' ), true );
		expect( $used['rules']['1'] ?? '' )->toMatch( '/^\d{4}-\d{2}-\d{2}$/' )
			->and( $used['rules'] )->not->toHaveKey( '4' );

		$autoload = tfi_wp( 'option', 'list', '--search=trafficflow_redirects*', '--fields=option_name,autoload', '--format=json' );
		expect( array_column( json_decode( $autoload['out'], true ), 'autoload', 'option_name' ) )->toBe(
			[
				'trafficflow_redirects'           => 'off',
				'trafficflow_redirects_last_used' => 'off',
			]
		);
	}
);
