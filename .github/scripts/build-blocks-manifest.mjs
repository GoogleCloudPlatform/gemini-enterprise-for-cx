/**
 * Copyright 2026 Google LLC
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Generates build/blocks-manifest.php from includes/blocks/<slug>/block.json
 * for WordPress 6.7+ wp_register_block_metadata_collection().
 *
 * Revisit and remove this script once @wordpress/build adds native
 * blocks-manifest.php generation:
 * https://github.com/WordPress/gutenberg/issues/74542
 */

import fs from 'node:fs';
import path from 'node:path';

const rootDir = path.resolve( import.meta.dirname, '../..' );
const blocksDir = path.join( rootDir, 'includes/blocks' );
const outputFile = path.join( rootDir, 'build/blocks-manifest.php' );

/**
 * Serializes a JSON value as PHP array/scalar literal syntax.
 *
 * @param {unknown} value JSON value to format.
 * @param {number}  depth Current indentation depth.
 * @return {string}
 */
function toPhpValue( value, depth = 0 ) {
	if ( typeof value === 'string' ) {
		return `'${ value.replace( /\\/g, '\\\\' ).replace( /'/g, "\\'" ) }'`;
	}
	if ( value === null || typeof value !== 'object' ) {
		return String( value );
	}

	const entries = Array.isArray( value )
		? value.map( ( item ) => toPhpValue( item, depth + 1 ) )
		: Object.entries( value ).map(
				( [ key, val ] ) =>
					`${ toPhpValue( key, depth + 1 ) } => ${ toPhpValue(
						val,
						depth + 1
					) }`
		  );

	if ( entries.length === 0 ) {
		return 'array()';
	}

	const indent = '\t'.repeat( depth );
	const childIndent = '\t'.repeat( depth + 1 );
	const lines = entries.map( ( line ) => `${ childIndent }${ line }` );
	return `array(\n${ lines.join( ',\n' ) }\n${ indent })`;
}

const manifest = {};
const slugs = fs
	.readdirSync( blocksDir, { withFileTypes: true } )
	.filter( ( entry ) => entry.isDirectory() )
	.map( ( entry ) => entry.name )
	.sort();

for ( const slug of slugs ) {
	const blockJsonPath = path.join( blocksDir, slug, 'block.json' );
	if ( ! fs.existsSync( blockJsonPath ) ) {
		continue;
	}
	try {
		manifest[ slug ] = JSON.parse(
			fs.readFileSync( blockJsonPath, 'utf8' )
		);
	} catch ( error ) {
		throw new Error( `Failed to parse ${ blockJsonPath }`, {
			cause: error,
		} );
	}
}

if ( Object.keys( manifest ).length === 0 ) {
	throw new Error( `No block.json files found in ${ blocksDir }` );
}

fs.mkdirSync( path.dirname( outputFile ), { recursive: true } );
const php =
	'<?php\n' +
	'// This file is generated. Do not modify it manually.\n' +
	"if ( ! defined( 'ABSPATH' ) ) {\n" +
	'\texit;\n' +
	'}\n\n' +
	`return ${ toPhpValue( manifest ) };\n`;

fs.writeFileSync( outputFile, php, 'utf8' );
