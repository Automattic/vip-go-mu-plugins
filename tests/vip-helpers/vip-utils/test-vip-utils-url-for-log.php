<?php

class VIP_Utils_Url_For_Log_Test extends WP_UnitTestCase {

	public function data_provider_url_for_log(): array {
		return [
			'user and password' => [ 'https://user:pass@example.com/path', 'https://[redacted]@example.com/path' ],
			'every arg'         => [ 'https://example.com/?apikey=abc&format=json', 'https://example.com/?apikey=[redacted]&format=[redacted]' ],
			'semicolon value'   => [ 'https://example.com/?password=a;b&format=json', 'https://example.com/?password=[redacted]&format=[redacted]' ],
			'encoded name'      => [ 'https://example.com/?%74oken=abc', 'https://example.com/?%74oken=[redacted]' ],
			'nested url'        => [ 'https://example.com/?r=https://y.com/?token=abc', 'https://example.com/?r=[redacted]' ],
			'no query'          => [ 'https://example.com/path', 'https://example.com/path' ],
		];
	}

	/**
	 * @dataProvider data_provider_url_for_log
	 */
	public function test__url_for_log( string $url, string $expected ) {
		$this->assertSame( $expected, _wpcom_vip_url_for_log( $url ) );
	}
}
