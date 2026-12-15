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
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname( fileURLToPath( import.meta.url ) );
const rootDir = path.resolve( __dirname, '../..' );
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
	if ( value === null ) {
		return 'null';
	}
	if ( typeof value === 'boolean' ) {
		return value ? 'true' : 'false';
	}
	if ( typeof value === 'number' ) {
		return String( value );
	}
	if ( typeof value === 'string' ) {
		return `'${ value.replace( /\\/g, '\\\\' ).replace( /'/g, "\\'" ) }'`;
	}

	const indent = '\t'.repeat( depth );
	const childIndent = '\t'.repeat( depth + 1 );

	if ( Array.isArray( value ) ) {
		if ( value.length === 0 ) {
			return 'array()';
		}
		const items = value.map(
			( item ) => `${ childIndent }${ toPhpValue( item, depth + 1 ) }`
		);
		return `array(\n${ items.join( ',\n' ) }\n${ indent })`;
	}

	const entries = Object.entries( value );
	if ( entries.length === 0 ) {
		return 'array()';
	}
	const lines = entries.map(
		( [ key, val ] ) =>
			`${ childIndent }${ toPhpValue( key, depth + 1 ) } => ${ toPhpValue(
				val,
				depth + 1
			) }`
	);
	return `array(\n${ lines.join( ',\n' ) }\n${ indent })`;
}

if ( fs.existsSync( blocksDir ) ) {
	const manifest = {};
	const slugs = fs
		.readdirSync( blocksDir, { withFileTypes: true } )
		.filter( ( entry ) => entry.isDirectory() )
		.map( ( entry ) => entry.name )
		.sort();

	for ( const slug of slugs ) {
		const blockJsonPath = path.join( blocksDir, slug, 'block.json' );
		if ( fs.existsSync( blockJsonPath ) ) {
			manifest[ slug ] = JSON.parse(
				fs.readFileSync( blockJsonPath, 'utf8' )
			);
		}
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
}
