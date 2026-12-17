/**
 * Verifies the generated admin bundle relies on WordPress-provided packages
 * instead of bundling its own copy of React or @wordpress/* code.
 */
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const buildDir = fileURLToPath( new URL( '../build/', import.meta.url ) );
const assetFile = `${ buildDir }index.asset.php`;
const bundleFile = `${ buildDir }index.js`;

const failures = [];

if ( ! existsSync( assetFile ) || ! existsSync( bundleFile ) ) {
	console.error( 'Missing admin/build output. Run `npm run build` first.' );
	process.exit( 1 );
}

const asset = readFileSync( assetFile, 'utf8' );
const depsMatch = asset.match( /'dependencies'\s*=>\s*array\(([^)]*)\)/ );
const versionMatch = asset.match( /'version'\s*=>\s*'([^']+)'/ );

if ( ! depsMatch ) {
	failures.push( 'index.asset.php has no dependencies array.' );
}
if ( ! versionMatch ) {
	failures.push( 'index.asset.php has no version string.' );
}

const dependencies = depsMatch
	? [ ...depsMatch[ 1 ].matchAll( /'([^']+)'/g ) ].map( ( m ) => m[ 1 ] )
	: [];

for ( const handle of [ 'react-jsx-runtime', 'wp-element', 'wp-components', 'wp-i18n' ] ) {
	if ( ! dependencies.includes( handle ) ) {
		failures.push( `Expected WordPress script dependency "${ handle }".` );
	}
}

const bundle = readFileSync( bundleFile, 'utf8' );
// Markers present in any bundled copy of React or ReactDOM.
for ( const marker of [
	'__SECRET_INTERNALS_DO_NOT_USE_OR_YOU_WILL_BE_FIRED',
	'react.production',
	'react-dom.production',
] ) {
	if ( bundle.includes( marker ) ) {
		failures.push( `Bundle contains React internals marker "${ marker }".` );
	}
}

if ( failures.length ) {
	console.error( failures.join( '\n' ) );
	process.exit( 1 );
}

console.log(
	`Admin build OK: dependencies [${ dependencies.join( ', ' ) }], no bundled React.`
);
