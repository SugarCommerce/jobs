<?php
/**
 * Several syncs run one after another.
 *
 * @package SugarCommerce\Jobs
 */

declare( strict_types=1 );

namespace SugarCommerce\Jobs\Tests;

use SugarCommerce\Jobs\Sequence;
use SugarCommerce\Jobs\Sync;
use SugarCommerce\Jobs\SyncRoutes;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_REST_Request;

/**
 * A sequence draws Start or Continue by whether a run is under way, hands
 * the script its steps, those done and the syncs that end it, and asks the
 * server's `start` and `finish` over REST, for those allowed.
 */
final class SequenceTest extends TestCase {

	protected function setUp(): void {
		jobs_reset();
		Sequence::reset();

		foreach ( array_keys( Sync::all() ) as $id ) {
			Sync::unregister( (string) $id );
		}

		foreach ( [ 'import_products', 'import_orders', 'import_retry' ] as $id ) {
			Sync::register(
				$id,
				[
					'title'            => $id,
					'data_callback'    => static fn(): array => [],
					'process_callback' => static fn(): bool => true,
				]
			);
		}
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	/**
	 * The import, as a plugin registers it.
	 *
	 * @param array<string, mixed> $config Over these.
	 */
	private function sequence( array $config = [] ): Sequence {
		return Sync::sequence(
			'shop_import',
			array_merge(
				[
					'steps'        => [ 'import_products', 'import_orders' ],
					'done'         => static fn(): array => [ 'import_orders', 'not_a_step' ],
					'running'      => static fn(): bool => false,
					'finish_after' => [ 'import_retry' ],
					'labels'       => [
						'start'    => 'Start Import',
						'continue' => 'Continue Import',
					],
				],
				$config
			)
		);
	}

	public function test_start_or_continue_and_the_script_given_the_steps(): void {
		$buttons = $this->sequence()->buttons();
		$handle  = Sync::script_handle();

		$this->assertSame(
			'<button type="button" class="button button-primary sugar-sequence-start" data-sequence-id="shop_import" data-sync-build="' . $handle . '">Start Import</button>'
			. '<button type="button" class="button button-primary sugar-sequence-continue" data-sequence-id="shop_import" data-sync-build="' . $handle . '" hidden>Continue Import</button>',
			$buttons
		);

		$inline = implode( "\n", $GLOBALS['jobs_inline'][ $handle ] );

		$this->assertTrue( wp_script_is( $handle ) );
		$this->assertStringContainsString( '.syncs["import_retry"]=', $inline, 'A sync that ends it is the script\'s too.' );
		$this->assertMatchesRegularExpression( '/\.sequences\["shop_import"\]=\{"steps":\["import_products","import_orders"\],"done":\{"import_orders":true\},"finishAfter":\["import_retry"\],"doneLabel":"Done","restUrl":"[^"]+","restNonce":"nonce-wp_rest"\};/', $inline );

		// Its config comes after the copy's entry is made.
		$this->assertLessThan( strpos( $inline, '.sequences[' ), strpos( $inline, '{syncs:{}}' ) );

		$running = $this->sequence( [ 'running' => true ] )->buttons();

		$this->assertStringContainsString( 'sugar-sequence-start" data-sequence-id="shop_import" data-sync-build="' . $handle . '" hidden>', $running );
		$this->assertStringContainsString( 'sugar-sequence-continue" data-sequence-id="shop_import" data-sync-build="' . $handle . '">', $running );
	}

	public function test_nothing_for_somebody_who_may_not_run_it(): void {
		$GLOBALS['jobs_caps'] = [];

		$this->assertSame( '', $this->sequence()->buttons() );
		$this->assertFalse( wp_script_is( Sync::script_handle() ) );

		$denied = SyncRoutes::check_sequence_permission( new WP_REST_Request( [ 'sequence_id' => 'shop_import' ] ) );

		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertSame( 'rest_forbidden', $denied->get_error_code() );
		$this->assertSame( 'unknown_sequence', SyncRoutes::check_sequence_permission( new WP_REST_Request( [ 'sequence_id' => 'nope' ] ) )->get_error_code() );
	}

	public function test_the_server_is_told_a_run_begins_and_ends(): void {
		$said = [];

		$this->sequence(
			[
				'start'  => static function () use ( &$said ) {
					$said[] = 'start';

					return true;
				},
				'finish' => static function () use ( &$said ): string {
					$said[] = 'finish';

					return 'complete';
				},
			]
		);

		SyncRoutes::register_routes();

		$this->assertArrayHasKey( SyncRoutes::rest_namespace() . '/sequence/start', $GLOBALS['jobs_routes'] );
		$this->assertTrue( SyncRoutes::check_sequence_permission( new WP_REST_Request( [ 'sequence_id' => 'shop_import' ] ) ) );

		$request = new WP_REST_Request( [ 'sequence_id' => 'shop_import' ] );

		$this->assertSame( 200, SyncRoutes::handle_sequence_start( $request )->get_status() );
		$this->assertSame( 'complete', SyncRoutes::handle_sequence_finish( $request )->get_data()['result'] );
		$this->assertSame( [ 'start', 'finish' ], $said );

		// A start that refuses is an error the button hears.
		$this->sequence( [ 'start' => static fn(): WP_Error => new WP_Error( 'no_key', 'Connect first.' ) ] );

		$refused = SyncRoutes::handle_sequence_start( $request );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'Connect first.', $refused->get_error_message() );
	}

	public function test_the_script_runs_the_steps(): void {
		$script = (string) file_get_contents( dirname( __DIR__ ) . '/assets/js/sync.js' );

		$this->assertStringContainsString( "'.sugar-sequence-start, .sugar-sequence-continue'", $script );
		$this->assertStringContainsString( "'sequence/' + what", $script );
		$this->assertStringContainsString( '[data-sequence-step]', $script );
	}
}
