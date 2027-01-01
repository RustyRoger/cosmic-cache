<?php
/**
 * Release-tree packaging tests.
 *
 * Regression: bin/build.sh once omitted dropins/, so every zip install
 * failed to generate the advanced-cache drop-in at activation (PHP warnings
 * as "unexpected output" + missing drop-in notice). The build has its own
 * self-check, but this pins the runtime file list at the source level: any
 * file the plugin reads at runtime must exist in the repo tree that the
 * release is zipped from.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests;

use PHPUnit\Framework\TestCase;

class PackagingTest extends TestCase {

	/**
	 * Every file read at runtime outside src/ must ship in the release.
	 *
	 * Mirrors the verification list at the end of bin/build.sh — keep the
	 * two in sync when adding new runtime file dependencies.
	 *
	 * @return array<string,array{string}>
	 */
	public function runtime_files(): array {
		return array(
			'plugin entry'            => array( 'cosmic-cache.php' ),
			'uninstall handler'       => array( 'uninstall.php' ),
			'wp.org readme'           => array( 'readme.txt' ),
			'container'               => array( 'src/Plugin.php' ),
			'settings model'          => array( 'src/Config.php' ),
			'advanced-cache template' => array( 'dropins/advanced-cache.php' ),
			'object-cache template'   => array( 'dropins/object-cache.php' ),
			'page-cache tab'          => array( 'views/page-cache.php' ),
			'optimization tab'        => array( 'views/optimization.php' ),
		);
	}

	/**
	 * @dataProvider runtime_files
	 */
	public function test_runtime_file_ships_in_release_tree( string $rel ): void {
		$this->assertFileExists(
			dirname( __DIR__, 2 ) . '/' . $rel,
			"{$rel} is read at runtime and must exist in the release tree (bin/build.sh would ship a broken zip)."
		);
	}

	public function test_build_script_packages_dropins(): void {
		$build = (string) file_get_contents( dirname( __DIR__, 2 ) . '/bin/build.sh' );
		$this->assertStringContainsString(
			'dropins',
			$build,
			'bin/build.sh must package dropins/ (templates compiled on activation).'
		);
	}

	public function test_release_version_artifact_guard_passes(): void {
		$root = dirname( __DIR__, 2 );
		$main = (string) file_get_contents( $root . '/cosmic-cache.php' );
		$this->assertSame(
			1,
			preg_match( '/^\s*\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+[^\s]*)/m', $main, $m )
		);
		$version = $m[1];

		exec(
			'bash ' . escapeshellarg( $root . '/bin/verify-release.sh' ) . ' ' . escapeshellarg( $version ) . ' 2>&1',
			$out,
			$status
		);
		$this->assertSame( 0, (int) $status, implode( "\n", (array) $out ) );
	}

	public function test_release_and_deploy_workflows_are_guarded(): void {
		$root    = dirname( __DIR__, 2 );
		$release = (string) file_get_contents( $root . '/.github/workflows/release.yml' );
		$deploy  = (string) file_get_contents( $root . '/.github/workflows/deploy-wporg.yml' );
		$assets  = (string) file_get_contents( $root . '/.github/workflows/wporg-assets.yml' );
		$ci      = (string) file_get_contents( $root . '/.github/workflows/ci.yml' );

		$this->assertStringContainsString( 'bin/verify-release.sh', $release );
		$this->assertStringContainsString( 'uses: ./.github/workflows/ci.yml', $release );
		$this->assertMatchesRegularExpression( '/needs:\s*\[\s*guard\s*,\s*ci\s*\]/', $release );
		$this->assertStringContainsString( 'vendor/bin/phpstan', $release );
		$this->assertStringContainsString( 'vendor/bin/phpcs', $release );
		$this->assertStringContainsString( "vars.ENABLE_WPORG_DEPLOY == 'true'", $release );
		$this->assertStringContainsString( "!contains(github.ref_name, '-')", $release );
		$this->assertStringContainsString( 'uses: ./.github/workflows/deploy-wporg.yml', $release );

		$this->assertStringContainsString( 'bin/verify-release.sh', $deploy );
		$this->assertStringContainsString( 'workflow_call:', $deploy );
		$this->assertMatchesRegularExpression( '/needs:\s*\[\s*guard\s*\]/', $deploy );
		$this->assertStringContainsString( "!contains(github.ref_name, '-')", $deploy );
		$this->assertStringNotContainsString( '@stable', $deploy );

		$this->assertStringContainsString( 'git diff --name-only', $assets );
		$this->assertStringContainsString( 'needs: [check]', $assets );
		$this->assertStringContainsString( "needs.check.outputs.deploy == 'true'", $assets );
		$this->assertStringContainsString( "vars.ENABLE_WPORG_DEPLOY == 'true'", $assets );
		$this->assertStringNotContainsString( '@stable', $assets );

		$this->assertStringContainsString( 'workflow_call:', $ci );
		$this->assertStringContainsString( "extensions: ':redis,:apcu'", $ci );
		$this->assertStringContainsString( "extensions: ':redis,:apcu'", $release );
		foreach ( array( 'bootstrap.sh', 'smoke.sh', 'extended.sh', 'deactivate.sh', 'sendfile.sh' ) as $script ) {
			$this->assertStringContainsString( 'tests/integration/' . $script, $ci );
		}
		$this->assertStringContainsString( 'ps -q redis', $ci );
		$this->assertStringNotContainsString( 'cosmic_redis_1', $ci );
	}

	public function test_composer_lock_is_tracked_for_reproducible_ci(): void {
		$root = dirname( __DIR__, 2 );

		$this->assertFileExists( $root . '/composer.lock' );
		$this->assertStringNotContainsString( 'composer.lock', (string) file_get_contents( $root . '/.gitignore' ) );
	}

	public function test_changelog_has_no_bare_at_mentions(): void {
		$changelog = (string) file_get_contents( dirname( __DIR__, 2 ) . '/CHANGELOG.md' );

		// Strip fenced blocks, inline code spans and HTML comments: GitHub only
		// turns bare @tokens in release notes into @mentions / Contributors.
		$clean = (string) preg_replace( '/```.*?```/s', '', $changelog );
		$clean = (string) preg_replace( '/`[^`\n]*`/', '', $clean );
		$clean = (string) preg_replace( '/<!--.*?-->/s', '', $clean );

		$count = preg_match_all( '/(?<![A-Za-z0-9._%+-])@[A-Za-z0-9][A-Za-z0-9-]*/', $clean, $matches );
		$this->assertSame(
			0,
			(int) $count,
			'Bare @mention-like tokens in CHANGELOG.md would show as false release contributors: ' . implode( ', ', (array) $matches[0] )
		);
	}
}
