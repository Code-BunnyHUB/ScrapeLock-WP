<?php
// Test site only (trap.sh): ?lab=csp,hidden,nocss,instant,flying shows the page the way a strict or careless site would.
$lab = isset( $_GET['lab'] ) ? explode( ',', (string) $_GET['lab'] ) : array();
if ( ! $lab ) { return; }
if ( in_array( 'csp', $lab, true ) ) {
	add_action( 'send_headers', function () { header( "Content-Security-Policy: default-src 'self' data:; style-src 'self'; script-src 'self'" ); } );
}
add_action( 'wp_head', function () use ( $lab ) {
	if ( in_array( 'hidden', $lab, true ) ) { echo '<link rel="stylesheet" href="/lab/hidden.css">'; }
	foreach ( array( 'instant', 'flying' ) as $js ) { if ( in_array( $js, $lab, true ) ) { echo '<script type="module" src="/lab/' . $js . '.js"></script>'; } }
}, 999 );
