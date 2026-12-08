<?php
/**
 * Several syncs run one after another from one button.
 *
 * @package   SugarCommerce\Jobs
 * @copyright Copyright (c) 2026, ArrayPress Limited
 * @license   GPL-2.0-or-later
 * @since     1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Jobs;

use WP_Error;

/**
 * An import in steps -- products, then customers, then orders -- is several
 * syncs that have to run in order, each starting when the one before has
 * finished. This is that, written once: a Start button that tells the
 * server a run begins (`start`) and runs the first step, each step starting
 * the next as it completes and its mark saying it is done, a Continue
 * button in place of Start when a step stops on an error or is cancelled
 * (it picks up from the step it was on, and that step from the page it was
 * on when it `resume`s), and after the last step the server told it is over
 * (`finish`) and the page reloaded.
 *
 *     $import = Sync::sequence( 'shop_import', [
 *         'steps'        => [ 'import_products', 'import_customers', 'import_orders' ],
 *         'done'         => fn(): array => My_Import::steps_done(),   // sync ids done already
 *         'running'      => fn(): bool => My_Import::is_running(),   // Continue in place of Start
 *         'start'        => [ My_Import::class, 'begin' ],          // (): true|WP_Error
 *         'finish'       => [ My_Import::class, 'end' ],            // (): mixed
 *         'finish_after' => [ 'import_retry' ],                     // syncs whose end ends it too
 *         'labels'       => [ 'start' => __( 'Start Import', 'my-plugin' ), 'continue' => __( 'Continue Import', 'my-plugin' ), 'done' => __( 'Done', 'my-plugin' ) ],
 *     ] );
 *
 *     $import->render_buttons();    // Start and Continue; the script with them
 *
 * Each step is a sync registered on its own (its bar, its container). An
 * element with `data-sequence-step="{sync id}"` is given the `done` words
 * as its step completes. On a screen with no buttons -- one that shows the
 * results, with a sync of `finish_after` on it -- enqueue() alone listens.
 *
 * @since 1.0.0
 */
final class Sequence {

	/**
	 * Every sequence registered with this copy, by ID.
	 *
	 * @since 1.0.0
	 * @var array<string, self>
	 */
	private static array $sequences = [];

	/**
	 * What a sequence gets unless it says otherwise.
	 *
	 * @since 1.0.0
	 * @var array<string, mixed>
	 */
	private const array DEFAULTS = [
		'steps'        => [],
		'done'         => [],
		'running'      => false,
		'start'        => null,
		'finish'       => null,
		'finish_after' => [],
		'capability'   => 'manage_options',
		'button_class' => 'button button-primary',
		'labels'       => [],
	];

	/**
	 * The sequence's ID.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private string $id;

	/**
	 * Its configuration.
	 *
	 * @since 1.0.0
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * Use Sync::sequence().
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id     The sequence's ID.
	 * @param array<string, mixed> $config Its configuration.
	 */
	private function __construct( string $id, array $config ) {
		$this->id     = $id;
		$this->config = array_merge( self::DEFAULTS, $config );
	}

	/**
	 * Register a sequence: Sync::sequence() is the way in.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id     A unique ID.
	 * @param array<string, mixed> $config See the class.
	 *
	 * @return self
	 */
	public static function register( string $id, array $config ): self {
		$sequence = new self( sanitize_key( $id ), $config );

		self::$sequences[ $sequence->id ] = $sequence;

		SyncRoutes::register();

		return $sequence;
	}

	/**
	 * A registered sequence.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id The sequence's ID.
	 *
	 * @return self|null
	 */
	public static function get( string $id ): ?self {
		return self::$sequences[ $id ] ?? null;
	}

	/**
	 * Forget a sequence.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id The sequence's ID.
	 *
	 * @return bool False when there was none.
	 */
	public static function unregister( string $id ): bool {
		if ( ! isset( self::$sequences[ $id ] ) ) {
			return false;
		}

		unset( self::$sequences[ $id ] );

		return true;
	}

	/**
	 * The sequence's ID.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * The steps, in order: sync IDs.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function steps(): array {
		return array_values( array_map( 'strval', (array) $this->config['steps'] ) );
	}

	/**
	 * The steps done already, in order.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public function done(): array {
		$done = $this->config['done'];
		$done = is_callable( $done ) ? $done() : $done;

		return array_values( array_intersect( $this->steps(), array_map( 'strval', (array) $done ) ) );
	}

	/**
	 * Whether a run is under way: Continue shows in place of Start.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function running(): bool {
		$running = $this->config['running'];

		return (bool) ( is_callable( $running ) ? $running() : $running );
	}

	/**
	 * The capability that may run it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function capability(): string {
		return (string) $this->config['capability'];
	}

	/**
	 * Its words: the caller's over these.
	 *
	 * @since 1.0.0
	 *
	 * @return array{start: string, continue: string, done: string}
	 */
	public function labels(): array {
		return array_merge(
			[
				'start'    => __( 'Start', 'sugarcommerce' ),
				'continue' => __( 'Continue', 'sugarcommerce' ),
				'done'     => __( 'Done', 'sugarcommerce' ),
			],
			array_map( 'strval', array_filter( (array) $this->config['labels'], 'is_scalar' ) )
		);
	}

	/**
	 * A run begins: the `start` callback, which may refuse.
	 *
	 * @since 1.0.0
	 *
	 * @return true|WP_Error
	 */
	public function start(): bool|WP_Error {
		$start = $this->config['start'];
		$began = is_callable( $start ) ? $start() : true;

		return $began instanceof WP_Error ? $began : true;
	}

	/**
	 * The run is over: the `finish` callback, and what it said.
	 *
	 * @since 1.0.0
	 *
	 * @return mixed
	 */
	public function finish(): mixed {
		$finish = $this->config['finish'];

		return is_callable( $finish ) ? $finish() : null;
	}

	/**
	 * Load the script, with this sequence and every sync it runs.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function enqueue(): void {
		$after = array_values( array_map( 'strval', (array) $this->config['finish_after'] ) );

		foreach ( [ ...$this->steps(), ...$after ] as $step ) {
			Sync::get( $step )?->enqueue();
		}

		$handle = Sync::script_handle();

		if ( ! wp_script_is( $handle, 'registered' ) ) {
			return;
		}

		wp_add_inline_script(
			$handle,
			sprintf(
				'window.SugarCommerceJobs[%1$s].sequences=window.SugarCommerceJobs[%1$s].sequences||{};window.SugarCommerceJobs[%1$s].sequences[%2$s]=%3$s;',
				wp_json_encode( $handle ),
				wp_json_encode( $this->id ),
				wp_json_encode(
					[
						'steps'       => $this->steps(),
						'done'        => (object) array_fill_keys( $this->done(), true ),
						'finishAfter' => $after,
						'doneLabel'   => $this->labels()['done'],
						'restUrl'     => rest_url( SyncRoutes::rest_namespace() . '/' ),
						'restNonce'   => wp_create_nonce( 'wp_rest' ),
					]
				)
			),
			'before'
		);
	}

	/**
	 * Print Start and Continue, and load the script.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_buttons(): void {
		echo $this->buttons(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped as built, below.
	}

	/**
	 * Start and Continue, as markup: one of them shown, by whether a run is
	 * under way. Nothing for a user who may not run it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function buttons(): string {
		if ( ! current_user_can( $this->capability() ) ) {
			return '';
		}

		$this->enqueue();

		$labels  = $this->labels();
		$running = $this->running();
		$button  = '<button type="button" class="%1$s sugar-sequence-%2$s" data-sequence-id="%3$s" data-sync-build="%4$s"%5$s>%6$s</button>';

		return sprintf( $button, esc_attr( (string) $this->config['button_class'] ), 'start', esc_attr( $this->id ), esc_attr( Sync::script_handle() ), $running ? ' hidden' : '', esc_html( $labels['start'] ) )
			. sprintf( $button, esc_attr( (string) $this->config['button_class'] ), 'continue', esc_attr( $this->id ), esc_attr( Sync::script_handle() ), $running ? '' : ' hidden', esc_html( $labels['continue'] ) );
	}

	/**
	 * Forget every sequence. For tests.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$sequences = [];
	}
}
