<?php
/**
 * WordPress test-suite config, loaded by wp-phpunit via WP_PHPUNIT__TESTS_CONFIG.
 *
 * Defaults match bin/mysql.sh (native MySQL on /tmp/mysql-bnog.sock, root/root).
 * CI overrides them with WP_TESTS_DB_* environment variables.
 *
 * The test suite DROPS AND RECREATES every table in this database on each run.
 * Never point it at a real site's database.
 *
 * @package BunnyNetOffloadGelform
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/vendor/roots/wordpress-no-content/' );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'wordpress_test' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'root' );
define( 'DB_PASSWORD', false !== getenv( 'WP_TESTS_DB_PASSWORD' ) ? getenv( 'WP_TESTS_DB_PASSWORD' ) : 'root' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: 'localhost:/tmp/mysql-bnog.sock' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

// BNOG_Unit_Test_Case fakes all HTTP, but only while a test runs. WordPress's cleanup between
// test classes must not reach Bunny either.
define( 'WP_HTTP_BLOCK_EXTERNAL', true );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
