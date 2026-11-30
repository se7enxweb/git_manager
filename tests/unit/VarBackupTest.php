<?php
/**
 * The var/ part of a caption: what it leaves out, and what stops it.
 *
 *  VB-01 - a file tar cannot read (one root left in var/) or one that changed while read is a warning, not a failure
 *  VB-02 - a real failure (a full disk, a folder that cannot be written, a fatal exit) still fails the caption
 *  VB-03 - a real tar run with --ignore-failed-read over an unreadable file (as a user that cannot read it) makes the
 *          archive and names the file (skipped when the test runs as root, who reads every file)
 *  VB-04 - the shipped settings leave caches, temporary files and Velocity's runtime out
 *  VB-05 - the exclude patterns: folders below var/, and folder names below var/ at any depth
 */

use PHPUnit\Framework\TestCase;

class VarBackupTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname( __DIR__, 2 ) . '/classes/backupmanager.php';
    }

    /** VB-01 */
    public function testUnreadableOrChangedFilesAreWarnings(): void
    {
        $verdict = BackupManager::tarVerdict( 0, array(
            'tar: Removing leading `/\' from member names',
            'tar: var/tmp/root-owned.txt: Cannot open: Permission denied',
            'tar: var/vc/qbix: Cannot savedir: Permission denied',
            'tar: var/storage/x.log: file changed as we read it',
            'tar: Exiting with failure status due to previous errors',
        ) );
        $this->assertTrue( $verdict['ok'] );
        $this->assertSame( array(
            'var/tmp/root-owned.txt: Cannot open: Permission denied',
            'var/vc/qbix: Cannot savedir: Permission denied',
            'var/storage/x.log: file changed as we read it',
        ), $verdict['warnings'] );
        $this->assertTrue( BackupManager::tarVerdict( 1, array( 'tar: var/a: file changed as we read it' ) )['ok'], 'exit 1: a file changed' );
        $this->assertSame( array( 'ok' => true, 'warnings' => array() ), BackupManager::tarVerdict( 0, array() ) );
    }

    /** VB-02 */
    public function testRealFailuresStillFail(): void
    {
        $this->assertFalse( BackupManager::tarVerdict( 2, array( 'tar: /backup/var_x.tar.gz: Cannot write: No space left on device' ) )['ok'] );
        $this->assertFalse( BackupManager::tarVerdict( 2, array() )['ok'], 'a fatal exit without a line' );
        $this->assertFalse( BackupManager::tarVerdict( 0, array( 'gzip: stdout: No space left on device' ) )['ok'], 'any other line' );
        $this->assertFalse( BackupManager::tarVerdict( 2, array( 'tar: var/a: Cannot open: Permission denied', 'tar: Error is not recoverable: exiting now' ) )['ok'] );
    }

    /** VB-03 */
    public function testARealTarGoesOnPastAnUnreadableFile(): void
    {
        if ( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 )
            $this->markTestSkipped( 'root reads every file: no file can be unreadable to this test' );
        if ( DIRECTORY_SEPARATOR === '\\' )
            $this->markTestSkipped( 'file modes are POSIX only' );
        $dir = sys_get_temp_dir() . '/gm-varbackup-' . getmypid();
        @mkdir( "$dir/var/tmp", 0700, true );
        file_put_contents( "$dir/var/readable.txt", 'yes' );
        file_put_contents( "$dir/var/secret.txt", 'no' );
        chmod( "$dir/var/secret.txt", 0000 );
        try {
            exec( 'cd ' . escapeshellarg( $dir ) . ' && tar --ignore-failed-read -czf out.tar.gz var/ 2>&1', $output, $code );
            $verdict = BackupManager::tarVerdict( $code, $output );
            $this->assertTrue( $verdict['ok'], implode( "\n", $output ) );
            $this->assertCount( 1, $verdict['warnings'] );
            $this->assertStringContainsString( 'var/secret.txt', $verdict['warnings'][0] );
            $this->assertFileExists( "$dir/out.tar.gz" );
        } finally {
            @chmod( "$dir/var/secret.txt", 0600 );
            foreach ( array( 'var/readable.txt', 'var/secret.txt', 'out.tar.gz' ) as $f )
                @unlink( "$dir/$f" );
            @rmdir( "$dir/var/tmp" );
            @rmdir( "$dir/var" );
            @rmdir( $dir );
        }
    }

    /** VB-04 */
    public function testTheShippedSettingsLeaveCachesAndTemporaryFilesOut(): void
    {
        $file = dirname( __DIR__, 2 ) . '/settings/git_manager.ini.append.php';
        $ini = (string)file_get_contents( $file );
        foreach ( array( 'cache', 'log', 'vc', 'site/backups', 'site/sessions' ) as $dir )
            $this->assertMatchesRegularExpression( '/^VarExcludeDirs\[\]=' . preg_quote( $dir, '/' ) . '$/m', $ini, $dir );
        foreach ( array( 'cache', 'log', 'tmp' ) as $name )
            $this->assertMatchesRegularExpression( '/^VarExcludeNames\[\]=' . preg_quote( $name, '/' ) . '$/m', $ini, $name );
        // the settings are a PHP comment: a "*" followed by "/" in a value would end it
        $this->assertSame( 1, substr_count( $ini, '*' . '/' ), 'the settings file closes its comment once' );
    }

    /** VB-05 */
    public function testExcludePatterns(): void
    {
        $this->assertSame(
            array( 'var/cache', 'var/site/sessions', 'var/tmp', 'var/*/tmp', 'var/log', 'var/*/log' ),
            BackupManager::varExcludePatterns( array( 'cache', '/site/sessions/', '' ), array( 'tmp', 'log', 'a/b', '' ) ) );
        $this->assertSame( array( 'var/cache', 'var/*/cache' ), BackupManager::varExcludePatterns( array( 'cache' ), array( 'cache' ) ),
                           'no pattern twice' );
    }
}
