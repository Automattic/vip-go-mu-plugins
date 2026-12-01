<?php

// Loads jetpack.php as production does with Jetpack skipped, which the test bootstrap can't, and prints the
// hooks the connection owner's protections add.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride, WordPress.Security.EscapeOutput
define( 'VIP_JETPACK_SKIP_LOAD', true );
$wp_version = '7.0';

function add_filter( $hook_name, $callback ) {
	if ( is_array( $callback ) && $callback[0] instanceof Automattic\VIP\Jetpack\Connection_Pilot\Attendant ) {
		echo $hook_name, "\n";
	}
}

function add_action( $hook_name, $callback ) {
	add_filter( $hook_name, $callback );
}

require __DIR__ . '/../../../jetpack.php';
