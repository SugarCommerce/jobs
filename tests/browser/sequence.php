<?php
/**
 * A sequence of two syncs as the package draws it, for the browser test:
 * its buttons and the script's configuration, printed as JSON:
 * `{ "buttons": "...", "inline": [ "..." ], "handle": "..." }`.
 *
 * Run by sequence.spec.mjs with `php tests/browser/sequence.php`.
 *
 * @package SugarCommerce\Jobs
 */

declare( strict_types=1 );

require dirname( __DIR__ ) . '/bootstrap.php';

use SugarCommerce\Jobs\Sync;

jobs_reset();

foreach ( [ 'import_products' => 'Products', 'import_orders' => 'Orders' ] as $jobs_id => $jobs_title ) {
	Sync::register(
		$jobs_id,
		[
			'title'              => $jobs_title,
			'container'          => '#' . $jobs_id . ' .bar',
			'reload_on_complete' => false,
			'data_callback'      => static fn(): array => [],
			'process_callback'   => static fn(): bool => true,
		]
	);
}

$jobs_buttons = Sync::sequence(
	'shop_import',
	[
		'steps'  => [ 'import_products', 'import_orders' ],
		'labels' => [
			'start'    => 'Start Import',
			'continue' => 'Continue Import',
		],
	]
)->buttons();

echo json_encode(
	[
		'buttons' => $jobs_buttons,
		'inline'  => $GLOBALS['jobs_inline'][ Sync::script_handle() ],
		'handle'  => Sync::script_handle(),
	]
);
