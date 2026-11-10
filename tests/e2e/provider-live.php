<?php
/**
 * Live provider round trip.
 *
 * This is the executable form of the "Per-provider live verification" runbook in
 * README.md. The unit suite mocks HTTP, so it can only prove what Puck sends and
 * how it parses a reply; this file proves that a real service accepts it.
 *
 * Scope per run:
 *   1. `test_connection` against the real API.
 *   2. A branch read, then a create / update / delete commit, each read back
 *      through the contents API.
 *   3. A full `Puck_Push_Manager::execute_push()` over a real theme directory,
 *      using a token stored through `Puck_Secret_Vault` — so the vault, the
 *      scanner, the manifest and the provider all run in one pass.
 *   4. Webhook signature acceptance and rejection with a real HMAC.
 *
 * Nothing is written to the repository that is not cleaned up, and the caller is
 * expected to delete the disposable repository afterwards.
 *
 * Usage inside the E2E stack (the token is passed through the environment, not
 * through argv):
 *
 *   docker compose run -T --rm \
 *     -e PUCK_LIVE_PROVIDER=github \
 *     -e PUCK_LIVE_TOKEN -e PUCK_LIVE_OWNER -e PUCK_LIVE_REPO -e PUCK_LIVE_BRANCH \
 *     cli wp eval-file wp-content/plugins/puck-push-pull/tests/e2e/provider-live.php
 *
 * The verdict is the trailing `PROVIDER_SUMMARY failures=N` line, because a file
 * evaluated by `wp eval-file` cannot set the process exit code on its own.
 *
 * @package Puck_Push_Pull
 */

defined( 'ABSPATH' ) || exit;

$GLOBALS['puck_live_checks']   = 0;
$GLOBALS['puck_live_failures'] = 0;

/**
 * Records one assertion.
 *
 * State lives in $GLOBALS because `wp eval-file` evaluates this file inside a
 * method: a file-scope variable would not be reachable from here.
 *
 * @param string $label  What was asserted.
 * @param bool   $ok     Whether it held.
 * @param string $detail Failure detail.
 * @return void
 */
function puck_live_check( $label, $ok, $detail = '' ) {
	$GLOBALS['puck_live_checks']++;

	if ( $ok ) {
		echo "  ok   {$label}\n";
		return;
	}

	$GLOBALS['puck_live_failures']++;
	echo "  FAIL {$label}";
	if ( '' !== $detail ) {
		echo " — {$detail}";
	}
	echo "\n";
}

/**
 * Extracts a message from a value that may be a WP_Error.
 *
 * @param mixed $value Value to describe.
 * @return string
 */
function puck_live_describe( $value ) {
	if ( is_wp_error( $value ) ) {
		return $value->get_error_message();
	}

	return is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
}

/**
 * Builds a request the way a provider would send it.
 *
 * @param string $body   Raw request body.
 * @param string $header Header name.
 * @param string $value  Header value.
 * @return WP_REST_Request
 */
function puck_live_request( $body, $header, $value ) {
	$request = new WP_REST_Request( 'POST', '/puck/v1/webhook/test' );
	$request->set_body( $body );
	$request->set_header( $header, $value );

	return $request;
}

/**
 * Reads a file back until it satisfies the caller's expectation.
 *
 * Provider contents APIs can briefly serve the previous tree after a commit
 * has landed, so an immediate read-back is not a reliable assertion. The plugin
 * does not depend on this — `push_commit()` trusts the commit SHA the API
 * returned — so the retry belongs to the harness, and a human following the
 * runbook should expect the same lag.
 *
 * @param object   $provider Driver instance.
 * @param array    $config   Repository config.
 * @param string   $path     Remote path.
 * @param callable $accept   Predicate applied to each read.
 * @param int      $attempts Maximum reads before giving up.
 * @return string|WP_Error The last value read.
 */
function puck_live_read_until( $provider, array $config, $path, $accept, $attempts = 6 ) {
	$last = '';

	for ( $i = 0; $i < $attempts; $i++ ) {
		$last = $provider->get_file_content( $config, $path, $config['branch'] );
		if ( $accept( $last ) ) {
			return $last;
		}
		if ( $i < $attempts - 1 ) {
			sleep( 1 );
		}
	}

	return $last;
}

/**
 * Removes a directory tree.
 *
 * @param string $dir Absolute directory path.
 * @return void
 */
function puck_live_remove_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $items as $item ) {
		if ( $item->isDir() ) {
			rmdir( $item->getPathname() );
		} else {
			unlink( $item->getPathname() );
		}
	}

	rmdir( $dir );
}

$provider_id = (string) getenv( 'PUCK_LIVE_PROVIDER' );
$provider_id = '' !== $provider_id ? $provider_id : 'github';
$token       = trim( (string) getenv( 'PUCK_LIVE_TOKEN' ) );
$owner       = trim( (string) getenv( 'PUCK_LIVE_OWNER' ) );
$repo_name   = trim( (string) getenv( 'PUCK_LIVE_REPO' ) );
$branch      = trim( (string) getenv( 'PUCK_LIVE_BRANCH' ) );
$branch      = '' !== $branch ? $branch : 'main';

echo "== live provider round trip: {$provider_id} ==\n";

if ( '' === $token || '' === $owner || '' === $repo_name ) {
	puck_live_check( 'PUCK_LIVE_TOKEN, PUCK_LIVE_OWNER and PUCK_LIVE_REPO are set', false );
	echo "PROVIDER_SUMMARY checks={$GLOBALS['puck_live_checks']} failures={$GLOBALS['puck_live_failures']}\n";
	return;
}

$provider = puck_push_pull()->get_provider( $provider_id );
if ( ! $provider ) {
	puck_live_check( "driver '{$provider_id}' is registered", false );
	echo "PROVIDER_SUMMARY checks={$GLOBALS['puck_live_checks']} failures={$GLOBALS['puck_live_failures']}\n";
	return;
}

$config = array(
	'owner'     => $owner,
	'repo_name' => $repo_name,
	'branch'    => $branch,
	'token'     => $token,
);

/*
 * 1. Credentials and repository access.
 */
$connection = $provider->test_connection( $config );
puck_live_check(
	'test_connection reports success',
	is_array( $connection ) && ! empty( $connection['success'] ),
	is_array( $connection ) && isset( $connection['message'] ) ? $connection['message'] : puck_live_describe( $connection )
);

/*
 * 2. Branch read.
 */
$head = $provider->get_branch_commit( $config, $branch );
puck_live_check(
	'get_branch_commit returns a full SHA',
	! is_wp_error( $head ) && isset( $head['sha'] ) && 1 === preg_match( '/^[0-9a-f]{40}$/', (string) $head['sha'] ),
	puck_live_describe( $head )
);

/*
 * 3. Create, update and delete a file through the commit API, reading each
 *    state back through the contents API rather than trusting the response.
 */
$marker     = 'puck-live-' . gmdate( 'YmdHis' ) . '.txt';
$created_at = 'created ' . gmdate( 'c' );

$create = $provider->push_commit(
	$config,
	array(
		array(
			'path'    => $marker,
			'content' => $created_at,
			'action'  => 'create',
		),
	),
	'puck live: create',
	$branch
);
puck_live_check(
	'push_commit creates a file',
	! is_wp_error( $create ) && ! empty( $create['new_commit_sha'] ),
	puck_live_describe( $create )
);

$after_create = $provider->get_branch_commit( $config, $branch );
puck_live_check(
	'the branch head advanced to the new commit',
	! is_wp_error( $create ) && ! is_wp_error( $after_create )
		&& isset( $create['new_commit_sha'], $after_create['sha'] )
		&& $create['new_commit_sha'] === $after_create['sha'],
	puck_live_describe( $after_create )
);

$read_back = puck_live_read_until(
	$provider,
	$config,
	$marker,
	static function ( $value ) use ( $created_at ) {
		return $value === $created_at;
	}
);
puck_live_check(
	'the created content reads back byte-for-byte',
	! is_wp_error( $read_back ) && $created_at === $read_back,
	puck_live_describe( $read_back )
);

$updated_at = 'updated ' . gmdate( 'c' );
$update     = $provider->push_commit(
	$config,
	array(
		array(
			'path'    => $marker,
			'content' => $updated_at,
			'action'  => 'update',
		),
	),
	'puck live: update',
	$branch
);
puck_live_check(
	'push_commit updates a file',
	! is_wp_error( $update ) && ! empty( $update['new_commit_sha'] ),
	puck_live_describe( $update )
);

$read_updated = puck_live_read_until(
	$provider,
	$config,
	$marker,
	static function ( $value ) use ( $updated_at ) {
		return $value === $updated_at;
	}
);
puck_live_check(
	'the updated content reads back byte-for-byte',
	! is_wp_error( $read_updated ) && $updated_at === $read_updated,
	puck_live_describe( $read_updated )
);

$delete = $provider->push_commit(
	$config,
	array(
		array(
			'path'    => $marker,
			'content' => '',
			'action'  => 'delete',
		),
	),
	'puck live: delete',
	$branch
);
puck_live_check(
	'push_commit deletes a file',
	! is_wp_error( $delete ) && ! empty( $delete['new_commit_sha'] ),
	puck_live_describe( $delete )
);

$read_deleted = puck_live_read_until(
	$provider,
	$config,
	$marker,
	static function ( $value ) {
		return is_wp_error( $value );
	}
);
puck_live_check(
	'the deleted file is gone (404 surfaces as WP_Error)',
	is_wp_error( $read_deleted ),
	puck_live_describe( $read_deleted )
);

/*
 * 4. Archive URL, and the rule that auth must not follow a redirect to the
 *    download host.
 */
$archive = $provider->get_archive_package( $config, $branch );
puck_live_check(
	'get_archive_package returns a package URL',
	! is_wp_error( $archive ) && ! empty( $archive['url'] ),
	puck_live_describe( $archive )
);

$download_args = $provider->filter_http_args( array( 'headers' => array() ), 'https://codeload.github.com/' . $owner . '/' . $repo_name . '/zip/main', $config );
puck_live_check(
	'auth is withheld from the download host',
	! isset( $download_args['headers']['Authorization'] ),
	'Authorization header was injected into a codeload request'
);

/*
 * 5. Webhook verification with a real HMAC, in both directions.
 */
$secret = bin2hex( random_bytes( 16 ) );
$body   = (string) wp_json_encode(
	array(
		'ref'   => 'refs/heads/' . $branch,
		'after' => str_repeat( 'a', 40 ),
	)
);

$signature = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
puck_live_check(
	'a correctly signed webhook is accepted',
	true === $provider->verify_webhook_signature( puck_live_request( $body, 'x-hub-signature-256', $signature ), $secret )
);

puck_live_check(
	'a tampered webhook is rejected',
	false === $provider->verify_webhook_signature( puck_live_request( $body . ' ', 'x-hub-signature-256', $signature ), $secret )
);

puck_live_check(
	'a webhook signed with another secret is rejected',
	false === $provider->verify_webhook_signature(
		puck_live_request( $body, 'x-hub-signature-256', 'sha256=' . hash_hmac( 'sha256', $body, $secret . '-other' ) ),
		$secret
	)
);

/*
 * 6. The full push path: registry -> vault -> scanner -> manifest -> provider.
 */
$slug      = 'puck-live-theme';
$theme_dir = trailingslashit( get_theme_root() ) . $slug;
puck_live_remove_dir( $theme_dir );
wp_mkdir_p( $theme_dir );

$style_css = "/*\nTheme Name: Puck Live Theme\nVersion: 1.0.0\n*/\n";
file_put_contents( $theme_dir . '/style.css', $style_css );
file_put_contents( $theme_dir . '/index.php', "<?php\n" );

$plugin   = puck_push_pull();
$registry = $plugin->registry;

$saved = $registry->save(
	array(
		'id'        => 'theme-' . $slug,
		'type'      => 'theme',
		'slug'      => $slug,
		'name'      => 'Puck Live Theme',
		'provider'  => $provider_id,
		'owner'     => $owner,
		'repo_name' => $repo_name,
		'branch'    => $branch,
		'token'     => $token,
	)
);
puck_live_check( 'the repository is registered through the vault', true === $saved, puck_live_describe( $saved ) );

$pushed = $plugin->push_manager->execute_push( 'theme-' . $slug, 'puck live: full push', $branch, true );
puck_live_check(
	'execute_push succeeds end to end',
	! is_wp_error( $pushed ) && ! empty( $pushed['new_commit_sha'] ),
	puck_live_describe( $pushed )
);

$remote_style = puck_live_read_until(
	$provider,
	$config,
	'style.css',
	static function ( $value ) use ( $style_css ) {
		return $value === $style_css;
	}
);
puck_live_check(
	'the pushed theme file is present on the remote',
	! is_wp_error( $remote_style ) && $style_css === $remote_style,
	puck_live_describe( $remote_style )
);

$manifest = $plugin->scanner->get_manifest( 'theme-' . $slug );
puck_live_check(
	'the baseline manifest was saved with the pushed paths',
	is_array( $manifest ) && isset( $manifest['style.css'], $manifest['index.php'] ),
	puck_live_describe( $manifest )
);

/*
 * 7. Clean up the entity and its registry record. The repository itself is
 *    deleted by the caller.
 */
$registry->delete( 'theme-' . $slug );
puck_live_remove_dir( $theme_dir );

echo "PROVIDER_SUMMARY checks={$GLOBALS['puck_live_checks']} failures={$GLOBALS['puck_live_failures']}\n";
