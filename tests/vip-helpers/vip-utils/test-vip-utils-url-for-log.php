<?php

class VIP_Utils_Url_For_Log_Test extends WP_UnitTestCase {

	public function data_provider_url_for_log(): array {
		return [
			'user and password' => [ 'https://user:pass@example.com/path', 'https://[redacted]@example.com/path' ],
			'sensitive arg'     => [ 'https://example.com/?apikey=abc&format=json', 'https://example.com/?apikey=[redacted]&format=json' ],
			'ordinary arg'      => [ 'https://example.com/?id=1&page=2', 'https://example.com/?id=1&page=2' ],
			'semicolon value'   => [ 'https://example.com/?password=a;b&format=json', 'https://example.com/?password=[redacted]&format=json' ],
		];
	}

	/**
	 * @dataProvider data_provider_url_for_log
	 */
	public function test__url_for_log( string $url, string $expected ) {
		$this->assertSame( $expected, _wpcom_vip_url_for_log( $url ) );
	}
}
