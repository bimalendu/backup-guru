<?php
/**
 * Catalog of backups.
 *
 * @package BackupGuru
 */

namespace BackupGuru;

use BackupGuru\Archive\Archive;
use BackupGuru\Destinations\Destinations;
use BackupGuru\Storage\BackupDir;

/**
 * Each backup is "{id}.{ext}", plus a local "{id}.json" sidecar (the manifest
 * plus storage info). The sidecar is kept after the local archive is deleted,
 * so the list still shows which destinations hold copies.
 * Backup ids look like "example-com_20261130-031500_ab12cd".
 */
class BackupRepository {

	const SLUG_MAX      = 60; // Characters of the site slug in backup names.
	const ID_RANDOM_LEN = 6;
	const ID_PATTERN    = '/^([a-z0-9-]{1,' . self::SLUG_MAX . '})_(\d{8}-\d{6})_([a-z0-9]{' . self::ID_RANDOM_LEN . '})$/';

	/**
	 * Create a new backup id for this site.
	 *
	 * @return string
	 */
	public static function new_id() {
		return self::site_slug() . '_' . gmdate( 'Ymd-His' ) . '_' . strtolower( wp_generate_password( self::ID_RANDOM_LEN, false, false ) );
	}

	/**
	 * Slug identifying this site in backup names.
	 *
	 * @return string
	 */
	public static function site_slug() {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$slug = sanitize_title( $host . ( '' !== $path ? '-' . $path : '' ) );
		$slug = trim( preg_replace( '/[^a-z0-9-]/', '-', $slug ), '-' );
		return '' !== $slug ? substr( $slug, 0, self::SLUG_MAX ) : 'site';
	}

	/**
	 * Split an archive file name into id and format.
	 *
	 * @param string $file File name.
	 * @return array|null ['id' => ..., 'format' => ..., 'time' => unix time].
	 */
	public static function parse_name( $file ) {
		$format = Archive::format_from_name( $file );
		if ( null === $format ) {
			return null;
		}
		$id = substr( $file, 0, -strlen( $format ) - 1 );
		if ( ! preg_match( self::ID_PATTERN, $id, $m ) ) {
			return null;
		}
		$time = \DateTime::createFromFormat( 'Ymd-His', $m[2], new \DateTimeZone( 'UTC' ) );
		return array(
			'id'     => $id,
			'format' => $format,
			'site'   => $m[1],
			'time'   => $time ? $time->getTimestamp() : 0,
		);
	}

	/**
	 * Local sidecar path.
	 *
	 * @param string $id Backup id.
	 * @return string
	 */
	public static function sidecar_path( $id ) {
		return BackupDir::backups() . '/' . $id . '.json';
	}

	/**
	 * Read a sidecar.
	 *
	 * @param string $id Backup id.
	 * @return array|null
	 */
	public static function get( $id ) {
		if ( ! preg_match( self::ID_PATTERN, (string) $id ) ) {
			return null;
		}
		$file = self::sidecar_path( $id );
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_array( $data ) ? self::normalize( $data ) : null;
	}

	/**
	 * Write a sidecar.
	 *
	 * @param array $data Sidecar data (must include id).
	 */
	public static function save( array $data ) {
		file_put_contents( self::sidecar_path( $data['id'] ), wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Local catalog, newest first.
	 *
	 * @return array[]
	 */
	public static function all() {
		$out = array();
		foreach ( (array) glob( BackupDir::backups() . '/*.json' ) as $file ) {
			$item = self::get( basename( $file, '.json' ) );
			if ( $item ) {
				$out[] = $item;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] - $a['created'];
			}
		);
		return $out;
	}

	/**
	 * Archives present on a destination (parsed from file names), newest first.
	 *
	 * @param string $destination Destination id.
	 * @return array[]
	 */
	public static function remote( $destination ) {
		$out = array();
		foreach ( Destinations::get( $destination )->list_files() as $file ) {
			$parsed = self::parse_name( $file['name'] );
			if ( ! $parsed ) {
				continue;
			}
			$local = self::get( $parsed['id'] );
			$out[] = array(
				'id'      => $parsed['id'],
				'archive' => $file['name'],
				'format'  => $parsed['format'],
				'size'    => $file['size'],
				'created' => $parsed['time'],
				'site'    => $parsed['site'],
				'parts'   => $local ? $local['parts'] : null,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] - $a['created'];
			}
		);
		return $out;
	}

	/**
	 * Delete a backup from the given destinations (or everywhere it is known to be).
	 *
	 * @param string        $id           Backup id.
	 * @param string[]|null $destinations Destination ids, or null for all known copies.
	 * @return string[] Error messages.
	 */
	public static function delete( $id, $destinations = null ) {
		$item   = self::get( $id );
		$errors = array();
		if ( null === $destinations ) {
			$destinations = $item ? array_merge( $item['local'] ? array( 'local' ) : array(), $item['destinations'] ) : array( 'local' );
		}
		$archive = $item ? $item['archive'] : null;
		foreach ( array_unique( $destinations ) as $dest ) {
			try {
				$d = Destinations::get( $dest );
				if ( null === $archive ) {
					foreach ( $d->list_files() as $file ) {
						$parsed = self::parse_name( $file['name'] );
						if ( $parsed && $parsed['id'] === $id ) {
							$archive = $file['name'];
						}
					}
				}
				if ( null !== $archive ) {
					$d->delete( $archive );
				}
			} catch ( \Exception $e ) {
				$errors[] = $dest . ': ' . $e->getMessage();
			}
		}
		if ( $item ) {
			$item['destinations'] = array_values( array_diff( $item['destinations'], $destinations ) );
			if ( in_array( 'local', $destinations, true ) ) {
				$item['local'] = false;
			}
			if ( ! $item['local'] && empty( $item['destinations'] ) ) {
				unlink( self::sidecar_path( $id ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			} else {
				self::save( $item );
			}
		}
		return $errors;
	}

	/**
	 * Fill in missing keys.
	 *
	 * @param array $data Sidecar.
	 * @return array
	 */
	private static function normalize( array $data ) {
		$data += array(
			'id'           => '',
			'archive'      => '',
			'format'       => 'zip',
			'size'         => 0,
			'created'      => 0,
			'parts'        => array(),
			'local'        => false,
			'destinations' => array(),
			'site_url'     => '',
			'wp_version'   => '',
			'trigger'      => 'manual',
			'warnings'     => array(),
		);
		if ( $data['local'] && ! is_file( BackupDir::backups() . '/' . basename( $data['archive'] ) ) ) {
			$data['local'] = false;
		}
		return $data;
	}
}
