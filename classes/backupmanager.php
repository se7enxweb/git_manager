<?php
/**
 * @package GitManager
 * @class   BackupManager
 * @author  SE7ENX
 * @date    2026-06-21
 **/

class BackupManager
{
    private $backupPath;
    private $varExcludeDirs;
    private $varExcludeNames;
    private $maxBackups;
    private $realInstallPath;
    
    public function __construct() {
        $ini = eZINI::instance( 'git_manager.ini' );
        $this->varExcludeDirs = $ini->variable( 'GitManagerSettings', 'VarExcludeDirs' );
        $this->varExcludeNames = $ini->hasVariable( 'GitManagerSettings', 'VarExcludeNames' )
                               ? (array)$ini->variable( 'GitManagerSettings', 'VarExcludeNames' ) : array();
        $this->maxBackups = $ini->variable( 'GitManagerSettings', 'MaxBackups' );
        
        // Resolve real installation path (follow symlinks)
        $this->realInstallPath = $this->resolveInstallPath();
        
        // Set backup path relative to real installation
        $configuredPath = $ini->hasVariable( 'GitManagerSettings', 'BackupPath' ) ? $ini->variable( 'GitManagerSettings', 'BackupPath' ) : '';
        $this->backupPath = self::backupPathFor( $this->realInstallPath, $configuredPath );
    }

    /** Where backups go when git_manager.ini names no folder (the extension's own default) */
    const DEFAULT_BACKUP_PATH = 'var/site/backups/captions';

    /**
     * The backup folder for $configuredPath below $installPath. An empty
     * setting, or one that names the installation root itself, falls back to
     * DEFAULT_BACKUP_PATH: the folder gets a "Require all denied" .htaccess
     * and an empty index.html, which in the root would shut the whole site
     * off (that happened when git_manager.ini was not loaded, on an
     * installation where git_manager is not an active extension).
     */
    public static function backupPathFor( $installPath, $configuredPath ) {
        $relative = trim( str_replace( '\\', '/', (string)$configuredPath ) );
        $relative = preg_replace( '#^(\./)+#', '', $relative );
        $relative = trim( $relative, '/' );
        if( $relative === '' || $relative === '.' ) {
            $relative = self::DEFAULT_BACKUP_PATH;
        }
        return rtrim( $installPath, '/' ) . '/' . $relative;
    }

    /**
     * Resolve the actual installation path, following symlinks if necessary
     * 
     * @return string The real path to the installation root
     */
    private function resolveInstallPath() {
        $currentPath = './';
        $gitDir = $currentPath . '.git';
        
        // Check if .git exists and is a symlink
        if( is_link( $gitDir ) ) {
            // Read the symlink target
            $symlinkTarget = readlink( $gitDir );
            
            // If it's a relative path, resolve it relative to current directory
            if( $symlinkTarget[0] !== '/' ) {
                $symlinkTarget = realpath( $currentPath . $symlinkTarget );
            }
            
            // Remove the .git suffix to get the repository root
            if( substr( $symlinkTarget, -5 ) === '/.git' ) {
                $repoRoot = substr( $symlinkTarget, 0, -5 );
                return $repoRoot;
            }
        }
        
        // If not a symlink or couldn't resolve, use realpath of current directory
        return realpath( $currentPath );
    }
    
    /**
     * Get database connection settings from site.ini
     * 
     * @return array Database settings
     */
    private function getDatabaseSettings() {
        $ini = eZINI::instance( 'site.ini' );
        
        return array(
            'host'     => $ini->variable( 'DatabaseSettings', 'Server' ),
            'port'     => $ini->variable( 'DatabaseSettings', 'Port' ),
            'user'     => $ini->variable( 'DatabaseSettings', 'User' ),
            'password' => $ini->variable( 'DatabaseSettings', 'Password' ),
            'database' => $ini->variable( 'DatabaseSettings', 'Database' )
        );
    }
    
    /**
     * Create a full caption (DB + var directory)
     * 
     * @param string $description Optional description for this caption
     * @param bool $encrypt Whether to encrypt the backup files
     * @param string $passphrase Passphrase for encryption (required if $encrypt is true)
     * @return array Result with success status and message
     */
    /** createFullCaption, with every file it writes readable by its owner only. */
    public function createFullCaption( $description = '', $encrypt = false, $passphrase = '', $agplCompatible = false ) {
        return $this->withPrivateFiles( function () use ( $description, $encrypt, $passphrase, $agplCompatible ) {
            return $this->createFullCaptionUnguarded( $description, $encrypt, $passphrase, $agplCompatible );
        } );
    }

    private function createFullCaptionUnguarded( $description = '', $encrypt = false, $passphrase = '', $agplCompatible = false ) {
        $timestamp = $this->catalogue()->nameFor( time() );
        $captionDir = $this->backupPath . '/' . $timestamp;
        
        // Create caption directory
        if( !$this->createDirectory( $captionDir ) ) {
            return array(
                'success' => false,
                'message' => 'Failed to create caption directory: ' . $captionDir
            );
        }
        
        // Save description if provided
        if( !empty($description) ) {
            file_put_contents( $captionDir . '/description.txt', $description );
        }
        
        // Bundle license files (GPL v2 + AGPL v3) into caption dir
        $this->writeLicenseFiles( $captionDir );
        
        // Create database dump
        $dbResult = $this->createDatabaseDump( $captionDir, $encrypt, $passphrase, $agplCompatible );
        if( !$dbResult['success'] ) {
            return $dbResult;
        }
        
        // Create var directory backup
        $varResult = $this->createVarBackup( $captionDir, $encrypt, $passphrase );
        if( !$varResult['success'] ) {
            return $varResult;
        }
        
        // Cleanup old backups if needed
        $this->cleanupOldBackups();
        
        $warnings = isset( $varResult['warnings'] ) ? $varResult['warnings'] : array();
        return array(
            'success' => true,
            'message' => 'Caption created successfully: ' . $timestamp . ($encrypt ? ' (encrypted)' : '') . ($agplCompatible ? ' [AGPL Compatible]' : '')
                . ( $warnings ? ' (' . count( $warnings ) . ' file(s) of var/ left out, listed in var-warnings.txt)' : '' ),
            'warnings' => $warnings,
            'timestamp' => $timestamp,
            'db_file' => $dbResult['file'],
            'var_file' => $varResult['file'],
            'encrypted' => $encrypt,
            'agpl_compatible' => $agplCompatible
        );
    }
    
    /**
     * Create database dump (schema, data, combined)
     * 
     * @param string $outputDir Directory to store dump files
     * @param bool $encrypt Whether to encrypt the backup file
     * @param string $passphrase Passphrase for encryption
     * @return array Result with success status and file path
     */
    /** createDatabaseDump, with every file it writes readable by its owner only. */
    public function createDatabaseDump( $outputDir, $encrypt = false, $passphrase = '', $agplCompatible = false ) {
        return $this->withPrivateFiles( function () use ( $outputDir, $encrypt, $passphrase, $agplCompatible ) {
            return $this->createDatabaseDumpUnguarded( $outputDir, $encrypt, $passphrase, $agplCompatible );
        } );
    }

    /**
     * The engines a caption can dump: MySQL/MariaDB (mysqldump), PostgreSQL (pg_dump), SQLite (VACUUM INTO, a
     * consistent copy while the site runs) and MongoDB (mongodump). Oracle has no dump here: make one with expdp
     * (databaseDumpHint()).
     *
     * @return string[]
     */
    public static function supportedEngines() {
        return array( 'mysql', 'postgresql', 'sqlite', 'mongodb' );
    }

    /**
     * The engine of the installation's database connection: mysql, postgresql, sqlite, oracle, mongodb, or the
     * driver's own name.
     *
     * @return string
     */
    public static function databaseEngine() {
        $db = eZDB::instance();
        if( class_exists( 'expKernelTableSchema' ) ) {
            return expKernelTableSchema::type( $db );
        }
        $name = strtolower( (string)$db->databaseName() );
        $map = array( 'mysqli' => 'mysql', 'mysql' => 'mysql', 'postgresql' => 'postgresql', 'sqlite' => 'sqlite', 'oracle' => 'oracle' );
        return isset( $map[ $name ] ) ? $map[ $name ] : ( strpos( $name, 'mongo' ) === 0 ? 'mongodb' : $name );
    }

    /** What an operator runs to dump an engine that has no built-in dump (Oracle). */
    public static function databaseDumpHint( $engine ) {
        if( $engine === 'oracle' ) {
            return 'Oracle: no built-in dump. Export with Data Pump before the upgrade, for example '
                . 'expdp <user> SCHEMAS=<user> DIRECTORY=DATA_PUMP_DIR DUMPFILE=<site>-%U.dmp LOGFILE=<site>.log';
        }
        return 'no built-in dump for ' . $engine;
    }

    private function createDatabaseDumpUnguarded( $outputDir, $encrypt = false, $passphrase = '', $agplCompatible = false ) {
        $engine = self::databaseEngine();
        if( $engine !== 'mysql' ) {
            return $this->createEngineDump( $engine, $outputDir, $encrypt, $passphrase );
        }
        $dbSettings = $this->getDatabaseSettings();
        
        if( empty($dbSettings['database']) ) {
            return array(
                'success' => false,
                'message' => 'Database settings not found'
            );
        }
        
        $ini = eZINI::instance( 'git_manager.ini' );
        $dumpCommand = $ini->variable( 'GitManagerSettings', 'MySQLDumpCommand' );
        
        // Create SQL dump directory
        $sqlDir = $outputDir . '/sql';
        if( !$this->createDirectory( $sqlDir ) ) {
            return array(
                'success' => false,
                'message' => 'Failed to create SQL directory'
            );
        }
        
        // Bundle license files if not already written (e.g. DB-only captions bypass createFullCaption)
        if( !is_dir($outputDir . '/licenses') ) {
            $this->writeLicenseFiles( $outputDir );
        }
        
        // The connection in an option file (not on the command line).
        $optionFile = $this->mysqlOptionFile( $dbSettings );
        if( $optionFile === false ) {
            return array(
                'success' => false,
                'message' => 'Could not write the mysqldump option file'
            );
        }

        // Dump schema only, data only, and complete (schema + data)
        $schemaFile = $sqlDir . '/schema.sql';
        $dataFile = $sqlDir . '/data.sql';
        $completeFile = $sqlDir . '/complete.sql';
        $schemaCmd = $this->mysqldumpCommand( $dumpCommand, $optionFile, $dbSettings, $schemaFile ) . ' --no-data > ' . escapeshellarg($schemaFile) . ' 2>&1';
        $dataCmd = $this->mysqldumpCommand( $dumpCommand, $optionFile, $dbSettings, $dataFile ) . ' --no-create-info > ' . escapeshellarg($dataFile) . ' 2>&1';
        $completeCmd = $this->mysqldumpCommand( $dumpCommand, $optionFile, $dbSettings, $completeFile ) . ' > ' . escapeshellarg($completeFile) . ' 2>&1';

        // Execute dumps
        exec( $schemaCmd, $schemaOutput, $schemaReturn );
        exec( $dataCmd, $dataOutput, $dataReturn );
        exec( $completeCmd, $completeOutput, $completeReturn );
        unlink( $optionFile );

        if( $schemaReturn !== 0 || $dataReturn !== 0 || $completeReturn !== 0 ) {
            return array(
                'success' => false,
                'message' => 'Database dump failed: ' . implode("\n", array_merge($schemaOutput, $dataOutput, $completeOutput))
            );
        }
        
        // Create tarball (include licenses/ if present)
        $timestamp = basename($outputDir);
        $tarFile = $outputDir . '/sql_' . $timestamp . '.tar.gz';
        $tarPaths = 'sql/' . ( is_dir($outputDir . '/licenses') ? ' licenses/' : '' );
        $tarCmd = 'cd ' . escapeshellarg($outputDir) . ' && tar -czf ' . escapeshellarg(basename($tarFile)) . ' ' . $tarPaths . ' 2>&1';
        exec( $tarCmd, $tarOutput, $tarReturn );
        
        if( $tarReturn !== 0 ) {
            return array(
                'success' => false,
                'message' => 'Failed to create SQL tarball: ' . implode("\n", $tarOutput)
            );
        }
        
        // Remove uncompressed SQL files
        exec( 'rm -rf ' . escapeshellarg($sqlDir) );
        $this->writeDumpDescription( $outputDir, 'mysql', basename( $tarFile ), 'sql/complete.sql', $encrypt && !empty( $passphrase ) );

        // Create AGPL-compatible sanitized dump if requested
        if( $agplCompatible ) {
            // Re-extract complete.sql, sanitize it, repackage as agpl_sql_*.tar.gz
            $agplSqlDir = $outputDir . '/sql_agpl';
            $this->createDirectory( $agplSqlDir );
            
            // Extract original tar to get complete.sql
            exec( 'cd ' . escapeshellarg($outputDir) . ' && tar -xzf ' . escapeshellarg(basename($tarFile)) . ' sql/complete.sql 2>&1' );
            $rawComplete = $outputDir . '/sql/complete.sql';
            
            if( file_exists($rawComplete) ) {
                $sanitizer = new AGPLDumpSanitizer();
                $agplSqlFile = $agplSqlDir . '/complete_agpl_compatible.sql';
                $sanitizeResult = $sanitizer->sanitize( $rawComplete, $agplSqlFile );
                
                if( $sanitizeResult['success'] ) {
                    $agplTarFile = $outputDir . '/sql_agpl_' . $timestamp . '.tar.gz';
                    $agplTarPaths = 'sql_agpl/' . ( is_dir($outputDir . '/licenses') ? ' licenses/' : '' );
                    exec( 'cd ' . escapeshellarg($outputDir) . ' && tar -czf ' . escapeshellarg(basename($agplTarFile)) . ' ' . $agplTarPaths . ' 2>&1' );
                    
                    // Write AGPL marker and sanitization log
                    $captionDir = $outputDir;
                    $agplLog = implode("\n", $sanitizeResult['log']);
                    file_put_contents( $captionDir . '/agpl_compatible.txt', 
                        "AGPL Compatible Release\nSanitized: " . date('Y-m-d H:i:s') . "\n\nSanitization log:\n" . $agplLog
                    );
                }
                exec( 'rm -rf ' . escapeshellarg($outputDir . '/sql') );
            }
            exec( 'rm -rf ' . escapeshellarg($agplSqlDir) );
        }
        
        // Encrypt if requested
        if( $encrypt && !empty($passphrase) ) {
            $gpg = new GPGEncryption();
            $ini = eZINI::instance( 'git_manager.ini' );
            $deleteOriginal = $ini->variable( 'GitManagerSettings', 'DeleteUnencryptedAfterEncryption' ) === 'enabled';
            
            $encResult = $gpg->encryptFile( $tarFile, $passphrase, $deleteOriginal );
            if( !$encResult['success'] ) {
                return $encResult;
            }
            
            return array(
                'success' => true,
                'file' => basename($encResult['file']),
                'size' => $encResult['size'],
                'encrypted' => true
            );
        }
        
        return array(
            'success' => true,
            'file' => basename($tarFile),
            'size' => filesize($tarFile),
            'encrypted' => false
        );
    }
    
    /**
     * The database dump of an engine other than MySQL, packed like the MySQL one (sql_<caption>.tar.gz with sql/ and
     * licenses/) and described in dump.json:
     *
     *   sqlite      sql/database.sqlite  VACUUM INTO, a consistent copy while the site runs; the file copied as fallback
     *   postgresql  sql/complete.sql     pg_dump --clean --if-exists --no-owner (the password in the environment)
     *   mongodb     sql/mongodb/         mongodump (the address with its password in a file only the owner reads)
     *   oracle      none                 the export hint (databaseDumpHint()); the caption fails
     *
     * @return array success, message | file, size, encrypted
     */
    private function createEngineDump( $engine, $outputDir, $encrypt, $passphrase ) {
        if( !in_array( $engine, self::supportedEngines(), true ) ) {
            return array( 'success' => false, 'message' => self::databaseDumpHint( $engine ) );
        }
        $sqlDir = $outputDir . '/sql';
        if( !$this->createDirectory( $sqlDir ) ) {
            return array( 'success' => false, 'message' => 'Failed to create SQL directory' );
        }
        if( !is_dir( $outputDir . '/licenses' ) ) {
            $this->writeLicenseFiles( $outputDir );
        }
        $db = eZDB::instance();
        $errors = '';
        switch( $engine ) {
            case 'sqlite':
                $inner = 'sql/database.sqlite';
                $file = $outputDir . '/' . $inner;
                $ok = false;
                try {
                    $db->query( "VACUUM INTO '" . str_replace( "'", "''", $file ) . "'" );
                    $ok = is_file( $file ) && filesize( $file ) > 0;
                } catch( Exception $e ) {
                    $errors = $e->getMessage();
                }
                if( !$ok ) {
                    $source = class_exists( 'eZSQLite3DB' ) ? eZSQLite3DB::filePath( (string)$db->DB ) : (string)$db->DB;
                    if( $source !== '' && $source[0] !== '/' ) {
                        $source = $this->realInstallPath . '/' . $source;
                    }
                    $ok = is_file( $source ) && copy( $source, $file );
                }
                break;
            case 'postgresql':
                $inner = 'sql/complete.sql';
                $file = $outputDir . '/' . $inner;
                // a pg_dump of at least the server's major version (an older one refuses: "server version mismatch");
                // the kernel's choice (Exponential 6.0.15) when it has one, else the one on PATH
                $pgDump = class_exists( 'expUpgradeBackup' ) && method_exists( 'expUpgradeBackup', 'postgresqlTool' )
                    ? expUpgradeBackup::postgresqlTool( 'pg_dump', $db ) : 'pg_dump';
                $cmd = escapeshellarg( $pgDump ) . ' --no-owner --clean --if-exists -h ' . escapeshellarg( $db->Server ?: 'localhost' )
                    . ( $db->Port ? ' -p ' . (int)$db->Port : '' ) . ' -U ' . escapeshellarg( (string)$db->User )
                    . ' -f ' . escapeshellarg( $file ) . ' ' . escapeshellarg( (string)$db->DB );
                $ok = $this->runWithEnvironment( $cmd, array( 'PGPASSWORD' => (string)$db->Password ), $errors ) === 0 && is_file( $file );
                break;
            case 'mongodb':
                $inner = 'sql/mongodb';
                $file = $outputDir . '/' . $inner;
                $uri = 'mongodb://' . ( (string)$db->User !== '' ? rawurlencode( (string)$db->User ) . ':' . rawurlencode( (string)$db->Password ) . '@' : '' )
                    . ( $db->Server ?: 'localhost' ) . ( $db->Port ? ':' . (int)$db->Port : '' ) . '/' . rawurlencode( (string)$db->DB );
                $config = $outputDir . '/.mongodump.yaml';
                file_put_contents( $config, '' );
                chmod( $config, self::fileMode( 0600 ) );
                file_put_contents( $config, 'uri: "' . str_replace( '"', '\\"', $uri ) . "\"\n" );
                $ok = $this->runWithEnvironment( 'mongodump --config=' . escapeshellarg( $config ) . ' --out=' . escapeshellarg( $file ), array(), $errors ) === 0 && is_dir( $file );
                unlink( $config );
                break;
        }
        if( !$ok ) {
            return array( 'success' => false, 'message' => 'Database dump failed (' . $engine . '): ' . trim( $errors ) );
        }
        $timestamp = basename( $outputDir );
        $tarFile = $outputDir . '/sql_' . $timestamp . '.tar.gz';
        $tarPaths = 'sql/' . ( is_dir( $outputDir . '/licenses' ) ? ' licenses/' : '' );
        exec( 'cd ' . escapeshellarg( $outputDir ) . ' && tar -czf ' . escapeshellarg( basename( $tarFile ) ) . ' ' . $tarPaths . ' 2>&1', $tarOutput, $tarReturn );
        if( $tarReturn !== 0 ) {
            return array( 'success' => false, 'message' => 'Failed to create SQL tarball: ' . implode( "\n", $tarOutput ) );
        }
        exec( 'rm -rf ' . escapeshellarg( $sqlDir ) );
        $encrypted = false;
        if( $encrypt && !empty( $passphrase ) ) {
            $gpg = new GPGEncryption();
            $deleteOriginal = eZINI::instance( 'git_manager.ini' )->variable( 'GitManagerSettings', 'DeleteUnencryptedAfterEncryption' ) === 'enabled';
            $enc = $gpg->encryptFile( $tarFile, $passphrase, $deleteOriginal );
            if( !$enc['success'] ) {
                return $enc;
            }
            $this->writeDumpDescription( $outputDir, $engine, basename( $enc['file'] ), $inner, true );
            return array( 'success' => true, 'file' => basename( $enc['file'] ), 'size' => $enc['size'], 'encrypted' => true );
        }
        $this->writeDumpDescription( $outputDir, $engine, basename( $tarFile ), $inner, $encrypted );
        return array( 'success' => true, 'file' => basename( $tarFile ), 'size' => filesize( $tarFile ), 'encrypted' => false );
    }

    /**
     * dump.json in the caption: which engine, which archive, and the dump inside it, so a restore (exp:upgrade:rollback)
     * finds it without guessing.
     */
    private function writeDumpDescription( $outputDir, $engine, $archive, $inner, $encrypted ) {
        file_put_contents( $outputDir . '/dump.json', json_encode( array(
            'format' => 'git_manager-dump/1', 'engine' => $engine, 'archive' => $archive, 'file' => $inner,
            'encrypted' => (bool)$encrypted, 'created' => date( 'c' ),
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
    }

    /**
     * Runs a command with extra environment variables (a password), never on a command line other accounts can read.
     *
     * Both pipes are read together: mongodump writes a progress line per collection to its error output, and with
     * the error output read only after the standard output had ended, a database of some hundred collections
     * filled the pipe, mongodump waited for it to be read and the backup (and the migration run that asked for
     * it) never finished.
     *
     * @return int the exit code
     */
    private function runWithEnvironment( $cmd, array $env, &$errors ) {
        $process = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, $env + getenv() );
        if( !is_resource( $process ) ) {
            $errors = 'cannot start ' . strtok( $cmd, ' ' );
            return 127;
        }
        $errors = '';
        $open = array( 1 => $pipes[1], 2 => $pipes[2] );
        foreach( $open as $pipe ) {
            stream_set_blocking( $pipe, false );
        }
        while( $open ) {
            $read = array_values( $open );
            $write = $except = null;
            if( @stream_select( $read, $write, $except, 5 ) === false ) {
                break;
            }
            foreach( $open as $n => $pipe ) {
                $chunk = fread( $pipe, 65536 );
                // the end of the error output is what names a failure; a megabyte of it is plenty
                if( $n === 2 && $chunk !== false && $chunk !== '' ) {
                    $errors = substr( $errors . $chunk, -1048576 );
                }
                if( feof( $pipe ) ) {
                    fclose( $pipe );
                    unset( $open[$n] );
                }
            }
        }
        foreach( $open as $pipe ) {
            fclose( $pipe );
        }
        return proc_close( $process );
    }

    /**
     * Create var directory backup (excluding cache, log, backups)
     * 
     * @param string $outputDir Directory to store backup file
     * @param bool $encrypt Whether to encrypt the backup file
     * @param string $passphrase Passphrase for encryption
     * @return array Result with success status and file path
     */
    /** createVarBackup, with every file it writes readable by its owner only. */
    public function createVarBackup( $outputDir, $encrypt = false, $passphrase = '' ) {
        return $this->withPrivateFiles( function () use ( $outputDir, $encrypt, $passphrase ) {
            return $this->createVarBackupUnguarded( $outputDir, $encrypt, $passphrase );
        } );
    }

    private function createVarBackupUnguarded( $outputDir, $encrypt = false, $passphrase = '' ) {
        // Ensure output directory exists
        if( !$this->createDirectory( $outputDir ) ) {
            return array(
                'success' => false,
                'message' => 'Failed to create output directory: ' . $outputDir
            );
        }
        
        $varDir = $this->realInstallPath . '/var';
        $timestamp = basename($outputDir);
        $tarFile = $outputDir . '/var_' . $timestamp . '.tar.gz';
        
        // Build exclude options
        $excludes = '';
        foreach( self::varExcludePatterns( (array)$this->varExcludeDirs, (array)$this->varExcludeNames ) as $pattern ) {
            $excludes .= ' --exclude=' . escapeshellarg($pattern);
        }
        
        // Create tarball from real installation path, include licenses/ from caption dir if present. A file the site
        // user cannot read (one root left in var/) or one that changed while it was read is no reason to stop the
        // safety copy: --ignore-failed-read goes on past it, and the files are listed as warnings of the caption.
        // A real failure (a full disk, a folder that cannot be written) still fails it.
        $tarCmd = 'cd ' . escapeshellarg($this->realInstallPath) . ' && tar --ignore-failed-read -czf ' . escapeshellarg($tarFile) . $excludes . ' var/';
        if( is_dir($outputDir . '/licenses') ) {
            $tarCmd .= ' -C ' . escapeshellarg($outputDir) . ' licenses/';
        }
        $tarCmd .= ' 2>&1';
        exec( $tarCmd, $tarOutput, $tarReturn );

        $tarVerdict = self::tarVerdict( $tarReturn, $tarOutput );
        if( !$tarVerdict['ok'] ) {
            return array(
                'success' => false,
                'message' => 'Failed to create var backup: ' . implode("\n", $tarOutput)
            );
        }
        $warnings = $tarVerdict['warnings'];
        if( $warnings ) {
            file_put_contents( $outputDir . '/var-warnings.txt', "Files of var/ left out of this caption (not readable, or changed while read):\n" . implode( "\n", $warnings ) . "\n" );
        }
        
        if( !file_exists($tarFile) ) {
            return array(
                'success' => false,
                'message' => 'Tar file was not created: ' . $tarFile
            );
        }
        
        // Encrypt if requested
        if( $encrypt && !empty($passphrase) ) {
            $gpg = new GPGEncryption();
            $ini = eZINI::instance( 'git_manager.ini' );
            $deleteOriginal = $ini->variable( 'GitManagerSettings', 'DeleteUnencryptedAfterEncryption' ) === 'enabled';
            
            $encResult = $gpg->encryptFile( $tarFile, $passphrase, $deleteOriginal );
            if( !$encResult['success'] ) {
                return $encResult;
            }
            
            return array(
                'success' => true,
                'file' => basename($encResult['file']),
                'size' => $encResult['size'],
                'encrypted' => true,
                'warnings' => $warnings
            );
        }

        return array(
            'success' => true,
            'file' => basename($tarFile),
            'size' => filesize($tarFile),
            'encrypted' => false,
            'warnings' => $warnings
        );
    }

    /**
     * The tar exclude patterns of the var/ archive: each folder of VarExcludeDirs below var/, and each folder name of
     * VarExcludeNames directly below var/ and at any depth below it (a cache, log or tmp folder wherever it is).
     *
     * @param string[] $dirs folders relative to var/
     * @param string[] $names folder names
     * @return string[]
     */
    public static function varExcludePatterns( array $dirs, array $names )
    {
        $patterns = array();
        foreach ( $dirs as $dir ) {
            $dir = trim( (string)$dir, '/' );
            if ( $dir !== '' )
                $patterns[] = 'var/' . $dir;
        }
        foreach ( $names as $name ) {
            $name = trim( (string)$name, '/' );
            if ( $name === '' || strpos( $name, '/' ) !== false )
                continue;
            $patterns[] = 'var/' . $name;
            $patterns[] = 'var/*/' . $name;
        }
        return array_values( array_unique( $patterns ) );
    }

    /**
     * Whether a "tar --ignore-failed-read" of var/ made a usable archive, and the files it left out. GNU tar answers 0
     * (done), 1 (some file changed while it was read) or 2 (fatal; with --ignore-failed-read an unreadable file no
     * longer is). Lines about a file that could not be opened, read or stat'ed, or that changed, are warnings; with 2,
     * or any other line, the archive failed (a full disk: "Cannot write: No space left on device").
     *
     * @param int $code tar's exit code
     * @param string[] $output tar's output lines
     * @return array( 'ok' => bool, 'warnings' => string[] )
     */
    public static function tarVerdict( $code, array $output ) {
        $warnings = array();
        $other = array();
        foreach( $output as $line ) {
            $line = trim( (string)$line );
            if( $line === '' ) {
                continue;
            }
            if( preg_match( '/: (Cannot open|Cannot stat|Cannot read|Cannot readlink|Cannot savedir): (Permission denied|Operation not permitted)/', $line )
                || preg_match( '/: file changed as we read it$/', $line )
                || preg_match( '/: File removed before we read it$/', $line ) ) {
                $warnings[] = preg_replace( '/^tar: /', '', $line );
                continue;
            }
            if( preg_match( '/^tar: Exiting with failure status due to previous errors$/', $line )
                || preg_match( '/^tar: Removing leading/', $line ) ) {
                continue;
            }
            $other[] = $line;
        }
        $ok = ( (int)$code === 0 || (int)$code === 1 ) && !$other;
        return array( 'ok' => $ok, 'warnings' => $warnings );
    }

    /**
     * The archive of the site's own files (extension/, settings/, config.php)
     * in the caption $name, encrypted when asked. Part of a full site backup.
     *
     * @return array( 'success' => bool, 'message' => string, 'file' => string )
     */
    public function createSiteArchive( $name, $encrypt = false, $passphrase = '' ) {
        return $this->withPrivateFiles( function () use ( $name, $encrypt, $passphrase ) {
            $captionDir = $this->catalogue()->captionPath( $name );
            if( $captionDir === null || !is_dir( $captionDir ) ) {
                return array( 'success' => false, 'message' => 'Caption not found: ' . $name );
            }
            $siteFile = $captionDir . '/site_' . $name . '.tar.gz';
            $excludes = '--exclude=\'./var/*\' --exclude=\'./.git\' --exclude=\'./vendor/composer\' --exclude=\'./autoload/*\'';
            $paths = array();
            foreach( array( './extension', './settings', './config.php', './config.php-RECOMMENDED' ) as $path ) {
                if( file_exists( $this->realInstallPath . '/' . $path ) ) {
                    $paths[] = $path;
                }
            }
            $cmd = 'cd ' . escapeshellarg( $this->realInstallPath ) . ' && tar -czf ' . escapeshellarg( $siteFile ) . ' ' . $excludes . ' ' . implode( ' ', $paths ) . ' 2>&1';
            exec( $cmd, $output, $return );
            if( $return !== 0 || !file_exists( $siteFile ) ) {
                return array( 'success' => false, 'message' => 'Failed to create site archive: ' . implode( "\n", $output ) );
            }
            if( $encrypt && $passphrase !== '' ) {
                $gpg = new GPGEncryption();
                $deleteOriginal = eZINI::instance( 'git_manager.ini' )->variable( 'GitManagerSettings', 'DeleteUnencryptedAfterEncryption' ) === 'enabled';
                $enc = $gpg->encryptFile( $siteFile, $passphrase, $deleteOriginal );
                if( !$enc['success'] ) {
                    return array( 'success' => false, 'message' => 'Site backup created but encryption failed: ' . $enc['message'] );
                }
                return array( 'success' => true, 'message' => '', 'file' => basename( $enc['file'] ) );
            }
            return array( 'success' => true, 'message' => '', 'file' => basename( $siteFile ) );
        } );
    }

    /**
     * Whether this request is served by a persistent PHP server (Exponential
     * Velocity), which keeps a response in memory until the script ends.
     */
    public static function isPersistentServer() {
        return defined( 'QBIX_WEBSERVER' ) || isset( $_SERVER['QBIX_WORKER'] ) || isset( $_SERVER['VELOCITY'] )
            || class_exists( 'Q_WebServer', false );
    }

    /** PersistentServerDownloadLimitMB of git_manager.ini in bytes; 0 = no limit. */
    public static function downloadLimitBytes() {
        $ini = eZINI::instance( 'git_manager.ini' );
        if( !$ini->hasVariable( 'GitManagerSettings', 'PersistentServerDownloadLimitMB' ) ) {
            return 128 * 1048576;
        }
        $mb = trim( (string)$ini->variable( 'GitManagerSettings', 'PersistentServerDownloadLimitMB' ) );
        return is_numeric( $mb ) && (float)$mb > 0 ? (int)round( (float)$mb * 1048576 ) : 0;
    }

    /** The backup folder, absolute. */
    public function backupPath() {
        return $this->backupPath;
    }

    /** The backups on disk (GitManagerBackupCatalogue), in the installation's time zone. */
    public function catalogue() {
        return new GitManagerBackupCatalogue( $this->backupPath );
    }

    /** How fresh the backups must be, from [BackupFreshnessSettings] of git_manager.ini. */
    public function freshness() {
        return GitManagerBackupFreshness::fromIni( eZINI::instance( 'git_manager.ini' ) );
    }

    /**
     * The folder of a new caption made now, created (owner only). Returns
     * array( name, path ) or false when it could not be created.
     */
    public function newCaptionDir() {
        $name = $this->catalogue()->nameFor( time() );
        $path = $this->backupPath . '/' . $name;
        if( !$this->withPrivateFiles( function () use ( $path ) { return $this->createDirectory( $path ); } ) ) {
            return false;
        }
        return array( $name, $path );
    }

    /**
     * Every caption, newest first, with the keys the page and the scripts
     * have used since 1.0: timestamp, date, description, files (name, size,
     * size_formatted, type, encrypted), total_size, total_size_formatted,
     * time_ago (value, unit, display, color) and agpl_compatible. Since 2.0.15
     * also created, created_source, readable, valid_name and per file archive
     * (whether it can be downloaded). See GitManagerBackupCatalogue::captions().
     *
     * @param int|null $now the moment the ages are taken at; default now
     * @return array
     */
    public function listCaptions( $now = null ) {
        $now = $now === null ? time() : (int)$now;
        $catalogue = $this->catalogue();
        $freshness = $this->freshness();
        $captions = $catalogue->captions();
        foreach( $captions as &$caption ) {
            $caption['date'] = self::formatCreated( $caption['created'], $catalogue->timeZone(), $caption['timestamp'] );
            $caption['time_ago'] = $freshness->timeAgo( $caption['created'], $now );
            foreach( $caption['files'] as &$file ) {
                $file['size_formatted'] = $file['size'] === null ? '?' : self::formatBytes( $file['size'] );
            }
            unset( $file );
            $caption['total_size_formatted'] = self::formatBytes( $caption['total_size'] );
        }
        unset( $caption );
        return $captions;
    }

    /** A moment as the list shows it, in the installation's time zone. */
    public static function formatCreated( $created, DateTimeZone $timeZone, $fallback = '' ) {
        if( $created === null ) {
            return (string)$fallback;
        }
        $dt = new DateTime( '@' . (int)$created );
        $dt->setTimezone( $timeZone );
        return $dt->format( 'F j, Y g:i:s A T' );
    }

    /** A size in bytes as text: 1.5 KB, 7.32 GB. */
    public static function formatBytes( $bytes ) {
        $units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
        $bytes = max( (float)$bytes, 0 );
        $pow = (int)floor( ( $bytes ? log( $bytes ) : 0 ) / log( 1024 ) );
        $pow = min( $pow, count( $units ) - 1 );
        $bytes /= pow( 1024, $pow );
        return round( $bytes, 2 ) . ' ' . $units[$pow];
    }

    /**
     * Delete a caption and all its files
     * 
     * @param string $timestamp Caption timestamp to delete
     * @return array Result with success status and message
     */
    public function deleteCaption( $timestamp ) {
        // Validate timestamp format to prevent directory traversal
        if( !GitManagerBackupCatalogue::isValidName( $timestamp ) ) {
            return array(
                'success' => false,
                'message' => 'Invalid timestamp format'
            );
        }
        
        $captionPath = $this->backupPath . '/' . $timestamp;
        
        if( !is_dir($captionPath) || is_link($captionPath) ) {
            return array(
                'success' => false,
                'message' => 'Caption not found: ' . $timestamp
            );
        }
        
        // Remove directory recursively
        $cmd = 'rm -rf ' . escapeshellarg($captionPath) . ' 2>&1';
        exec( $cmd, $output, $return );
        
        if( $return !== 0 ) {
            return array(
                'success' => false,
                'message' => 'Failed to delete caption: ' . implode("\n", $output)
            );
        }
        
        return array(
            'success' => true,
            'message' => 'Caption deleted successfully: ' . $timestamp
        );
    }
    
    /**
     * Write GPL v2 and AGPL v3 license files into a licenses/ subdirectory of the caption dir.
     * These are bundled for legal distribution compliance when sharing backup archives.
     *
     * @param string $captionDir Absolute path to the caption directory
     * @return bool Success
     */
    private function writeLicenseFiles( $captionDir ) {
        $licenseDir = $captionDir . '/licenses';
        if( !$this->createDirectory( $licenseDir ) ) {
            return false;
        }

        $docPath = dirname( dirname( __FILE__ ) ) . '/doc';

        // Copy all four pre-built license files (plain text + Markdown)
        foreach( array( 'LICENSE-GPL-2.0.txt', 'LICENSE-GPL-2.0.md', 'LICENSE-AGPL-3.0.txt', 'LICENSE-AGPL-3.0.md' ) as $file ) {
            $src = $docPath . '/' . $file;
            if( file_exists( $src ) ) {
                copy( $src, $licenseDir . '/' . $file );
            }
        }

        // Write a human-readable README explaining the inclusions
        file_put_contents( $licenseDir . '/README.txt',
            "License Files – Why Are These Here?\n" .
            "====================================\n\n" .
            "This backup caption was created by the eZ Publish git_manager extension.\n\n" .
            "LICENSE-GPL-2.0.txt / LICENSE-GPL-2.0.md\n" .
            "  GNU General Public License, Version 2 (June 1991)\n" .
            "  Governs eZ Publish CMS source code and this extension.\n" .
            "  https://www.gnu.org/licenses/old-licenses/gpl-2.0.txt\n\n" .
            "LICENSE-AGPL-3.0.txt / LICENSE-AGPL-3.0.md\n" .
            "  GNU Affero General Public License, Version 3 (November 2007)\n" .
            "  Any sql_agpl_*.tar.gz file in this caption is a sanitized dump\n" .
            "  intended for public sharing. Recipients may use it under AGPL v3.\n" .
            "  https://www.gnu.org/licenses/agpl-3.0.txt\n\n" .
            "Both licenses are included verbatim as required by their terms.\n"
        );

        return true;
    }

    /**
     * Cleanup old backups based on MaxBackups setting
     */
    private function cleanupOldBackups() {
        if( $this->maxBackups <= 0 ) {
            return; // Unlimited backups
        }
        
        $captions = $this->listCaptions();
        $count = count($captions);
        
        if( $count > $this->maxBackups ) {
            // Delete oldest captions
            $toDelete = array_slice($captions, $this->maxBackups);
            foreach( $toDelete as $caption ) {
                $this->deleteCaption($caption['timestamp']);
            }
        }
    }
    
    /**
     * Create directory recursively
     * 
     * @param string $dir Directory path
     * @return bool Success status
     */
    private function createDirectory( $dir ) {
        if( is_dir($dir) ) {
            return true;
        }
        
        return mkdir($dir, self::dirMode( 0700 ), true);
    }

    /**
     * Runs $work with umask 077, so every file and directory it and the
     * commands it starts create (dumps, archives, encrypted copies) is its
     * owner's only. Backups hold the database and the settings with their
     * passwords; world-readable, any account on a shared server could read
     * them. The umask is put back afterwards: several servers (PHP-FPM,
     * Velocity) share this installation's cache and run as different users.
     */
    private function withPrivateFiles( $work ) {
        $old = umask( self::creationUmask( 0077 ) );
        try {
            $this->protectBackupRoot();
            return $work();
        } finally {
            umask( $old );
        }
    }

    /**
     * The backup folder refuses web requests itself (Apache .htaccess), in
     * case the web server's rules ever let a request through to var/.
     */
    public function protectBackupRoot() {
        if( !is_dir( $this->backupPath ) && !mkdir( $this->backupPath, self::dirMode( 0700 ), true ) ) {
            return false;
        }
        $htaccess = $this->backupPath . '/.htaccess';
        if( !is_file( $htaccess ) ) {
            file_put_contents( $htaccess, "# git_manager backups: never served.\nRequire all denied\n" );
        }
        if( !is_file( $this->backupPath . '/index.html' ) ) {
            file_put_contents( $this->backupPath . '/index.html', '' );
        }
        return true;
    }

    /**
     * The client settings for mysqldump in an option file only its owner can
     * read, so the password is never on a command line (where every account
     * on the server can see it in the process list). Returns the file path;
     * the caller removes it.
     */
    private function mysqlOptionFile( array $db ) {
        $file = tempnam( sys_get_temp_dir(), 'gm-my-' );
        if( $file === false ) {
            return false;
        }
        chmod( $file, self::fileMode( 0600 ) );
        $quote = function ( $value ) {
            return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), (string)$value ) . '"';
        };
        $lines = array( '[client]' );
        foreach( array( 'host', 'port', 'user', 'password' ) as $key ) {
            if( isset( $db[ $key ] ) && (string)$db[ $key ] !== '' ) {
                $lines[] = $key . '=' . $quote( $db[ $key ] );
            }
        }
        file_put_contents( $file, implode( "\n", $lines ) . "\n" );
        return $file;
    }

    /**
     * The MySQLDumpCommand of git_manager.ini as a shell command: the option
     * file first (mysqldump reads it only as its first argument), the
     * connection placeholders dropped (the option file has them), the database
     * and output file quoted.
     */
    private function mysqldumpCommand( $template, $optionFile, array $db, $outputFile ) {
        $template = preg_replace( '/\s*(--host=\{host\}|--port=\{port\}|--user=\{user\}|--password=\{password\}|-p\{password\}|-h\s*\{host\}|-P\s*\{port\}|-u\s*\{user\})/', '', $template );
        $parts = preg_split( '/\s+/', trim( $template ), 2 );
        $command = $parts[0] . ' --defaults-extra-file=' . escapeshellarg( $optionFile ) . ( isset( $parts[1] ) ? ' ' . $parts[1] : '' );
        return str_replace( array( '{database}', '{output_file}' ),
                            array( escapeshellarg( (string)$db['database'] ), escapeshellarg( $outputFile ) ), $command );
    }

    /**
     * The mode $mode within the limit EZP_FILE_MODE_MAX of the kernel (eZFile::fileMode()); on a kernel without
     * that helper $mode as it is.
     */
    private static function fileMode( $mode ) {
        return method_exists( 'eZFile', 'fileMode' ) ? eZFile::fileMode( $mode ) : (int)$mode;
    }

    /**
     * The mode $mode within the limit EZP_DIR_MODE_MAX of the kernel (eZDir::dirMode()); on a kernel without that
     * helper $mode as it is.
     */
    private static function dirMode( $mode ) {
        return method_exists( 'eZDir', 'dirMode' ) ? eZDir::dirMode( $mode ) : (int)$mode;
    }

    /**
     * The umask $umask, narrowed further by the limits EZP_FILE_MODE_MAX / EZP_DIR_MODE_MAX of the kernel
     * (eZFile::creationUmask()); on a kernel without that helper $umask as it is.
     */
    private static function creationUmask( $umask ) {
        return method_exists( 'eZFile', 'creationUmask' ) ? eZFile::creationUmask( $umask ) : (int)$umask & 0777;
    }
}

?>