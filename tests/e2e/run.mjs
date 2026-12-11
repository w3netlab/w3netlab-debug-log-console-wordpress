/**
 * Tests the plugin in a real browser-like session against the local wp-env site.
 *
 * Run "npm run env:start" first, then "npm run test:e2e".
 *
 * It changes the wp-config.php of that local site and always puts the original
 * back. It talks only to the Docker container that serves localhost:8896.
 */
import { execFileSync } from 'node:child_process';

const BASE = 'http://localhost:8896';
const PAGE = '/wp-admin/tools.php?page=w3netlab-debug-log-console';
const SLUG = 'w3netlab-debug-log-console';
const CONFIG = '/var/www/html/wp-config.php';
const STORAGE = '/var/www/html/wp-content/uploads/w3netlab-debug-log-console';

const docker = ( args, input ) =>
	execFileSync( 'docker', args, { input, encoding: 'utf8', maxBuffer: 1e8 } );

const server = docker( [ 'ps', '--filter', 'publish=8896', '--format', '{{.Names}}' ] ).trim();

if ( ! /^wp-env-.*debug-log-console.*-wordpress-1$/.test( server ) ) {
	throw new Error( 'Start the local site first: npm run env:start' );
}

const cli = server.replace( /-wordpress-1$/, '-cli-1' );
const shell = ( command, input ) => docker( [ 'exec', '-i', server, 'sh', '-c', command ], input );
const wp = ( ...args ) => docker( [ 'exec', cli, 'wp', ...args ] ).trim();
const readConfig = () => shell( `cat ${ CONFIG }` );
const EXTRA = '/var/www/html/wp-config-extra.php';
const CACHE_HELPER = '/var/www/html/wdlc-cache.php';

// PHP may serve the old file for some seconds after it was changed from outside (OPcache).
// The plugin clears that cache for its own changes, so the test must do it for its changes.
function writeFile( path, contents ) {
	shell( `cat > ${ path }`, contents );
	shell( `cat > ${ CACHE_HELPER }`, `<?php foreach ( array( '${ CONFIG }', '${ EXTRA }' ) as $file ) { if ( function_exists( 'opcache_invalidate' ) ) { opcache_invalidate( $file, true ); } } echo 'cleared';` );
	const result = shell( `curl -s http://localhost/wdlc-cache.php; rm -f ${ CACHE_HELPER }` );

	if ( result !== 'cleared' ) {
		throw new Error( 'Could not clear the PHP file cache: ' + result.slice( 0, 200 ) );
	}
}

const writeConfig = ( contents ) => writeFile( CONFIG, contents );

let cookies = new Map();

async function request( path, options = {} ) {
	const response = await fetch( path.startsWith( 'http' ) ? path : BASE + path, {
		redirect: 'manual',
		...options,
		headers: { connection: 'close', cookie: [ ...cookies ].map( ( pair ) => pair.join( '=' ) ).join( '; ' ) },
	} );

	for ( const cookie of response.headers.getSetCookie() ) {
		const pair = cookie.split( ';' )[ 0 ];
		const split = pair.indexOf( '=' );
		cookies.set( pair.slice( 0, split ), pair.slice( split + 1 ) );
	}

	const text = await response.text();
	const location = response.headers.get( 'location' );

	if ( location && ! options.stay ) {
		return request( location );
	}

	return { status: response.status, text };
}

const post = ( path, fields, stay ) =>
	request( path, { method: 'POST', body: new URLSearchParams( fields ), stay } );

async function login( user, password ) {
	cookies = new Map();
	await request( '/wp-login.php' );
	await post( '/wp-login.php', { log: user, pwd: password, testcookie: '1' }, true );
}

const nonceFor = ( html, action ) =>
	html.match( new RegExp( `value="${ action }"[\\s\\S]*?name="_wpnonce" value="([^"]+)"` ) )?.[ 1 ];

async function act( action, fields = {} ) {
	const { text } = await request( PAGE );
	const nonce = nonceFor( text, action );

	if ( ! nonce ) {
		return { notice: '(no form)', text };
	}

	const result = await post( '/wp-admin/admin-post.php', { action, _wpnonce: nonce, ...fields } );
	const notice = result.text.match( /wdlc-action-notice">\s*<p>([\s\S]*?)<\/p>/ );

	return { ...result, notice: notice ? notice[ 1 ].trim() : '(no notice)' };
}

const enable = ( fields = {} ) =>
	act( 'wdlc_toggle_debug', { enabled: '1', duration: '600', resolve_conflicts: '1', ...fields } );
const disable = () => act( 'wdlc_toggle_debug', { enabled: '0' } );
const isLogging = async () => ( await request( PAGE ) ).text.includes( 'Configured on' );

let failed = 0;

function check( name, passed, detail = '' ) {
	failed += passed ? 0 : 1;
	console.log( `${ passed ? 'pass' : 'FAIL' }  ${ name }${ passed ? '' : `  ${ detail }` }` );
}

const original = readConfig();
const withDebug = ( line ) => {
	const changed = original
		.replace( "define( 'WP_DEBUG', true );", () => line )
		// Show PHP errors on the page, as some hosts do.
		.replace( '<?php', "<?php ini_set( 'display_errors', '1' );" );

	if ( changed === original || ! changed.includes( line ) ) {
		throw new Error( 'Unexpected wp-config.php in the local site.' );
	}

	return changed;
};

function reset( contents ) {
	shell( `rm -rf ${ STORAGE }` );
	wp( 'eval', "foreach ( array( 'wdlc_log_path', 'wdlc_auto_disable_at', 'wdlc_auto_disable_error', 'wdlc_enable_verification_pending', 'wdlc_log_retention_days' ) as $o ) { delete_option( $o ); }" );
	writeConfig( contents );
}

const DEFAULT = "define( 'WP_DEBUG', false );";

try {
	wp( 'plugin', 'activate', SLUG );
	await login( 'admin', 'password' );

	console.log( '\nNormal use' );
	reset( withDebug( DEFAULT ) );
	let result = await enable( { resolve_conflicts: '0' } );
	check( 'enabling works with one click', result.notice.startsWith( 'Debug logging is enabled' ), result.notice );
	check( 'page says logging is on', await isLogging() );

	const logPath = wp( 'option', 'get', 'wdlc_log_path' );
	shell( `rm -f /var/www/html/wdlc-error.php; echo '<?php require "wp-load.php"; trigger_error( "E2E <b>х</b> visitor error", E_USER_WARNING ); echo "done";' > /var/www/html/wdlc-error.php` );
	result = await request( '/wdlc-error.php' );
	check( 'visitors do not see the error', result.text === 'done', result.text );
	result = await request( PAGE );
	check( 'the log shows it, escaped and complete', result.text.includes( 'E2E &lt;b&gt;х&lt;/b&gt; visitor error' ) );
	shell( 'rm -f /var/www/html/wdlc-error.php' );

	const logUrl = logPath.replace( '/var/www/html', '' );
	check( 'the log file is blocked on Apache', ( await request( logUrl ) ).status === 403 );

	result = await disable();
	check( 'disabling works', result.notice === 'Debug logging is disabled.', result.notice );
	result = await act( 'wdlc_restore_manual_debug' );
	check( 'wp-config.php is restored exactly', readConfig() === withDebug( DEFAULT ), result.notice );

	console.log( '\nAutomatic shutoff' );
	await enable();
	wp( 'option', 'update', 'wdlc_auto_disable_at', String( Math.floor( Date.now() / 1000 ) - 5 ) );
	await request( '/' );
	check( 'a visit after the end time switches logging off', ! ( await isLogging() ) );
	check( 'the marker file is gone', shell( `ls -a ${ STORAGE }` ).includes( '.wdlc-debug-enabled' ) === false );

	await enable();
	shell( `printf '2026-12-01T00:00:00+00:00\\nexpires:%s\\n' $(( $(date +%s) - 5 )) > ${ STORAGE }/.wdlc-debug-enabled` );
	shell( `cat > /var/www/html/wdlc-state.php`, '<?php define( "SHORTINIT", true ); require "wp-load.php"; echo WP_DEBUG ? "on" : "off";' );
	result = await request( '/wdlc-state.php' );
	check( 'the end time works without the plugin', result.text === 'off', result.text );
	shell( 'rm -f /var/www/html/wdlc-state.php' );
	check( 'the page then says logging is off', ! ( await isLogging() ) );

	console.log( '\nLogging without an end time' );
	const hasReminder = async ( path ) => ( await request( path ) ).text.includes( 'has no end time' );
	await enable( { duration: '0' } );
	check( 'no reminder on the first day', await isLogging() && ! ( await hasReminder( '/wp-admin/index.php' ) ) );
	shell( `printf '2026-01-01T00:00:00+00:00\\n' > ${ STORAGE }/.wdlc-debug-enabled` );
	check( 'a reminder on the dashboard after a day', await hasReminder( '/wp-admin/index.php' ) );
	check( 'a reminder on the plugin page', await hasReminder( PAGE ) );
	check( 'no reminder on other screens', ! ( await hasReminder( '/wp-admin/edit.php' ) ) );
	await disable();

	console.log( '\nOld logs' );
	const oldLog = wp( 'option', 'get', 'wdlc_log_path' );
	shell( `echo old > ${ oldLog }; touch -d '10 days ago' ${ oldLog }` );
	result = await act( 'wdlc_save_retention', { retention: '7' } );
	check( 'the setting is saved', result.notice === 'Old logs will be deleted automatically.', result.notice );
	wp( 'cron', 'event', 'run', 'wdlc_delete_old_logs' );
	check( 'the old log is emptied', shell( `cat ${ oldLog }` ) === '' );

	console.log( '\nSettings that need approval, and sites that forbid file changes' );
	reset( withDebug( "define( 'WP_DEBUG', true );" ) );
	await enable( { resolve_conflicts: '0' } );
	check( 'a changed setting still needs approval', readConfig() === withDebug( "define( 'WP_DEBUG', true );" ) );
	const locked = withDebug( `${ DEFAULT }\ndefine( 'DISALLOW_FILE_MODS', true );` );
	reset( locked );
	result = await enable();
	check( 'DISALLOW_FILE_MODS stops the setup', readConfig() === locked && ! ( await isLogging() ), result.notice );
	check( 'the page explains why', ( await request( PAGE ) ).text.includes( 'does not allow file changes from the dashboard' ) );
	reset( withDebug( DEFAULT ) );
	await enable();
	await disable();
	writeConfig( readConfig().replace( "/* That's all", "define( 'DISALLOW_FILE_MODS', true );\n/* That's all" ) );
	await enable();
	check( 'a site that is already set up can still be switched on', await isLogging() );
	await disable();
	check( 'and off', ! ( await isLogging() ) );

	console.log( '\nDifferent wp-config.php files' );
	writeFile( EXTRA, "<?php\ndefine( 'WP_DEBUG', false );\n" );

	for ( const [ name, line, works ] of [
		[ 'comment after the setting', "define( 'WP_DEBUG', false ); // off", true ],
		[ 'commented-out code', `${ DEFAULT }\n/*\nrequire_once ABSPATH . 'wp-settings.php';\n*/`, true ],
		[ 'const', 'const WP_DEBUG = false;', false ],
		[ 'included file', "require __DIR__ . '/wp-config-extra.php';", false ],
	] ) {
		reset( withDebug( line ) );
		await enable();
		check( `${ name }: logging is ${ works ? 'on' : 'refused' }`, ( await isLogging() ) === works );
		result = await request( '/' );
		check( `${ name }: the website works without warnings`, result.status === 200 && ! /already defined|Parse error/.test( result.text ), result.text.slice( 0, 200 ) );
		wp( 'plugin', 'deactivate', SLUG );
		check( `${ name }: deactivation restores wp-config.php`, readConfig() === withDebug( line ) );
		wp( 'plugin', 'activate', SLUG );
	}

	console.log( '\nBlock installed by the hosting provider in another file' );
	reset( withDebug( '' ) );
	wp( 'eval', "WDLC_Log_Manager::prepare_storage();" );
	const hostBlock = wp( 'eval', "echo WDLC_Config_Manager::get_host_configuration_block( WDLC_Log_Manager::get_log_path() );" );
	shell( `chmod -R 777 ${ STORAGE }` );
	writeFile( EXTRA, '<?php\n' + hostBlock + '\n' );
	const hostConfig = withDebug( "require __DIR__ . '/wp-config-extra.php';" );

	for ( const mode of [ '444', '644' ] ) {
		writeConfig( hostConfig );
		shell( `chmod ${ mode } ${ CONFIG }` );
		await enable();
		check( `mode ${ mode }: it can be switched on`, await isLogging() );
		check( `mode ${ mode }: wp-config.php is not changed`, readConfig() === hostConfig );
		await disable();
		check( `mode ${ mode }: it can be switched off`, ! ( await isLogging() ) );
		shell( `chmod 644 ${ CONFIG }` );
	}

	console.log( '\nUpdate from version 1.0.0 while logging is on' );
	reset( withDebug( DEFAULT ) );
	await enable();
	writeConfig( readConfig()
		.replace( /\$wdlc_debug_expires = array\(\);\r?\nif [\s\S]*?\n\}\r?\n/, '' )
		.replace( ', $wdlc_debug_expires', '' )
		.replace( /if \( ! defined\( '(WP_DEBUG\w*)' \) \) \{\r?\n\t(define\( '\1', (?:\$wdlc|false).*;)\r?\n\}/g, '$2' ) );
	check( 'the old block is in place', /^define\( 'WP_DEBUG', \$wdlc_debug_enabled \);$/m.test( readConfig() ) );
	check( 'it is the block of version 1.0.0', ! readConfig().includes( 'expires' ) && readConfig().includes( 'unset( $wdlc_debug_enabled );' ) );
	check( 'logging is still on', await isLogging() );
	await disable();
	check( 'it can be switched off', ! ( await isLogging() ) );
	await enable();
	check( 'and on again', await isLogging() );
	check( 'the block now checks the end time', readConfig().includes( 'expires:' ) );
	await disable();
	await act( 'wdlc_restore_manual_debug' );
	check( 'wp-config.php is restored exactly', readConfig() === withDebug( DEFAULT ) );
	await enable();
	await act( 'wdlc_save_retention', { retention: '30' } );

	console.log( '\nPermissions' );
	const adminPage = ( await request( PAGE ) ).text;
	const clearNonce = nonceFor( adminPage, 'wdlc_clear_log' );
	result = await post( '/wp-admin/admin-post.php', { action: 'wdlc_clear_log', _wpnonce: 'wrong' }, true );
	check( 'a wrong nonce is refused', result.status === 403, String( result.status ) );
	wp( 'eval', "if ( ! username_exists( 'wdlc_editor' ) ) { wp_create_user( 'wdlc_editor', 'wdlc-local-test' ); } ( new WP_User( get_user_by( 'login', 'wdlc_editor' )->ID ) )->set_role( 'editor' );" );
	await login( 'wdlc_editor', 'wdlc-local-test' );
	check( 'an editor cannot open the page', ( await request( PAGE ) ).status === 403 );
	for ( const action of [ 'wdlc_clear_log', 'wdlc_download_log', 'wdlc_toggle_debug', 'wdlc_rotate_log', 'wdlc_save_retention' ] ) {
		result = await post( '/wp-admin/admin-post.php', { action, _wpnonce: clearNonce }, true );
		check( `an editor cannot use ${ action }`, result.status === 403, String( result.status ) );
	}
	wp( 'user', 'delete', 'wdlc_editor', '--yes' );
	await login( 'admin', 'password' );

	console.log( '\nUninstall' );
	shell( `echo old > ${ STORAGE }/debug-aaaaaaaaaaaaaaaaaaaaaaaa.log` );
	// --skip-delete keeps the plugin files, because this folder is the repository itself.
	wp( 'plugin', 'uninstall', SLUG, '--deactivate', '--skip-delete' );
	check( 'wp-config.php is restored', readConfig() === withDebug( DEFAULT ) );
	check( 'the storage folder is gone', shell( `[ -e ${ STORAGE } ] && echo yes || echo no` ).trim() === 'no' );
	check( 'no scheduled events are left', ! wp( 'cron', 'event', 'list', '--field=hook' ).includes( 'wdlc' ) );
	check( 'no options are left', wp( 'option', 'list', '--search=wdlc_*', '--format=count' ) === '0' );
} finally {
	shell( `chmod 644 ${ CONFIG }` );
	writeConfig( original );
	shell( 'rm -f /var/www/html/wp-config-extra.php /var/www/html/wdlc-error.php /var/www/html/wdlc-state.php' );
	wp( 'plugin', 'activate', SLUG );
}

console.log( failed ? `\n${ failed } failed` : '\nAll passed' );
process.exitCode = failed ? 1 : 0;
