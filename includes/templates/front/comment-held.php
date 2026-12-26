<?php
/**
 * "Comment received": the page a comment kept in the spam folder gets (200).
 *
 * Rendered by ZeroSpam\Core\Front\Block_Page; a theme can replace this file
 * with the zerospam_block_page_template filter. Escape everything.
 *
 * $args:
 * - back_url (string) The post.
 *
 * @package ZeroSpam
 */

defined( 'ABSPATH' ) || die();
?>
<h1 class="zs-h1"><?php esc_html_e( 'Comment received.', 'zero-spam' ); ?> <span><?php esc_html_e( 'It is waiting for a check.', 'zero-spam' ); ?></span></h1>
<div class="zs-lede"><p><?php esc_html_e( 'The spam filter was not sure about your comment, so it was saved for the site owner. It appears on the page only if the owner approves it.', 'zero-spam' ); ?></p></div>
<div class="zs-card">
	<p class="zs-hint"><?php esc_html_e( 'You don’t need to send it again.', 'zero-spam' ); ?></p>
	<p><a class="zs-btn zs-btn-secondary" href="<?php echo esc_url( $args['back_url'] ?? home_url( '/' ) ); ?>"><?php echo \ZeroSpam\Core\Front\Block_Page::icon( 'back', 'zs-icon-sm zs-flip' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG from Block_Page::ICONS. ?><?php esc_html_e( 'Go back', 'zero-spam' ); ?></a></p>
</div>
