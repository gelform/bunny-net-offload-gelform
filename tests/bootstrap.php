<?php
/**
 * PHPUnit bootstrap file for Bunny.net Offload by Gelform.
 *
 * Uses the WordPress test library and core from Composer (wp-phpunit/wp-phpunit,
 * roots/wordpress-no-content). Run `composer install`, start the database with
 * `bin/mysql.sh start`, then `composer test`. See TESTING.md.
 *
 * @package BunnyNetOffloadGelform
 */

$_plugin_dir = dirname( __DIR__ );

if ( ! file_exists( $_plugin_dir . '/vendor/autoload.php' ) ) {
	echo "Dev dependencies missing: run `composer install` in the plugin root.\n"; // phpcs:ignore
	exit( 1 );
}

// Composer's autoload sets WP_PHPUNIT__DIR to the wp-phpunit test library.
require_once $_plugin_dir . '/vendor/autoload.php';

if ( false === getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) {
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
}

$_tests_dir = getenv( 'WP_PHPUNIT__DIR' );

require_once "{$_tests_dir}/includes/functions.php";

/**
 * Load the plugin.
 */
function _manually_load_plugin() {
	require dirname( __DIR__ ) . '/bunny-net-offload-gelform.php';
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

require "{$_tests_dir}/includes/bootstrap.php";

require_once __DIR__ . '/includes/class-bnog-unit-test-case.php';
