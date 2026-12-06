<?php

namespace ArchiveForReddit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {
	const CAP = 'use_reddit_archive';

	public static function activate(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP );
		}
		// Tables are created here from Task 3 on.
	}
}
