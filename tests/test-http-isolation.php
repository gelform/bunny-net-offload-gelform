<?php
/**
 * Tests that the test suite can't make real requests to other hosts.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_HTTP_Isolation extends BNOG_Unit_Test_Case {

	const URL = 'https://example.invalid/';

	public function test_requests_are_faked_during_a_test() {
		$this->assertSame( 200, wp_remote_retrieve_response_code( wp_remote_get( self::URL ) ) );
		$this->assertSame( array( self::URL ), $this->requested_urls( 'GET' ) );
	}

	/**
	 * As between test classes, after tear_down() removed the fake.
	 */
	public function test_requests_without_the_fake_are_blocked_before_connecting() {
		remove_filter( 'pre_http_request', array( $this, 'intercept_http' ), 10 );
		$attempts = did_action( 'requests-requests.before_request' );

		$response = wp_remote_get( self::URL );

		$this->assertWPError( $response );
		$this->assertSame( 'http_request_not_executed', $response->get_error_code() );
		$this->assertSame( $attempts, did_action( 'requests-requests.before_request' ) );
		$this->assertEmpty( $this->http_requests );
	}
}
