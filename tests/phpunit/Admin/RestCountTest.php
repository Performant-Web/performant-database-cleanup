<?php
/**
 * POST /perfdbc/v1/count (SPEC §8 F3, §9 component 15).
 *
 * @package Performant\DatabaseCleanup
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Row counts of fixtures.

namespace Performant\DatabaseCleanup\Tests\Admin;

use Performant\DatabaseCleanup\Kinds\Posts;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers the count route.
 */
class RestCountTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		remove_all_filters( 'perfdbc_kinds' );
		parent::tear_down();
	}

	private function post_count( array $params ): \WP_REST_Response {
		global $wp_rest_server;
		$request = new WP_REST_Request( 'POST', '/perfdbc/v1/count' );
		$request->set_body_params( $params );
		return $wp_rest_server->dispatch( $request );
	}

	public function test_auto_drafts_counted_with_examples_and_ticket() {
		for ( $i = 0; $i < 2; $i++ ) {
			self::factory()->post->create(
				array(
					'post_status' => 'auto-draft',
					'post_title'  => 'Draft ' . $i,
					'post_date'   => Posts::site_time( time() - 30 * DAY_IN_SECONDS ),
				)
			);
		}
		$response = $this->post_count( array( 'kind' => 'auto_drafts' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $data['number'] );
		$this->assertCount( 2, $data['examples'] );
		$this->assertFalse( $data['capped'] );
		$this->assertIsArray( get_transient( 'perfdbc_ticket_auto_drafts' ) );
		$this->assertSame( get_current_user_id(), get_transient( 'perfdbc_ticket_auto_drafts' )['user'] );
	}

	public function test_revision_settings_are_saved_and_used() {
		global $wpdb;
		$post_id = self::factory()->post->create();
		$old     = Posts::site_time( time() - 11 * DAY_IN_SECONDS );
		for ( $i = 0; $i < 6; $i++ ) {
			$id = self::factory()->post->create(
				array(
					'post_type'   => 'revision',
					'post_status' => 'inherit',
					'post_parent' => $post_id,
					'post_date'   => $old,
				)
			);
			$wpdb->update( $wpdb->posts, array( 'post_date' => $old ), array( 'ID' => $id ) );
		}
		$data = $this->post_count(
			array(
				'kind'           => 'revisions',
				'revisions_days' => 10,
				'revisions_keep' => 2,
			)
		)->get_data();

		$this->assertSame( 4, $data['number'] );
		$settings = get_option( 'perfdbc_settings' );
		$this->assertSame( 10, (int) $settings['revisions_days'] );
		$this->assertSame( 2, (int) $settings['revisions_keep'] );
	}

	public function test_orphans_answer_and_make_no_ticket() {
		global $wpdb;
		$response = $this->post_count( array( 'kind' => 'orphans' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'orphans', $data['kind'] );
		foreach ( array( 'postmeta', 'commentmeta', 'termmeta' ) as $key ) {
			$this->assertIsInt( $data[ $key ] );
			$this->assertFalse( $data['capped'][ $key ] );
		}
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%perfdbc_ticket_%'" ) );
	}

	/**
	 * Out-of-range input is a 400 and saves nothing.
	 *
	 * @dataProvider invalid
	 * @param array $params Request parameters.
	 */
	public function test_invalid_params_get_400_and_change_nothing( array $params ) {
		$response = $this->post_count( $params );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertFalse( get_option( 'perfdbc_settings' ) );
	}

	public function invalid(): array {
		return array(
			'kind' => array( array( 'kind' => 'everything' ) ),
			'keep' => array(
				array(
					'kind'           => 'revisions',
					'revisions_keep' => 0,
				),
			),
			'days' => array(
				array(
					'kind'           => 'revisions',
					'revisions_days' => 4000,
				),
			),
		);
	}

	public function test_a_filtered_out_kind_is_unknown() {
		add_filter(
			'perfdbc_kinds',
			function ( $kinds ) {
				unset( $kinds['spam_comments'] );
				return $kinds;
			}
		);
		$response = $this->post_count( array( 'kind' => 'spam_comments' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfdbc_unknown_kind', $response->get_data()['code'] );
	}

	public function test_a_count_changes_only_options() {
		global $wpdb;
		$tables = $wpdb->get_col( 'SHOW TABLES' );
		$before = array();
		foreach ( $tables as $table ) {
			if ( $table !== $wpdb->options ) {
				$before[ $table ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
			}
		}
		$this->post_count( array( 'kind' => 'auto_drafts' ) );
		$this->post_count( array( 'kind' => 'orphans' ) );
		foreach ( $before as $table => $rows ) {
			$this->assertSame( $rows, (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ), $table );
		}
	}
}
