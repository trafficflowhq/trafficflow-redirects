<?php
/**
 * Test content for wp-env. Run with WP-CLI, more than once is fine:
 *
 *     pnpm wp-env run cli wp eval-file wp-content/mu-plugins/trafficflow-redirects/tests/wp-env/seed.php
 *
 * No strict-types line: wp eval-file runs the file through eval(), where a declare statement is a fatal error.
 * Writes the option `tf_test_content` (key => post ID) for the tests and leaves the site without rules.
 *
 * @package TrafficFlowRedirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stop the seed with a message.
 *
 * @param string $message Message.
 * @return never
 */
function tf_seed_fail( string $message ) {
	WP_CLI::error( $message );
	exit( 1 );
}

/**
 * A post of a type by slug, created when missing.
 *
 * @param string $type   Post type.
 * @param string $slug   Slug.
 * @param string $title  Title.
 * @param string $status Post status.
 * @return int Post ID.
 */
function tf_seed_post( string $type, string $slug, string $title, string $status ): int {
	$found = get_posts(
		[
			'post_type'   => $type,
			'name'        => $slug,
			'post_status' => 'any',
			'numberposts' => 1,
			'fields'      => 'ids',
		]
	);
	if ( $found ) {
		wp_update_post(
			[
				'ID'          => $found[0],
				'post_status' => $status,
			]
		);
		return (int) $found[0];
	}

	$id = wp_insert_post(
		[
			'post_type'    => $type,
			'post_name'    => $slug,
			'post_title'   => $title,
			'post_status'  => $status,
			'post_content' => 'Test content.',
		],
		true
	);
	if ( is_wp_error( $id ) ) {
		tf_seed_fail( $type . ' ' . $slug . ': ' . $id->get_error_message() );
	}
	return (int) $id;
}

// The shop is open and asks nothing on the first admin visit.
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'woocommerce_onboarding_profile', [ 'skipped' => true ] );
delete_transient( '_wc_activation_redirect' );

// Pretty permalinks, as in the shops.
update_option( 'permalink_structure', '/%postname%/' );
$htaccess = ABSPATH . '.htaccess';
if ( ! file_exists( $htaccess ) ) {
	file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$htaccess,
		"# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase /\n"
		. "RewriteRule ^index\\.php$ - [L]\n"
		. "RewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n"
		. "</IfModule>\n# END WordPress\n"
	);
}

// Languages as in the shops: German without a prefix, English under /en/.
if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
	tf_seed_fail( 'Polylang is not active.' );
}
foreach ( [ [ 'de_DE', 'de', 'Deutsch', 0 ], [ 'en_GB', 'en', 'English', 1 ] ] as [ $locale, $slug, $name, $order ] ) {
	if ( ! PLL()->model->get_language( $slug ) ) {
		$added = PLL()->model->languages->add(
			[
				'locale'         => $locale,
				'slug'           => $slug,
				'name'           => $name,
				'term_group'     => $order,
				'no_default_cat' => true,
			]
		);
		if ( is_wp_error( $added ) ) {
			tf_seed_fail( 'Language ' . $slug . ': ' . $added->get_error_message() );
		}
	}
}
// Polylang keeps its options in memory and writes them back at the end of the request: set them through its API.
foreach ( [
	'force_lang'   => 1,
	'hide_default' => true,
	'post_types'   => array_values( array_unique( array_merge( (array) PLL()->options->get( 'post_types' ), [ 'product' ] ) ) ),
] as $key => $value ) {
	$result = PLL()->options->set( $key, $value );
	if ( $result->has_errors() ) {
		tf_seed_fail( 'Polylang ' . $key . ': ' . $result->get_error_message() );
	}
}
PLL()->options->save();

// Content the rules point at.
$content = [
	'product'       => tf_seed_post( 'product', 'emu-oel', 'Emu-Öl', 'publish' ),
	'product_en'    => tf_seed_post( 'product', 'emu-oil', 'Emu oil', 'publish' ),
	'product_draft' => tf_seed_post( 'product', 'entwurf', 'Entwurf', 'draft' ),
	'page'          => tf_seed_post( 'page', 'kontakt', 'Kontakt', 'publish' ),
];
foreach ( [ 'product', 'product_draft' ] as $key ) {
	wp_set_object_terms( $content[ $key ], 'simple', 'product_type' );
	update_post_meta( $content[ $key ], '_regular_price', '19.90' );
	update_post_meta( $content[ $key ], '_price', '19.90' );
}
wp_set_object_terms( $content['product_en'], 'simple', 'product_type' );
pll_set_post_language( $content['product'], 'de' );
pll_set_post_language( $content['product_draft'], 'de' );
pll_set_post_language( $content['page'], 'de' );
pll_set_post_language( $content['product_en'], 'en' );
pll_save_post_translations(
	[
		'de' => $content['product'],
		'en' => $content['product_en'],
	]
);
update_option( 'tf_test_content', $content, false );

// No setup wizards: Polylang and WooCommerce send the first admin visit within 30 seconds of activation to theirs.
delete_transient( 'pll_activation_redirect' );
delete_transient( '_wc_activation_redirect' );

// An editor, to check that the page stays admins-only. Password as the admin's: password.
if ( ! get_user_by( 'login', 'editor' ) ) {
	$editor = wp_insert_user(
		[
			'user_login' => 'editor',
			'user_pass'  => 'password',
			'user_email' => 'editor@example.com',
			'role'       => 'editor',
		]
	);
	if ( is_wp_error( $editor ) ) {
		tf_seed_fail( 'Editor: ' . $editor->get_error_message() );
	}
}

// No rules, nothing used yet.
delete_option( TRAFFICFLOW_REDIRECTS_OPTION );
delete_option( TRAFFICFLOW_REDIRECTS_USED_OPTION );

flush_rewrite_rules( false );
WP_CLI::success( 'Seeded: ' . wp_json_encode( $content ) );
