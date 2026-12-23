<?php
/**
 * What runs next to the token that can write to the repository.
 *
 * @package Factuarea\WooCommerce
 */

declare( strict_types = 1 );

namespace Factuarea\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The development dependencies have no lock file, so they are resolved when the
 * job runs. The job that can write releases therefore installs and runs none of
 * them: another job builds and verifies the artefact with a read-only token.
 */
final class ReleaseWorkflowTest extends TestCase {

	/**
	 * The jobs of the release workflow, by name, without their comment lines.
	 *
	 * @return array<string, string>
	 */
	private function jobs(): array {
		$workflow = (string) file_get_contents( __DIR__ . '/../../.github/workflows/release.yml' );
		$lines    = explode( "\n", (string) explode( "\njobs:\n", $workflow, 2 )[1] );
		$jobs     = array();
		$name     = '';

		foreach ( $lines as $line ) {
			if ( 1 === preg_match( '/^  ([a-z0-9_-]+):$/', $line, $header ) ) {
				$name          = $header[1];
				$jobs[ $name ] = '';
			} elseif ( '' !== $name && 1 !== preg_match( '/^\s*#/', $line ) ) {
				$jobs[ $name ] .= $line . "\n";
			}
		}

		return $jobs;
	}

	public function test_the_token_that_writes_belongs_to_one_job_only(): void {
		$workflow = (string) file_get_contents( __DIR__ . '/../../.github/workflows/release.yml' );
		$head     = (string) explode( "\njobs:\n", $workflow, 2 )[0];

		$this->assertStringNotContainsString( 'contents: write', $head );
		$this->assertCount( 1, array_filter( $this->jobs(), static fn( string $job ): bool => str_contains( $job, 'contents: write' ) ) );
	}

	public function test_the_job_that_writes_installs_and_runs_no_dependency(): void {
		foreach ( $this->jobs() as $name => $job ) {
			if ( ! str_contains( $job, 'contents: write' ) ) {
				continue;
			}

			// A command line, not the word inside the text of the release notes.
			$this->assertDoesNotMatchRegularExpression( '/^\s*(?:- )?(?:run:\s*)?(?:composer|npm|npx|pnpm|yarn|php|vendor\/bin\/)\s/m', $job, $name );
			$this->assertStringNotContainsString( 'setup-php', $job, $name );
			$this->assertStringNotContainsString( 'actions/checkout', $job, $name );
			$this->assertStringContainsString( 'needs:', $job, $name );
		}
	}

	public function test_the_artefact_is_still_verified_before_it_is_attached(): void {
		$verifying = array_filter( $this->jobs(), static fn( string $job ): bool => str_contains( $job, 'run: composer verify' ) );

		$this->assertCount( 1, $verifying );
		$this->assertStringContainsString( 'upload-artifact', (string) reset( $verifying ) );
	}
}
