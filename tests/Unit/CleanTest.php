<?php

declare( strict_types=1 );

dataset(
	'pasted values',
	[
		'full URL of the first domain'   => [ 'https://www.example.ch/alte-seite', '/alte-seite/' ],
		'full URL of the second domain'  => [ 'http://example.de/alte-seite/', '/alte-seite/' ],
		'own domain without https'       => [ 'www.example.ch/alte-seite', '/alte-seite/' ],
		'own domain alone'               => [ 'https://example.ch', '/' ],
		'own domain with port and case'  => [ 'HTTPS://WWW.Example.CH:443/Alt', '/Alt/' ],
		'missing leading slash'          => [ 'alte-seite', '/alte-seite/' ],
		'double slashes'                 => [ '//alt//seite///', '//alt//seite///' ],
		'double slashes after the host'  => [ 'https://example.ch//alt//seite', '/alt/seite/' ],
		'double slashes in a path'       => [ '/alt//seite', '/alt/seite/' ],
		'file keeps its name'            => [ '/files/preise.pdf', '/files/preise.pdf' ],
		'query and fragment stay'        => [ 'https://example.ch/shop?seite=2#liste', '/shop/?seite=2#liste' ],
		'other domain stays'             => [ 'https://example.org/alt', 'https://example.org/alt' ],
		'protocol-relative other domain' => [ '//cdn.example.org/a.pdf', '//cdn.example.org/a.pdf' ],
		'pattern stays'                  => [ '#^/alt/(.*)$#', '#^/alt/(.*)$#' ],
		'old Joomla path stays a path'   => [ 'index.php/de/component/x', '/index.php/de/component/x/' ],
		'encoded characters stay'        => [ '/lexikon/%ef%bb%bfbeerenwachs', '/lexikon/%ef%bb%bfbeerenwachs/' ],
		'empty'                          => [ '', '' ],
	]
);

it(
	'saves a pasted value as a path on this site',
	fn( string $value, string $expected ) => expect( trafficflow_redirects_clean_path( $value, [ 'example.ch', 'example.de' ] ) )->toBe( $expected )
)->with( 'pasted values' );

it(
	'keeps $1 at the end of a pattern target',
	function () {
		expect( trafficflow_redirects_clean_path( 'https://www.example.ch/ratgeber/$1', [ 'example.ch' ], false ) )->toBe( '/ratgeber/$1' );
	}
);

it(
	'keeps patterns and encoded paths intact, removes control characters and invalid UTF-8',
	function () {
		expect( trafficflow_redirects_clean_input( "  #^/(?<slug>[a-z]+)(?<!x)$#\t" ) )->toBe( '#^/(?<slug>[a-z]+)(?<!x)$#' )
			->and( trafficflow_redirects_clean_input( "/lexikon/%ef%bb%bfbeerenwachs\n" ) )->toBe( '/lexikon/%ef%bb%bfbeerenwachs' )
			->and( trafficflow_redirects_clean_input( "/alt\xC3" ) )->toBe( '' );
	}
);

it(
	'refuses a source on another domain and a source with a query string or fragment',
	function () {
		$rule = fn( string $source ) => [
			'source'  => $source,
			'target'  => '/neu/',
			'status'  => 301,
			'regex'   => false,
			'enabled' => true,
		];

		expect( trafficflow_redirects_errors( $rule( 'https://example.org/alt' ), [] ) )->toBe( [ 'This address is on another domain. A rule matches paths on this site, on every domain it serves.' ] )
			->and( trafficflow_redirects_errors( $rule( '//example.org/alt' ), [] ) )->toHaveCount( 1 )
			->and( trafficflow_redirects_errors( $rule( '/alt/?Itemid=101' ), [] ) )->toBe( [ "A source matches the path only. Remove everything from the ? or # on. Parameters in the visitor's link, such as utm_source, are passed on automatically." ] )
			->and( trafficflow_redirects_errors( $rule( '/alt/#teil' ), [] ) )->toHaveCount( 1 );
	}
);

it(
	'matches an encoded request path to a rule saved with umlauts, and the other way round',
	function () {
		$compiled = trafficflow_redirects_compile(
			[
				1 => [
					'id'     => 1,
					'source' => '/produkt/emu-öl',
					'target' => '/neu/',
					'status' => 301,
				],
				2 => [
					'id'     => 2,
					'source' => '/lexikon/%ef%bb%bfbeerenwachs',
					'target' => '/lexikon/beerenwachs/',
					'status' => 301,
				],
			]
		);

		expect( trafficflow_redirects_match( '/produkt/emu-%C3%B6l', $compiled )['id'] ?? null )->toBe( 1 )
			->and( trafficflow_redirects_match( '/lexikon/%EF%BB%BFbeerenwachs/', $compiled )['id'] ?? null )->toBe( 2 );
	}
);
