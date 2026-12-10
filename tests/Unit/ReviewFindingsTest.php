<?php

declare( strict_types=1 );

it( 'treats an address of another domain without https:// as another domain', function ( string $value, string $expected ) {
	expect( trafficflow_redirects_clean_path( $value, [ 'kingnature.ch' ] ) )->toBe( $expected );
} )->with(
	[
		'other domain'          => [ 'kingnature.de/alt', 'https://kingnature.de/alt' ],
		'other domain with www' => [ 'www.example.com/a/b?x=1', 'https://www.example.com/a/b?x=1' ],
		'own domain'            => [ 'www.kingnature.ch/alt', '/alt/' ],
		'own domain with port'  => [ 'kingnature.ch:8080/alt', '/alt/' ],
		'file, not a domain'    => [ 'index.php/de/alt', '/index.php/de/alt/' ],
		'html file'             => [ 'old.html', '/old.html' ],
		'plain path'            => [ 'produkt/alt', '/produkt/alt/' ],
	]
);

it( 'refuses a source on another domain typed without https://', function () {
	$rule = [
		'source'  => trafficflow_redirects_clean_path( 'kingnature.de/alt', [ 'kingnature.ch' ] ),
		'target'  => '/neu/',
		'status'  => 301,
		'regex'   => false,
		'enabled' => true,
	];
	expect( trafficflow_redirects_errors( $rule, [] ) )->toBe( [ 'This address is on another domain. A rule matches paths on this site, on every domain it serves.' ] );
} );

it( 'warns in «Test a URL» about another domain typed without https://', function () {
	expect( trafficflow_redirects_test_input( 'example.com/alt/', [ 'kingnature.ch' ] )['error'] )->toBe( 'other_domain' );
} );

it( 'encodes a path as a browser sends it, and only once', function () {
	expect( trafficflow_redirects_request_path( '/produkt/emu-öl mit duft' ) )->toBe( '/produkt/emu-%C3%B6l%20mit%20duft' );
	expect( trafficflow_redirects_request_path( '/produkt/emu-%C3%B6l' ) )->toBe( '/produkt/emu-%C3%B6l' );
} );

it( 'matches patterns against the path as the browser sends it, like the site', function () {
	$compiled = trafficflow_redirects_compile(
		[
			1 => [ 'source' => '#^/alt/emu-%C3%B6l/(.*)$#', 'target' => '/neu/$1', 'status' => 301, 'regex' => true ],
			2 => [ 'source' => '#^/alt/ö/$#', 'target' => '/nie/', 'status' => 301, 'regex' => true ],
		]
	);
	expect( array_column( trafficflow_redirects_follow( '/alt/emu-öl/x/', $compiled )['hops'], 'target' ) )->toBe( [ '/neu/x/' ] );
	expect( trafficflow_redirects_follow( '/alt/ö/', $compiled )['hops'] )->toBe( [] );
} );

it( 'keeps %xx and backslashes in a search', function () {
	expect( trafficflow_redirects_list_args( [ 's' => 'emu-%C3%B6l' ] ) )->toBe( [ 's' => 'emu-%C3%B6l' ] );
	expect( trafficflow_redirects_list_args( [ 's' => '<script>' ] ) )->toBe( [ 's' => '<script>' ] );
} );
