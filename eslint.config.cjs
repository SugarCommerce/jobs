/**
 * The scripts' lint: WordPress's own rules, as `wp-scripts lint-js` gives
 * them, and three things this package needs.
 */
const wordpress = require( '@wordpress/scripts/config/eslint.config.cjs' );
const globals = require( 'globals' );

module.exports = [
	...wordpress,

	// Every top-level and exported function, and every class, says what
	// it does (the rest of eslint-plugin-jsdoc's recommended rules come
	// with @wordpress/scripts).
	{
		rules: {
			'jsdoc/require-jsdoc': [
				'error',
				{
					require: {
						FunctionDeclaration: false,
						ClassDeclaration: true,
					},
					contexts: [
						'Program > FunctionDeclaration',
						'Program > ExportNamedDeclaration > FunctionDeclaration',
						'Program > ExportDefaultDeclaration > FunctionDeclaration',
						'Program > VariableDeclaration > VariableDeclarator > ArrowFunctionExpression',
						'Program > VariableDeclaration > VariableDeclarator > FunctionExpression',
						'Program > ExportNamedDeclaration > VariableDeclaration > VariableDeclarator > ArrowFunctionExpression',
						'Program > ExportNamedDeclaration > VariableDeclaration > VariableDeclarator > FunctionExpression',
						'Program > ExportDefaultDeclaration > ArrowFunctionExpression',
					],
				},
			],
			'jsdoc/require-param-description': 'error',
			'jsdoc/require-returns-description': 'error',
		},
	},

	// The tests run in jsdom, under Vitest.
	{
		files: [ 'tests/js/**/*.js' ],
		languageOptions: { globals: { ...globals.browser, ...globals.node } },
	},

	// A callback is a Function and a value from a page can be anything;
	// naming either more narrowly would be a guess.
	{
		rules: {
			'jsdoc/reject-function-type': 'off',
			'jsdoc/reject-any-type': 'off',
		},
	},
];
