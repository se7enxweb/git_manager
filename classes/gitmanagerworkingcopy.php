<?php
/**
 * @package GitManager
 * @class   GitManagerWorkingCopy
 *
 * One git working copy of a package or an extension (extension/<name>, a source install under vendor/), for the
 * tools that install and update code from git: the App Store (extension/exp_app_store), the command line
 * (bin/php/workingcopy.php).
 *
 * - clone a repository at a tag (or branch, or commit);
 * - status: branch, commit, the tag of the commit, local changes;
 * - update to another tag with a record of what was there before, so the update can be rolled back; local changes
 *   are refused, or stashed (git stash, kept in the repository) when the caller asks for it;
 * - rollback of an update or a clone from its record;
 * - private repositories: the SSH key or the HTTPS token comes from the kernel's secret store (expSecrets) by
 *   name, is written to a 0600 file for the one git call that needs it and removed right after; it is never put
 *   on a command line, in a record or in the output.
 *
 * Every git call runs without a shell (GitManager::gitAt()), never waits for a password (GIT_TERMINAL_PROMPT=0,
 * ssh BatchMode) and has a time limit.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

class GitManagerWorkingCopy
{
	/** What to do with local changes before an update: stop, or stash them. */
	const LOCAL_CHANGES = array( 'refuse', 'stash' );

	/** @var string the working copy's directory, absolute */
	public $path;

	/** @var string what went wrong in the last call that failed */
	public $error = '';

	/** @var callable|null gets every line worth showing: the git commands run and what they printed */
	public $logger = null;

	/** @var string|null the directory of the update records (null: <var>/git_manager/workingcopies) */
	public static $recordDir = null;

	/** @var bool the tests clone from a local directory; never set in a site */
	public static $allowLocalPaths = false;

	/** @var array name => value of secrets to keep out of the output (set while credentials are in use) */
	private $hide = array();

	public function __construct( $path, $logger = null ) {
		$this->path = rtrim( (string)$path, '/' );
		$this->logger = $logger;
	}

	/**
	 * A tag, branch or commit as a ref git takes: letters, digits and . _ / + -, not starting with - or ., no "..".
	 */
	public static function isRef( $ref ) {
		return is_string( $ref ) && strlen( $ref ) <= 128 && preg_match( '#^[A-Za-z0-9_][A-Za-z0-9._/+-]*$#', $ref ) === 1
			&& strpos( $ref, '..' ) === false && substr( $ref, -1 ) !== '/' && substr( $ref, -5 ) !== '.lock';
	}

	/**
	 * A repository address: https://host/path, ssh://[user@]host[:port]/path or user@host:path. No local paths, no
	 * other transports (ext::, file://), no option-like start.
	 */
	public static function isRepositoryUrl( $url ) {
		if( !is_string( $url ) || strlen( $url ) > 512 || $url === '' || $url[0] === '-' || preg_match( '/\s/', $url ) ) {
			return false;
		}
		if( self::$allowLocalPaths && $url[0] === '/' && is_dir( $url ) ) {
			return true;
		}
		return preg_match( '#^https://[A-Za-z0-9.-]+(:\d+)?/[A-Za-z0-9._~/%+-]+$#', $url ) === 1
			|| preg_match( '#^ssh://([A-Za-z0-9._-]+@)?[A-Za-z0-9.-]+(:\d+)?/[A-Za-z0-9._~/+-]+$#', $url ) === 1
			|| preg_match( '#^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:[A-Za-z0-9._~/+-]+$#', $url ) === 1;
	}

	/** An operation id: what the caller names one update by (8 to 64 letters, digits, - and _). */
	public static function isOperationId( $id ) {
		return is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $id ) === 1;
	}

	public function isWorkingCopy() {
		return is_dir( $this->path . '/.git' ) || is_file( $this->path . '/.git' );
	}

	/**
	 * Runs git in the working copy (or $cwd), logging the command; $env adds variables (credentials, config).
	 *
	 * @return array exit, ok, output, errors
	 */
	public function git( array $arguments, $seconds = 120, array $env = array(), $cwd = null ) {
		$this->log( '$ git ' . implode( ' ', array_map( array( __CLASS__, 'shown' ), $arguments ) ) );
		// the working copy may belong to another user than the one running this (root, the site user)
		$env += array(
			'GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes -o ConnectTimeout=20',
			'GIT_CONFIG_COUNT' => '1',
			'GIT_CONFIG_KEY_0' => 'safe.directory',
			'GIT_CONFIG_VALUE_0' => '*',
		);
		$result = GitManager::gitAt( $cwd !== null ? $cwd : $this->path, $arguments, $seconds, 0, $env );
		$text = trim( $this->hidden( $result['output'] . ( $result['errors'] !== '' ? "\n" . $result['errors'] : '' ) ) );
		if( $text !== '' ) {
			$this->log( $text );
		}
		if( !$result['ok'] ) {
			$this->error = $text !== '' ? $text : 'git ' . $arguments[0] . ' failed (exit ' . $result['exit'] . ')';
		}
		$result['output'] = $this->hidden( $result['output'] );
		$result['errors'] = $this->hidden( $result['errors'] );
		return $result;
	}

	/**
	 * Branch, commit, the tag on the commit ('' when none), the origin address (without credentials) and whether
	 * there are local changes.
	 *
	 * @return array|false
	 */
	public function head() {
		if( !$this->isWorkingCopy() ) {
			$this->error = $this->path . ' is not a git working copy';
			return false;
		}
		$commit = $this->git( array( 'rev-parse', 'HEAD' ), 30 );
		if( !$commit['ok'] ) {
			return false;
		}
		$branch = $this->git( array( 'symbolic-ref', '--quiet', '--short', 'HEAD' ), 30 );
		$tag = $this->git( array( 'describe', '--tags', '--exact-match', 'HEAD' ), 30 );
		$remote = $this->git( array( 'config', '--get', 'remote.origin.url' ), 30 );
		return array(
			'commit' => trim( $commit['output'] ),
			'branch' => $branch['ok'] ? trim( $branch['output'] ) : '',
			'tag'    => $tag['ok'] ? trim( $tag['output'] ) : '',
			'remote' => $remote['ok'] ? preg_replace( '#(https?://)[^/@\s]+@#', '$1', trim( $remote['output'] ) ) : '',
		);
	}

	/**
	 * The local changes: one "XY path" line each (git status --porcelain), untracked files included.
	 *
	 * @return array|false
	 */
	public function localChanges() {
		$status = $this->git( array( 'status', '--porcelain', '--untracked-files=normal' ), 60 );
		if( !$status['ok'] ) {
			return false;
		}
		return array_values( array_filter( explode( "\n", rtrim( $status['output'] ) ), 'strlen' ) );
	}

	/**
	 * branch, commit, tag, remote and the local changes.
	 */
	public function status() {
		$head = $this->head();
		if( $head === false ) {
			return false;
		}
		$changes = $this->localChanges();
		$head['changes'] = $changes === false ? array() : $changes;
		return $head;
	}

	/**
	 * Stashes the local changes (untracked files too). Returns the stash's commit, '' when there was nothing.
	 *
	 * @return string|false
	 */
	public function stash( $message ) {
		$changes = $this->localChanges();
		if( $changes === false ) {
			return false;
		}
		if( !$changes ) {
			return '';
		}
		$env = array( 'GIT_AUTHOR_NAME' => 'git_manager', 'GIT_AUTHOR_EMAIL' => 'git_manager@localhost',
		              'GIT_COMMITTER_NAME' => 'git_manager', 'GIT_COMMITTER_EMAIL' => 'git_manager@localhost' );
		$result = $this->git( array( 'stash', 'push', '--include-untracked', '-m', (string)$message ), 120, $env );
		if( !$result['ok'] ) {
			return false;
		}
		$ref = $this->git( array( 'rev-parse', 'stash@{0}' ), 30 );
		return $ref['ok'] ? trim( $ref['output'] ) : '';
	}

	/**
	 * Clones $url into this working copy's directory at $ref (a tag or branch; '' for the default branch). The
	 * directory must not exist yet. With $operation, a record is written so that rollback() removes the clone again
	 * (by moving it aside, never deleting).
	 */
	public function cloneAt( $url, $ref = '', $keySecret = '', $operation = '' ) {
		$this->error = '';
		if( !self::isRepositoryUrl( $url ) ) {
			$this->error = 'Not a repository address: ' . $url;
			return false;
		}
		if( $ref !== '' && !self::isRef( $ref ) ) {
			$this->error = 'Not a tag or branch name: ' . $ref;
			return false;
		}
		if( file_exists( $this->path ) ) {
			$this->error = $this->path . ' exists already';
			return false;
		}
		$parent = dirname( $this->path );
		if( !is_dir( $parent ) && !@mkdir( $parent, 0775, true ) ) {
			$this->error = 'Cannot create ' . $parent;
			return false;
		}
		$arguments = array( 'clone', '--quiet' );
		if( $ref !== '' && !GitManager::isCommitHash( $ref ) ) {
			$arguments[] = '--branch';
			$arguments[] = $ref;
		}
		$arguments[] = '--';
		$arguments[] = $url;
		$arguments[] = $this->path;
		$ok = $this->withCredentials( $keySecret, function ( array $env ) use ( $arguments, $parent ) {
			return $this->git( $arguments, 600, $env, $parent )['ok'];
		} );
		if( !$ok ) {
			return false;
		}
		if( $ref !== '' && GitManager::isCommitHash( $ref ) && !$this->git( array( 'checkout', '--quiet', $ref ), 120 )['ok'] ) {
			return false;
		}
		$this->packTags();
		$head = $this->head();
		if( $operation !== '' ) {
			$this->writeRecord( $operation, array( 'kind' => 'clone', 'path' => $this->path, 'url' => self::withoutCredentials( $url ),
			                                       'before' => null, 'after' => $head, 'stash' => '' ) );
		}
		return $head;
	}

	/**
	 * Fetches the remote's tags and branches.
	 */
	public function fetch( $keySecret = '' ) {
		return $this->withCredentials( $keySecret, function ( array $env ) {
			return $this->git( array( 'fetch', '--quiet', '--tags', '--force', '--prune', 'origin' ), 600, $env )['ok'];
		} ) && $this->packTags();
	}

	/**
	 * The tags of the working copy, newest version first.
	 */
	public function tags() {
		$result = $this->git( array( 'tag', '--list', '--sort=-version:refname' ), 30 );
		return $result['ok'] ? array_values( array_filter( explode( "\n", trim( $result['output'] ) ), 'strlen' ) ) : array();
	}

	/**
	 * Updates the working copy to $ref (a tag, branch or commit): local changes are refused, or stashed with
	 * $localChanges = 'stash'; the remote is fetched first ($fetch); what was checked out before is recorded under
	 * $operation, so rollback( $operation ) goes back to it. When the checkout fails, the working copy is put back
	 * at once.
	 *
	 * @return array|false the new head, with previous and stash
	 */
	public function update( $ref, $operation = '', $localChanges = 'refuse', $keySecret = '', $fetch = true ) {
		$this->error = '';
		if( !self::isRef( $ref ) ) {
			$this->error = 'Not a tag, branch or commit: ' . $ref;
			return false;
		}
		if( !in_array( $localChanges, self::LOCAL_CHANGES, true ) ) {
			$this->error = 'Local changes: refuse or stash, not ' . $localChanges;
			return false;
		}
		$before = $this->head();
		if( $before === false ) {
			return false;
		}
		$changes = $this->localChanges();
		if( $changes === false ) {
			return false;
		}
		$stash = '';
		if( $changes ) {
			if( $localChanges === 'refuse' ) {
				$this->error = $this->path . ' has ' . count( $changes ) . " local change(s); commit them, stash them, or run the update with local changes stashed:\n" . implode( "\n", array_slice( $changes, 0, 20 ) );
				return false;
			}
			$stash = $this->stash( 'git_manager: before the update to ' . $ref . ( $operation !== '' ? ' (' . $operation . ')' : '' ) );
			if( $stash === false ) {
				return false;
			}
			$this->log( 'Local changes stashed as ' . $stash . ' (git stash list shows them; git stash pop brings them back).' );
		}
		if( $fetch && !$this->fetch( $keySecret ) ) {
			return false;
		}
		$verify = $this->git( array( 'rev-parse', '--verify', '--quiet', $ref . '^{commit}' ), 30 );
		if( !$verify['ok'] ) {
			$this->error = 'The repository has no tag, branch or commit ' . $ref;
			return false;
		}
		$checkout = $this->git( array( 'checkout', '--quiet', $ref ), 300 );
		if( !$checkout['ok'] ) {
			$failed = $this->error;
			$this->restore( $before );
			$this->error = $failed;
			return false;
		}
		$after = $this->head();
		if( $operation !== '' ) {
			$this->writeRecord( $operation, array( 'kind' => 'update', 'path' => $this->path, 'url' => $before['remote'],
			                                       'before' => $before, 'after' => $after, 'stash' => $stash ) );
		}
		$after['previous'] = $before;
		$after['stash'] = $stash;
		return $after;
	}

	/**
	 * Checks out what a head() returned: its branch when it was on one (and that branch still points where it
	 * did), else its commit.
	 */
	public function restore( array $head ) {
		if( $head['branch'] !== '' && self::isRef( $head['branch'] ) ) {
			$result = $this->git( array( 'checkout', '--quiet', $head['branch'] ), 300 );
			if( $result['ok'] ) {
				$now = $this->head();
				if( $now && $now['commit'] !== $head['commit'] ) {
					$this->git( array( 'reset', '--quiet', '--keep', $head['commit'] ), 120 );
				}
				return true;
			}
		}
		return GitManager::isCommitHash( $head['commit'] ) && $this->git( array( 'checkout', '--quiet', $head['commit'] ), 300 )['ok'];
	}

	/**
	 * Undoes the update or clone recorded under $operation: an update goes back to what was checked out before (a
	 * stash made for it stays in the stash list), a clone is moved aside to <path>.rolled-back-<operation>. The
	 * record is kept, marked rolled back.
	 *
	 * @return array|false the record
	 */
	public static function rollback( $operation, $logger = null ) {
		$record = self::readRecord( $operation );
		if( $record === null ) {
			$copy = new self( '', $logger );
			$copy->error = 'No record of the operation ' . $operation;
			return array( 'ok' => false, 'error' => $copy->error );
		}
		if( !empty( $record['rolled_back'] ) ) {
			return array( 'ok' => true, 'error' => '', 'record' => $record, 'already' => true );
		}
		$copy = new self( $record['path'], $logger );
		if( $record['kind'] === 'clone' ) {
			$aside = $record['path'] . '.rolled-back-' . $operation;
			$copy->log( 'Moving the clone aside: ' . $record['path'] . ' -> ' . $aside );
			$ok = is_dir( $record['path'] ) && @rename( $record['path'], $aside );
			if( !$ok ) {
				return array( 'ok' => false, 'error' => 'Could not move ' . $record['path'] . ' aside' );
			}
			$record['moved_to'] = $aside;
		} else {
			if( !$copy->restore( $record['before'] ) ) {
				return array( 'ok' => false, 'error' => $copy->error );
			}
		}
		$record['rolled_back'] = time();
		self::storeRecord( $operation, $record );
		return array( 'ok' => true, 'error' => '', 'record' => $record );
	}

	/** The directory of the records */
	public static function recordDirectory() {
		if( self::$recordDir !== null ) {
			return self::$recordDir;
		}
		$var = class_exists( 'eZSys' ) ? eZSys::varDirectory() : 'var';
		$dir = $var[0] === '/' ? $var : ( class_exists( 'eZSys' ) ? eZSys::rootDir() : getcwd() ) . '/' . $var;
		return rtrim( $dir, '/' ) . '/git_manager/workingcopies';
	}

	public static function readRecord( $operation ) {
		if( !self::isOperationId( $operation ) ) {
			return null;
		}
		$file = self::recordDirectory() . '/' . $operation . '.json';
		$data = is_file( $file ) ? json_decode( (string)file_get_contents( $file ), true ) : null;
		return is_array( $data ) ? $data : null;
	}

	/** Every record, newest first */
	public static function records( $limit = 50 ) {
		$files = glob( self::recordDirectory() . '/*.json' ) ?: array();
		usort( $files, function ( $a, $b ) { return filemtime( $b ) - filemtime( $a ); } );
		$records = array();
		foreach( array_slice( $files, 0, $limit ) as $file ) {
			$data = json_decode( (string)file_get_contents( $file ), true );
			if( is_array( $data ) ) {
				$records[basename( $file, '.json' )] = $data;
			}
		}
		return $records;
	}

	private function writeRecord( $operation, array $record ) {
		if( !self::isOperationId( $operation ) ) {
			return false;
		}
		$record['operation'] = $operation;
		$record['time'] = time();
		return self::storeRecord( $operation, $record );
	}

	private static function storeRecord( $operation, array $record ) {
		$dir = self::recordDirectory();
		if( !is_dir( $dir ) && !@mkdir( $dir, 0775, true ) && !is_dir( $dir ) ) {
			return false;
		}
		$file = $dir . '/' . $operation . '.json';
		file_put_contents( $file . '.tmp', json_encode( $record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		return rename( $file . '.tmp', $file );
	}

	/**
	 * Packs the refs, so annotated tags are listed with the commit they point at (a reader of packed-refs without
	 * git, such as the App Store's library, then knows the tag of a commit).
	 */
	private function packTags() {
		$this->git( array( 'pack-refs', '--all' ), 60 );
		return true;
	}

	/**
	 * Runs $call( $env ) with the credentials of the secret $keySecret in $env: a private key (a value starting
	 * with -----BEGIN) through GIT_SSH_COMMAND -i with a 0600 file removed afterwards, any other value as an HTTPS
	 * token (an Authorization header that GitHub, GitLab and Gitea accept). No secret: $call( array() ).
	 */
	public function withCredentials( $keySecret, $call ) {
		$keySecret = (string)$keySecret;
		if( $keySecret === '' ) {
			return $call( array() );
		}
		if( !class_exists( 'expSecrets' ) ) {
			$this->error = 'The kernel has no secret store (expSecrets) for the key ' . $keySecret;
			return false;
		}
		$value = expSecrets::get( $keySecret );
		if( $value === null || $value === '' ) {
			$this->error = 'The secret store has no secret named ' . $keySecret;
			return false;
		}
		$this->hide[$keySecret] = $value;
		$file = '';
		try {
			if( strpos( ltrim( $value ), '-----BEGIN' ) === 0 ) {
				$dir = self::recordDirectory() . '/keys';
				if( !is_dir( $dir ) ) {
					@mkdir( $dir, 0700, true );
				}
				$file = $dir . '/' . bin2hex( random_bytes( 8 ) );
				$old = umask( 0077 );
				file_put_contents( $file, rtrim( $value ) . "\n" );
				umask( $old );
				chmod( $file, 0600 );
				$env = array( 'GIT_SSH_COMMAND' => 'ssh -i ' . escapeshellarg( $file ) . ' -o IdentitiesOnly=yes -o BatchMode=yes -o ConnectTimeout=20 -o StrictHostKeyChecking=accept-new' );
			} else {
				$env = array(
					'GIT_CONFIG_COUNT' => '2',
					'GIT_CONFIG_KEY_0' => 'safe.directory',
					'GIT_CONFIG_VALUE_0' => '*',
					'GIT_CONFIG_KEY_1' => 'http.extraHeader',
					'GIT_CONFIG_VALUE_1' => 'Authorization: Basic ' . base64_encode( 'x-access-token:' . $value ),
				);
				$this->hide[$keySecret . ':basic'] = base64_encode( 'x-access-token:' . $value );
			}
			return $call( $env );
		} finally {
			if( $file !== '' && is_file( $file ) ) {
				unlink( $file );
			}
		}
	}

	/** An address without user:password@ */
	public static function withoutCredentials( $url ) {
		return preg_replace( '#^(https?://)[^/@\s]+@#', '$1', (string)$url );
	}

	private static function shown( $argument ) {
		$argument = self::withoutCredentials( $argument );
		return preg_match( '#^[A-Za-z0-9_@%+=:,./^{}-]+$#', $argument ) ? $argument : "'" . str_replace( "'", "'\\''", $argument ) . "'";
	}

	private function hidden( $text ) {
		foreach( $this->hide as $value ) {
			if( $value !== '' ) {
				$text = str_replace( $value, GitManagerSecretMask::MASK, $text );
			}
		}
		return preg_replace( '#([a-z][a-z0-9+.-]*://)[^/@\s]+@#i', '$1***@', (string)$text );
	}

	public function log( $text ) {
		if( $this->logger !== null ) {
			call_user_func( $this->logger, (string)$text );
		}
	}
}
