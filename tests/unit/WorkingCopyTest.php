<?php
/**
 * GitManagerWorkingCopy against real git repositories made in a temporary directory: clone at a tag, update to
 * another tag and roll back, local changes refused or stashed, a clone rolled back by moving it aside, refs and
 * addresses that are refused before git runs.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tests
 */

class WorkingCopyTest extends PHPUnit\Framework\TestCase
{
    private $dir;
    private $origin;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gm-wc-' . bin2hex( random_bytes( 4 ) );
        mkdir( $this->dir . '/records', 0775, true );
        GitManagerWorkingCopy::$recordDir = $this->dir . '/records';
        GitManagerWorkingCopy::$allowLocalPaths = true;

        // an "upstream" repository with three tags
        $this->origin = $this->dir . '/origin';
        mkdir( $this->origin );
        $this->sh( 'git init -q -b main && git config user.email t@example.com && git config user.name T', $this->origin );
        foreach ( array( 'v1.0.0', 'v1.1.0', 'v2.0.0' ) as $tag )
        {
            file_put_contents( $this->origin . '/version.txt', $tag . "\n" );
            $this->sh( 'git add -A && git commit -q -m ' . $tag . ' && git tag -a ' . $tag . ' -m ' . $tag, $this->origin );
        }
    }

    protected function tearDown(): void
    {
        GitManagerWorkingCopy::$recordDir = null;
        GitManagerWorkingCopy::$allowLocalPaths = false;
        $this->sh( 'rm -rf ' . escapeshellarg( $this->dir ), sys_get_temp_dir() );
    }

    private function sh( $command, $cwd )
    {
        $out = array();
        exec( 'cd ' . escapeshellarg( $cwd ) . ' && ( ' . $command . ' ) 2>&1', $out, $exit );
        $this->assertSame( 0, $exit, implode( "\n", $out ) );
        return implode( "\n", $out );
    }

    public function testRefsAndAddresses()
    {
        $this->assertTrue( GitManagerWorkingCopy::isRef( 'v1.2.3' ) );
        $this->assertTrue( GitManagerWorkingCopy::isRef( 'release/6.0' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRef( '--upload-pack=x' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRef( 'a..b' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRef( '.hidden' ) );
        GitManagerWorkingCopy::$allowLocalPaths = false;
        $this->assertTrue( GitManagerWorkingCopy::isRepositoryUrl( 'https://github.com/se7enxweb/git_manager.git' ) );
        $this->assertTrue( GitManagerWorkingCopy::isRepositoryUrl( 'git@github.com:se7enxweb/git_manager.git' ) );
        $this->assertTrue( GitManagerWorkingCopy::isRepositoryUrl( 'ssh://git@gitlab.example.com:2222/a/b.git' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRepositoryUrl( 'ext::sh -c touch% /tmp/x' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRepositoryUrl( 'file:///etc' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRepositoryUrl( '-oProxyCommand=x' ) );
        $this->assertFalse( GitManagerWorkingCopy::isRepositoryUrl( $this->origin ) );
    }

    public function testCloneUpdateAndRollback()
    {
        $path = $this->dir . '/site/extension/demo';
        $copy = new GitManagerWorkingCopy( $path );
        $head = $copy->cloneAt( $this->origin, 'v1.0.0', '', 'op-clone-0001' );
        $this->assertNotFalse( $head, $copy->error );
        $this->assertSame( 'v1.0.0', $head['tag'] );
        $this->assertSame( "v1.0.0\n", file_get_contents( $path . '/version.txt' ) );

        $after = $copy->update( 'v2.0.0', 'op-update-0002' );
        $this->assertNotFalse( $after, $copy->error );
        $this->assertSame( 'v2.0.0', $after['tag'] );
        $this->assertSame( 'v1.0.0', $after['previous']['tag'] );
        $this->assertSame( "v2.0.0\n", file_get_contents( $path . '/version.txt' ) );
        $this->assertContains( 'v1.1.0', $copy->tags() );

        $rolled = GitManagerWorkingCopy::rollback( 'op-update-0002' );
        $this->assertTrue( $rolled['ok'], $rolled['error'] );
        $this->assertSame( "v1.0.0\n", file_get_contents( $path . '/version.txt' ) );
        $again = GitManagerWorkingCopy::rollback( 'op-update-0002' );
        $this->assertTrue( !empty( $again['already'] ) );

        // the library reads the tag from packed-refs without git
        $this->assertNotFalse( strpos( (string)file_get_contents( $path . '/.git/packed-refs' ), 'refs/tags/v1.0.0' ) );

        $rolled = GitManagerWorkingCopy::rollback( 'op-clone-0001' );
        $this->assertTrue( $rolled['ok'], $rolled['error'] );
        $this->assertDirectoryDoesNotExist( $path );
        $this->assertDirectoryExists( $path . '.rolled-back-op-clone-0001' );
    }

    public function testLocalChangesAreRefusedOrStashed()
    {
        $path = $this->dir . '/wc';
        $copy = new GitManagerWorkingCopy( $path );
        $this->assertNotFalse( $copy->cloneAt( $this->origin, 'v1.0.0' ), $copy->error );
        file_put_contents( $path . '/version.txt', "edited here\n" );
        file_put_contents( $path . '/new.txt', "new\n" );
        $this->assertCount( 2, $copy->localChanges() );

        $this->assertFalse( $copy->update( 'v1.1.0', 'op-refused-01' ) );
        $this->assertStringContainsString( 'local change', $copy->error );
        $this->assertSame( "edited here\n", file_get_contents( $path . '/version.txt' ) );
        $this->assertNull( GitManagerWorkingCopy::readRecord( 'op-refused-01' ) );

        $after = $copy->update( 'v1.1.0', 'op-stashed-01', 'stash' );
        $this->assertNotFalse( $after, $copy->error );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $after['stash'] );
        $this->assertSame( "v1.1.0\n", file_get_contents( $path . '/version.txt' ) );
        $this->assertFileDoesNotExist( $path . '/new.txt' );
        $this->assertSame( array(), $copy->localChanges() );
        $this->assertStringContainsString( 'op-stashed-01', $this->sh( 'git stash list', $path ) );
    }

    public function testUnknownTagLeavesTheCopyAsItWas()
    {
        $path = $this->dir . '/wc2';
        $copy = new GitManagerWorkingCopy( $path );
        $this->assertNotFalse( $copy->cloneAt( $this->origin, 'v1.1.0' ), $copy->error );
        $this->assertFalse( $copy->update( 'v9.9.9', 'op-missing-01' ) );
        $this->assertStringContainsString( 'no tag', $copy->error );
        $this->assertSame( 'v1.1.0', $copy->head()['tag'] );
    }

    public function testCloneRefusesAnExistingDirectory()
    {
        mkdir( $this->dir . '/taken' );
        $copy = new GitManagerWorkingCopy( $this->dir . '/taken' );
        $this->assertFalse( $copy->cloneAt( $this->origin, 'v1.0.0' ) );
        $this->assertStringContainsString( 'exists', $copy->error );
    }
}
