<?php

declare( strict_types=1 );

/**
 * Warnings for a plain 301 rule, with the given answers of the site.
 *
 * @param string                           $source  Source.
 * @param string                           $target  Target.
 * @param array<int, array<string, mixed>> $rules   Stored rules.
 * @param array<string, mixed>|null        $answer  Answer of the site for the target.
 * @param string[]                         $content Paths with published content.
 * @return string[]
 */
function redirects_test_warnings( string $source, string $target, array $rules = [], ?array $answer = [ 'code' => 200, 'location' => '' ], array $content = [] ): array {
	foreach ( $rules as $id => $rule ) {
		$rules[ $id ] += [
			'id'      => $id,
			'status'  => 301,
			'regex'   => false,
			'enabled' => true,
		];
	}
	$rule = [
		'source'  => $source,
		'target'  => $target,
		'status'  => 301,
		'regex'   => false,
		'enabled' => true,
	];

	return trafficflow_redirects_warnings( $rule, $rules, 0, fn( $path ) => $answer, fn( $path ) => in_array( $path, $content, true ) );
}

it(
	'warns about a chain and names the end of it',
	function () {
		$rules = [
			4 => [
				'source' => '/b/',
				'target' => '/c/',
			],
			5 => [
				'source' => '/c/',
				'target' => '/d/',
			],
		];

		expect( redirects_test_warnings( '/a/', '/b/', $rules ) )->toBe( [ 'Chain: rule #4 redirects /b/ again to /d/. Point straight to /d/.' ] );
	}
);

it(
	'ignores a switched-off rule in the chain',
	function () {
		$rules = [
			4 => [
				'source'  => '/b/',
				'target'  => '/c/',
				'enabled' => false,
			],
		];

		expect( redirects_test_warnings( '/a/', '/b/', $rules ) )->toBe( [] );
	}
);

it(
	'warns when the chain ends in a 410',
	function () {
		$rules = [
			4 => [
				'source' => '/b/',
				'target' => '',
				'status' => 410,
			],
		];

		expect( redirects_test_warnings( '/a/', '/b/', $rules ) )->toBe( [ 'Rule #4 answers /b/ with 410 Gone. Choose 410 here too, or another target.' ] );
	}
);

it(
	'warns about a target the site answers with 404 or redirects itself',
	function () {
		expect( redirects_test_warnings( '/a/', '/fehlt/', [], [ 'code' => 404, 'location' => '' ] ) )->toBe( [ 'No published page found at /fehlt/ (the site answers 404).' ] )
			->and( redirects_test_warnings( '/a/', '/alt/', [], [ 'code' => 301, 'location' => '/neu/' ] ) )->toBe( [ 'The site redirects /alt/ to /neu/. Point straight to /neu/.' ] );
	}
);

it(
	'stays quiet when the site cannot be asked or answers 200, and for external targets',
	function () {
		expect( redirects_test_warnings( '/a/', '/b/', [], null ) )->toBe( [] )
			->and( redirects_test_warnings( '/a/', '/b/' ) )->toBe( [] )
			->and( redirects_test_warnings( '/a/', 'https://example.org/', [], [ 'code' => 404, 'location' => '' ] ) )->toBe( [] );
	}
);

it(
	'warns that the redirect hides a published page',
	function () {
		expect( redirects_test_warnings( '/seite/', '/b/', [], [ 'code' => 200, 'location' => '' ], [ '/seite/' ] ) )->toBe( [ 'A published page lives at /seite/. The redirect will hide it.' ] );
	}
);

it(
	'gives the same fingerprint only for the same rule',
	function () {
		$rule = [
			'source'  => '/a/',
			'target'  => '/b/',
			'status'  => 301,
			'regex'   => false,
			'enabled' => true,
		];

		expect( trafficflow_redirects_fingerprint( $rule ) )->toBe( trafficflow_redirects_fingerprint( array_merge( $rule, [ 'enabled' => false ] ) ) )
			->not->toBe( trafficflow_redirects_fingerprint( array_merge( $rule, [ 'target' => '/c/' ] ) ) );
	}
);
