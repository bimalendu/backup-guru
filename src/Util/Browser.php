<?php
/**
 * Browser quirks that affect downloads.
 *
 * @package BackupGuru
 */

namespace BackupGuru\Util;

/**
 * User-agent checks. WordPress-free so the unit tests can cover them.
 */
class Browser {

	/**
	 * Tokens of browsers whose user agent also says "Safari/" but which do not
	 * unpack downloads (Chromium family, Android, and the iOS shells of other browsers).
	 */
	const NOT_SAFARI = array( 'Chrome/', 'Chromium/', 'Edg/', 'OPR/', 'Android', 'CriOS/', 'FxiOS/', 'EdgiOS/', 'OPiOS/' );

	/**
	 * Whether the browser unpacks "safe" downloads such as .zip and .tar.gz by default.
	 * That is Safari ("Open 'safe' files after downloading"), on macOS and iOS.
	 *
	 * @param string $user_agent User-Agent header.
	 * @return bool
	 */
	public static function unpacks_downloads( $user_agent ) {
		$user_agent = (string) $user_agent;
		if ( false === strpos( $user_agent, 'Safari/' ) || false === strpos( $user_agent, 'Version/' ) ) {
			return false;
		}
		foreach ( self::NOT_SAFARI as $token ) {
			if ( false !== strpos( $user_agent, $token ) ) {
				return false;
			}
		}
		return true;
	}
}
