<?php
// php set-look.php <look> with WP_DIR=<local wp>: the studio's look on a throwaway local site ('' = the vivid default).
// Olivia's editions have no looks (oys_looks_on); for the check a must-use plugin turns them on, and '' removes it.
// (No $wp, $s … here: WordPress's own globals have those names.)
$qa_dir  = getenv( 'WP_DIR' );
$qa_mu   = $qa_dir . '/wp-content/mu-plugins/qa-looks-on.php';
$qa_look = (string) ( $argv[1] ?? '' );
if ( '' !== $qa_look ) {
	@mkdir( dirname( $qa_mu ), 0777, true );
	file_put_contents( $qa_mu, "<?php\nadd_filter( 'oys_looks_on', '__return_true' ); // dev/qa/looks: removed by set-look.php ''\n" );
} elseif ( file_exists( $qa_mu ) ) {
	unlink( $qa_mu );
}
require $qa_dir . '/wp-load.php';
if ( '' !== $qa_look ) {
	add_filter( 'oys_looks_on', '__return_true' );
}
$qa_set         = get_option( 'oys_settings', array() );
$qa_set         = is_array( $qa_set ) ? $qa_set : array();
$qa_set['look'] = $qa_look;
update_option( 'oys_settings', $qa_set );
echo 'look: "' . oys_look() . '"' . "\n";
