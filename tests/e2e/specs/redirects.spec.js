/**
 * Tools → Redirects in the browser: add, edit, delete, errors and warnings, list tools, «Test a URL», keyboard and
 * accessibility (axe, WCAG 2.2 AA).
 */
import AxeBuilder from '@axe-core/playwright';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const PAGE = '/wp-admin/tools.php?page=trafficflow-redirects';

const RULES = [
	{ source: '/alt/', target: '/kontakt/', status: 301 },
	{
		source: '/produkt/emu-%C3%B6l',
		target: '/product/emu-oel/',
		status: 301,
	},
	{ source: '/aus/', target: '/kontakt/', status: 302, enabled: false },
	{
		source: '#^/kategorie/(.*)$#',
		target: '/neu/$1',
		status: 301,
		regex: true,
	},
];

/**
 * Store the given rules as the only rules, through the REST route of tests/wp-env/mu-plugins/shop.php.
 *
 * @param {Object} requestUtils Request utils of the test.
 * @param {Array}  rules        Rules.
 */
async function setRules( requestUtils, rules ) {
	await requestUtils.rest( {
		method: 'PUT',
		path: '/tf-test/v1/rules',
		data: { rules },
	} );
}

/**
 * Accessibility check of the plugin's part of the page.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectAccessible( page ) {
	const results = await new AxeBuilder( { page } )
		.include( '.trafficflow-redirects' )
		.withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ] )
		.analyze();
	expect(
		results.violations.map(
			( v ) =>
				`${ v.id }: ${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) }`
		)
	).toEqual( [] );
}

test.beforeEach( async ( { requestUtils } ) => {
	await setRules( requestUtils, RULES );
} );

test.describe( 'Add and edit', () => {
	test( 'adds a pasted full URL as a path and shows how it was saved', async ( {
		page,
	} ) => {
		await page.goto( PAGE );
		await page.getByRole( 'link', { name: 'Add redirect' } ).click();

		await expect(
			page.getByRole( 'textbox', { name: 'Source path', exact: true } )
		).toBeFocused();
		await page
			.getByRole( 'textbox', { name: 'Source path', exact: true } )
			.fill( 'http://localhost:8888/zz-pasted' );
		await page
			.getByRole( 'textbox', { name: 'Target', exact: true } )
			.fill( '/kontakt' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Saved as /zz-pasted/ → /kontakt/ (301).'
		);
		// After the save the browser is on the list URL, so a refresh sends nothing again.
		await expect( page ).not.toHaveURL( /panel=add/ );
		await page.reload();
		await expect(
			page
				.locator( '.trafficflow-redirects-shown, .displaying-num' )
				.first()
		).toBeVisible();
		await expect(
			page.locator( 'tbody tr', { hasText: '/zz-pasted/' } )
		).toHaveCount( 1 );
	} );

	test( 'refuses a broken rule, keeps the typed values and passes axe', async ( {
		page,
	} ) => {
		await page.goto( `${ PAGE }&panel=add` );
		await page
			.getByRole( 'textbox', { name: 'Source path', exact: true } )
			.fill( '/zz-query/?Itemid=101' );
		await page
			.getByRole( 'textbox', { name: 'Target', exact: true } )
			.fill( '/kontakt/' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();

		await expect( page.getByText( 'Nothing was saved.' ) ).toBeVisible();
		await expect(
			page.getByRole( 'textbox', { name: 'Source path', exact: true } )
		).toHaveValue( '/zz-query/?Itemid=101' );
		await expect(
			page.getByRole( 'textbox', { name: 'Source path', exact: true } )
		).toHaveAttribute( 'aria-invalid', 'true' );
		await expectAccessible( page );
	} );

	test( 'warns about a risky target: Enter keeps the warning, «Save anyway» saves', async ( {
		page,
	} ) => {
		await page.goto( `${ PAGE }&panel=add` );
		await page
			.getByRole( 'textbox', { name: 'Source path', exact: true } )
			.fill( '/zz-risky/' );
		await page
			.getByRole( 'textbox', { name: 'Target', exact: true } )
			.fill( '/gibt-es-nicht/' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();

		await expect( page.getByText( 'Check before saving.' ) ).toBeVisible();
		await expectAccessible( page );

		// Enter presses the first submit button, the primary one: the warning comes again, nothing is saved.
		await page
			.getByRole( 'textbox', { name: 'Target', exact: true } )
			.press( 'Enter' );
		await expect( page.getByText( 'Check before saving.' ) ).toBeVisible();
		await expect(
			page.getByRole( 'cell', { name: '/zz-risky/' } )
		).toHaveCount( 0 );

		await page.getByRole( 'button', { name: 'Save anyway' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Saved as /zz-risky/ → /gibt-es-nicht/ (301).'
		);
	} );

	test( '«Save and update» points the rules that would become chains at the new target, by keyboard', async ( {
		page,
		requestUtils,
	} ) => {
		await setRules( requestUtils, [
			{ source: '/zz-vorher/', target: '/zz-mitte/', status: 301 },
		] );
		await page.goto( `${ PAGE }&panel=add` );
		await page
			.getByRole( 'textbox', { name: 'Source path', exact: true } )
			.fill( '/zz-mitte/' );
		await page
			.getByRole( 'textbox', { name: 'Target', exact: true } )
			.fill( '/kontakt/' );
		await page.getByRole( 'button', { name: 'Add redirect' } ).click();

		await expect(
			page.getByText( '1 rule (#1) redirects to /zz-mitte/' )
		).toBeVisible();
		await expectAccessible( page );

		await page
			.getByRole( 'button', { name: 'Save and update 1 rule' } )
			.focus();
		await page.keyboard.press( 'Enter' );
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'1 other redirect now points straight to its target.'
		);
		await expect(
			page.locator( 'tbody tr', { hasText: '/zz-vorher/' } )
		).toContainText( '/kontakt/' );
	} );

	test( 'edits a rule from its row', async ( { page } ) => {
		await page.goto( PAGE );
		// Row actions show on hover or focus; the keyboard reaches them too.
		await page.getByRole( 'link', { name: 'Edit redirect /alt/' } ).focus();
		await page.keyboard.press( 'Enter' );

		await expect(
			page.getByRole( 'heading', { name: 'Edit redirect' } )
		).toBeVisible();
		await page
			.getByRole( 'textbox', { name: 'Target', exact: true } )
			.fill( '/product/emu-oel/' );
		await page
			.getByRole( 'combobox', { name: 'Status', exact: true } )
			.selectOption( '302' );
		await page.getByRole( 'button', { name: 'Update redirect' } ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Saved as /alt/ → /product/emu-oel/ (302).'
		);
	} );
} );

test.describe( 'List', () => {
	test( 'sorts, filters and searches, and passes axe', async ( { page } ) => {
		await page.goto( PAGE );
		await expectAccessible( page );

		await page.locator( 'thead th.column-source a' ).click();
		await expect( page ).toHaveURL( /orderby=source/ );
		await expect( page.locator( 'tbody tr' ).first() ).toContainText(
			'#^/kategorie/(.*)$#'
		);

		await page
			.locator( '.subsubsub' )
			.getByRole( 'link', { name: /^Disabled/ } )
			.click();
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 1 );
		await expect( page.locator( 'tbody tr' ) ).toContainText( '/aus/' );

		await page.goto( PAGE );
		await page.getByRole( 'searchbox' ).fill( '%C3%B6' );
		await page.getByRole( 'searchbox' ).press( 'Enter' );
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 1 );
		await expect( page.locator( 'tbody tr' ) ).toContainText(
			'/produkt/emu-%C3%B6l'
		);
	} );

	test( 'shows the rules with a problem and the unused rules, and passes axe', async ( {
		page,
		requestUtils,
	} ) => {
		await setRules( requestUtils, [
			{ source: '/zz-a/', target: '/zz-b/', status: 301 },
			{ source: '/zz-b/', target: '/kontakt/', status: 301 },
		] );
		await page.goto( PAGE );
		await page
			.locator( '.subsubsub' )
			.getByRole( 'link', { name: /^Problems/ } )
			.click();

		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 1 );
		await expect(
			page.locator( 'tbody tr .trafficflow-redirects-problem' )
		).toContainText( 'Chain: 2 redirects in a row (#1 → #2).' );
		await expectAccessible( page );

		await page.goto( PAGE );
		await page
			.getByRole( 'combobox', { name: 'Filter by last use' } )
			.selectOption( '90' );
		await page
			.getByRole( 'button', { name: 'Filter', exact: true } )
			.click();
		await expect( page ).toHaveURL( /unused=90/ );
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 2 );
		await expect(
			page.locator( '.trafficflow-redirects-shown' )
		).toContainText( 'has not counted any visit yet' );
		await expectAccessible( page );
	} );

	test( 'hides a column and sets the rules per page in Screen Options', async ( {
		page,
	} ) => {
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'Screen Options' } ).click();
		await expect(
			page.getByRole( 'checkbox', { name: 'Source', exact: true } )
		).toHaveCount( 0 );

		const saved = page.waitForResponse( ( r ) =>
			r.request().postData()?.includes( 'action=hidden-columns' )
		);
		await page.getByRole( 'checkbox', { name: 'Last used' } ).uncheck();
		await saved;
		await expect(
			page.locator( 'thead th.column-last_used' )
		).toBeHidden();

		await page.getByLabel( 'Redirects per page' ).fill( '2' );
		await page.locator( '#screen-options-apply' ).click();
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 2 );
		await expect(
			page.locator( 'thead th.column-last_used' )
		).toBeHidden();
		await expect( page.locator( 'thead th.column-source' ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Screen Options' } ).click();
		const restored = page.waitForResponse( ( r ) =>
			r.request().postData()?.includes( 'action=hidden-columns' )
		);
		await page.getByRole( 'checkbox', { name: 'Last used' } ).check();
		await restored;
		await page.getByLabel( 'Redirects per page' ).fill( '20' );
		await page.locator( '#screen-options-apply' ).click();
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 4 );
		await expect(
			page.locator( 'thead th.column-last_used' )
		).toBeVisible();
	} );

	test( 'switches a rule off and on', async ( { page } ) => {
		await page.goto( PAGE );
		const toggle = page.getByRole( 'button', { name: 'Active: /alt/' } );
		await expect( toggle ).toHaveAttribute( 'aria-pressed', 'true' );

		await toggle.click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Redirect switched off. /alt/'
		);
		await expect(
			page.getByRole( 'button', { name: 'Active: /alt/' } )
		).toHaveAttribute( 'aria-pressed', 'false' );

		await page.getByRole( 'button', { name: 'Active: /alt/' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText(
			'Redirect switched on. /alt/'
		);
	} );

	test( 'deletes several rules after the confirm screen', async ( {
		page,
	} ) => {
		await page.goto( PAGE );
		await page.getByLabel( 'Select /alt/' ).check();
		await page.getByLabel( 'Select /aus/' ).check();
		await page
			.locator( '#bulk-action-selector-top' )
			.selectOption( 'delete' );
		await page.getByRole( 'button', { name: 'Apply' } ).first().click();

		await expect( page.getByText( '/alt/' ) ).toBeVisible();
		await expectAccessible( page );
		await page.getByRole( 'button', { name: /Delete/ } ).click();

		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		await expect( page.locator( 'tbody tr' ) ).toHaveCount( 2 );
	} );

	test( 'deletes one rule after the browser asks', async ( { page } ) => {
		await page.goto( PAGE );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page
			.getByRole( 'link', { name: 'Delete redirect /aus/' } )
			.focus();
		await page.keyboard.press( 'Enter' );

		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		await expect( page.getByRole( 'cell', { name: '/aus/' } ) ).toHaveCount(
			0
		);
	} );
} );

test.describe( 'Test a URL', () => {
	test( 'shows every hop with the query string kept, by keyboard, and passes axe', async ( {
		page,
	} ) => {
		await page.goto( PAGE );
		await page.getByRole( 'link', { name: 'Test a URL' } ).click();

		const field = page
			.getByRole( 'textbox', { name: /URL|address/i } )
			.first();
		await field.fill( '/produkt/emu-öl?utm_source=x' );
		await field.press( 'Enter' );

		await expect(
			page.locator( '.trafficflow-redirects-test-result' )
		).toContainText(
			'/produkt/emu-öl?utm_source=x → rule #2 (301) → /product/emu-oel/?utm_source=x'
		);
		await expectAccessible( page );
	} );
} );
