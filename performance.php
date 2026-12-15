<?php

/*
Plugin Name: VIP Performance
Description: Various performance enhancements.
Author: Automattic
Version: 1.0
License: GPL version 2 or later - http://www.gnu.org/licenses/old-licenses/gpl-2.0.html
*/

require_once __DIR__ . '/performance/lastpostmodified.php';
require_once __DIR__ . '/performance/bulk-edit.php';
require_once __DIR__ . '/performance/vip-tweaks.php';
require_once __DIR__ . '/performance/do-pings.php';
require_once __DIR__ . '/performance/media.php';
require_once __DIR__ . '/performance/plugins.php';
if ( file_exists( __DIR__ . '/performance/post-content-size.php' ) ) {
	require_once __DIR__ . '/performance/post-content-size.php';
}
