<?php
/**
 * Tests for BNOG_Bunny_API.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Bunny_API extends BNOG_Unit_Test_Case {

	/**
	 * API instance.
	 *
	 * @var BNOG_Bunny_API
	 */
	private $api;

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
		$this->api = bunny_net_offload_gelform()->api;
	}

	/**
	 * Bunny rejects a JSON body for /purge; the URL must be a query parameter.
	 */
	public function test_purge_url_sends_url_as_query_parameter() {
		$url = 'https://test-zone.b-cdn.net/wp-content/uploads/2026/12/my photo.jpg';

		$result = $this->api->purge_url( $url );

		$this->assertNotWPError( $result );
		$this->assertCount( 1, $this->http_requests );

		$request = $this->http_requests[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( BNOG_Bunny_API::API_BASE . '/purge?url=' . rawurlencode( $url ) . '&async=false', $request['url'] );
		$this->assertEmpty( $request['body'] );
		$this->assertSame( 'test-api-key', $request['headers']['AccessKey'] );
	}

	public function test_purge_url_async_flag() {
		$this->api->purge_url( 'https://test-zone.b-cdn.net/a.jpg', true );

		$this->assertStringEndsWith( '&async=true', $this->http_requests[0]['url'] );
	}

	/**
	 * With a custom CDN domain, a purge also clears the file on that hostname (#56).
	 */
	public function test_purge_url_also_purges_custom_domain() {
		$this->configure_plugin( array( 'custom_cdn_domain' => 'cdn.example.com' ) );

		$result = $this->api->purge_url( 'https://test-zone.b-cdn.net/wp-content/uploads/photo*', true );

		$this->assertNotWPError( $result );
		$this->assertSame(
			array(
				BNOG_Bunny_API::API_BASE . '/purge?url=' . rawurlencode( 'https://test-zone.b-cdn.net/wp-content/uploads/photo*' ) . '&async=true',
				BNOG_Bunny_API::API_BASE . '/purge?url=' . rawurlencode( 'https://cdn.example.com/wp-content/uploads/photo*' ) . '&async=true',
			),
			$this->requested_urls( 'POST', '/purge' )
		);
	}

	/**
	 * A URL on another host isn't changed.
	 */
	public function test_purge_url_of_other_host_is_purged_once() {
		$this->configure_plugin( array( 'custom_cdn_domain' => 'cdn.example.com' ) );

		$this->api->purge_url( 'https://cdn.example.com/a.jpg' );

		$this->assertCount( 1, $this->http_requests );
	}

	/**
	 * A failed purge on one hostname doesn't stop the other, and its error is returned.
	 */
	public function test_purge_url_returns_first_error_and_still_purges_custom_domain() {
		$this->configure_plugin( array( 'custom_cdn_domain' => 'cdn.example.com' ) );
		$this->http_response_code = function ( $url ) {
			return false !== strpos( $url, 'b-cdn.net' ) ? 400 : 404;
		};

		$result = $this->api->purge_url( 'https://test-zone.b-cdn.net/a.jpg' );

		$this->assertWPError( $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertCount( 2, $this->http_requests );
	}

	/**
	 * API errors come back as WP_Error carrying Bunny's message and status.
	 */
	public function test_request_returns_wp_error_on_4xx() {
		$this->http_response_code = 400;

		$result = $this->api->purge_url( 'https://test-zone.b-cdn.net/a.jpg' );

		$this->assertWPError( $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Starts at the last retry, so the test doesn't sleep through the backoff.
	 */
	public function test_request_logs_when_rate_limit_retries_run_out() {
		$this->http_response_code = 429;

		$log_file = wp_tempnam( 'bnog-log' );
		$old_log  = ini_set( 'error_log', $log_file );
		$result   = $this->api->request( '/purge', 'POST', array(), 3 );
		ini_set( 'error_log', (string) $old_log );
		$log = file_get_contents( $log_file );
		unlink( $log_file );

		$this->assertWPError( $result );
		$this->assertSame( 'rate_limited', $result->get_error_code() );
		$this->assertCount( 1, $this->http_requests );
		$this->assertStringContainsString( '[Bunny.net Offload][ERROR] API error (429)', $log );
	}

	public function test_request_without_api_key_makes_no_call() {
		bunny_net_offload_gelform()->auth->delete_api_key();

		$result = $this->api->purge_url( 'https://test-zone.b-cdn.net/a.jpg' );

		$this->assertWPError( $result );
		$this->assertSame( 'no_api_key', $result->get_error_code() );
		$this->assertEmpty( $this->http_requests );
	}
}
