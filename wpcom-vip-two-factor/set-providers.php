<?php

add_filter( 'two_factor_providers', function ( $p ) {
	require_once __DIR__ . '/class-vip-auth-code-service.php';

	// SMS codes are sent through VIP Auth, which needs a token.
	if ( \Automattic\VIP\Two_Factor\VIP_Auth_Code_Service::is_available() ) {
		$p['Two_Factor_SMS'] = __DIR__ . '/sms-provider.php';
	}

	unset( $p['Two_Factor_Dummy'] );
	return $p;
} );
