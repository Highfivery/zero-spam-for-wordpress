/**
 * The setup notice (Core\Admin\Setup_Notice): a site or network where
 * Zero Spam is active but was never set up says that its checks are off,
 * turns nothing on by itself, turns the recommended checks on when asked,
 * and stays away once dismissed.
 */

import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';

import type { ZsApi } from '../support/e2e-api';
import { expect, test } from '../support/fixtures';
import { AREA, protectionReady } from '../support/screens';
import { subsiteURL } from '../support/targets';

const DASHBOARD = 'wp-admin/index.php';
const PLUGINS = 'wp-admin/plugins.php';
const NETWORK_DASHBOARD = 'wp-admin/network/index.php';

/** The notice, or the message its button leaves. */
const notice = ( page: Page ) => page.locator( '#zerospam-setup-notice' );

/** Whether the comment check is stored as on. */
async function commentsOn( zs: ZsApi ): Promise< boolean > {
	const options = await zs.options( 'zero-spam-comments' );
	const value = options[ 'zero-spam-comments' ] as Record< string, unknown > | undefined;
	return 'enabled' === value?.verify_comments;
}

/** WCAG A and AA violations inside the notice. */
async function violations( page: Page ): Promise< string[] > {
	const results = await new AxeBuilder( { page } ).include( '#zerospam-setup-notice' ).withTags( [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ] ).analyze();
	return results.violations.map( ( v ) => v.id );
}

test.describe( 'Setup notice', () => {
	test.beforeEach( async ( { zs } ) => {
		// On a network this clears the network's defaults too: a site that follows them is set up.
		await zs.reset( 'defaults' );
		await zs.firstRun( 'fresh' );
	} );

	test( 'says the checks are off and turns nothing on until its button is pressed', async ( { page, zs, gallery } ) => {
		await page.goto( DASHBOARD );
		await expect( notice( page ) ).toContainText( 'its spam checks are off because nobody has set it up' );
		expect( await violations( page ) ).toEqual( [] );
		await gallery.capture( page, 'Setup notice on the Dashboard' );
		await page.goto( PLUGINS );
		await expect( notice( page ) ).toBeVisible();
		expect( await commentsOn( zs ) ).toBe( false );

		// Keyboard only.
		await notice( page ).getByRole( 'button', { name: 'Turn on recommended checks' } ).focus();
		await page.keyboard.press( 'Enter' );
		await expect( notice( page ) ).toContainText( 'The recommended checks are on' );
		expect( page.url() ).toContain( 'plugins.php' );
		expect( await violations( page ) ).toEqual( [] );
		expect( await commentsOn( zs ) ).toBe( true );

		await page.goto( DASHBOARD );
		await expect( page.locator( '#wpbody-content' ) ).toBeVisible();
		await expect( notice( page ) ).toHaveCount( 0 );
	} );

	test( 'Dismiss hides it for good and leaves the checks off', async ( { page, zs } ) => {
		await page.goto( DASHBOARD );
		await notice( page ).getByRole( 'button', { name: 'Dismiss the Zero Spam setup notice' } ).click();
		await page.waitForLoadState();
		await expect( notice( page ) ).toHaveCount( 0 );
		await page.goto( PLUGINS );
		await expect( page.locator( '#wpbody-content' ) ).toBeVisible();
		await expect( notice( page ) ).toHaveCount( 0 );
		expect( await commentsOn( zs ) ).toBe( false );
	} );

	test( 'shows in the Zero Spam areas but not on the Overview, which has the setup itself', async ( { page } ) => {
		await page.goto( AREA( 'protection' ) );
		await protectionReady( page );
		await expect( notice( page ) ).toBeVisible();

		await notice( page ).getByRole( 'link', { name: 'Choose settings myself' } ).click();
		await page.locator( '.zs-onb' ).waitFor();
		await expect( notice( page ) ).toHaveCount( 0 );
	} );

	test( 'fits a phone', async ( { newRoleContext } ) => {
		const context = await newRoleContext( 'admin', { viewport: { width: 375, height: 812 } } );
		const page = await context.newPage();
		await page.goto( DASHBOARD );
		await expect( notice( page ).getByRole( 'button', { name: 'Turn on recommended checks' } ) ).toBeVisible();
		const box = await notice( page ).boundingBox();
		expect( box!.x ).toBeGreaterThanOrEqual( 0 );
		expect( box!.x + box!.width ).toBeLessThanOrEqual( 375 );
	} );

	test( 'does not show to an editor or on a site with settings', async ( { page, asEditor, zs } ) => {
		await asEditor.goto( DASHBOARD );
		await expect( asEditor.locator( '#wpbody-content' ) ).toBeVisible();
		await expect( notice( asEditor ) ).toHaveCount( 0 );

		await zs.reset( 'baseline' );
		await page.goto( DASHBOARD );
		await expect( page.locator( '#wpbody-content' ) ).toBeVisible();
		await expect( notice( page ) ).toHaveCount( 0 );
	} );

	test( 'on a network, one press sets the default for every site', { tag: '@multisite' }, async ( { page, zs, target, asSiteAdmin } ) => {
		const site2 = zs.forSite( target.subsitePath! );
		await zs.reset( 'defaults', { network: true } );
		await site2.firstRun( 'fresh' );

		// A site administrator sees their own site's notice, not the network's.
		await asSiteAdmin.goto( subsiteURL( target, DASHBOARD ) );
		await expect( notice( asSiteAdmin ) ).toContainText( 'Zero Spam is active, but' );

		await page.goto( NETWORK_DASHBOARD );
		await expect( notice( page ) ).toContainText( 'active on this network' );
		expect( await violations( page ) ).toEqual( [] );
		await notice( page ).getByRole( 'button', { name: 'Turn on recommended checks' } ).click();
		await expect( notice( page ) ).toContainText( 'The recommended checks are on' );

		// The second site follows the network, so its notice is gone.
		await asSiteAdmin.goto( subsiteURL( target, DASHBOARD ) );
		await expect( asSiteAdmin.locator( '#wpbody-content' ) ).toBeVisible();
		await expect( notice( asSiteAdmin ) ).toHaveCount( 0 );
		await zs.reset( 'defaults', { network: true } );
	} );

	test( 'the network notice can be dismissed without turning anything on', { tag: '@multisite' }, async ( { page, zs, target } ) => {
		await zs.reset( 'defaults', { network: true } );
		await zs.forSite( target.subsitePath! ).firstRun( 'fresh' );

		await page.goto( NETWORK_DASHBOARD );
		await notice( page ).getByRole( 'button', { name: 'Dismiss the Zero Spam setup notice' } ).click();
		await page.waitForLoadState();
		await expect( notice( page ) ).toHaveCount( 0 );
		await page.goto( NETWORK_DASHBOARD );
		await expect( page.locator( '#wpbody-content' ) ).toBeVisible();
		await expect( notice( page ) ).toHaveCount( 0 );
		expect( await commentsOn( zs ) ).toBe( false );
	} );
} );
