import type { APIRequestContext } from '@playwright/test';

import { expect, test } from '../support/fixtures';
import { COMMENTS_POST_PATH, CommentForm } from '../support/pages/front';
import { AREA, activityReady } from '../support/screens';

/**
 * Reads what a bot needs from the post page: the post ID and the honeypot name.
 *
 * @param request Bot request context.
 */
async function scrapeForm( request: APIRequestContext ): Promise< { postId: string; honeypot: string } > {
	const html = await ( await request.get( COMMENTS_POST_PATH ) ).text();
	const postId = html.match( /name=['"]comment_post_ID['"] value=['"](\d+)['"]/ )?.[ 1 ] ?? '';
	const honeypot = html.match( /<input type="text" name="([^"]+)" value="" style="display: none !important;"/ )?.[ 1 ] ?? '';
	expect( postId, 'the post has an open comment form' ).not.toBe( '' );
	return { postId, honeypot };
}

test.describe( 'Comment protection', () => {
	test.beforeEach( async ( { zs } ) => {
		await zs.reset( 'baseline' );
	} );

	test( 'a real visitor with JavaScript posts a comment and nothing is logged', async ( { visitor, zs, gallery } ) => {
		const form = new CommentForm( visitor.page );
		await form.goto();
		await form.fill( { author: 'Real Person', email: 'real.person@example.com', comment: `A genuine comment ${ Date.now() }` } );
		await gallery.capture( form.form, 'visitor fills in the comment form' );
		const status = await form.submit();
		expect( status, 'WordPress accepted the comment (redirect back to the post)' ).toBe( 302 );
		await expect( visitor.page ).toHaveURL( /e2e-comments/ );
		await gallery.capture( visitor.page, 'comment accepted' );
		expect( await zs.logRows( { ip: visitor.ip } ) ).toEqual( [] );
	} );

	test( 'a detected comment waits in the spam folder with its reason, and "Not spam" brings it back and counts it', async ( { bot, zs, page, gallery } ) => {
		const { postId, honeypot } = await scrapeForm( bot.request );
		const text = `Held comment ${ Date.now() }`;
		const response = await bot.request.post( 'wp-comments-post.php', {
			form: { comment_post_ID: postId, author: 'Held Person', email: 'held@example.com', comment: text, [ honeypot ]: 'filled' },
			maxRedirects: 0,
		} );
		expect( response.status(), 'the comment was saved' ).toBe( 200 );
		expect( await response.text() ).toContain( 'It is waiting for a check.' );
		const rows = await zs.logRows( { ip: bot.ip, type: 'comment' } );
		expect( rows.map( ( r ) => r.submission_data?.failed ) ).toContain( 'honeypot' );

		await page.goto( 'wp-admin/edit-comments.php?comment_status=spam' );
		const row = page.locator( '#the-comment-list tr', { hasText: text } );
		await expect( row ).toContainText( 'A hidden field was filled in.' );
		await gallery.capture( page, 'the held comment on the spam list' );
		await row.hover();
		await row.locator( '.unspam a' ).click();
		await expect( row ).toBeHidden();

		await page.reload();
		await expect( page.locator( '.notice', { hasText: 'Zero Spam keeps the comments' } ) ).toContainText( /Hidden field: \d+/ );
	} );

	test( 'Stop Forum Spam: a comment from a listed email is blocked and logged with a real reason', async ( { visitor, zs } ) => {
		await zs.set( { stop_forum_spam: 'enabled', comment_spam_folder: false } );
		const form = new CommentForm( visitor.page );
		await form.goto();
		await form.fill( { author: 'Listed Person', email: 'e2e-sfs-listed@example.com', comment: `Listed ${ Date.now() }` } );
		expect( await form.submit() ).toBe( 403 );
		const rows = await zs.logRows( { ip: visitor.ip, type: 'comment' } );
		expect( rows.map( ( r ) => r.submission_data?.failed ) ).toEqual( [ 'stop_forum_spam_email' ] );
	} );

	test( 'a bot that fills the honeypot is refused with the comment spam message when the spam folder is off, and logged as comment/honeypot', async ( { bot, zs, page, gallery } ) => {
		await zs.set( { comment_spam_folder: false } );
		const { postId, honeypot } = await scrapeForm( bot.request );
		expect( honeypot, 'the honeypot field is rendered' ).not.toBe( '' );

		const response = await bot.request.post( 'wp-comments-post.php', {
			form: { comment_post_ID: postId, author: 'Bot', email: 'bot@example.com', comment: `Buy now ${ Date.now() }`, [ honeypot ]: 'filled-by-bot' },
			maxRedirects: 0,
		} );
		expect( response.status() ).toBe( 403 );
		expect( await response.text() ).toContain( 'This looks like spam, so it wasn' );

		const rows = await zs.logRows( { ip: bot.ip, type: 'comment' } );
		expect( rows.map( ( r ) => r.submission_data?.failed ) ).toContain( 'honeypot' );

		await test.step( 'the detection appears on Activity', async () => {
			await page.goto( AREA( 'activity', '', { ip: bot.ip } ) );
			await activityReady( page );
			await expect( page.locator( '.zs-log' ).getByText( bot.ip ).first() ).toBeVisible();
			await expect( page.locator( '.zs-log' ) ).toContainText( 'Comment' );
			await gallery.capture( page, 'detection on Activity' );
		} );
	} );

	test( 'a bot without JavaScript (no David Walsh key) is blocked and logged; the key still arrives through admin-ajax when REST is blocked', async ( { bot, zs, visitor } ) => {
		await test.step( 'a form post without the key is blocked', async () => {
			await zs.set( { comment_spam_folder: false } );
			const { postId, honeypot } = await scrapeForm( bot.request );
			const response = await bot.request.post( 'wp-comments-post.php', {
				form: { comment_post_ID: postId, author: 'Bot', email: 'bot@example.com', comment: `No JS ${ Date.now() }`, ...( honeypot ? { [ honeypot ]: '' } : {} ) },
				maxRedirects: 0,
			} );
			expect( response.status() ).toBe( 403 );
			const rows = await zs.logRows( { ip: bot.ip, type: 'comment' } );
			expect( rows.map( ( r ) => r.submission_data?.failed ) ).toContain( 'david_walsh' );
		} );

		await test.step( 'with the REST API blocked, the browser gets the key from admin-ajax and the comment goes through', async () => {
			await visitor.context.route( /davidwalsh-key|rest_route=%2Fzero-spam%2Fv5/, ( route ) => route.fulfill( { status: 403, body: '{}' } ) );
			const ajax = visitor.page.waitForResponse( ( r ) => r.url().includes( 'action=zerospam_davidwalsh_token' ) );
			const form = new CommentForm( visitor.page );
			await form.goto();
			await form.form.locator( '#comment' ).click();
			const answer = await ( await ajax ).json();
			expect( answer.key ).toBeTruthy();
			await expect( form.form.locator( 'input[name="zerospam_david_walsh_key"]' ) ).toHaveValue( answer.key );
			await form.fill( { author: 'Real Person', email: 'real.person@example.com', comment: `Through admin-ajax ${ Date.now() }` } );
			expect( await form.submit() ).toBe( 302 );
			expect( await zs.logRows( { ip: visitor.ip } ) ).toEqual( [] );
		} );
	} );
} );
