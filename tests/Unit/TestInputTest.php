<?php

declare( strict_types=1 );

it( 'reads the path and query of an address to test', function ( string $value, array $expected ) {
	expect( trafficflow_redirects_test_input( $value, [ 'kingnature.ch', 'kingnature.de' ] ) )->toBe( $expected );
} )->with(
	[
		'path'              => [ '/produkt/alt/', [ 'path' => '/produkt/alt/', 'query' => '', 'error' => '' ] ],
		'no leading slash'  => [ 'produkt/alt', [ 'path' => '/produkt/alt', 'query' => '', 'error' => '' ] ],
		'own URL with www.' => [ 'https://www.kingnature.de/alt/?utm_source=x#top', [ 'path' => '/alt/', 'query' => 'utm_source=x', 'error' => '' ] ],
		'own host only'     => [ 'https://kingnature.ch', [ 'path' => '/', 'query' => '', 'error' => '' ] ],
		'spaces'            => [ "  /alt/ \n", [ 'path' => '/alt/', 'query' => '', 'error' => '' ] ],
		'empty'             => [ '   ', [ 'path' => '', 'query' => '', 'error' => 'empty' ] ],
		'pattern'           => [ '#^/alt/(.*)$#', [ 'path' => '', 'query' => '', 'error' => 'pattern' ] ],
		'other domain'      => [ 'https://example.com/alt/', [ 'path' => '', 'query' => '', 'error' => 'other_domain' ] ],
		'scheme-less other' => [ '//example.com/alt/', [ 'path' => '', 'query' => '', 'error' => 'other_domain' ] ],
		'domain, no scheme' => [ 'example.com/alt/', [ 'path' => '', 'query' => '', 'error' => 'other_domain' ] ],
	]
);

it( 'follows the hops of a tested path and fills in $1', function () {
	$compiled = trafficflow_redirects_compile(
		[
			1 => [ 'source' => '/a/', 'target' => '/b/x/', 'status' => 301, 'regex' => false ],
			2 => [ 'source' => '#^/b/(.*)$#', 'target' => '/c/$1', 'status' => 302, 'regex' => true ],
		]
	);
	$trace    = trafficflow_redirects_follow( '/a/', $compiled );
	expect( array_column( $trace['hops'], 'target' ) )->toBe( [ '/b/x/', '/c/x/' ] );
	expect( $trace['loop'] )->toBeFalse();
} );
