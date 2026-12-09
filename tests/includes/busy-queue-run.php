<?php
/**
 * Run the sync queue in a process of its own, and hang during the upload until killed.
 *
 * Started by test_killed_process_does_not_block_the_next_run(). It loads WordPress from
 * the test database but writes nothing there: the test's open transaction has the
 * option rows locked, so the plugin's options are kept in memory instead.
 *
 * @package BunnyNetOffloadGelform
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$_SERVER['HTTP_HOST']       = 'example.org';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = '/';

define( 'DISABLE_WP_CRON', true );

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require dirname( __DIR__ ) . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
require dirname( __DIR__, 2 ) . '/bunny-net-offload-gelform.php';

$bnog_options = array(
	'bnog_upload_queue' => array( 1 ),
	'bnog_sync_status'  => array( 'running' => true ),
	'bnog_config'       => array(
		'cdn_url'               => 'https://test-zone.b-cdn.net',
		'storage_zone_name'     => 'test-zone',
		'storage_zone_password' => 'storage-password',
	),
);

foreach ( array_keys( $bnog_options ) as $bnog_option ) {
	add_filter(
		"pre_option_$bnog_option",
		function () use ( &$bnog_options, $bnog_option ) {
			return $bnog_options[ $bnog_option ];
		}
	);
	// Returning the old value makes update_option() skip the database.
	add_filter(
		"pre_update_option_$bnog_option",
		function ( $value, $old_value ) use ( &$bnog_options, $bnog_option ) {
			$bnog_options[ $bnog_option ] = $value;
			return $old_value;
		},
		10,
		2
	);
}

// The file to upload is passed by the test.
add_filter(
	'get_attached_file',
	function () use ( $argv ) {
		return $argv[1];
	}
);

add_filter(
	'pre_http_request',
	function () {
		echo "UPLOADING\n";
		sleep( 60 );
		exit;
	}
);

bunny_net_offload_gelform()->media_handler->process_queue();
