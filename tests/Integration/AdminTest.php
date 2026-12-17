<?php
/**
 * Tools → Redirects as an admin in the browser would use it: real logins, nonces from the forms, the redirect after a save.
 *
 * @package TrafficFlowRedirects
 */

declare( strict_types=1 );

beforeEach(
	function () {
		tfi_rules(
			[
				[ 'source' => '/alt/', 'target' => '/kontakt/', 'status' => 301 ],
				[ 'source' => '/produkt/emu-%C3%B6l', 'target' => '/product/emu-oel/', 'status' => 301 ],
				[ 'source' => '/aus/', 'target' => '/kontakt/', 'status' => 302, 'enabled' => false ],
				[ 'source' => '/ohne-flag/', 'target' => '/kontakt/', 'status' => 301, 'enabled' => null ],
			]
		);
	}
);

/**
 * Send the add or edit form as the panel shows it.
 *
 * @param array<string, string|int> $fields source, target, status and more.
 * @param string                    $query  Query string of the panel.
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function tfi_save( array $fields, string $query = '&panel=add' ): array {
	$panel = tfi_admin( $query )['body'];

	return tfi_admin(
		'',
		$fields + [
			'_wpnonce'                     => tfi_field( $panel, '_wpnonce' ),
			'trafficflow_redirects_action' => 'save',
			'id'                           => tfi_field( $panel, 'id' ),
			'status'                       => 301,
			'enabled'                      => 1,
		]
	);
}

it(
	'lists the rules for an admin and refuses an editor',
	function () {
		$page = tfi_admin();
		expect( $page['status'] )->toBe( 200 )
			->and( tfi_text( $page['body'] ) )->toContain( '/alt/' )
			->and( tfi_text( $page['body'] ) )->toContain( 'All (4)' );

		expect( tfi_admin( '', [], 'editor' )['status'] )->toBe( 403 );
	}
);

it(
	'opens the page to the role a site gives the capability',
	function () {
		tfi_wp( 'option', 'update', 'tf_test_redirects_capability', 'edit_others_pages' );

		try {
			$page = tfi_admin( '', [], 'editor' );
			expect( $page['status'] )->toBe( 200 )
				->and( tfi_text( $page['body'] ) )->toContain( '/alt/' );
		} finally {
			tfi_wp( 'option', 'delete', 'tf_test_redirects_capability' );
		}

		expect( tfi_admin( '', [], 'editor' )['status'] )->toBe( 403 );
	}
);

it(
	'saves a pasted full URL of either domain as a path, then sends the browser to the list',
	function () {
		$saved = tfi_save(
			[
				'source' => TFI_OTHER . '/zz-pasted',
				'target' => 'localhost:8888/kontakt',
			]
		);
		expect( $saved['status'] )->toBe( 302 );

		$list = tfi_text( tfi_follow( $saved )['body'] );
		expect( $list )->toContain( 'Saved as /zz-pasted/ → /kontakt/ (301).' );

		$rules = tfi_stored();
		expect( end( $rules ) )->toMatchArray(
			[
				'source'  => '/zz-pasted/',
				'target'  => '/kontakt/',
				'enabled' => true,
			]
		);
	}
);

it(
	'refuses a broken rule, saves nothing and shows the typed values again',
	function ( string $source, string $message ) {
		$response = tfi_save(
			[
				'source' => $source,
				'target' => '/kontakt/',
			]
		);

		expect( $response['status'] )->toBe( 200 )
			->and( tfi_text( $response['body'] ) )->toContain( 'Nothing was saved.' )
			->and( tfi_text( $response['body'] ) )->toContain( $message )
			->and( tfi_field( $response['body'], 'source' ) )->not->toBe( '' )
			->and( tfi_stored() )->toHaveCount( 4 );
	}
)->with(
	[
		'query string'              => [ '/zz-query/?Itemid=101', '?' ],
		'another domain, no scheme' => [ 'example.com/zz-other', 'This address is on another domain.' ],
		'path a rule redirects'     => [ '/alt/', '/alt/' ],
	]
);

it(
	'warns about a risky target, and saves it only with «Save anyway»',
	function () {
		$warned = tfi_save(
			[
				'source' => '/zz-risky/',
				'target' => '/gibt-es-nicht/',
			]
		);
		expect( $warned['status'] )->toBe( 200 )
			->and( tfi_text( $warned['body'] ) )->toContain( 'Check before saving.' )
			->and( tfi_stored() )->toHaveCount( 4 );

		// The primary button comes before «Save anyway», so Enter never confirms.
		expect( strpos( $warned['body'], 'button-primary' ) )->toBeLessThan( strpos( $warned['body'], 'name="confirm"' ) );

		preg_match( '/name="confirm" value="([^"]+)"/', $warned['body'], $confirm );
		$saved = tfi_save(
			[
				'source'  => '/zz-risky/',
				'target'  => '/gibt-es-nicht/',
				'confirm' => $confirm[1],
			]
		);
		expect( $saved['status'] )->toBe( 302 )
			->and( tfi_stored() )->toHaveCount( 5 );
	}
);

it(
	'shows a rule stored without the enabled flag as active in the edit panel',
	function () {
		expect( tfi_admin( '&edit=4' )['body'] )->toMatch( '/name="enabled" value="1"\s+checked/' );
	}
);

it(
	'switches a rule off and on from the list',
	function () {
		$list   = tfi_admin()['body'];
		$toggle = [
			'_wpnonce_toggle'              => tfi_field( $list, '_wpnonce_toggle' ),
			'trafficflow_redirects_action' => 'toggle',
			'id'                           => 1,
		];

		expect( tfi_text( tfi_follow( tfi_admin( '', $toggle ) )['body'] ) )->toContain( 'Redirect switched off. /alt/' )
			->and( tfi_stored()[1]['enabled'] )->toBeFalse();
		expect( tfi_text( tfi_follow( tfi_admin( '', $toggle ) )['body'] ) )->toContain( 'Redirect switched on. /alt/' )
			->and( tfi_stored()[1]['enabled'] )->toBeTrue();
	}
);

it(
	'enables and disables several rules at once, and deletes them only after the confirm screen',
	function () {
		$nonce = tfi_field( tfi_admin()['body'], '_wpnonce' );
		$bulk  = static function ( string $action ) use ( $nonce ): array {
			return tfi_admin( '&' . http_build_query( [ '_wpnonce' => $nonce, 'action' => $action, 'id' => [ 1, 2 ], 'bulk_apply' => 'top' ] ) );
		};

		$bulk( 'disable' );
		expect( array_column( tfi_stored(), 'enabled', 'id' ) )->toMatchArray( [ 1 => false, 2 => false ] );
		$bulk( 'enable' );
		expect( array_column( tfi_stored(), 'enabled', 'id' ) )->toMatchArray( [ 1 => true, 2 => true ] );

		$confirm = $bulk( 'delete' );
		expect( $confirm['status'] )->toBe( 200 )
			->and( tfi_stored() )->toHaveCount( 4 );

		$deleted = tfi_admin(
			'',
			[
				'_wpnonce'                     => tfi_field( $confirm['body'], '_wpnonce' ),
				'trafficflow_redirects_action' => 'bulk_delete',
				'id'                           => [ 1, 2 ],
			]
		);
		expect( $deleted['status'] )->toBe( 302 )
			->and( array_keys( tfi_stored() ) )->toBe( [ 3, 4 ] );
	}
);

it(
	'searches for encoded characters as typed',
	function () {
		$text = tfi_text( tfi_admin( '&s=' . rawurlencode( '%C3%B6' ) )['body'] );

		expect( $text )->toContain( '/produkt/emu-%C3%B6l' )
			->and( $text )->not->toContain( '/ohne-flag/' );
	}
);

it(
	'shows every hop of «Test a URL», with the query string kept',
	function () {
		$text = tfi_text( tfi_admin( '&panel=test&test=' . rawurlencode( '/produkt/emu-öl?utm_source=x' ) )['body'] );

		expect( $text )->toContain( '/produkt/emu-öl?utm_source=x → rule #2 (301) → /product/emu-oel/?utm_source=x' );
	}
);

it(
	'speaks German for a user with the de_DE locale',
	function () {
		tfi_wp( 'user', 'meta', 'update', 'admin', 'locale', 'de_DE' );
		try {
			$text = tfi_text( tfi_admin()['body'] );
		} finally {
			tfi_wp( 'user', 'meta', 'delete', 'admin', 'locale' );
		}

		expect( $text )->toContain( 'Weiterleitung hinzufügen' );
	}
);

it(
	'saves the rules per page of Screen Options per user and hides the columns a user unticked',
	function () {
		$page = tfi_admin()['body'];
		expect( $page )->toContain( 'id="last_used-hide"' )
			->and( $page )->not->toContain( 'id="source-hide"' )
			->and( $page )->toMatch( '/id="trafficflow_redirects_per_page"[^>]*value="20"/' );

		$apply = static function ( string $value ) use ( $page ): array {
			return tfi_admin(
				'',
				[
					'screenoptionnonce'    => tfi_field( $page, 'screenoptionnonce' ),
					'wp_screen_options'    => [
						'option' => 'trafficflow_redirects_per_page',
						'value'  => $value,
					],
					'screen-options-apply' => 'Apply',
				]
			);
		};
		$rows = static function (): int {
			return (int) preg_match_all( '/id="cb-select-\d+"/', tfi_admin()['body'] );
		};

		try {
			expect( $apply( '2' )['status'] )->toBe( 302 )
				->and( $rows() )->toBe( 2 );

			$apply( '0' );
			expect( $rows() )->toBe( 2 );

			tfi_wp( 'user', 'meta', 'update', 'admin', 'managetools_page_trafficflow-redirectscolumnshidden', '["last_used","source"]', '--format=json' );
			$list = tfi_admin()['body'];
			expect( $list )->toMatch( '/<th[^>]*id=[\'"]last_used[\'"][^>]*class=[\'"][^\'"]*\bhidden\b/' )
				->and( $list )->not->toMatch( '/<th[^>]*id=[\'"]source[\'"][^>]*class=[\'"][^\'"]*\bhidden\b/' );
		} finally {
			tfi_wp( 'user', 'meta', 'delete', 'admin', 'trafficflow_redirects_per_page' );
			tfi_wp( 'user', 'meta', 'delete', 'admin', 'managetools_page_trafficflow-redirectscolumnshidden' );
		}

		expect( $rows() )->toBe( 4 );
	}
);

it(
	'lists the rules with a problem in their own view, with the reason under the source',
	function () {
		tfi_rules(
			[
				[ 'source' => '/zz-a/', 'target' => '/zz-b/' ],
				[ 'source' => '/zz-b/', 'target' => '/kontakt/' ],
			]
		);

		$page = tfi_text( tfi_admin( '&view=problems' )['body'] );
		expect( $page )->toContain( 'Problems (1)' )
			->and( $page )->toContain( '/zz-a/ Chain: 2 redirects in a row (#1 → #2). Point this rule at /kontakt/.' )
			->and( $page )->toContain( '1 of 2 redirects' );
	}
);

it(
	'filters the rules no visitor used for 90 days, and says when «Last used» has counted fewer days',
	function () {
		$used = [
			'since' => gmdate( 'Y-m-d', strtotime( '-30 days' ) ),
			'rules' => [ 1 => gmdate( 'Y-m-d', strtotime( '-1 day' ) ) ],
		];
		tfi_wp( 'option', 'update', 'trafficflow_redirects_last_used', json_encode( $used ), '--format=json' );

		$body = tfi_admin( '&unused=90' )['body'];
		$page = tfi_text( $body );
		expect( $page )->toContain( '3 of 4 redirects' )
			->and( $page )->toContain( '«Last used» has counted visits for 30 days only, not 90' )
			->and( $body )->not->toContain( 'id="cb-select-1"' )
			->and( $body )->toContain( 'id="cb-select-2"' );
	}
);

it(
	'offers to point the rules that would become chains at the new target, keeping their query string',
	function () {
		tfi_rules(
			[
				[ 'source' => '/zz-a1/', 'target' => '/zz-mitte/' ],
				[ 'source' => '/zz-a2/', 'target' => '/zz-mitte/?utm_source=alt' ],
			]
		);

		$fields = [
			'source' => '/zz-mitte/',
			'target' => '/kontakt/',
		];
		$warned = tfi_save( $fields );
		expect( tfi_text( $warned['body'] ) )->toContain( '2 rules (#1, #2) redirect to /zz-mitte/, so they become chains.' )
			->and( $warned['body'] )->toContain( 'Save and update 2 rules' )
			->and( strpos( $warned['body'], 'button-primary' ) )->toBeLessThan( strpos( $warned['body'], 'name="update_inbound"' ) );

		preg_match( '/name="update_inbound" value="([^"]+)"/', $warned['body'], $update );
		$saved = tfi_save( $fields + [ 'update_inbound' => $update[1] ] );
		expect( $saved['status'] )->toBe( 302 )
			->and( tfi_text( tfi_follow( $saved )['body'] ) )->toContain( 'Redirect added. 2 other redirects now point straight to its target.' );

		$rules = tfi_stored();
		expect( $rules[1]['target'] )->toBe( '/kontakt/' )
			->and( $rules[2]['target'] )->toBe( '/kontakt/?utm_source=alt' )
			->and( $rules[3]['created'] )->toMatch( '/^\d{4}-\d{2}-\d{2}$/' );
	}
);
