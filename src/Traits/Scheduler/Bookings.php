<?php
/**
 * Bookings: whether an action is in the calendar, and when it is next due.
 *
 * @package     SugarCommerce\Jobs
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Jobs\Traits\Scheduler;

/**
 * Bookings: whether an action is in the calendar, and when it is next due.
 *
 * Action Scheduler counts an action that is running as booked. That is
 * right for another request's run and wrong for this one's, so the action
 * this request is running is followed here and left out.
 *
 * @since 1.0.0
 */
trait Bookings {

	/**
	 * The Action Scheduler action this request is running, if any.
	 *
	 * Action Scheduler counts an action that is running as booked, so a
	 * job booking its own next run -- the next batch, a hand-off, its next
	 * date -- would find itself and book nothing, and the chain would stop.
	 * Deduplication leaves this one out. See self::queued().
	 *
	 * @since 1.0.0
	 * @var int|null
	 */
	private static ?int $running = null;

	/**
	 * Whether Action Scheduler's runner is being listened to for it.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private static bool $watching = false;

	/**
	 * Listen to Action Scheduler's runner for the action this request runs.
	 *
	 * Set as the action begins and cleared when it ends, whether it ended
	 * well or threw. A runner works through its batch one action at a time,
	 * so there is one at a time to know about.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private static function watch(): void {
		if ( self::$watching ) {
			return;
		}

		self::$watching = true;

		add_action(
			'action_scheduler_begin_execute',
			static function ( $action_id ): void {
				self::$running = (int) $action_id;
			},
			10,
			1
		);

		$ended = static function ( $action_id ): void {
			if ( self::$running === (int) $action_id ) {
				self::$running = null;
			}
		};

		add_action( 'action_scheduler_after_execute', $ended, 10, 1 );
		add_action( 'action_scheduler_failed_execution', $ended, 10, 1 );
	}

	/**
	 * Whether an action is waiting, or running in another request.
	 *
	 * The run asking is left out: from inside its own run a job is not
	 * booked until it books itself again. See self::queued().
	 *
	 * @since 1.0.0
	 *
	 * @param string                 $hook The action.
	 * @param array<int, mixed>|null $args Its arguments, or null for any.
	 *
	 * @return bool
	 */
	public function scheduled( string $hook, ?array $args = null ): bool {
		return self::available() && $this->queued( $hook, $args );
	}

	/**
	 * Whether the same action is booked: waiting, or running somewhere other
	 * than here.
	 *
	 * Action Scheduler's own answer counts an action that is running as
	 * booked, which is right for another request's run -- it may be about to
	 * book what it books -- and wrong for this one's: a job booking its next
	 * batch, or handing on, finds itself and books nothing, and the chain
	 * stops with nothing to say why. So when this request is running an
	 * action and Action Scheduler finds a match, the matches are listed and
	 * the one running here is left out. One more query, and only then.
	 *
	 * @since 1.0.0
	 *
	 * @param string                 $hook The action.
	 * @param array<int, mixed>|null $args Its arguments, or null for any.
	 *
	 * @return bool
	 */
	private function queued( string $hook, ?array $args ): bool {
		if ( ! as_has_scheduled_action( $hook, $args, $this->group ) ) {
			return false;
		}

		if ( null === self::$running ) {
			return true;
		}

		// Two at most: one of them may be this run, and any other is a
		// booking.
		$found = as_get_scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => $args,
				'group'    => $this->group,
				'status'   => [ 'pending', 'in-progress' ],
				'per_page' => 2,
				'orderby'  => 'none',
			],
			'ids'
		);

		return [] !== array_diff( array_map( 'intval', (array) $found ), [ self::$running ] );
	}

	/**
	 * Whether the same action is waiting to run by a moment.
	 *
	 * Waiting only: Action Scheduler's has- and next-action answers count a
	 * running action too, and say `true` in place of a date for it, which
	 * hid a booking for later behind it.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $hook      The action.
	 * @param array<int, mixed> $args      Its arguments.
	 * @param int               $timestamp The moment.
	 *
	 * @return bool
	 */
	private function waiting_by( string $hook, array $args, int $timestamp ): bool {
		return [] !== (array) as_get_scheduled_actions(
			[
				'hook'         => $hook,
				'args'         => $args,
				'group'        => $this->group,
				'status'       => 'pending',
				'date'         => $timestamp,
				'date_compare' => '<=',
				'per_page'     => 1,
				'orderby'      => 'none',
			],
			'ids'
		);
	}

	/**
	 * The same action's waiting bookings, whenever they are for.
	 *
	 * @since 1.0.0
	 *
	 * @param string            $hook The action.
	 * @param array<int, mixed> $args Its arguments.
	 *
	 * @return array<int, int> Their ids.
	 */
	private function waiting_ids( string $hook, array $args ): array {
		$found = as_get_scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => $args,
				'group'    => $this->group,
				'status'   => 'pending',
				'per_page' => 100,
				'orderby'  => 'none',
			],
			'ids'
		);

		return array_map( 'intval', array_values( (array) $found ) );
	}

	/**
	 * Take bookings out of the calendar by their ids.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, int> $ids The actions.
	 *
	 * @return bool False when there is no store to cancel them in.
	 */
	private static function cancel( array $ids ): bool {
		$store = class_exists( \ActionScheduler::class ) ? \ActionScheduler::store() : null;

		if ( null === $store || ! method_exists( $store, 'cancel_action' ) ) {
			return false;
		}

		foreach ( $ids as $id ) {
			try {
				$store->cancel_action( $id );
			} catch ( \Exception $gone ) {
				// Cleaned up by another process meanwhile: gone either way.
				unset( $gone );
			}
		}

		return true;
	}

	/**
	 * Whether Action Scheduler stored an action it was given.
	 *
	 * It answers with the action's id, and with 0 when it could not -- for
	 * arguments longer than 8,000 characters as JSON, before its store is
	 * ready, on a database error -- with no more than a line in the error
	 * log. Only a 0 or a false is a refusal: a stand-in in a plugin's tests
	 * may answer nothing at all.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $id What it answered.
	 *
	 * @return bool
	 */
	private static function stored( mixed $id ): bool {
		return 0 !== $id && false !== $id;
	}

	/**
	 * Whether any of this group's actions has been due for longer than a
	 * wait and has not run: WP-Cron switched off with nothing in its place,
	 * a runner that keeps dying.
	 *
	 * For a health check. One id is read, so it costs the same for a
	 * calendar of any size; a busy site's actions are always a little late,
	 * so ask about an hour and not a minute.
	 *
	 * @since 1.0.0
	 *
	 * @param int $seconds How long is too long.
	 *
	 * @return bool False without Action Scheduler.
	 */
	public function is_late( int $seconds = 3600 ): bool {
		if ( ! self::available() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		return [] !== (array) as_get_scheduled_actions(
			[
				'group'        => $this->group,
				'status'       => 'pending',
				'date'         => time() - max( 0, $seconds ),
				'date_compare' => '<=',
				'per_page'     => 1,
				'orderby'      => 'none',
			],
			'ids'
		);
	}

	/**
	 * When an action is next due.
	 *
	 * @since 1.0.0
	 *
	 * @param string                 $hook The action.
	 * @param array<int, mixed>|null $args Its arguments, or null for any.
	 *
	 * @return int|true|null A timestamp; true when it is running this
	 *                       moment, which the scheduler says in place of a
	 *                       time; null when nothing is waiting.
	 */
	public function next_run( string $hook, ?array $args = null ): int|true|null {
		if ( ! self::available() || ! function_exists( 'as_next_scheduled_action' ) ) {
			return null;
		}

		$next = as_next_scheduled_action( $hook, $args, $this->group );

		if ( true === $next ) {
			return true;
		}

		return is_int( $next ) || ( is_numeric( $next ) && (int) $next > 0 ) ? (int) $next : null;
	}
}
