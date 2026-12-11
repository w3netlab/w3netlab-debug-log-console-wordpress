/**
 * Copies the release files to dist/w3netlab-debug-log-console.
 *
 * Only files saved in Git are used, minus everything listed in .distignore.
 * Run it with "npm run build".
 */
import { execFileSync } from 'node:child_process';
import { cpSync, mkdirSync, readFileSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';

const slug = 'w3netlab-debug-log-console';
const target = join( 'dist', slug );
const git = ( ...args ) => execFileSync( 'git', args, { encoding: 'utf8' } );
const read = ( file ) => readFileSync( file, 'utf8' );
const find = ( file, pattern ) => read( file ).match( pattern )?.[ 1 ];

const versions = {
	'plugin header': find( `${ slug }.php`, /^ \* Version:\s+(\S+)/m ),
	WDLC_VERSION: find( `${ slug }.php`, /WDLC_VERSION', '([^']+)'/ ),
	'Stable tag': find( 'readme.txt', /^Stable tag: (\S+)/m ),
};

if ( new Set( Object.values( versions ) ).size !== 1 ) {
	console.error( 'The version numbers do not match:', versions );
	process.exit( 1 );
}

if ( git( 'status', '--porcelain', '--untracked-files=no' ).trim() ) {
	console.error( 'There are changes that are not committed. Commit them first.' );
	process.exit( 1 );
}

const rules = read( '.distignore' ).split( /\r?\n/ ).filter( ( line ) => line && ! line.startsWith( '#' ) );
const isIgnored = ( file ) =>
	rules.some( ( rule ) =>
		rule.startsWith( '/' )
			? file === rule.slice( 1 ) || file.startsWith( rule.slice( 1 ) + '/' )
			: file.endsWith( rule.replace( '*', '' ) )
	);

rmSync( target, { recursive: true, force: true } );

const files = git( 'ls-files', '-z' ).split( '\0' ).filter( ( file ) => file && ! isIgnored( file ) );

for ( const file of files ) {
	mkdirSync( dirname( join( target, file ) ), { recursive: true } );
	cpSync( file, join( target, file ) );
}

console.log( `Version ${ versions[ 'Stable tag' ] }, ${ files.length } files in ${ target }:` );
console.log( files.join( '\n' ) );
