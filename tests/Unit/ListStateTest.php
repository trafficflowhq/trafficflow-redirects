<?php

declare( strict_types=1 );

it(
	'keeps search, filters, sorting and page of the list, sanitized, the search text as typed',
	function () {
		$args = trafficflow_redirects_list_args(
			[
				'page'                         => 'trafficflow-redirects',
				's'                            => " /alt\\'s <b>x</b> ",
				'paged'                        => '3',
				'orderby'                      => 'Source',
				'order'                        => 'desc',
				'status'                       => '410',
				'edit'                         => '7',
				'trafficflow_redirects_action' => 'delete',
				'_wpnonce'                     => 'abc',
			]
		);

		expect( $args )->toBe(
			[
				's'       => "/alt's <b>x</b>",
				'paged'   => 3,
				'orderby' => 'source',
				'order'   => 'desc',
				'status'  => '410',
			]
		);
	}
);

it(
	'drops empty values, page 1 and arrays',
	function () {
		expect( trafficflow_redirects_list_args( [ 's' => '', 'paged' => '1', 'view' => [ 'x' ] ] ) )->toBe( [] );
	}
);

it(
	'names a notice for each action and none for an unknown code',
	function () {
		expect( trafficflow_redirects_notice_text( 'added' ) )->toBe( 'Redirect added.' )
			->and( trafficflow_redirects_notice_text( 'updated' ) )->toBe( 'Redirect updated.' )
			->and( trafficflow_redirects_notice_text( 'deleted' ) )->toBe( 'Redirect deleted.' )
			->and( trafficflow_redirects_notice_text( '<script>' ) )->toBe( '' );
	}
);

it(
	'keeps %xx and pattern characters in a search',
	function () {
		expect( trafficflow_redirects_list_args( [ 's' => 'emu-%C3%B6l' ] ) )->toBe( [ 's' => 'emu-%C3%B6l' ] )
			->and( trafficflow_redirects_list_args( [ 's' => '<script>' ] ) )->toBe( [ 's' => '<script>' ] );
	}
);
