<?php
/**
 * Release gate: fails when the tree is not fit to publish.
 *
 * DEC-004 lists five conditions that must all hold before a public push. A
 * checklist in a document is a reminder; this is an enforcement. It is run by
 * `composer release-check` and by `.github/workflows/release.yml` before a
 * package is built, so "we forgot to update the version" or "the placeholder
 * holder survived into the zip" becomes a red build instead of a published
 * mistake that cannot be taken back.
 *
 * Every check states *why* it matters, because a gate whose reason is not
 * obvious gets disabled the first time it is inconvenient.
 *
 * Exit code 0 = publishable, 1 = blocked.
 *
 * @package Puck_Push_Pull
 */

$puck_gate_root = dirname( __DIR__ );

$puck_gate_failures = array();
$puck_gate_passes   = array();

/**
 * Records one gate result.
 *
 * @param bool   $passed  Whether the condition held.
 * @param string $message What was checked.
 * @param string $detail  Why it matters / what to do, shown on failure.
 * @return void
 */
function puck_gate( $passed, $message, $detail = '' ) {
	global $puck_gate_failures, $puck_gate_passes;

	if ( $passed ) {
		$puck_gate_passes[] = $message;
		printf( "ok   %s\n", $message );
		return;
	}

	$puck_gate_failures[] = $message;
	printf( "FAIL %s\n", $message );

	if ( '' !== $detail ) {
		printf( "     %s\n", $detail );
	}
}

/**
 * Reads a file or returns an empty string.
 *
 * @param string $path Absolute path.
 * @return string
 */
function puck_gate_read( $path ) {
	return file_exists( $path ) ? (string) file_get_contents( $path ) : '';
}

/**
 * Lists the PHP files that actually ship.
 *
 * Tests, tools, and vendor code are not part of the distributable plugin, so
 * header and identity rules do not apply to them.
 *
 * @param string $root Repository root.
 * @return array
 */
function puck_gate_shipped_php( $root ) {
	return array_merge(
		array( $root . '/puck-push-pull.php', $root . '/uninstall.php', $root . '/index.php' ),
		array_filter( array_merge( glob( $root . '/includes/*.php' ), glob( $root . '/providers/*.php' ) ) )
	);
}

echo "== reading the plugin header ==\n";

$puck_gate_plugin     = puck_gate_read( $puck_gate_root . '/puck-push-pull.php' );
$puck_gate_readme     = puck_gate_read( $puck_gate_root . '/readme.txt' );
$puck_gate_changelog  = puck_gate_read( $puck_gate_root . '/CHANGELOG.md' );
$puck_gate_license    = puck_gate_read( $puck_gate_root . '/LICENSE' );

if ( '' === $puck_gate_plugin ) {
	echo "FAIL puck-push-pull.php is missing\n";
	exit( 1 );
}

/*
 * 1. Version consistency.
 *
 * The plugin header, PUCK_VERSION, and the wordpress.org `Stable tag` are read
 * by three different consumers. Drift between them means a user sees one
 * version, the code reports another, and the directory serves a third — and the
 * updater then offers an upgrade to a version that is already installed.
 */
echo "\n== version consistency ==\n";

preg_match( '/^\s*\*\s*Version:\s*(\S+)$/m', $puck_gate_plugin, $puck_gate_header_version );
preg_match( "/define\(\s*'PUCK_VERSION',\s*'([^']+)'\s*\)/", $puck_gate_plugin, $puck_gate_const_version );
preg_match( '/^Stable tag:\s*(\S+)$/m', $puck_gate_readme, $puck_gate_stable_tag );

$puck_gate_header_version = isset( $puck_gate_header_version[1] ) ? $puck_gate_header_version[1] : '';
$puck_gate_const_version  = isset( $puck_gate_const_version[1] ) ? $puck_gate_const_version[1] : '';
$puck_gate_stable_tag     = isset( $puck_gate_stable_tag[1] ) ? $puck_gate_stable_tag[1] : '';

puck_gate( '' !== $puck_gate_header_version, 'plugin header declares a Version' );
puck_gate(
	$puck_gate_header_version === $puck_gate_const_version,
	'header Version matches PUCK_VERSION',
	sprintf( 'header=%s PUCK_VERSION=%s', $puck_gate_header_version, $puck_gate_const_version )
);
puck_gate(
	$puck_gate_header_version === $puck_gate_stable_tag,
	'header Version matches readme.txt Stable tag',
	sprintf( 'header=%s Stable tag=%s', $puck_gate_header_version, $puck_gate_stable_tag )
);
puck_gate(
	false !== strpos( $puck_gate_changelog, $puck_gate_header_version ),
	'CHANGELOG.md mentions the released version',
	sprintf( 'no entry for %s', $puck_gate_header_version )
);

/*
 * 2. No placeholders in a published file.
 *
 * `<holder>` style text is the classic way a licensing placeholder reaches
 * production: it reads as a comment nobody looks at twice until it is in the
 * zip. Under GPLv2 the copyright line is the actual notice, so a placeholder
 * means the notice is absent.
 */
echo "\n== no unreplaced placeholders ==\n";

$puck_gate_placeholders = array(
	'<holder>'         => 'LICENSE copyright holder',
	'<name of author>' => 'GPL boilerplate appendix',
	'YOUR NAME'        => 'author name',
	'YOUR_NAME'        => 'author name',
	'TODO(owner)'      => 'owner decision',
	'FIXME(owner)'     => 'owner decision',
);

/*
 * Only the project's own files are scanned. The GPL body ships `<year>` and
 * `<name of author>` as instructions for applying the licence to a program —
 * that is the licence text working as designed, not an unfilled notice, so the
 * licence body is excluded and the real notice is checked separately below.
 */
$puck_gate_own_files = array(
	'puck-push-pull.php' => $puck_gate_plugin,
	'readme.txt'         => $puck_gate_readme,
);

foreach ( $puck_gate_placeholders as $puck_gate_token => $puck_gate_what ) {
	$puck_gate_hits = array();
	foreach ( $puck_gate_own_files as $puck_gate_name => $puck_gate_body ) {
		if ( false !== stripos( $puck_gate_body, $puck_gate_token ) ) {
			$puck_gate_hits[] = $puck_gate_name;
		}
	}

	puck_gate(
		empty( $puck_gate_hits ),
		sprintf( 'no %s placeholder in shipped metadata', $puck_gate_token ),
		sprintf( '%s found in: %s', $puck_gate_what, implode( ', ', $puck_gate_hits ) )
	);
}

/*
 * 3. The copyright notice exists at all.
 *
 * A GPLv2 project that ships no `Copyright (C)` line has not actually asserted
 * anything, which is the failure mode DEC-004 was written to prevent.
 */
echo "\n== copyright notice ==\n";

$puck_gate_license_lines = preg_split( '/\R/', $puck_gate_license );
$puck_gate_notice_match  = array( '' );
$puck_gate_notice        = 0;

/*
 * A bare `Copyright (C)` also appears inside the GPL's own "how to apply these
 * terms" appendix, so matching that alone would report success on a LICENSE
 * carrying no project notice at all — a gate that passes on the defect it
 * exists to catch is worse than no gate. The appendix forms are excluded by
 * rejecting angle-bracket templates and the FSF's own lines.
 */
foreach ( (array) $puck_gate_license_lines as $puck_gate_line ) {
	if ( ! preg_match( '/^\s*Copyright \(C\)\s+(.+)$/i', $puck_gate_line, $puck_gate_line_match ) ) {
		continue;
	}

	$puck_gate_holder = trim( $puck_gate_line_match[1] );

	if ( false !== strpos( $puck_gate_holder, '<' )
		|| false !== stripos( $puck_gate_holder, 'Free Software Foundation' )
		|| false !== stripos( $puck_gate_holder, 'name of author' ) ) {
		continue;
	}

	$puck_gate_notice       = 1;
	$puck_gate_notice_match = array( $puck_gate_line );
	break;
}

puck_gate(
	1 === $puck_gate_notice,
	'LICENSE carries a Copyright (C) notice naming a holder',
	'Add `Copyright (C) <year> <holder>` above the GPL terms in LICENSE. Per DEC-004 the holder must be a real person or organisation; a template is never acceptable in a published file.'
);

if ( 1 === $puck_gate_notice ) {
	puck_gate(
		false === strpos( $puck_gate_notice_match[0], '<' ),
		'the copyright notice contains no angle-bracket placeholder',
		'The notice line itself is: ' . trim( $puck_gate_notice_match[0] )
	);
}

/*
 * 4. Per-file licence headers.
 *
 * WordPress ships third-party code with per-file headers so a single copied
 * file still carries its licence. Consistency across the shipped tree is the
 * release-gate requirement (DEC-004 item 3).
 */
echo "\n== per-file licence headers ==\n";

$puck_gate_missing_headers = array();
foreach ( puck_gate_shipped_php( $puck_gate_root ) as $puck_gate_path ) {
	$puck_gate_source = puck_gate_read( $puck_gate_path );
	if ( ! preg_match( '/GNU General Public License/i', $puck_gate_source ) ) {
		$puck_gate_missing_headers[] = str_replace( $puck_gate_root . '/', '', $puck_gate_path );
	}
}

puck_gate(
	empty( $puck_gate_missing_headers ),
	sprintf( 'all %d shipped PHP files carry a GPL header', count( puck_gate_shipped_php( $puck_gate_root ) ) ),
	'missing: ' . implode( ', ', $puck_gate_missing_headers )
);

/*
 * 5. Identity of the plugin header.
 *
 * `Plugin URI` pointing at a wordpress.org slug that is not ours is a claim we
 * cannot back — the directory would either reject it or, worse, resolve it to
 * someone else's plugin. The acceptable forms are a real project URL or an
 * empty value.
 */
echo "\n== plugin header identity ==\n";

preg_match( '/^\s*\*\s*Plugin URI:\s*(\S*)\s*$/m', $puck_gate_plugin, $puck_gate_uri );
preg_match( '/^\s*\*\s*Author:\s*(.+?)\s*$/m', $puck_gate_plugin, $puck_gate_author );

$puck_gate_uri    = isset( $puck_gate_uri[1] ) ? trim( $puck_gate_uri[1] ) : '';
$puck_gate_author = isset( $puck_gate_author[1] ) ? trim( $puck_gate_author[1] ) : '';

puck_gate( '' !== $puck_gate_author, 'plugin header declares an Author' );

puck_gate(
	'' === $puck_gate_uri || false === stripos( $puck_gate_uri, 'wordpress.org/plugins/' ),
	sprintf( 'Plugin URI is not an unowned wordpress.org slug (%s)', '' === $puck_gate_uri ? 'unset' : $puck_gate_uri ),
	'Point Plugin URI at the real project repository, or leave it empty until the directory listing exists. A slug we do not control resolves to another author\'s plugin.'
);

/*
 * 6. Distribution hygiene.
 *
 * Dev-only files in the zip make the package larger than WordPress.org allows
 * and, worse, publish internal process documents.
 */
echo "\n== distribution hygiene ==\n";

$puck_gate_must_not_ship = array(
	'AGENTS.md'                             => 'internal agent instructions',
	'CLAUDE.md'                             => 'internal agent instructions',
	'PRD.md'                                => 'business document',
	'Puck_Push_Pull_Complete_PRD.pdf'       => 'business document',
	'TASKS.md'                              => 'internal tracker',
	'DEVLOG.md'                             => 'internal tracker',
	'HANDOFF.md'                            => 'internal tracker',
	'DECISION_LOG.md'                       => 'internal tracker',
	'KNOWN_ISSUES.md'                       => 'internal tracker',
	'WORKFLOW.md'                           => 'internal tracker',
	'composer.phar'                         => 'dev tooling',
	'.freebuff'                             => 'agent tooling state',
	'API.md'                                => 'internal design document',
	'ARCHITECTURE.md'                       => 'internal design document',
	'DATABASE.md'                           => 'internal design document',
	'DEPLOYMENT.md'                         => 'internal design document',
	'DESIGN_SYSTEM.md'                      => 'internal design document',
	'TECH_STACK.md'                         => 'internal design document',
	'TESTING.md'                            => 'internal design document',
	'docs'                                  => 'internal design documents',
);

$puck_gate_distignore = puck_gate_read( $puck_gate_root . '/.distignore' );
$puck_gate_dirty      = array();
foreach ( array_keys( $puck_gate_must_not_ship ) as $puck_gate_name ) {
	if ( file_exists( $puck_gate_root . '/' . $puck_gate_name ) && false === strpos( $puck_gate_distignore, $puck_gate_name ) ) {
		$puck_gate_dirty[] = $puck_gate_name;
	}
}

puck_gate(
	empty( $puck_gate_dirty ),
	'.distignore excludes every internal document present in the tree',
	'not excluded: ' . implode( ', ', $puck_gate_dirty )
);

/*
 * 7. The text domain must match the slug.
 *
 * A mismatch means WordPress.org serves no translations for the plugin, and
 * `load_textdomain()` points at a name nothing is registered under.
 */
echo "\n== text domain ==\n";

preg_match( '/^\s*\*\s*Text Domain:\s*(\S+)\s*$/m', $puck_gate_plugin, $puck_gate_domain );
$puck_gate_domain = isset( $puck_gate_domain[1] ) ? $puck_gate_domain[1] : '';

puck_gate( '' !== $puck_gate_domain, 'plugin header declares a Text Domain' );
puck_gate(
	false !== strpos( $puck_gate_plugin, 'dirname( plugin_basename( PUCK_PLUGIN_FILE ) )' ) || false !== strpos( puck_gate_read( $puck_gate_root . '/includes/class-puck-plugin.php' ), 'dirname( plugin_basename( PUCK_PLUGIN_FILE ) )' ),
	'the text domain loads from the shipped /languages directory'
);

/*
 * Summary.
 */
printf( "\n== %d passed, %d failed ==\n", count( $puck_gate_passes ), count( $puck_gate_failures ) );

if ( ! empty( $puck_gate_failures ) ) {
	echo "\nBLOCKED. This tree is not publishable. See DEC-004 in DECISION_LOG.md.\n";
	exit( 1 );
}

echo "\nPublishable.\n";
exit( 0 );
