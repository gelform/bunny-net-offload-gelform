<?php
/**
 * Base test case: blocks real HTTP and records outgoing requests.
 *
 * Every request the plugin makes during a test is answered by a fake
 * response (200 by default) and recorded in $this->http_requests, so tests
 * can assert on what would have been sent to Bunny without touching the network.
 *
 * @package BunnyNetOffloadGelform
 */

abstract class BNOG_Unit_Test_Case extends WP_UnitTestCase {

	/**
	 * Requests made during the current test: each array( 'url', 'method', 'body', 'headers' ).
	 *
	 * @var array
	 */
	protected $http_requests = array();

	/**
	 * Fake response: an HTTP code, a WP_Error (simulates a connection failure),
	 * or a callable( $url, $args ) returning either.
	 *
	 * @var int|WP_Error|callable
	 */
	protected $http_response_code = 200;

	/**
	 * Request start time, which queue tests change.
	 *
	 * @var float
	 */
	private $request_time;

	public function set_up() {
		parent::set_up();

		$this->request_time = $_SERVER['REQUEST_TIME_FLOAT'];

		$this->http_requests      = array();
		$this->http_response_code = 200;
		add_filter( 'pre_http_request', array( $this, 'intercept_http' ), 10, 3 );

		$this->reset_plugin_caches();
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'intercept_http' ), 10 );
		$this->reset_plugin_caches();
		$_SERVER['REQUEST_TIME_FLOAT'] = $this->request_time;
		parent::tear_down();
	}

	/**
	 * Record a request and return a fake response instead of sending it.
	 *
	 * @param false|array $preempt Short-circuit value.
	 * @param array       $args    Request args.
	 * @param string      $url     Request URL.
	 * @return array Fake response.
	 */
	public function intercept_http( $preempt, $args, $url ) {
		$this->http_requests[] = array(
			'url'     => $url,
			'method'  => isset( $args['method'] ) ? $args['method'] : 'GET',
			'body'    => isset( $args['body'] ) ? $args['body'] : null,
			'headers' => isset( $args['headers'] ) ? $args['headers'] : array(),
		);

		$code = is_callable( $this->http_response_code )
			? call_user_func( $this->http_response_code, $url, $args )
			: $this->http_response_code;

		if ( is_wp_error( $code ) ) {
			return $code;
		}

		return array(
			'headers'  => array(),
			'body'     => '{}',
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Requests made with a given method, optionally filtered by URL substring.
	 *
	 * @param string $method   HTTP method.
	 * @param string $contains Optional substring the URL must contain.
	 * @return array List of URLs.
	 */
	protected function requested_urls( $method, $contains = '' ) {
		$urls = array();

		foreach ( $this->http_requests as $request ) {
			if ( $method === $request['method'] && ( '' === $contains || false !== strpos( $request['url'], $contains ) ) ) {
				$urls[] = $request['url'];
			}
		}

		return $urls;
	}

	/**
	 * Configure the plugin as connected to a fake storage zone and pull zone.
	 *
	 * @param array $overrides Config values to override.
	 */
	protected function configure_plugin( $overrides = array() ) {
		update_option(
			'bnog_config',
			array_merge(
				array(
					'cdn_url'               => 'https://test-zone.b-cdn.net',
					'storage_zone_name'     => 'test-zone',
					'storage_zone_password' => 'storage-password',
					'storage_hostname'      => 'storage.bunnycdn.com',
					'keep_local_files'      => true,
				),
				$overrides
			)
		);
		bunny_net_offload_gelform()->auth->set_api_key( 'test-api-key' );
		$this->reset_plugin_caches();
	}

	/**
	 * Call a private or protected method.
	 *
	 * @param object $object Instance.
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed Return value.
	 */
	protected function invoke_private( $object, $method, ...$args ) {
		$reflection = new ReflectionMethod( $object, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}
		return $reflection->invoke( $object, ...$args );
	}

	/**
	 * Clear values the plugin singletons cache between calls.
	 */
	protected function reset_plugin_caches() {
		bunny_net_offload_gelform()->url_rewriter->clear_availability_cache();
		bunny_net_offload_gelform()->url_rewriter->clear_failed_files_cache();
	}
}
