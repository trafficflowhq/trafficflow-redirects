<?php

declare( strict_types=1 );

it(
	'opens the admin page for manage_options unless a site names another capability',
	function () {
		expect( trafficflow_redirects_capability() )->toBe( 'manage_options' );

		$GLOBALS['redirects_test']['filters']['trafficflow_redirects_capability'] = fn() => 'manage_seo';
		expect( trafficflow_redirects_capability() )->toBe( 'manage_seo' );

		$GLOBALS['redirects_test']['filters']['trafficflow_redirects_capability'] = fn() => '';
		expect( trafficflow_redirects_capability() )->toBe( 'manage_options' );

		$GLOBALS['redirects_test']['filters']['trafficflow_redirects_capability'] = fn() => [ 'manage_seo' ];
		expect( trafficflow_redirects_capability() )->toBe( 'manage_options' );
	}
);
