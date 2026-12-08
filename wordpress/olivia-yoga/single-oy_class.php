<?php
/**
 * A class type: details, booking and upcoming dates for just this class.
 * The page head uses the same photo as the class list, so the two always match.
 */
defined( 'ABSPATH' ) || exit;
get_header();
while ( have_posts() ) :
	the_post();
	$id   = get_the_ID();
	$slug = get_post_field( 'post_name' );
	$aside_photo = (int) get_post_meta( $id, 'oy_aside_photo', true );
	$prenatal    = oy_prenatal_slug() === $slug;
	// one-to-one services of the booking plugin (online site: individual yoga, prenatal, stretching, relaxation): asked for
	$service     = class_exists( 'OYS_Services' ) ? OYS_Services::for_class( $slug ) : null;
	$private     = $prenatal || $service || 'singing-bowl-massage' === $slug;
	// the online site books a prenatal session through the request form (the booking plugin), the others ask by message
	$ask = ( $service || $prenatal && oy_online_only() ) && function_exists( 'oys_account_url' ) ? add_query_arg( 'topic', $service ? $service[0] : 'prenatal', oy_private_url() ) : oy_contact_url( $prenatal ? 'prenatal' : 'massage' );
	$cta = $private ? oy_btn( $ask, __( 'Ask for a session', 'olivia-yoga' ), 'orchid' ) : oy_btn( oy_book_url(), __( 'Book this class', 'olivia-yoga' ), 'orchid' );
	// Áron, 19 November: „mobilon az egyik cta minden szolgáltatás aloldalon legyen az elején! a másik maradjon a végén” – on
	// a phone the side card's button is in the page head, under the lead (online.css); the button in the text stays last
	$head_cta = oy_online_only() ? '<p class="page-head__cta">' . ( $private ? oy_btn( $ask, __( 'Ask for a session', 'olivia-yoga' ), 'sun' ) : oy_btn( oy_book_url(), __( 'Book this class', 'olivia-yoga' ), 'sun' ) ) . '</p>' : '';
	echo oy_page_head( get_the_title(), get_the_excerpt(), array( array( __( 'Classes', 'olivia-yoga' ), oy_page_link( 'yoga-classes' ) ), array( get_the_title(), get_permalink() ) ), 'c' . $slug, oy_class_facts( $id, 'chips page-head__chips' ) . $head_cta, oy_post_photo( $id, '', '(min-width: 960px) 36vw, 90vw', true ) ); // phpcs:ignore
	?>
	<div class="container">
		<div class="layout layout--aside">
			<div class="main-col entry">
				<?php
				oy_main_transform_set( 'opening', oy_class_tone( $slug ) . ( 'egyeni-online-joga' === $slug ? ':2' : '' ) ); // the opening lines in a box, after Olívia's own edits (oy_main_transform)
				the_content();
				?>
				<?php if ( shortcode_exists( 'oys_schedule' ) && ! $private ) : ?>
					<h2><?php esc_html_e( 'Next dates', 'olivia-yoga' ); ?></h2>
					<div class="block-wide"><?php echo do_shortcode( '[oys_schedule days="21" class="' . esc_attr( $slug ) . '" empty_days="no"]' ); // phpcs:ignore ?>
					<?php // Olívia, 19 November: „csoportos online flow jóga aloldalon még hiányzik az órák alatt a további órák a naptárban gomb”
					echo oy_online_only() && method_exists( 'OYS_Frontend', 'more_calendar' ) ? OYS_Frontend::more_calendar( array( 'class' => $slug ) ) : ''; // phpcs:ignore ?></div>
				<?php endif; ?>
			</div>
			<?php // Áron, 8 December: „ez a rész asztalin legyen rögzített” – on a short window the long notes fold to two lines (site.js) ?>
			<aside class="aside-sticky" data-more="<?php esc_attr_e( 'Read more', 'olivia-yoga' ); ?>" data-less="<?php esc_attr_e( 'Show less', 'olivia-yoga' ); ?>"><div class="aside-card aside-card--class">
				<?php // Olívia, 14 November: „legyen ez is kép nélküli mint a többinél, egységesen és fixált” – on the online site the side box has no picture, so it stays whole and fixed
				$aside_pics = ! oy_online_only(); ?>
				<?php if ( $aside_photo && $aside_pics ) : ?><div class="frame"><?php echo oy_photo( $aside_photo, '340px' ); // phpcs:ignore ?></div><?php endif; ?>
				<h2><?php the_title(); ?></h2>
				<?php echo oy_class_facts( $id, 'aside-facts' ); // phpcs:ignore ?>
				<?php if ( $prenatal && $aside_pics ) : ?><?php echo oy_fitmummy( 'credential--aside' ); // phpcs:ignore ?><?php endif; ?>
				<?php
				echo $cta; // phpcs:ignore
				echo $private ? '' : oy_replay_note( 'oj-replay--aside' ); // phpcs:ignore
				echo oy_cancel_note( 'oj-policy--aside', $private ? 'private' : 'group' ); // phpcs:ignore
				?>
			</div></aside>
		</div>
	</div>
	<section class="section section--pale"><div class="container">
		<?php echo oy_section_head( __( 'Other classes', 'olivia-yoga' ) ) . oy_classes_list( $slug ); // phpcs:ignore ?>
	</div></section>
	<?php
endwhile;
get_footer();
