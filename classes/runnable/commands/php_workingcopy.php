<?php
/**
 * The code of extension/git_manager/bin/php/workingcopy.php (the runnable pattern of doc/bc/6.0/cli_cronjob_view_abstractions.md).
 * @description git_manager: clone, status, update with rollback and stash of the git working copies of packages
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package GitManager
 */

namespace
{
foreach ( array( 'GitManager' => 'git_manager.php', 'GitManagerSecretMask' => 'gitmanagersecretmask.php', 'GitManagerWorkingCopy' => 'gitmanagerworkingcopy.php' ) as $gitManagerClass => $gitManagerFile )
{
    if ( !class_exists( $gitManagerClass ) )
    {
        require_once __DIR__ . '/../../' . $gitManagerFile;
    }
}
unset( $gitManagerClass, $gitManagerFile );
}

namespace Exponential\Command\Extension\GitManager
{

class WorkingCopy extends \Exponential\Runnable\Command
{
    public function run()
    {
        $cli = $this->cli();
        $script = $this->script( array(
            'description'    => "git_manager: the git working copies of packages and extensions.\n\n" .
                "Commands:\n" .
                "  status <path> [--json]                 branch, commit, tag and local changes\n" .
                "  tags <path> [--key=<secret>]           fetch, then the tags, newest first\n" .
                "  clone <address> <path> [--ref=<tag>]   clone at a tag or branch (--operation records it for a rollback)\n" .
                "  update <path> --ref=<tag>              check out another tag; local changes are refused unless\n" .
                "                                         --local-changes=stash (--operation records it for a rollback)\n" .
                "  rollback --operation=<id>              back to what was there before that clone or update\n" .
                "  stash <path>                           stash the local changes (untracked files too)\n" .
                "  records [--json]                       the recorded clones and updates\n\n" .
                "--key=<secret> names an SSH private key or an HTTPS token in the secret store (Setup > Secrets).\n",
            'use-session'    => false,
            'use-modules'    => true,
            'use-extensions' => true,
        ) );
        $options = $this->startup( '[ref:][key:][operation:][local-changes:][json][no-fetch]', '', array(
            'ref'           => 'clone, update: the tag, branch or commit',
            'key'           => 'clone, update, tags: the name of a secret holding an SSH key or an HTTPS token',
            'operation'     => 'clone, update: record the change under this id; rollback: the id to undo',
            'local-changes' => 'update: refuse (the default) or stash',
            'json'          => 'status, records: JSON instead of text',
            'no-fetch'      => 'update: do not fetch first',
        ) );
        $arguments = array_values( $options['arguments'] );
        $command = isset( $arguments[0] ) ? $arguments[0] : 'records';
        $logger = function ( $line ) use ( $cli ) { $cli->output( $line ); };
        $fail = function ( $text ) use ( $cli, $script )
        {
            $cli->error( 'FAIL ' . $text );
            $script->shutdown( 1 );
        };
        $pathOf = function ( $index ) use ( $arguments, $fail )
        {
            $path = isset( $arguments[$index] ) ? (string)$arguments[$index] : '';
            if ( $path === '' || strpos( $path, '..' ) !== false )
            {
                $fail( 'Give the working copy\'s path (no "..").' );
            }
            return $path[0] === '/' ? $path : getcwd() . '/' . $path;
        };
        $operation = (string)$options['operation'];
        if ( $operation !== '' && !\GitManagerWorkingCopy::isOperationId( $operation ) )
        {
            $fail( '--operation: 8 to 64 letters, digits, - and _' );
        }

        switch ( $command )
        {
            case 'status':
                $copy = new \GitManagerWorkingCopy( $pathOf( 1 ) );
                $status = $copy->status();
                if ( $status === false )
                {
                    $fail( $copy->error );
                }
                if ( $options['json'] )
                {
                    $cli->output( json_encode( $status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
                    break;
                }
                $cli->output( 'branch:  ' . ( $status['branch'] !== '' ? $status['branch'] : '(detached)' ) );
                $cli->output( 'commit:  ' . $status['commit'] );
                $cli->output( 'tag:     ' . ( $status['tag'] !== '' ? $status['tag'] : '-' ) );
                $cli->output( 'remote:  ' . $status['remote'] );
                $cli->output( 'changes: ' . count( $status['changes'] ) );
                foreach ( $status['changes'] as $line )
                {
                    $cli->output( '  ' . $line );
                }
                break;

            case 'tags':
                $copy = new \GitManagerWorkingCopy( $pathOf( 1 ), $logger );
                if ( !$copy->fetch( (string)$options['key'] ) )
                {
                    $fail( $copy->error );
                }
                foreach ( $copy->tags() as $tag )
                {
                    $cli->output( $tag );
                }
                break;

            case 'clone':
                $url = isset( $arguments[1] ) ? (string)$arguments[1] : '';
                $copy = new \GitManagerWorkingCopy( $pathOf( 2 ), $logger );
                $head = $copy->cloneAt( $url, (string)$options['ref'], (string)$options['key'], $operation );
                if ( $head === false )
                {
                    $fail( $copy->error );
                }
                $cli->output( 'PASS cloned ' . \GitManagerWorkingCopy::withoutCredentials( $url ) . ' at ' . ( $head['tag'] !== '' ? $head['tag'] : $head['commit'] ) );
                break;

            case 'update':
                $copy = new \GitManagerWorkingCopy( $pathOf( 1 ), $logger );
                $mode = $options['local-changes'] ? (string)$options['local-changes'] : 'refuse';
                $head = $copy->update( (string)$options['ref'], $operation, $mode, (string)$options['key'], !$options['no-fetch'] );
                if ( $head === false )
                {
                    $fail( $copy->error );
                }
                $from = $head['previous']['tag'] !== '' ? $head['previous']['tag'] : substr( $head['previous']['commit'], 0, 12 );
                $cli->output( 'PASS updated from ' . $from . ' to ' . ( $head['tag'] !== '' ? $head['tag'] : substr( $head['commit'], 0, 12 ) )
                    . ( $head['stash'] !== '' ? ', local changes stashed as ' . $head['stash'] : '' ) );
                break;

            case 'rollback':
                if ( $operation === '' )
                {
                    $fail( 'rollback needs --operation=<id>' );
                }
                $result = \GitManagerWorkingCopy::rollback( $operation, $logger );
                if ( !$result['ok'] )
                {
                    $fail( $result['error'] );
                }
                $cli->output( !empty( $result['already'] ) ? 'PASS already rolled back' : 'PASS rolled back ' . $result['record']['kind'] . ' of ' . $result['record']['path'] );
                break;

            case 'stash':
                $copy = new \GitManagerWorkingCopy( $pathOf( 1 ), $logger );
                $stash = $copy->stash( 'git_manager: stashed from the command line' );
                if ( $stash === false )
                {
                    $fail( $copy->error );
                }
                $cli->output( $stash === '' ? 'PASS nothing to stash' : 'PASS stashed as ' . $stash );
                break;

            case 'records':
                $records = \GitManagerWorkingCopy::records();
                if ( $options['json'] )
                {
                    $cli->output( json_encode( $records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
                    break;
                }
                foreach ( $records as $id => $record )
                {
                    $cli->output( sprintf( '%s  %s  %-6s %s %s', $id, date( 'Y-m-d H:i', $record['time'] ), $record['kind'], $record['path'],
                        !empty( $record['rolled_back'] ) ? '(rolled back)' : '' ) );
                }
                break;

            default:
                $fail( "Unknown command $command. Commands: status, tags, clone, update, rollback, stash, records." );
        }
        $script->shutdown( 0 );
    }
}

}
