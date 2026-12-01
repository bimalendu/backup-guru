<?php
/**
 * Local (server) storage.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Destinations;

use BackupGuru\Job\Deadline;
use BackupGuru\Storage\BackupDir;

/**
 * The protected backups directory on this server.
 */
class Local implements Destination {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'local';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'This server', 'backup-guru' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_configured() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When the directory is not writable.
	 */
	public function test() {
		if ( ! wp_is_writable( BackupDir::backups() ) ) {
			throw new \RuntimeException( 'The backup directory is not writable.' );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $local    Local.
	 * @param string   $name     Name.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException When the copy fails.
	 */
	public function upload( $local, $name, array &$state, Deadline $deadline ) {
		$target = $this->path( $name );
		if ( realpath( $local ) !== realpath( $target ) && ! copy( $local, $target ) ) {
			throw new \RuntimeException( 'Could not copy the backup into the backup directory.' );
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $name     Name.
	 * @param string   $local    Local.
	 * @param array    $state    State.
	 * @param Deadline $deadline Deadline.
	 * @throws \RuntimeException When the copy fails.
	 */
	public function download( $name, $local, array &$state, Deadline $deadline ) {
		$source = $this->path( $name );
		if ( realpath( $source ) !== realpath( $local ) && ! copy( $source, $local ) ) {
			throw new \RuntimeException( 'Could not copy the backup.' );
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function list_files() {
		$out = array();
		foreach ( (array) glob( BackupDir::backups() . '/*' ) as $file ) {
			if ( is_file( $file ) && ! in_array( basename( $file ), array( 'index.php', 'index.html', '.htaccess', 'web.config' ), true ) ) {
				$out[] = array(
					'name' => basename( $file ),
					'size' => (int) filesize( $file ),
					'time' => (int) filemtime( $file ),
				);
			}
		}
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function get_contents( $name ) {
		$file = $this->path( $name );
		return is_file( $file ) ? (string) file_get_contents( $file ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 * @param string $data Data.
	 */
	public function put_contents( $name, $data ) {
		file_put_contents( $this->path( $name ), $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $name Name.
	 */
	public function delete( $name ) {
		$file = $this->path( $name );
		if ( is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Absolute path of a stored file.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public function path( $name ) {
		return BackupDir::backups() . '/' . basename( $name );
	}
}
