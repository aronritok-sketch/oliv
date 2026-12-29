<?php
/**
 * Journal (posts page).
 */
defined( 'ABSPATH' ) || exit;
get_header();
$page_id = (int) get_option( 'page_for_posts' );
$title   = $page_id ? get_the_title( $page_id ) : __( 'Journal', 'olivia-yoga' );
$lead    = $page_id ? ( oy_tr( $page_id, 'excerpt' ) ?: get_post_field( 'post_excerpt', $page_id ) ) : '';
echo oy_page_head( $title, $lead, array( array( $title, $page_id ? get_permalink( $page_id ) : home_url( '/' ) ) ), 'journal', '', $page_id ? oy_post_photo( $page_id, 'olivia-terrace-profile', '(min-width: 960px) 36vw, 90vw', true ) : '' ); // phpcs:ignore
global $wp_query;
?>
<?php $limbs = is_paged() ? array() : oy_limbs_posts(); // the eight limbs of yoga together (Olivia, 13 November) ?>
<?php $lists = oy_journal_lists( $wp_query->posts, $limbs ); // the list, taken before anything else renders ?>
<?php $limbs_title = $limbs ? get_term_by( 'slug', OY_LIMBS_CATEGORY, 'category' )->name : ''; ?>
<div class="container"><div class="layout">
	<?php if ( oy_online_only() ) : // the eight limbs as one closed fold on top, then the newest articles (29 December: „így kerülhet felülre”) ?>
		<?php if ( $limbs ) : ?>
	<details class="oj-limbs oj-limbs--fold" id="<?php echo esc_attr( OY_LIMBS_CATEGORY ); ?>">
		<summary class="oj-limbs__head"><h2><?php echo esc_html( $limbs_title ); ?></h2><span class="oj-limbs__count"><?php echo esc_html( sprintf( __( '%d articles', 'olivia-yoga' ), count( $limbs ) ) ); ?></span><span class="oj-fold__icon" aria-hidden="true"></span></summary>
		<?php get_template_part( 'template-parts/cards', null, array( 'posts' => $limbs ) ); ?>
	</details>
		<?php endif; ?>
	<h2 class="oj-all-title"><?php esc_html_e( 'Latest articles', 'olivia-yoga' ); ?></h2>
	<?php get_template_part( 'template-parts/cards', null, array( 'posts' => $lists['fresh'] ) ); ?>
	<?php else : ?>
		<?php if ( $limbs ) : ?>
	<section class="oj-limbs" id="<?php echo esc_attr( OY_LIMBS_CATEGORY ); ?>" aria-labelledby="limbs-title">
		<header class="section__head"><h2 id="limbs-title"><?php echo esc_html( $limbs_title ); ?></h2><p class="lead"><?php esc_html_e( 'All eight limbs, one article each, in order.', 'olivia-yoga' ); ?></p></header>
		<?php get_template_part( 'template-parts/cards', null, array( 'posts' => $limbs ) ); ?>
	</section>
	<h2 class="oj-all-title"><?php esc_html_e( 'All articles', 'olivia-yoga' ); ?></h2>
		<?php endif; ?>
	<?php get_template_part( 'template-parts/cards', null, array( 'posts' => $lists['fresh'] ) ); ?>
	<?php endif; ?>
	<?php the_posts_pagination( array( 'mid_size' => 1 ) ); ?>
</div></div>
<?php
get_footer();
