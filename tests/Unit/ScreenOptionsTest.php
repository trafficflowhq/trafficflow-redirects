<?php

declare( strict_types=1 );

it(
	'accepts 1 to 999 rules per page and keeps the saved number for anything else',
	function ( $typed, $expected ) {
		expect( trafficflow_redirects_per_page( $typed ) )->toBe( $expected );
	}
)->with(
	[
		'default'      => [ '50', 50 ],
		'one'          => [ '1', 1 ],
		'most'         => [ '999', 999 ],
		'spaces'       => [ ' 100 ', 100 ],
		'number'       => [ 200, 200 ],
		'zero'         => [ '0', null ],
		'too many'     => [ '1000', null ],
		'negative'     => [ '-5', null ],
		'decimal'      => [ '2.5', null ],
		'text'         => [ 'all', null ],
		'empty'        => [ '', null ],
		'array'        => [ [ '50' ], null ],
	]
);

it(
	'saves a valid number from Screen Options and nothing for an invalid one',
	function () {
		expect( trafficflow_redirects_save_per_page( false, TRAFFICFLOW_REDIRECTS_PER_PAGE_OPTION, '25' ) )->toBe( 25 )
			->and( trafficflow_redirects_save_per_page( false, TRAFFICFLOW_REDIRECTS_PER_PAGE_OPTION, '0' ) )->toBeFalse();
	}
);

it(
	'lets Screen Options hide every column but the checkbox and Source',
	function () {
		expect( array_keys( trafficflow_redirects_screen_columns() ) )->toBe( [ 'target', 'status', 'type', 'last_used', 'active' ] )
			->and( trafficflow_redirects_hidden_columns( [ 'last_used', 'source', 'cb', 'type', 'unknown' ] ) )->toBe( [ 'type', 'last_used' ] )
			->and( trafficflow_redirects_hidden_columns( 'last_used' ) )->toBe( [] )
			->and( trafficflow_redirects_hidden_columns( null ) )->toBe( [] );
	}
);
