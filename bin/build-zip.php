<?php
/**
 * Builds the WordPress.org zip: every file of the checkout except what
 * .distignore leaves out, under a top-level `hostsherlock-email-guard/`
 * folder, the layout the plugin uploader expects.
 *
 * Usage: php bin/build-zip.php [output.zip]   (default build/hostsherlock-email-guard.zip)
 *
 * .distignore syntax read here: one pattern per line, `#` comments. A pattern
 * starting with `/` names a path from the plugin root and covers everything
 * under it; any other pattern is matched (fnmatch) against each path segment.
 *
 * @package HostSherlock\EmailGuardWp
 */

const HOSTSHERLOCK_EMAIL_GUARD_ZIP_FOLDER = 'hostsherlock-email-guard';

/**
 * Reads the patterns of a .distignore file.
 *
 * @param string $file Path to the .distignore file.
 * @return string[]
 */
function hostsherlock_email_guard_distignore_patterns( $file ) {
	$patterns = array();
	foreach ( file( $file, FILE_IGNORE_NEW_LINES ) as $line ) {
		$line = trim( $line );
		if ( '' !== $line && '#' !== $line[0] ) {
			$patterns[] = $line;
		}
	}

	return $patterns;
}

/**
 * Whether a root-relative path is left out by one of the patterns.
 *
 * @param string   $path     Path relative to the plugin root, `/` separated.
 * @param string[] $patterns Patterns from .distignore.
 * @return bool
 */
function hostsherlock_email_guard_distignored( $path, array $patterns ) {
	foreach ( $patterns as $pattern ) {
		if ( '/' === $pattern[0] ) {
			$anchored = ltrim( $pattern, '/' );
			if ( $path === $anchored || 0 === strpos( $path, $anchored . '/' ) ) {
				return true;
			}
			continue;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( fnmatch( $pattern, $segment ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * The root-relative paths of every file that goes into the zip, sorted.
 *
 * @param string $root Plugin root directory.
 * @return string[]
 */
function hostsherlock_email_guard_dist_files( $root ) {
	$patterns = hostsherlock_email_guard_distignore_patterns( $root . '/.distignore' );
	$files    = array();
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
	);
	foreach ( $iterator as $file ) {
		if ( ! $file->isFile() ) {
			continue;
		}
		$path = str_replace( DIRECTORY_SEPARATOR, '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
		if ( ! hostsherlock_email_guard_distignored( $path, $patterns ) ) {
			$files[] = $path;
		}
	}
	sort( $files );

	return $files;
}

/**
 * Writes the zip and returns the paths it holds, root-relative.
 *
 * @param string $root   Plugin root directory.
 * @param string $output Zip file to write; replaced if it exists.
 * @return string[]
 */
function hostsherlock_email_guard_build_zip( $root, $output ) {
	if ( ! is_dir( dirname( $output ) ) ) {
		mkdir( dirname( $output ), 0777, true );
	}
	if ( is_file( $output ) ) {
		unlink( $output );
	}

	$files = hostsherlock_email_guard_dist_files( $root );
	$zip   = new ZipArchive();
	if ( true !== $zip->open( $output, ZipArchive::CREATE ) ) {
		throw new RuntimeException( 'Cannot write ' . $output );
	}
	foreach ( $files as $path ) {
		$zip->addFile( $root . '/' . $path, HOSTSHERLOCK_EMAIL_GUARD_ZIP_FOLDER . '/' . $path );
	}
	$zip->close();

	return $files;
}

if ( isset( $argv ) && realpath( $argv[0] ) === __FILE__ ) {
	$hostsherlock_email_guard_root   = dirname( __DIR__ );
	$hostsherlock_email_guard_output = $argv[1] ?? $hostsherlock_email_guard_root . '/build/' . HOSTSHERLOCK_EMAIL_GUARD_ZIP_FOLDER . '.zip';
	$hostsherlock_email_guard_files  = hostsherlock_email_guard_build_zip( $hostsherlock_email_guard_root, $hostsherlock_email_guard_output );
	fwrite( STDOUT, sprintf( "%s: %d files\n", $hostsherlock_email_guard_output, count( $hostsherlock_email_guard_files ) ) );
}
