/**
 * Two entries: the free admin app (build/free) and the premium-only app (build/pro).
 * build/pro/ is listed under @fs_premium_only so Freemius removes it from the free build.
 */
const path = require( 'path' );
const fs = require( 'fs' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const entry = {
	'free/index': path.resolve( __dirname, 'assets/src/free/index.js' ),
};
const proEntry = path.resolve( __dirname, 'assets/src/pro/index.js' );
if ( fs.existsSync( proEntry ) ) {
	entry[ 'pro/index' ] = proEntry;
}

module.exports = {
	...defaultConfig,
	entry,
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
	},
};
