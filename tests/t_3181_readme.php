<?php
/**
 * ScrapeLock 3.18.1 — το WordPress.org δείχνει ολόκληρο το readme.txt: τα όρια λέξεων του επίσημου αναλυτή.
 *
 *   php t_3181_readme.php
 *
 * Ό,τι δεν είναι γνωστή ενότητα («External services») προστίθεται στην περιγραφή, και το σύνολο κόβεται στις 2.500 λέξεις.
 */

$fails = 0;
function t( $label, $ok, $extra = '' ) {
	global $fails;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $extra ? '' : ' [' . $extra . ']' ) . "\n";
	$fails += $ok ? 0 : 1;
}

$readme = (string) file_get_contents( getenv( 'README' ) ? getenv( 'README' ) : dirname( __DIR__ ) . '/readme.txt' );
$known  = array( 'Installation', 'Frequently Asked Questions', 'Screenshots', 'Changelog', 'Upgrade Notice' );
$words  = array( 'Description' => 0 );
$parts  = preg_split( '/^== (.+?) ==\s*$/m', $readme, -1, PREG_SPLIT_DELIM_CAPTURE );
for ( $i = 1; $i < count( $parts ); $i += 2 ) {
	$to           = in_array( $parts[ $i ], $known, true ) ? $parts[ $i ] : 'Description';
	$extra        = 'Description' === $to && 'Description' !== $parts[ $i ] ? $parts[ $i ] . ' ' : '';
	$words[ $to ] = ( isset( $words[ $to ] ) ? $words[ $to ] : 0 ) + count( preg_split( '/\s+/u', trim( $extra . $parts[ $i + 1 ] ) ) );
}
// Λίγο κάτω από το όριο: ο αναλυτής μετρά και τις ετικέτες που προσθέτει.
foreach ( array( 'Description' => 2480, 'Changelog' => 4980, 'Frequently Asked Questions' => 4980 ) as $name => $max ) {
	t( "$name: έως $max λέξεις", $words[ $name ] > 0 && $words[ $name ] <= $max, (string) $words[ $name ] );
}
preg_match( '/^Stable tag: (\S+)$/m', $readme, $stable );
t( 'η τρέχουσα έκδοση έχει Changelog και Upgrade Notice', 2 === substr_count( $readme, "\n= " . $stable[1] . " =\n" ) );
echo "Αποτυχίες: $fails\n";
exit( $fails ? 1 : 0 );
