<?php
/**
 * Tests for a site where Action Scheduler could not load.
 *
 * @package SugarCommerce\Jobs
 */

declare( strict_types=1 );

namespace SugarCommerce\Jobs\Tests;

use SugarCommerce\Jobs\Scheduler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * No scheduler: work runs where it stands, or is left for the caller.
 *
 * Run on their own, with WITHOUT_ACTION_SCHEDULER set, so that none of its
 * functions exist -- `composer test` does both runs. A function cannot be
 * undefined once it is, so the two cannot share a process.
 */
#[Group( 'without-action-scheduler' )]
final class WithoutActionSchedulerTest extends TestCase {

	/**
	 * Empty the registries; skip in the run that has a scheduler.
	 */
	protected function setUp(): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			$this->markTestSkipped( 'Runs without Action Scheduler: WITHOUT_ACTION_SCHEDULER=1.' );
		}

		jobs_reset();
	}

	/**
	 * by() books on WP-Cron, as a single event, and moves a later one.
	 */
	public function test_by_books_on_wp_cron(): void {
		$queue = Scheduler::group( 'myplugin' );
		$now   = time();

		$this->assertTrue( $queue->by( 'myplugin_due', [], $now + 600 ) );
		$this->assertTrue( $queue->by( 'myplugin_due', [], $now + 60 ) );
		$this->assertTrue( $queue->by( 'myplugin_due', [], $now + 3600 ) );

		$this->assertCount( 1, $GLOBALS['cron_queue'] );
		$this->assertSame( $now + 60, wp_next_scheduled( 'myplugin_due', [] ) );
	}

	/**
	 * It says so.
	 */
	public function test_it_is_not_available(): void {
		$this->assertFalse( Scheduler::available() );
	}

	/**
	 * A deferred job runs now, with its id and attempt.
	 */
	public function test_a_deferred_job_runs_now(): void {
		$ran   = [];
		$queue = Scheduler::group( 'myplugin' );

		$queue->job(
			'myplugin_sync',
			static function ( $id, $attempt ) use ( &$ran ): void {
				$ran[] = [ $id, $attempt ];
			}
		);

		$queue->defer( 'myplugin_sync', 12 );

		$this->assertSame( [ [ 12, 1 ] ], $ran );
	}

	/**
	 * A job declared with `cron` is booked on WP-Cron, once, not run.
	 */
	public function test_a_cron_job_is_booked_on_wp_cron_not_run(): void {
		$ran   = 0;
		$queue = Scheduler::group( 'myplugin' );

		$queue->job(
			'myplugin_push',
			static function () use ( &$ran ): void {
				++$ran;
			},
			[ 'cron' => true ]
		);

		$queue->defer( 'myplugin_push', 12 );
		$queue->defer( 'myplugin_push', 12 );

		$this->assertSame( 0, $ran );
		$this->assertCount( 1, $GLOBALS['cron_queue'] );
		$this->assertSame( [ 12, 1 ], $GLOBALS['cron_queue'][0]['args'] );
		$this->assertTrue( $queue->waiting( 'myplugin_push', 12 ) );

		// And its retry goes there too, rather than being given up on.
		$this->assertTrue( $queue->failed( 'myplugin_push', 12, 1, 503 ) );
		$this->assertCount( 2, $GLOBALS['cron_queue'] );
		$this->assertSame( [ 12, 2 ], $GLOBALS['cron_queue'][1]['args'] );
	}

	/**
	 * What was booked on WP-Cron in Action Scheduler's place comes out of
	 * the calendar the same way: exactly those arguments, nothing else.
	 */
	public function test_a_job_booked_on_wp_cron_can_be_unscheduled(): void {
		$queue = Scheduler::group( 'myplugin' );

		$queue->job( 'myplugin_push', static fn() => null, [ 'cron' => true ] );
		$queue->defer( 'myplugin_push', 12 );
		$queue->defer( 'myplugin_push', 13 );
		$queue->by( 'myplugin_due', [ 'a' ], time() + 60 );

		$queue->unschedule( 'myplugin_push', [ 12, 1 ] );
		$queue->unschedule( 'myplugin_due', [ 'a' ] );

		$this->assertFalse( wp_next_scheduled( 'myplugin_push', [ 12, 1 ] ) );
		$this->assertFalse( wp_next_scheduled( 'myplugin_due', [ 'a' ] ) );
		$this->assertNotFalse( wp_next_scheduled( 'myplugin_push', [ 13, 1 ] ), 'Another id stays booked.' );
	}

	/**
	 * A job nobody declared has nothing to run, and nothing breaks.
	 */
	public function test_an_undeclared_job_does_nothing(): void {
		Scheduler::group( 'myplugin' )->defer( 'myplugin_unknown', 12 );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A failure is given up on at once: the same second fails the same way.
	 */
	public function test_a_failure_is_not_retried_in_the_same_request(): void {
		$runs    = 0;
		$gave_up = 0;
		$queue   = Scheduler::group(
			'myplugin',
			[
				'gave_up' => static function () use ( &$gave_up ): void {
					++$gave_up;
				},
			]
		);

		$queue->job(
			'myplugin_sync',
			static function ( $id, $attempt ) use ( &$runs, $queue ): void {
				++$runs;

				$queue->failed( 'myplugin_sync', $id, $attempt, 0 );
			}
		);

		$queue->defer( 'myplugin_sync', 12 );

		$this->assertSame( 1, $runs );
		$this->assertSame( 1, $gave_up );
	}

	/**
	 * The caller's own actions are its to run.
	 */
	public function test_single_actions_are_refused(): void {
		$queue = Scheduler::group( 'myplugin' );

		$this->assertFalse( $queue->later( 'myplugin_deliver', [ 'x' ] ) );
		$this->assertFalse( $queue->once( 'myplugin_changed' ) );
		$this->assertFalse( $queue->scheduled( 'myplugin_deliver' ) );
		$this->assertNull( $queue->next_run( 'myplugin_deliver' ) );
		$this->assertFalse( $queue->unschedule_all() );
	}

	/**
	 * Nothing recurring is put anywhere, and nothing breaks.
	 */
	public function test_a_recurring_job_waits_for_a_scheduler(): void {
		$GLOBALS['jobs_did']['init'] = 1;

		$this->assertTrue( Scheduler::group( 'myplugin' )->recurring( 'myplugin_sweep', DAY_IN_SECONDS, static fn() => null ) );
		$this->assertFalse( Scheduler::group( 'myplugin' )->schedule_recurring( 'myplugin_sweep' ) );
	}

	/**
	 * A recurring job that asks for WP-Cron is booked there, once, on a
	 * schedule WP-Cron knows by name.
	 */
	public function test_a_recurring_job_falls_back_to_wp_cron(): void {
		$GLOBALS['jobs_did']['init'] = 1;

		$queue = Scheduler::group( 'myplugin' );

		$this->assertTrue( $queue->recurring( 'myplugin_sweep', 600, static fn() => null, [ 'cron' => true, 'first' => 300 ] ) );
		$this->assertTrue( $queue->schedule_recurring( 'myplugin_sweep' ) );
		$this->assertTrue( $queue->schedule_recurring( 'myplugin_sweep' ) );

		$this->assertCount( 1, $GLOBALS['cron_queue'] );
		$this->assertSame( 'myplugin_every_600', $GLOBALS['cron_queue'][0]['recurrence'] );
		$this->assertEqualsWithDelta( time() + 300, $GLOBALS['cron_queue'][0]['timestamp'], 2 );
		$this->assertSame( 600, wp_get_schedules()['myplugin_every_600']['interval'] ?? 0 );
	}

	/**
	 * Not wanted, it is taken off WP-Cron too.
	 */
	public function test_a_cron_job_not_wanted_is_cleared(): void {
		$GLOBALS['jobs_did']['init'] = 1;
		$wanted                      = true;

		$queue = Scheduler::group( 'myplugin' );
		$queue->recurring( 'myplugin_sweep', 600, static fn() => null, [ 'cron' => true, 'wanted' => static function () use ( &$wanted ): bool {
			return $wanted;
		} ] );

		$queue->schedule_recurring( 'myplugin_sweep' );
		$this->assertCount( 1, $GLOBALS['cron_queue'] );

		$wanted = false;

		$this->assertFalse( $queue->schedule_recurring( 'myplugin_sweep' ) );
		$this->assertSame( [], $GLOBALS['cron_queue'] );
	}

	/**
	 * A wall-clock job is not booked, and the note of it is not written.
	 */
	public function test_a_wall_clock_job_is_not_booked(): void {
		$job = Scheduler::group( 'myplugin' )->at( 'myplugin_digest', static fn() => null, [ 'time' => '08:00', 'every' => 'day' ] );

		$job->ensure( true );

		$this->assertFalse( $job->book( 'day' ) );
		$this->assertSame( '', $job->booked() );
	}

	/**
	 * load() requires the first copy it can read, once.
	 */
	public function test_load_requires_the_first_readable_copy(): void {
		$dir  = sys_get_temp_dir() . '/cron-load-' . bin2hex( random_bytes( 4 ) );
		$file = $dir . '/action-scheduler.php';

		mkdir( $dir );
		file_put_contents( $file, '<?php $GLOBALS["cron_loaded"] = ( $GLOBALS["cron_loaded"] ?? 0 ) + 1;' );

		try {
			$this->assertFalse( Scheduler::load( $dir . '/missing.php' ) );
			$this->assertTrue( Scheduler::load( $dir . '/missing.php', $file ) );
			$this->assertTrue( Scheduler::load( $file ) );
			$this->assertSame( 1, $GLOBALS['cron_loaded'] );
		} finally {
			unlink( $file );
			rmdir( $dir );
		}
	}
}
