<?php

namespace Automattic\VIP\Two_Factor;

add_filter( 'two_factor_providers', function ( $p ) {
	require_once __DIR__ . '/class-vip-auth-code-service.php';

	// On VIP, SMS stays registered even when codes can't be sent. The Two Factor plugin ignores the providers it doesn't
	// know, so users with SMS could log in with only their password. This way, the login form shows an error instead.
	$is_vip = defined( 'WPCOM_IS_VIP_ENV' ) && true === constant( 'WPCOM_IS_VIP_ENV' );

	if ( $is_vip || VIP_Auth_Code_Service::is_available() ) {
		$p['Two_Factor_SMS'] = __DIR__ . '/sms-provider.php';
	}

	unset( $p['Two_Factor_Dummy'] );
	return $p;
} );
