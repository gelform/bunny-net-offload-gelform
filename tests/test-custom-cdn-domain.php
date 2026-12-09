<?php
/**
 * Tests that the settings form saves the custom CDN domain.
 *
 * Regression: the pattern that strips a path used its own delimiter inside a character
 * class, so preg_replace() failed and every save emptied the domain.
 *
 * @package BunnyNetOffloadGelform
 */

class BNOG_Test_Custom_CDN_Domain extends BNOG_Unit_Test_Case {

	public function set_up() {
		parent::set_up();
		$this->configure_plugin();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ) );
	}

	public function tear_down() {
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * The handler exits after its redirect, so leave it by throwing.
	 *
	 * @param string $location Redirect URL.
	 * @throws WPDieException Always.
	 */
	public function stop_at_redirect( $location ) {
		throw new WPDieException( $location );
	}

	/**
	 * Submit the settings form.
	 *
	 * @param string $domain Custom domain as typed.
	 * @return string Saved domain.
	 */
	private function save_domain( $domain ) {
		$_POST = wp_slash(
			array(
				'bnog_action'         => 'save_settings',
				'bnog_settings_nonce' => wp_create_nonce( 'bnog_save_settings' ),
				'keep_local_files'    => '1',
				'custom_cdn_domain'   => $domain,
			)
		);

		try {
			bunny_net_offload_gelform()->admin->handle_save_settings();
			$this->fail( 'The settings were not saved.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'settings-updated=true', $e->getMessage() );
		}

		return bunny_net_offload_gelform()->get_config( 'custom_cdn_domain' );
	}

	/**
	 * @dataProvider data_domains
	 *
	 * @param string $typed Domain as typed.
	 * @param string $saved Expected saved domain.
	 */
	public function test_domain_is_saved( $typed, $saved ) {
		$this->assertSame( $saved, $this->save_domain( $typed ) );
	}

	public function data_domains() {
		return array(
			'plain'             => array( 'cdn.example.com', 'cdn.example.com' ),
			'surrounding space' => array( ' cdn.example.com ', 'cdn.example.com' ),
			'https'             => array( 'https://cdn.example.com', 'cdn.example.com' ),
			'http and slash'    => array( 'http://cdn.example.com/', 'cdn.example.com' ),
			'path'              => array( 'cdn.example.com/wp-content/uploads', 'cdn.example.com' ),
			'query'             => array( 'cdn.example.com?a=b', 'cdn.example.com' ),
			'fragment'          => array( 'cdn.example.com#top', 'cdn.example.com' ),
			'full URL'          => array( 'https://cdn.example.com/path/?a=b#top', 'cdn.example.com' ),
			'invalid'           => array( 'not a domain!', '' ),
			'empty'             => array( '', '' ),
		);
	}

	public function test_saved_domain_is_used_in_urls_until_it_is_cleared() {
		$attachment_id = self::factory()->attachment->create_object( 'canola.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $attachment_id, '_bnog_cdn_url', 'https://test-zone.b-cdn.net/wp-content/uploads/canola.jpg' );

		$rewriter = bunny_net_offload_gelform()->url_rewriter;
		$local    = 'http://example.org/wp-content/uploads/canola.jpg';

		// Fill the rewriter's caches with the default domain first.
		$this->assertSame( 'https://test-zone.b-cdn.net/wp-content/uploads/canola.jpg', $rewriter->filter_attachment_url( $local, $attachment_id ) );

		$this->save_domain( 'https://cdn.example.com/' );
		$this->assertSame( 'https://cdn.example.com/wp-content/uploads/canola.jpg', $rewriter->filter_attachment_url( $local, $attachment_id ) );
		$this->assertSame( '<img src="https://cdn.example.com/wp-content/uploads/canola.jpg">', $rewriter->filter_content( '<img src="' . $local . '">' ) );

		$this->save_domain( '' );
		$this->assertSame( 'https://test-zone.b-cdn.net/wp-content/uploads/canola.jpg', $rewriter->filter_attachment_url( $local, $attachment_id ) );
	}
}
