<?php

// Loads jetpack.php as production does with Jetpack skipped, which the test bootstrap can't, and prints the hooks it adds.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride, WordPress.Security.EscapeOutput
define( 'VIP_JETPACK_SKIP_LOAD', true );
$wp_version = '7.0';

function add_filter( $hook_name ) {
	echo $hook_name, "\n";
}

function add_action( $hook_name ) {
	add_filter( $hook_name );
}

require __DIR__ . '/../../../jetpack.php';
