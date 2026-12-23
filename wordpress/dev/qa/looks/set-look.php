<?php
// php set-look.php <look> with WP_DIR=<local wp>: the studio's look on a throwaway local site ('' = the vivid default).
require getenv( 'WP_DIR' ) . '/wp-load.php';
$s         = get_option( 'oys_settings', array() );
$s         = is_array( $s ) ? $s : array();
$s['look'] = (string) ( $argv[1] ?? '' );
update_option( 'oys_settings', $s );
echo 'look: "' . oys_look() . '"' . "\n";
