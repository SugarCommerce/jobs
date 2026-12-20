<?php
/**
 * Scheduling: running a job now, once, later, at a time or on repeat, and taking it back.
 *
 * @package     SugarCommerce\Jobs
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Jobs\Traits\Scheduler;

use SugarCommerce\Dates\Clock;
use SugarCommerce\Jobs\LocalJob;

/**
 * Scheduling: running a job now, once, later, at a time or on repeat, and taking it back.
 *
 * Through Action Scheduler when it is there, and WP-Cron when it is not.
 *
 * @since 1.0.0
 */
trait Scheduling {

	/**
	 * Queue an action for a moment. No deduplication, no retry.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $hook      The action.
	 * @param array<int, mixed> $args      What it is handed.
	 * @param int               $timestamp When.
	 *
	 * @return bool False without a scheduler, or when it refused the action:
	 *              arguments longer than 8,000 characters as JSON, say.
	 */
	public function schedule( string $hook, array $args, int $timestamp ): bool {
		if ( ! self::available() ) {
			return false;
		}

		return self::stored( as_schedule_single_action( $timestamp, $hook, $args, $this->group ) );
	}

	/**
	 * Queue an action, unless the same one is already waiting.
	 *
	 * For "something changed, tell them in a minute": ten changes in that
	 * minute are one action, which reads the state when it runs. The first
	 * booking stands: for "run by then", where a sooner one should win, use
	 * self::by().
	 *
	 * The run asking is not a booking: an action booking itself again from
	 * inside its own run is booked (self::queued()).
	 *
	 * @since 1.0.0
	 *
	 * @param string            $hook  The action.
	 * @param array<int, mixed> $args  What it is handed, and matched on.
	 * @param int               $delay Seconds to wait first.
	 *
	 * @return bool False without a scheduler, or when it refused the action.
	 */
	public function once( string $hook, array $args = [], int $delay = 0 ): bool {
		if ( ! self::available() ) {
			return false;
		}

		if ( $this->queued( $hook, $args ) ) {
			return true;
		}

		return $this->schedule( $hook, $args, Clock::time() + max( 0, $delay ) );
	}

	/**
	 * Make sure an action runs by a moment: booked for then, unless the same
	 * one is already booked sooner.
	 *
	 * For work that is due at a time worked out from the data -- the next
	 * reminder, the end of a sale -- in place of a job that wakes every few
	 * minutes to look. A booking waiting for later than this is moved to
	 * it; one for sooner is left, and its run books the next. Only waiting
	 * bookings count: one running this moment -- the run asking, booking its
	 * successor, or another request's -- has already read what it reads.
	 *
	 * On WP-Cron without Action Scheduler, as a single event: it is always
	 * there, and a moment worked out from the data is not a job to lose.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $hook      The action.
	 * @param array<int, mixed> $args      What it is handed, and matched on.
	 * @param int               $timestamp When it should run at the latest.
	 *
	 * @return bool Whether it is booked for then or sooner.
	 */
	public function by( string $hook, array $args, int $timestamp ): bool {
		if ( '' === $hook ) {
			return false;
		}

		if ( self::available() ) {
			if ( $this->waiting_by( $hook, $args, $timestamp ) ) {
				return true;
			}

			// Booked before the one waiting for later is taken out, if there
			// is one: refused, the later one still stands.
			$later = $this->waiting_ids( $hook, $args );

			if ( ! $this->schedule( $hook, $args, $timestamp ) ) {
				return false;
			}

			if ( [] === $later || self::cancel( $later ) ) {
				return true;
			}

			// No store to cancel one in, only the functions: both go, and
			// this one is booked again.
			$this->unschedule( $hook, $args );

			return $this->schedule( $hook, $args, $timestamp );
		}

		$next = wp_next_scheduled( $hook, $args );

		if ( false !== $next && (int) $next <= $timestamp ) {
			return true;
		}

		if ( false !== $next ) {
			wp_clear_scheduled_hook( $hook, $args );
		}

		return true === wp_schedule_single_event( $timestamp, $hook, $args );
	}

	/**
	 * Make sure a deferred job runs by a moment: self::by() for a job
	 * declared with self::job(), as its first attempt.
	 *
	 * For a job whose time is worked out from the data -- a subscription
	 * resumed on its date, a warning a day before a deadline -- and for a
	 * job booking its own next run for a time it has worked out. A job
	 * deferred for later is moved to this; one deferred for sooner is left.
	 *
	 * On WP-Cron without Action Scheduler, as self::by() is, never run where
	 * it stands: a job booked for a date is not due now.
	 *
	 * @since 1.0.0
	 *
	 * @param string     $hook      The job.
	 * @param int|string $id        What it concerns.
	 * @param int        $timestamp When it should run at the latest.
	 *
	 * @return bool Whether it is booked for then or sooner.
	 */
	public function defer_by( string $hook, int|string $id, int $timestamp ): bool {
		if ( is_string( $id ) ? '' === $id : $id < 1 ) {
			return false;
		}

		return $this->by( $hook, [ $id, 1 ], $timestamp );
	}

	/**
	 * Declare a recurring job.
	 *
	 * Attached now and put in the calendar once, on `init` -- Action
	 * Scheduler's store is not ready before then, and a job asked for
	 * earlier is silently not queued. Every `interval` seconds after that,
	 * counting from the first run, which is an hour away so that
	 * activating a plugin does not start its clear-out in the same request.
	 *
	 * Seconds, so a daily job drifts an hour when the clocks change. For
	 * "at eight in the morning" use self::at().
	 *
	 * Without Action Scheduler a recurring job is not booked anywhere,
	 * unless it asks for WP-Cron (`cron`): then it is an event at the same
	 * interval, under a schedule of its own, booked on the same requests.
	 * Once Action Scheduler is there again the WP-Cron event is taken back
	 * out, so the two never both run it. Off by default, because a job that
	 * has only ever run on Action Scheduler -- one that leans on its log, or
	 * on one run at a time -- should not quietly move.
	 *
	 * A job that is only sometimes wanted -- a sweep behind a setting that
	 * starts off -- says so with `wanted`. While it answers false nothing is
	 * booked, and a booking already in the calendar is taken out, on the
	 * next admin, cron or command-line request: a shop that never switches
	 * the feature on has no action running every few minutes for nothing.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $hook     The action.
	 * @param int                  $interval Seconds between runs.
	 * @param callable             $callback What runs.
	 * @param array<string, mixed> $config   {
	 *     Optional.
	 *
	 *     @type int               $first  Seconds from now to the first run.
	 *                                     An hour by default.
	 *     @type array<int, mixed> $args   What it is handed.
	 *     @type bool              $cron   Whether to fall back to WP-Cron
	 *                                     without Action Scheduler. False
	 *                                     by default.
	 *     @type callable          $wanted `(): bool`, whether it should be in
	 *                                     the calendar now. Always, when left
	 *                                     out.
	 * }
	 *
	 * @return bool False if it cannot run as described.
	 */
	public function recurring( string $hook, int $interval, callable $callback, array $config = [] ): bool {
		if ( '' === $hook || $interval < 1 ) {
			return false;
		}

		$this->recurring[ $hook ] = [
			'interval' => $interval,
			'first'    => max( 0, (int) ( $config['first'] ?? HOUR_IN_SECONDS ) ),
			'args'     => array_values( (array) ( $config['args'] ?? [] ) ),
			'cron'     => (bool) ( $config['cron'] ?? false ),
			'wanted'   => self::callable_or_null( $config['wanted'] ?? null ),
		];

		add_action( $hook, $callback, 10, count( $this->recurring[ $hook ]['args'] ) );

		// WP-Cron runs an event only on a schedule it knows by name, and
		// asks for the list every time it runs one: so the schedule is
		// named on every request, not only the one that books it.
		if ( $this->recurring[ $hook ]['cron'] ) {
			$name    = $this->cron_schedule( $interval );
			$display = sprintf( 'Every %d seconds', $interval );

			add_filter(
				'cron_schedules',
				static function ( $schedules ) use ( $name, $interval, $display ) {
					$schedules = (array) $schedules;

					$schedules[ $name ] ??= [
						'interval' => $interval,
						'display'  => $display,
					];

					return $schedules;
				}
			);
		}

		// On an admin, cron or command-line request, as at() tends its
		// calendar: a look at the calendar is two queries, and a visitor
		// to the front of the site -- or a webhook, or a REST call -- has
		// no business paying for them. Action Scheduler itself runs from
		// cron, so a job that has never been booked is booked on the
		// request that would run it.
		self::when_ready(
			function () use ( $hook ): void {
				if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
					$this->schedule_recurring( $hook );
				}
			},
			20
		);

		return true;
	}

	/**
	 * Put a recurring job in the calendar, if it is not there already.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook The action.
	 *
	 * @return bool Whether it is in the calendar.
	 */
	public function schedule_recurring( string $hook ): bool {
		$job = $this->recurring[ $hook ] ?? null;

		if ( null === $job ) {
			return false;
		}

		// Not wanted now: out of the calendar, wherever it was booked.
		if ( null !== $job['wanted'] && ! (bool) call_user_func( $job['wanted'] ) ) {
			$this->unschedule( $hook, $job['args'] );

			if ( $job['cron'] ) {
				wp_clear_scheduled_hook( $hook, $job['args'] );
			}

			return false;
		}

		if ( self::available() && function_exists( 'as_schedule_recurring_action' ) ) {
			// Booked on WP-Cron while Action Scheduler was missing, and
			// Action Scheduler is back: one calendar, or it runs twice.
			if ( $job['cron'] && false !== wp_next_scheduled( $hook, $job['args'] ) ) {
				wp_clear_scheduled_hook( $hook, $job['args'] );
			}

			if ( as_has_scheduled_action( $hook, $job['args'], $this->group ) ) {
				return true;
			}

			return self::stored( as_schedule_recurring_action( Clock::time() + $job['first'], $job['interval'], $hook, $job['args'], $this->group ) );
		}

		if ( ! $job['cron'] ) {
			return false;
		}

		if ( false !== wp_next_scheduled( $hook, $job['args'] ) ) {
			return true;
		}

		return true === wp_schedule_event( Clock::time() + max( 1, $job['first'] ), $this->cron_schedule( $job['interval'] ), $hook, $job['args'] );
	}

	/**
	 * The name of the WP-Cron schedule for an interval: the group's own,
	 * so two plugins with the same interval do not fight over one name.
	 *
	 * @since 1.0.0
	 *
	 * @param int $interval Seconds between runs.
	 *
	 * @return string
	 */
	private function cron_schedule( int $interval ): string {
		return sanitize_key( $this->group ) . '_every_' . $interval;
	}

	/**
	 * Declare a job that runs at a time of day, where the site is.
	 *
	 * One action that books the next when it runs, and not a repeating one.
	 * Action Scheduler repeats by a number of seconds or by a cron line read
	 * in UTC, and neither is "eight o'clock here": the first drifts an hour
	 * twice a year when the clocks change, and the second is eight o'clock
	 * in Greenwich. Working the next time out afresh each time, in the
	 * site's timezone, is right through both.
	 *
	 * Often the schedule is a setting -- off, weekly or monthly -- so the
	 * job is booked under a key, `wanted` says which key is wanted now,
	 * and the calendar is made to agree with it on the next admin or cron
	 * request. A booking for a key no longer wanted does not run its
	 * callback when it fires; it puts the calendar right instead.
	 *
	 *     $queue->at( 'myplugin_send_summary', [ Summary::class, 'send' ], [
	 *         'time'   => '08:00',
	 *         'every'  => [ 'weekly' => 'week:mon', 'monthly' => 'month:1' ],
	 *         'wanted' => fn(): string => Summary::enabled() ? Summary::frequency() : '',
	 *     ] );
	 *
	 * @since 1.0.0
	 *
	 * @param string               $hook     The action.
	 * @param callable             $callback What runs, handed the key.
	 * @param array<string, mixed> $config   {
	 *     @type string                       $time   `HH:MM`, the site's
	 *                                                own clock.
	 *     @type string|array<string, string> $every  A rule, or rules by
	 *                                                key: `day`,
	 *                                                `week:mon` … `week:sun`,
	 *                                                `month:1` … `month:31`.
	 *     @type callable                     $wanted Which key is wanted
	 *                                                now, '' for none. The
	 *                                                first key when left out.
	 *     @type string                       $option Remembers which key is
	 *                                                booked. The hook with
	 *                                                `_booked` by default.
	 * }
	 *
	 * @return LocalJob|null Null if it cannot run as described.
	 */
	public function at( string $hook, callable $callback, array $config ): ?LocalJob {
		$job = LocalJob::make( $this, $hook, $callback, $config );

		if ( null === $job ) {
			return null;
		}

		$this->local[ $hook ] = $job;

		add_action( $hook, [ $job, 'run' ], 10, 1 );

		self::when_ready( static fn() => $job->ensure(), 30 );

		return $job;
	}

	/**
	 * A wall-clock job declared with self::at().
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook The action.
	 *
	 * @return LocalJob|null
	 */
	public function local( string $hook ): ?LocalJob {
		return $this->local[ $hook ] ?? null;
	}

	/**
	 * Take an action out of the calendar.
	 *
	 * Exactly these arguments: Action Scheduler matches them as written,
	 * so an empty list is only the actions queued with none. WP-Cron too,
	 * where by() and a `cron` job's defer() book in Action Scheduler's
	 * place when it is missing -- or was, when they were booked.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $hook The action.
	 * @param array<int, mixed> $args Its arguments.
	 *
	 * @return void
	 */
	public function unschedule( string $hook, array $args = [] ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, $args, $this->group );
		}

		wp_clear_scheduled_hook( $hook, $args );
	}

	/**
	 * Take every action in the group out of the calendar. For uninstall.
	 *
	 * The reason a group is worth having: an orphaned action outlives the
	 * plugin that queued it, and Action Scheduler runs it -- or logs it
	 * failing -- on somebody else's site for ever.
	 *
	 * Only when a copy of Action Scheduler is running, which at uninstall
	 * means one another plugin loaded: the uninstalling plugin is not.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether there was a scheduler to ask.
	 */
	public function unschedule_all(): bool {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return false;
		}

		as_unschedule_all_actions( '', [], $this->group );

		foreach ( $this->local as $job ) {
			$job->forget();
		}

		return true;
	}
}
