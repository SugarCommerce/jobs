<?php
/**
 * Booking from inside a run, and booking by a moment.
 *
 * @package SugarCommerce\Jobs
 */

declare( strict_types=1 );

namespace SugarCommerce\Jobs\Tests;

use SugarCommerce\Jobs\Scheduler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Action Scheduler counts an action that is running as booked. A job that
 * books its own next run -- the next batch, a hand-off, its next date --
 * found itself and booked nothing, and the chain stopped. These run actions
 * the way Action Scheduler's runner does (jobs_run_action()).
 */
final class BookingTest extends TestCase {

	/**
	 * Start clean.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		jobs_reset();
	}

	/**
	 * The actions waiting to run.
	 *
	 * @param string $hook The action.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function waiting( string $hook ): array {
		return array_values(
			array_filter(
				$GLOBALS['as_actions'],
				static fn( array $action ): bool => $hook === $action['hook'] && 'pending' === $action['status']
			)
		);
	}

	/**
	 * A job deferring itself from inside its run -- a hand-off to the next
	 * run -- is booked.
	 */
	public function test_a_running_job_defers_itself(): void {
		$queue = Scheduler::group( 'myplugin' );
		$runs  = 0;

		$queue->job(
			'myplugin_build',
			static function ( $id ) use ( $queue, &$runs ): void {
				++$runs;

				if ( $runs < 3 ) {
					$queue->defer( 'myplugin_build', $id );
				}
			}
		);

		$queue->defer( 'myplugin_build', 'build' );

		jobs_run_action( $this->waiting( 'myplugin_build' )[0]['id'] );

		$this->assertCount( 1, $this->waiting( 'myplugin_build' ), 'The hand-off was dropped: the run counted as booked.' );

		jobs_run_action( $this->waiting( 'myplugin_build' )[0]['id'] );
		jobs_run_action( $this->waiting( 'myplugin_build' )[0]['id'] );

		$this->assertSame( 3, $runs );
		$this->assertSame( [], $this->waiting( 'myplugin_build' ) );
	}

	/**
	 * once() and scheduled() leave the run asking out too.
	 */
	public function test_once_from_inside_its_run_is_booked(): void {
		$queue = Scheduler::group( 'myplugin' );
		$seen  = null;

		add_action(
			'myplugin_changed',
			static function () use ( $queue, &$seen ): void {
				$seen = $queue->scheduled( 'myplugin_changed', [] );

				$queue->once( 'myplugin_changed', [], 60 );
			}
		);

		$queue->once( 'myplugin_changed' );

		jobs_run_action( $this->waiting( 'myplugin_changed' )[0]['id'] );

		$this->assertFalse( $seen );
		$this->assertCount( 1, $this->waiting( 'myplugin_changed' ) );
	}

	/**
	 * Booked from inside a run, a duplicate is still one booking: the
	 * second ask finds the first.
	 */
	public function test_a_running_job_books_its_successor_once(): void {
		$queue = Scheduler::group( 'myplugin' );

		$queue->job(
			'myplugin_build',
			static function ( $id ) use ( $queue ): void {
				$queue->defer( 'myplugin_build', $id );
				$queue->defer( 'myplugin_build', $id );
			}
		);

		$queue->defer( 'myplugin_build', 'build' );

		jobs_run_action( $this->waiting( 'myplugin_build' )[0]['id'] );

		$this->assertCount( 1, $this->waiting( 'myplugin_build' ) );
	}

	/**
	 * Another request's run is still a booking: it reads the state when it
	 * runs, so asking for the same job meanwhile books nothing more.
	 */
	public function test_another_requests_run_still_deduplicates(): void {
		$queue = Scheduler::group( 'myplugin' );

		$queue->defer( 'myplugin_sync', 12 );

		$GLOBALS['as_actions'][0]['status'] = 'in-progress';

		$queue->defer( 'myplugin_sync', 12 );
		$queue->once( 'myplugin_sync', [ 12, 1 ] );

		$this->assertCount( 1, $GLOBALS['as_actions'] );
		$this->assertTrue( $queue->scheduled( 'myplugin_sync', [ 12, 1 ] ) );
	}

	/**
	 * Once the run is over -- finished or thrown -- nothing is left out:
	 * a plain duplicate is de-duplicated as ever.
	 */
	public function test_after_a_run_a_duplicate_is_deduplicated(): void {
		$queue = Scheduler::group( 'myplugin' );

		$queue->defer( 'myplugin_sync', 12 );
		$queue->defer( 'myplugin_sync', 13 );

		do_action( 'action_scheduler_begin_execute', 2, 'test' );
		do_action( 'action_scheduler_failed_execution', 2, new RuntimeException( 'Down.' ), 'test' );

		// Still waiting, as an action Action Scheduler will run again would be.
		$queue->defer( 'myplugin_sync', 13 );

		jobs_run_action( 1 );

		$queue->defer( 'myplugin_sync', 13 );

		$this->assertCount( 1, $this->waiting( 'myplugin_sync' ) );
	}

	/**
	 * A booking waiting for later, and a sooner one asked for by(): the
	 * sooner wins, and the later is taken back -- also while the action is
	 * running, which Action Scheduler answers with `true` in place of a
	 * date, and which hid the later booking.
	 */
	public function test_by_moves_a_later_booking_while_running(): void {
		$queue = Scheduler::group( 'myplugin' );
		$now   = time();

		add_action(
			'myplugin_due',
			static function () use ( $queue, $now ): void {
				$queue->by( 'myplugin_due', [], $now + 60 );
			}
		);

		$queue->by( 'myplugin_due', [], $now );
		$queue->schedule( 'myplugin_due', [], $now + DAY_IN_SECONDS );

		jobs_run_action( 1 );

		$waiting = $this->waiting( 'myplugin_due' );

		$this->assertCount( 1, $waiting );
		$this->assertSame( $now + 60, $waiting[0]['timestamp'] );
	}

	/**
	 * defer_by(): a deferred job made sure to run by a moment. A later one
	 * deferred before is moved to it, a sooner one stands, and a job
	 * booking its own next date from inside its run is booked.
	 */
	public function test_defer_by_books_the_soonest_moment(): void {
		$queue = Scheduler::group( 'myplugin' );
		$now   = time();

		$queue->defer( 'myplugin_resume', 7, 1, DAY_IN_SECONDS );

		$this->assertTrue( $queue->defer_by( 'myplugin_resume', 7, $now + HOUR_IN_SECONDS ) );
		$this->assertCount( 1, $this->waiting( 'myplugin_resume' ) );
		$this->assertSame( [ 7, 1 ], $this->waiting( 'myplugin_resume' )[0]['args'] );
		$this->assertSame( $now + HOUR_IN_SECONDS, $this->waiting( 'myplugin_resume' )[0]['timestamp'] );

		$this->assertTrue( $queue->defer_by( 'myplugin_resume', 7, $now + WEEK_IN_SECONDS ) );
		$this->assertSame( $now + HOUR_IN_SECONDS, $this->waiting( 'myplugin_resume' )[0]['timestamp'] );

		// Its run books its next date.
		$queue->job( 'myplugin_resume', static fn( $id ) => $queue->defer_by( 'myplugin_resume', $id, $now + WEEK_IN_SECONDS ) );

		jobs_run_action( $this->waiting( 'myplugin_resume' )[0]['id'] );

		$this->assertCount( 1, $this->waiting( 'myplugin_resume' ) );
		$this->assertSame( $now + WEEK_IN_SECONDS, $this->waiting( 'myplugin_resume' )[0]['timestamp'] );

		// No id, no job.
		$this->assertFalse( $queue->defer_by( 'myplugin_resume', 0, $now ) );
		$this->assertFalse( $queue->defer_by( 'myplugin_resume', '', $now ) );
	}
}
