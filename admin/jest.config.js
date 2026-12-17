const defaultConfig = require( '@wordpress/scripts/config/jest-unit.config' );

module.exports = {
	...defaultConfig,
	rootDir: '..',
	roots: [ '<rootDir>/admin/src' ],
};
