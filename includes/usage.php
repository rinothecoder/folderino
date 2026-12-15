<?php
/**
 * Folderino. Media usage: which files are used somewhere, and where.
 *
 * A scan reads the whole database, the theme and other text files, and the public pages of the site,
 * in small batches, and stamps each used file with the scan token. A file is "used" when its stamp
 * matches the last finished scan. It does not depend on any plugin or page builder.
 * Nothing is ever deleted by this code.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_ajax_folderino_usage_status', 'folderino_ajax_usage_status' );
add_action( 'wp_ajax_folderino_usage_step', 'folderino_ajax_usage_step' );
add_filter( 'ajax_query_attachments_args', 'folderino_filter_usage_grid' );
add_action( 'pre_get_posts', 'folderino_filter_usage_list' );
add_filter( 'attachment_fields_to_edit', 'folderino_usage_field', 10, 2 );

/* ==================================================================
 * 1. FILTERING THE MEDIA LIBRARY BY USAGE
 * ================================================================== */

/** The last finished scan: array( token, time ) or an empty array. */
function folderino_usage_done() {
	$done = get_option( 'folderino_scan_done' );
	return ( is_array( $done ) && ! empty( $done['token'] ) ) ? $done : array();
}

/** The meta_query clause for "used" or "unused", or null when nothing was scanned yet. */
function folderino_usage_clause( $mode ) {
	$done = folderino_usage_done();
	if ( ! $done ) {
		return null;
	}
	if ( 'used' === $mode ) {
		return array(
			'key'     => '_folderino_scan',
			'value'   => $done['token'],
			'compare' => '=',
		);
	}
	if ( 'unused' === $mode ) {
		return array(
			'relation' => 'OR',
			array(
				'key'     => '_folderino_scan',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_folderino_scan',
				'value'   => $done['token'],
				'compare' => '!=',
			),
		);
	}
	return null;
}

function folderino_usage_merge_meta_query( $existing, $clause ) {
	$existing = is_array( $existing ) ? $existing : array();
	return $existing ? array( 'relation' => 'AND', $existing, $clause ) : array( $clause );
}

/** Grid view and media modals: our value comes in the raw request. */
function folderino_filter_usage_grid( $args ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- read-only filter; core already checked upload_files.
	$mode = ( isset( $_REQUEST['query']['folderino_usage'] ) && is_scalar( $_REQUEST['query']['folderino_usage'] ) ) ? sanitize_key( wp_unslash( $_REQUEST['query']['folderino_usage'] ) ) : '';
	$clause = folderino_usage_clause( $mode );
	if ( $clause ) {
		$args['meta_query'] = folderino_usage_merge_meta_query( isset( $args['meta_query'] ) ? $args['meta_query'] : array(), $clause ); // phpcs:ignore WordPress.DB.SlowDBQuery
	}
	return $args;
}

/** List view: ?folderino_usage=used|unused */
function folderino_filter_usage_list( $query ) {
	global $pagenow;
	if ( ! is_admin() || 'upload.php' !== $pagenow || ! $query->is_main_query() || empty( $_GET['folderino_usage'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	$clause = folderino_usage_clause( sanitize_key( wp_unslash( $_GET['folderino_usage'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( $clause ) {
		$query->set( 'meta_query', folderino_usage_merge_meta_query( $query->get( 'meta_query' ), $clause ) );
	}
}

/* ==================================================================
 * 2. STATUS: COUNTS AND "IS THE LAST SCAN STILL CURRENT?"
 * ================================================================== */

function folderino_usage_status() {
	global $wpdb;
	$out   = array(
		'scanned' => false,
		'running' => false,
		'stale'   => true,
	);
	$state = get_option( 'folderino_scan_state' );
	if ( is_array( $state ) && ( time() - (int) $state['touched'] ) < 30 ) {
		$out['running'] = true;
	}
	$done = folderino_usage_done();
	if ( ! $done ) {
		return $out;
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- counts only.
	$total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status IN ('inherit','private')" );
	$used    = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_folderino_scan' AND m.meta_value = %s WHERE p.post_type = 'attachment' AND p.post_status IN ('inherit','private')",
			$done['token']
		)
	);
	$changed = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_modified_gmt > %s AND post_type NOT IN ('revision','customize_changeset','oembed_cache') AND post_status <> 'auto-draft' LIMIT 1",
			$done['time']
		)
	);
	// phpcs:enable
	$started = strtotime( $done['time'] . ' UTC' );

	$out['scanned'] = true;
	$out['used']    = min( $used, $total );
	$out['unused']  = max( 0, $total - $used );
	$out['ago']     = human_time_diff( $started, time() );
	// "failed": the site could not open its own pages, so images that only show up there may be missing.
	$out['render'] = isset( $done['render'] ) ? (string) $done['render'] : '';
	// Stale: something was saved or uploaded since the scan, or the scan is over a day old (options can change quietly).
	$out['stale'] = ( null !== $changed ) || ( time() - $started ) > DAY_IN_SECONDS;
	return $out;
}

function folderino_ajax_usage_status() {
	folderino_ajax_guard();
	wp_send_json_success( array( 'usage' => folderino_usage_status() ) );
}

/* ==================================================================
 * 3. THE SCAN (small batches, a few seconds per request)
 *
 * The scan does not depend on any plugin or builder. It looks in three places:
 *  1. Every table of this site in the database, every text column, row by row.
 *     Core tables first, then the tables that plugins made.
 *  2. Text files that can point to files: the theme, and CSS/JS/JSON files in the uploads folder
 *     (page builders write their CSS there).
 *  3. The site itself: it opens the public pages and their style sheets, like a visitor,
 *     and notes every file it sees. This catches images that a theme or plugin adds while the page is built.
 *
 * A file counts as used when its file name or its attachment ID shows up. When in doubt, a file
 * counts as used: the list of unused files should only hold files that are probably unused.
 * ================================================================== */

/** The folder name in file URLs, normally "uploads". */
function folderino_usage_segment() {
	static $seg = null;
	if ( null === $seg ) {
		$dir = wp_get_upload_dir();
		$seg = basename( (string) wp_parse_url( $dir['baseurl'], PHP_URL_PATH ) );
		if ( '' === $seg || ctype_digit( $seg ) ) {
			$seg = 'uploads';
		}
	}
	return $seg;
}

/**
 * Turn a file path into a key that ignores size suffixes and the extension:
 * 2024/05/photo-scaled-300x200.jpg => 2024/05/photo
 * Also: photo.jpg.webp (image optimizers), photo@2x, and long hash suffixes (builder thumbnails).
 */
function folderino_usage_key( $path, $strip_ext ) {
	$bs   = chr( 92 );
	$path = strtolower( ltrim( str_replace( $bs, '/', (string) $path ), '/' ) );
	if ( $strip_ext ) {
		$path = preg_replace( '#[.][a-z0-9]{2,5}$#', '', $path );
	}
	$path = preg_replace( '#[.](?:jpe?g|png|gif|webp|avif|bmp|tiff?|heic)$#', '', $path );
	do {
		$new  = preg_replace( '#(?:-(?:scaled|rotated|e[0-9]{10,}|[0-9]{1,5}x[0-9]{1,5}|[a-z0-9]{28,})|@[1-4]x)$#', '', $path );
		$done = ( $new === $path );
		$path = $new;
	} while ( ! $done );
	return $path;
}

/**
 * Does a field name sound like it holds a file? "background_image", "logo", "gallery", "profile_photo_id"...
 * The name must end in the word, so "image_size" or "slides_to_show" do not count.
 */
function folderino_usage_hot( $name ) {
	if ( ! is_string( $name ) || '' === $name || strlen( $name ) > 80 ) {
		return false;
	}
	// backgroundImage => background_image
	$name = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name ) );
	return (bool) preg_match( '/(?:^|[^a-z])(?:image|img|logo|icon|photo|picture|thumb|thumbnail|gallery|attachment|background|bg|banner|avatar|cover|poster|video|audio|pdf|hero|slide|media|file)s?(?:_?ids?)?$/', $name );
}

/** Whole numbers inside a value: "12", "12,13" or a serialized array. */
function folderino_usage_ints( $value ) {
	$out = array();
	if ( ! is_string( $value ) || '' === $value ) {
		return $out;
	}
	if ( preg_match( '/^[0-9]{1,9}(,[0-9]{1,9})*$/', $value ) ) {
		return array_map( 'intval', explode( ',', $value ) );
	}
	$data = folderino_usage_decode( $value );
	if ( is_array( $data ) ) {
		array_walk_recursive(
			$data,
			function ( $v ) use ( &$out ) {
				if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) && strlen( $v ) < 10 ) ) {
					$out[] = (int) $v;
				}
			}
		);
	}
	return $out;
}

/** A serialized or JSON value as an array, or null. Objects are never created. */
function folderino_usage_decode( $text ) {
	$text = (string) $text;
	if ( '' === $text || strlen( $text ) > 4 * MB_IN_BYTES ) {
		return null;
	}
	$data = null;
	$c    = substr( ltrim( $text ), 0, 1 );
	if ( is_serialized( $text ) ) {
		$data = @unserialize( $text, array( 'allowed_classes' => false ) ); // phpcs:ignore
	} elseif ( '{' === $c || '[' === $c ) {
		$data = json_decode( $text, true );
	}
	if ( is_object( $data ) ) {
		$data = (array) $data;
	}
	return is_array( $data ) ? $data : null;
}

/** Numbers stored under a name that sounds like a file: array( 'header' => array( 'background_image' => 12 ) ). */
function folderino_usage_walk( $data, $parent_hot, &$out, $depth = 0 ) {
	if ( $depth > 40 ) {
		return;
	}
	foreach ( $data as $k => $v ) {
		$hot = folderino_usage_hot( (string) $k );
		if ( is_object( $v ) ) {
			$v = (array) $v;
		}
		if ( is_array( $v ) ) {
			folderino_usage_walk( $v, $hot || ( $parent_hot && ! folderino_usage_hot_blocker( $k ) ), $out, $depth + 1 );
			continue;
		}
		if ( ! ( is_int( $v ) || ( is_string( $v ) && preg_match( '/^[0-9]{1,9}(,[0-9]{1,9})*$/', $v ) ) ) ) {
			continue;
		}
		if ( $hot || ( $parent_hot && ( is_int( $k ) || preg_match( '/^(?:id|ids|value|attachment|attachment_id|media_id)$/i', (string) $k ) ) ) ) {
			foreach ( explode( ',', (string) $v ) as $n ) {
				$out[] = (int) $n;
			}
		}
	}
}

/** Inside a "gallery" or "background" group, keys like "width" or "count" stop the search. */
function folderino_usage_hot_blocker( $k ) {
	return is_string( $k ) && preg_match( '/(?:width|height|size|count|columns|settings|options|style|typography)$/i', $k );
}

/**
 * Attachment IDs that a piece of text uses.
 *
 * $mode: 'all' for database values, 'file' for theme and other text files, 'html' for rendered pages.
 * $field: the name of the column or setting the text came from, if any.
 */
function folderino_usage_extract( $text, $maps, $mode = 'all', $field = '' ) {
	$found = array();
	if ( ! is_string( $text ) || '' === $text ) {
		return $found;
	}
	$bs    = chr( 92 );
	$q     = chr( 39 );
	$ids   = $maps['ids'];
	$plain = str_replace( array( $bs . '/', $bs . '"' ), array( '/', '"' ), $text );
	if ( false !== stripos( $plain, $bs . 'u00' ) ) {
		$plain = str_ireplace( array( $bs . 'u002f', $bs . 'u0022', $bs . 'u0027' ), array( '/', '"', $q ), $plain );
	}
	if ( false !== strpos( $plain, '&' ) ) {
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	if ( false !== stripos( $plain, '%2f' ) ) {
		$plain .= "\n" . rawurldecode( $plain );
	}

	// 1. File names, with or without the uploads folder, on this domain or another one (CDN).
	if ( ! empty( $maps['ext'] ) && false !== strpos( $plain, '.' ) ) {
		$pattern = '#([^[:space:]"' . $q . '`<>()\[\]{},;|=*^' . $bs . $bs . ']+?)[.](?:' . $maps['ext'] . ')(?![a-z0-9])#i';
		if ( preg_match_all( $pattern, $plain, $m ) ) {
			foreach ( array_unique( $m[1] ) as $token ) {
				foreach ( folderino_usage_lookup( $token, $maps ) as $id ) {
					$found[ $id ] = $id;
				}
			}
		}
	}

	// 2. IDs in the class names WordPress adds to images: wp-image-12.
	$cands = array();
	if ( false !== strpos( $plain, 'wp-image-' ) && preg_match_all( '#wp-image-([0-9]+)#', $plain, $m ) ) {
		$cands = array_merge( $cands, $m[1] );
	}

	// 3. Theme code that shows an image by ID: wp_get_attachment_image( 12 ).
	if ( 'html' !== $mode && preg_match_all( '#(?:wp_get_attachment_[a-z_]+|get_attached_file|wp_get_attachment_url)[[:space:]]*[(][[:space:]]*([0-9]{1,9})[[:space:]]*[,)]#', $plain, $m ) ) {
		$cands = array_merge( $cands, $m[1] );
	}

	if ( 'all' === $mode ) {
		// 4. IDs stored next to a name: "id":12, "image_id":"12", image="12", [gallery ids="1,2"], "ids":[1,2].
		$pair = '#(?<![A-Za-z0-9_-])(["' . $q . ']?)([A-Za-z][A-Za-z0-9_-]{0,60})["' . $q . ']?[[:space:]]*([:=])[[:space:]]*(?:' . $bs . $bs . ')?["' . $q . ']?([0-9]{1,9}(?:,[[:space:]]*[0-9]{1,9})*)(?![0-9.])#';
		if ( preg_match_all( $pair, $plain, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$name = strtolower( $x[2] );
				$ok   = folderino_usage_hot( $x[2] )
					|| in_array( $name, array( 'ids', 'mediaid', 'data-id', 'attachmentid' ), true )
					|| ( 'id' === $name && '"' === $x[1] && ':' === $x[3] );
				if ( $ok && preg_match_all( '#[0-9]+#', $x[4], $n ) ) {
					$cands = array_merge( $cands, $n[0] );
				}
			}
		}
		if ( false !== strpos( $plain, '"ids"' ) && preg_match_all( '#"ids"[[:space:]]*:[[:space:]]*\[([^\]]*)\]#', $plain, $m ) ) {
			foreach ( $m[1] as $list ) {
				if ( preg_match_all( '#[0-9]+#', $list, $n ) ) {
					$cands = array_merge( $cands, $n[0] );
				}
			}
		}
		// 5. A plain number in a field whose name sounds like a file, and numbers inside stored arrays.
		if ( '' !== $field && folderino_usage_hot( $field ) && preg_match( '/^[0-9]{1,9}(,[0-9]{1,9})*$/', trim( $text ) ) ) {
			$cands = array_merge( $cands, explode( ',', trim( $text ) ) );
		}
		$data = folderino_usage_decode( $text );
		if ( $data ) {
			$out = array();
			folderino_usage_walk( $data, '' !== $field && folderino_usage_hot( $field ), $out );
			$cands = array_merge( $cands, $out );
		}
	}

	foreach ( $cands as $id ) {
		$id = (int) $id;
		if ( isset( $ids[ $id ] ) ) {
			$found[ $id ] = $id;
		}
	}
	return array_values( $found );
}

/**
 * Which attachments a file reference points to. Accepts full URLs, CDN URLs, relative paths and bare file names.
 */
function folderino_usage_lookup( $token, $maps ) {
	$t = strtolower( rawurldecode( (string) $token ) );
	$t = preg_replace( '#^(?:[a-z][a-z0-9+.-]*:)?//[^/]*/?#', '', $t ); // scheme and domain
	$t = preg_replace( '#^(?:[.]{1,2}/)+#', '', ltrim( $t, '/' ) );
	$t = ltrim( preg_replace( '#/(?:[.]{1,2}/)+#', '/', $t ), '/' );
	if ( '' === $t ) {
		return array();
	}
	$seg = '/' . strtolower( folderino_usage_segment() ) . '/';
	$pos = strrpos( '/' . $t, $seg );
	if ( false !== $pos ) {
		$in_uploads = true;
		$rel        = substr( '/' . $t, $pos + strlen( $seg ) );
	} else {
		// Files of plugins, themes and WordPress itself are never media library files.
		if ( preg_match( '#(?:^|/)(?:plugins|themes|mu-plugins|wp-includes|wp-admin|node_modules)/#', $t ) ) {
			return array();
		}
		$in_uploads = false;
		$rel        = $t;
	}
	$map = $maps['map'];
	$key = folderino_usage_key( $rel, false );
	for ( $try = 0; $try < 3 && '' !== $key; $try++ ) {
		$parts = explode( '/', $key );
		$count = count( $parts );
		// The full path first, then shorter tails: a CDN or offload service may add its own folders in front.
		for ( $i = 0; $i < $count; $i++ ) {
			if ( $i === $count - 1 && $count > 1 && ! $in_uploads ) {
				break; // A bare name from a longer path outside uploads is too weak.
			}
			$k = implode( '/', array_slice( $parts, $i ) );
			if ( isset( $map[ $k ] ) ) {
				return array( $map[ $k ] );
			}
		}
		// Inside uploads (builder thumbnails, other folders) or a bare file name: match on the name alone.
		$name = $parts[ $count - 1 ];
		if ( ( $in_uploads || 1 === $count ) && isset( $maps['names'][ $name ] ) ) {
			return (array) $maps['names'][ $name ];
		}
		// Unknown size names, like photo-600x400-crop or photo-medium: drop the last part and try again.
		$cut = preg_replace( '#-[a-z0-9]+$#', '', $key );
		if ( $cut === $key || '' === basename( $cut ) ) {
			break;
		}
		$key = folderino_usage_key( $cut, false );
	}
	return array();
}

/* ---------- 3a. What to scan ---------- */

/** Tables where a file is used even if a row lists many files (posts, menus, users...). */
function folderino_usage_trusted_tables() {
	global $wpdb;
	return array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_taxonomy, $wpdb->termmeta, $wpdb->usermeta, $wpdb->comments, $wpdb->commentmeta );
}

/**
 * Tables that hold history or logs, not what the site shows: old versions, backups, logs, caches, sessions.
 * A file named there is not in use, so these are skipped. Filter: folderino_usage_skip_table.
 */
function folderino_usage_skip_table( $table ) {
	global $wpdb;
	$short = strtolower( substr( $table, strlen( $wpdb->prefix ) ) );
	$words = preg_split( '/[^a-z0-9]+/', $short );
	$bad   = array( 'log', 'logs', 'logger', 'logging', 'hits', 'session', 'sessions', 'stats', 'statistics', 'cache', 'cached', '404', '404s', 'audit', 'activity', 'activities', 'visits', 'visitors', 'queue', 'journal', 'version', 'versions', 'backup', 'backups', 'snapshot', 'snapshots', 'revision', 'revisions', 'history', 'histories', 'token', 'tokens', 'lookup', 'claims', 'migrations', 'expiring', 'indexable', 'oauth', 'transient', 'transients', 'actionscheduler', 'events', 'analytics', 'tracking', 'trash', 'deleted' );
	$skip  = (bool) array_intersect( $words, $bad ) || 0 === strpos( $short, 'wf' );
	return (bool) apply_filters( 'folderino_usage_skip_table', $skip, $table );
}

/** Every table of this site with the columns that can hold a file name or an attachment ID. */
function folderino_usage_table_list() {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	$names   = array_merge( folderino_usage_trusted_tables(), array( $wpdb->options ) );
	$network = array( $wpdb->users, $wpdb->terms, $wpdb->term_relationships, $wpdb->base_prefix . 'blogs', $wpdb->base_prefix . 'blogmeta', $wpdb->base_prefix . 'site', $wpdb->base_prefix . 'sitemeta', $wpdb->base_prefix . 'signups', $wpdb->base_prefix . 'registration_log' );
	$all     = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
	$others  = array();
	foreach ( (array) $all as $t ) {
		if ( in_array( $t, $names, true ) || in_array( $t, $network, true ) ) {
			continue;
		}
		if ( is_multisite() && preg_match( '#^' . preg_quote( $wpdb->prefix, '#' ) . '[0-9]+_#', $t ) ) {
			continue; // Another site of the network.
		}
		if ( folderino_usage_skip_table( $t ) ) {
			continue;
		}
		$others[] = $t;
	}
	sort( $others );
	$list = array();
	foreach ( array_merge( $names, $others ) as $t ) {
		$cols = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $t ) );
		if ( ! $cols ) {
			continue;
		}
		$info = array(
			't'    => $t,
			'pk'   => '',
			'text' => array(),
			'ids'  => array(),
			'mk'   => '',
			'mv'   => '',
			'own'  => '',
		);
		$pri  = array();
		foreach ( $cols as $c ) {
			$type  = strtolower( $c->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$field = $c->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			if ( 'PRI' === $c->Key ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				$pri[] = $c;
			}
			if ( preg_match( '/(?:char|text|json|blob)/', $type ) ) {
				if ( 'guid' === $field || ( preg_match( '/char\(([0-9]+)\)/', $type, $len ) && (int) $len[1] < 5 ) ) {
					continue;
				}
				$info['text'][] = $field;
				if ( ! $info['mk'] && preg_match( '/^(?:[a-z_]*meta_key|option_name|key|setting_name|name)$/i', $field ) ) {
					$info['mk'] = $field;
				}
				if ( ! $info['mv'] && preg_match( '/^(?:[a-z_]*meta_value|option_value|value|setting_value)$/i', $field ) ) {
					$info['mv'] = $field;
				}
			} elseif ( false !== strpos( $type, 'int' ) && 'PRI' !== $c->Key ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				if ( folderino_usage_hot( $field ) ) {
					$info['ids'][] = $field;
				}
				if ( ! $info['own'] && preg_match( '/_id$/i', $field ) ) {
					$info['own'] = $field;
				}
			}
		}
		if ( 1 === count( $pri ) && false !== strpos( strtolower( $pri[0]->Type ), 'int' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$info['pk'] = $pri[0]->Field; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
		if ( ! $info['mk'] || ! $info['mv'] ) {
			$info['mk'] = '';
			$info['mv'] = '';
		}
		if ( ! $info['text'] && ! $info['ids'] ) {
			continue;
		}
		$info['max'] = $info['pk'] ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(%i) FROM %i', $info['pk'], $t ) ) : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t ) );
		if ( $info['max'] < 1 ) {
			continue;
		}
		$list[] = $info;
	}
	// phpcs:enable
	return $list;
}

/**
 * Text files of the active theme (and its parent theme) and the uploads folder that can hold file URLs,
 * such as a background image in style.css, a hard-coded image in a template, or CSS that a page builder wrote.
 * Theme files come first and are marked with "t|".
 */
function folderino_usage_text_files() {
	$files = array();
	$sets  = array();
	foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $root ) {
		$sets[] = array( 't|', $root, '#[.](?:css|scss|less|php|html|json|js)$#i' );
	}
	$up     = wp_get_upload_dir();
	$sets[] = array( 'u|', $up['basedir'], '#[.](?:css|json|js|html?)$#i' );
	foreach ( $sets as $set ) {
		list( $tag, $root, $ext ) = $set;
		if ( ! $root || ! is_dir( $root ) ) {
			continue;
		}
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		} catch ( Exception $e ) {
			continue;
		}
		$n = 0;
		foreach ( $it as $file ) {
			if ( ++$n > 300000 ) {
				break;
			}
			$path = wp_normalize_path( $file->getPathname() );
			if ( ! preg_match( $ext, $path ) || ! $file->isFile() || $file->getSize() > 2 * MB_IN_BYTES ) {
				continue;
			}
			if ( preg_match( '#/(?:node_modules|vendor|[.]git|backups?|logs?|wflogs|updraft|ai1wm-backups|folderino-dev-backups)/#i', $path ) ) {
				continue;
			}
			$files[] = $tag . $path;
			if ( count( $files ) >= 8000 ) {
				break 2;
			}
		}
	}
	return $files;
}

/** The public pages the scan opens: the home page, then pages, then the newest posts. Filter: folderino_usage_render_urls. */
function folderino_usage_render_urls() {
	global $wpdb;
	$urls  = array( home_url( '/' ) );
	$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	if ( $types ) {
		$limit = (int) apply_filters( 'folderino_usage_render_limit', 150 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") ORDER BY ( post_type = 'page' ) DESC, post_modified_gmt DESC LIMIT %d", array_merge( $types, array( max( 0, $limit ) ) ) ) );
		foreach ( (array) $ids as $id ) {
			$urls[] = get_permalink( (int) $id );
		}
		foreach ( $types as $type ) {
			$link = get_post_type_archive_link( $type );
			if ( $link ) {
				$urls[] = $link;
			}
		}
	}
	$terms = get_terms(
		array(
			'taxonomy'   => array_values( array_diff( get_taxonomies( array( 'public' => true ) ), array( FOLDERINO_TAX, 'post_format' ) ) ),
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => 20,
			'hide_empty' => true,
		)
	);
	foreach ( is_array( $terms ) ? $terms : array() as $term ) {
		$link = get_term_link( $term );
		if ( is_string( $link ) ) {
			$urls[] = $link;
		}
	}
	$urls[] = home_url( '/folderino-check-404-' . wp_generate_password( 6, false, false ) . '/' );
	$urls   = array_values( array_unique( array_filter( $urls, 'is_string' ) ) );
	return array_values( (array) apply_filters( 'folderino_usage_render_urls', $urls ) );
}

/** Start a scan: list every attachment once, so batches can look files up fast. */
function folderino_usage_begin() {
	global $wpdb;
	wp_raise_memory_limit( 'admin' );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$rows = $wpdb->get_results(
		"SELECT p.ID, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' WHERE p.post_type = 'attachment' AND p.post_status IN ('inherit','private')",
		ARRAY_N
	);
	// phpcs:enable
	$map   = array();
	$names = array();
	$ids   = array();
	$exts  = array();
	foreach ( (array) $rows as $row ) {
		$id         = (int) $row[0];
		$ids[ $id ] = 1;
		$key        = folderino_usage_key( $row[1], true );
		if ( '' === $key ) {
			continue;
		}
		$map[ $key ]      = $id;
		$names[ basename( $key ) ][] = $id;
		if ( preg_match( '#[.]([a-z0-9]{2,5})$#', strtolower( $row[1] ), $e ) ) {
			$exts[ $e[1] ] = 1;
		}
	}
	// Images can also be shown in other formats than the original (optimizers make webp and avif copies).
	if ( array_intersect_key( $exts, array_flip( array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ) ) ) ) {
		$exts += array_fill_keys( array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ), 1 );
	}
	$exts = array_keys( $exts );
	usort(
		$exts,
		function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		}
	);
	update_option(
		'folderino_scan_map',
		array(
			'map'    => $map,
			'names'  => $names,
			'ids'    => $ids,
			'total'  => count( $ids ),
			'ext'    => implode( '|', array_map( 'preg_quote', $exts ) ),
			'tables' => folderino_usage_table_list(),
			'files'  => folderino_usage_text_files(),
			'urls'   => folderino_usage_render_urls(),
		),
		false
	);
	delete_option( 'folderino_scan_pending' );
	$state = array(
		'token'   => wp_generate_password( 12, false, false ),
		'started' => gmdate( 'Y-m-d H:i:s' ),
		'phase'   => 'tables',
		'ti'      => 0,
		'cursor'  => 0,
		'touched' => time(),
		'css'     => array(),
		'seen'    => array(),
		'render'  => '',
		'skipped' => array(),
	);
	update_option( 'folderino_scan_state', $state, false );
	return $state;
}

/* ---------- 3b. One batch ---------- */

/** A meta key or setting name that can never point to a file in use. */
function folderino_usage_skip_key( $table, $key ) {
	global $wpdb;
	if ( $table === $wpdb->options ) {
		return 0 === strpos( $key, '_transient_' ) || 0 === strpos( $key, '_site_transient_' ) || 0 === strpos( $key, 'folderino_scan' ) || in_array( $key, array( 'cron', 'rewrite_rules', 'recently_edited' ), true );
	}
	return in_array( $key, array( '_edit_lock', '_edit_last', '_wp_page_template', '_wp_old_slug', '_wp_old_date', '_folderino_scan', '_folderino_used_in', '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_encloseme', '_pingme', 'session_tokens' ), true );
}

/** Where a database row is shown: p12 (post), t5 (term), u1 (user), c9 (comment), o:name (setting), d:table. */
function folderino_usage_source( $info, $r ) {
	global $wpdb;
	$t = $info['t'];
	if ( $t === $wpdb->posts ) {
		return 'p' . (int) $r['ID'];
	}
	if ( $t === $wpdb->postmeta ) {
		return 'p' . (int) $r['post_id'];
	}
	if ( $t === $wpdb->comments ) {
		return 'p' . (int) $r['comment_post_ID'];
	}
	if ( $t === $wpdb->termmeta || $t === $wpdb->term_taxonomy ) {
		return 't' . (int) $r['term_id'];
	}
	if ( $t === $wpdb->usermeta ) {
		return 'u' . (int) $r['user_id'];
	}
	if ( $t === $wpdb->commentmeta ) {
		return 'c' . (int) $r['comment_id'];
	}
	if ( $t === $wpdb->options ) {
		return 'o:' . $r['option_name'];
	}
	return 'd:' . $t;
}

/** One slice of one table. Fills $hits and returns true at the end of the table. */
function folderino_usage_table_batch( &$state, $info, $maps, &$hits ) {
	global $wpdb;
	$t      = $info['t'];
	$pk     = $info['pk'];
	$cursor = (int) $state['cursor'];
	$step   = ( $t === $wpdb->posts ) ? 100 : 500;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	if ( $pk ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %d AND %i <= %d', $t, $pk, $cursor, $pk, $cursor + $step ), ARRAY_A );
		$end  = ( $cursor + $step ) >= (int) $info['max'];
	} else {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d, %d', $t, $cursor, $step ), ARRAY_A );
		$end  = count( (array) $rows ) < $step;
	}
	$state['cursor'] = $cursor + $step;

	$trusted = in_array( $t, folderino_usage_trusted_tables(), true );
	$skip_pt = array( 'attachment', 'revision', 'customize_changeset', 'oembed_cache', 'user_request' );
	$skip_ps = array( 'trash', 'auto-draft', 'inherit' );

	// Meta and comments of attachments, revisions or trashed posts do not count.
	$owner_ok = null;
	if ( ( $t === $wpdb->postmeta || $t === $wpdb->comments ) && $rows ) {
		$owners   = array_unique( array_map( 'intval', wp_list_pluck( $rows, $info['own'] ) ) );
		$owner_ok = array();
		if ( $owners ) {
			$prow = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_status FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, count( $owners ), '%d' ) ) . ')', array_values( $owners ) ) );
			foreach ( (array) $prow as $p ) {
				$owner_ok[ (int) $p->ID ] = ! in_array( $p->post_type, $skip_pt, true ) && ( ! in_array( $p->post_status, $skip_ps, true ) || 'nav_menu_item' === $p->post_type );
			}
		}
	}
	// phpcs:enable

	$acf = array();
	foreach ( (array) $rows as $r ) {
		if ( $t === $wpdb->posts && ( in_array( $r['post_type'], $skip_pt, true ) || in_array( $r['post_status'], array( 'trash', 'auto-draft' ), true ) ) ) {
			continue;
		}
		if ( null !== $owner_ok && empty( $owner_ok[ (int) $r[ $info['own'] ] ] ) ) {
			continue;
		}
		if ( ! $trusted && array_intersect( array_map( 'strval', $r ), array( 'attachment', 'post_attachment', 'wp_attachment' ) ) ) {
			continue; // A row about a media file itself (an SEO index, a translation link...), not a use of it.
		}
		$mkey = $info['mk'] ? (string) $r[ $info['mk'] ] : '';
		if ( '' !== $mkey && folderino_usage_skip_key( $t, $mkey ) ) {
			continue;
		}
		$found = array();
		foreach ( $info['text'] as $c ) {
			if ( $c === $info['mk'] || null === $r[ $c ] || '' === $r[ $c ] ) {
				continue;
			}
			$val   = (string) $r[ $c ];
			$found = array_merge( $found, folderino_usage_extract( $val, $maps, 'all', ( $c === $info['mv'] ) ? $mkey : $c ) );
			// ACF and similar: a plain number under a normal key counts when the "_key" => "field_..." partner exists.
			if ( $c === $info['mv'] && $info['own'] && '' !== $mkey && '_' !== $mkey[0] && ! folderino_usage_hot( $mkey ) && ( 'a:' === substr( $val, 0, 2 ) || preg_match( '/^[0-9]{1,9}(,[0-9]{1,9})*$/', $val ) ) ) {
				$acf[] = array( (int) $r[ $info['own'] ], $mkey, $val, folderino_usage_source( $info, $r ) );
			}
		}
		foreach ( $info['ids'] as $c ) {
			$n = (int) $r[ $c ];
			if ( $n > 0 && isset( $maps['ids'][ $n ] ) ) {
				$found[] = $n;
			}
		}
		$found = array_unique( $found );
		// One row that lists almost every file is a list of the library (an optimizer, an index), not a use.
		if ( $t !== $wpdb->posts && $t !== $wpdb->postmeta && count( $found ) >= 20 && count( $found ) > 0.6 * max( 1, (int) $maps['total'] ) ) {
			continue;
		}
		if ( $found ) {
			$src = folderino_usage_source( $info, $r );
			foreach ( $found as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
		}
	}

	if ( $acf ) {
		$owners = array();
		$keys   = array();
		foreach ( $acf as $c ) {
			$owners[ $c[0] ]     = 1;
			$keys[ '_' . $c[1] ] = 1;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		$refs = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS o, %i AS k FROM %i WHERE %i LIKE %s AND %i IN (' . implode( ',', array_fill( 0, count( $owners ), '%d' ) ) . ') AND %i IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', array_merge( array( $info['own'], $info['mk'], $t, $info['mv'], $wpdb->esc_like( 'field_' ) . '%', $info['own'] ), array_keys( $owners ), array( $info['mk'] ), array_keys( $keys ) ) ) );
		$ok   = array();
		foreach ( (array) $refs as $ref ) {
			$ok[ $ref->o . '|' . $ref->k ] = 1;
		}
		foreach ( $acf as $c ) {
			if ( isset( $ok[ $c[0] . '|_' . $c[1] ] ) ) {
				foreach ( folderino_usage_ints( $c[2] ) as $id ) {
					if ( isset( $maps['ids'][ $id ] ) ) {
						$hits[ $id ][ $c[3] ] = 1;
					}
				}
			}
		}
	}
	return $end;
}

/** Fetch a page or style sheet of this site. Returns the body, or null. */
function folderino_usage_fetch( $url, &$state ) {
	$args = array(
		'timeout'             => 8,
		'redirection'         => 3,
		'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests.
		'limit_response_size' => 3 * MB_IN_BYTES,
		'headers'             => array( 'Cache-Control' => 'no-cache' ),
	);
	$cookie = ( defined( 'LOGGED_IN_COOKIE' ) && isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) ? sanitize_text_field( wp_unslash( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) : '';
	if ( ! empty( $state['cookies'] ) && '' !== $cookie ) {
		$args['cookies'] = array( LOGGED_IN_COOKIE => $cookie );
	}
	$res  = wp_remote_get( $url, $args );
	$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
	// A site that hides itself from visitors (maintenance mode, coming soon): look as the signed-in user instead.
	if ( ( 0 === $code || $code >= 400 ) && 404 !== $code && empty( $state['cookies'] ) && 'ok' !== $state['render'] && '' !== $cookie ) {
		$state['cookies'] = 1;
		$args['cookies']  = array( LOGGED_IN_COOKIE => $cookie );
		$res              = wp_remote_get( $url, $args );
		$code             = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
	}
	if ( 0 === $code || ( $code >= 400 && 404 !== $code ) ) {
		return null;
	}
	return (string) wp_remote_retrieve_body( $res );
}

/** Style sheets of this site that a page loads. */
function folderino_usage_css_links( $html, $base ) {
	$out = array();
	if ( preg_match_all( '#<link[^>]+>#i', $html, $m ) ) {
		foreach ( $m[0] as $tag ) {
			if ( preg_match( '#rel=["\']?[^"\'>]*stylesheet#i', $tag ) && preg_match( '#href=["\']?([^"\'[:space:]>]+)#i', $tag, $h ) ) {
				$out[] = html_entity_decode( $h[1], ENT_QUOTES );
			}
		}
	}
	if ( preg_match_all( '#@import[[:space:]]+(?:url[(])?["\']?([^"\')[:space:];]+)#i', $html, $m ) ) {
		$out = array_merge( $out, $m[1] );
	}
	$home  = wp_parse_url( home_url(), PHP_URL_HOST );
	$cont  = wp_parse_url( content_url(), PHP_URL_HOST );
	$local = array();
	foreach ( $out as $url ) {
		$url  = WP_Http::make_absolute_url( $url, $base );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ( $host === $home || $host === $cont ) && ! preg_match( '#/wp-(?:includes|admin)/#', $url ) ) {
			$local[] = $url;
		}
	}
	return $local;
}

/** Make url(...) in a style sheet absolute, so relative paths can be matched. */
function folderino_usage_css_absolute( $css, $base ) {
	return preg_replace_callback(
		'#url[(][[:space:]]*["\']?([^"\')]+)#i',
		function ( $m ) use ( $base ) {
			return 'url(' . ( 0 === strpos( $m[1], 'data:' ) ? '' : WP_Http::make_absolute_url( trim( $m[1] ), $base ) );
		},
		$css
	);
}

/** Run one batch of the current phase. Returns the new state. */
function folderino_usage_batch( $state ) {
	$maps = get_option( 'folderino_scan_map' );
	if ( ! is_array( $maps ) || ! isset( $maps['map'], $maps['ids'] ) ) {
		$state['phase'] = 'done';
		return $state;
	}
	$hits = array();

	if ( 'tables' === $state['phase'] ) {
		$list = isset( $maps['tables'] ) ? (array) $maps['tables'] : array();
		$ti   = (int) $state['ti'];
		if ( ! isset( $list[ $ti ] ) ) {
			$state['phase']  = 'files';
			$state['cursor'] = 0;
			return $state;
		}
		$info    = $list[ $ti ];
		$trusted = in_array( $info['t'], folderino_usage_trusted_tables(), true ) || $GLOBALS['wpdb']->options === $info['t'];
		$end     = folderino_usage_table_batch( $state, $info, $maps, $hits );
		if ( ! $trusted ) {
			// Plugin tables: wait until the whole table is read. A table that names almost every file is a list, not a use.
			$pending = get_option( 'folderino_scan_pending', array() );
			$pending = is_array( $pending ) ? $pending : array();
			foreach ( $hits as $id => $src ) {
				$pending[ $id ] = 1;
			}
			$hits = array();
			if ( $end ) {
				if ( count( $pending ) >= 20 && count( $pending ) > 0.6 * max( 1, (int) $maps['total'] ) ) {
					$state['skipped'][] = $info['t'];
				} else {
					foreach ( array_keys( $pending ) as $id ) {
						$hits[ $id ][ 'd:' . $info['t'] ] = 1;
					}
				}
				delete_option( 'folderino_scan_pending' );
			} else {
				update_option( 'folderino_scan_pending', $pending, false );
			}
		}
		if ( $end ) {
			$state['ti']     = $ti + 1;
			$state['cursor'] = 0;
		}
	} elseif ( 'files' === $state['phase'] ) {
		$files  = isset( $maps['files'] ) ? (array) $maps['files'] : array();
		$cursor = (int) $state['cursor'];
		$slice  = array_slice( $files, $cursor, 25 );
		if ( ! $slice ) {
			$state['phase']  = 'render';
			$state['cursor'] = 0;
			return $state;
		}
		$state['cursor'] = $cursor + count( $slice );
		$themes          = trailingslashit( wp_normalize_path( get_theme_root() ) );
		$content         = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		foreach ( $slice as $entry ) {
			$tag  = substr( $entry, 0, 2 );
			$path = substr( $entry, 2 );
			$text = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( '' === $text ) {
				continue;
			}
			$found = folderino_usage_extract( $text, $maps, 'file' );
			if ( ! $found ) {
				continue;
			}
			if ( 't|' === $tag ) {
				$src = 'f:' . ( 0 === strpos( $path, $themes ) ? substr( $path, strlen( $themes ) ) : basename( $path ) );
			} else {
				if ( count( $found ) >= 20 && count( $found ) > 0.6 * max( 1, (int) $maps['total'] ) ) {
					continue; // An export or a list of the library.
				}
				$src = 'g:' . ( 0 === strpos( $path, $content ) ? substr( $path, strlen( $content ) ) : basename( $path ) );
			}
			foreach ( $found as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
		}
	} elseif ( 'render' === $state['phase'] ) {
		$urls = isset( $maps['urls'] ) ? (array) $maps['urls'] : array();
		$i    = (int) $state['cursor'];
		if ( 'failed' === $state['render'] ) {
			$state['phase'] = 'done';
			return $state;
		}
		if ( ! empty( $state['css'] ) ) {
			$url  = array_shift( $state['css'] );
			$kind = 'css';
		} elseif ( isset( $urls[ $i ] ) ) {
			$url             = $urls[ $i ];
			$kind            = 'page';
			$state['cursor'] = $i + 1;
		} else {
			$state['phase'] = 'done';
			return $state;
		}
		$body = folderino_usage_fetch( $url, $state );
		if ( null === $body ) {
			if ( 'page' === $kind && 0 === $i ) {
				$state['render'] = 'failed'; // The site can not open its own pages (a firewall or a password). The database scan still counts.
			}
			return $state;
		}
		if ( 'page' === $kind ) {
			$state['render'] = 'ok';
			foreach ( folderino_usage_css_links( $body, $url ) as $css ) {
				$h = substr( md5( $css ), 0, 12 );
				if ( ! isset( $state['seen'][ $h ] ) && count( $state['seen'] ) < 80 ) {
					$state['seen'][ $h ] = 1;
					$state['css'][]      = $css;
				}
			}
		}
		$body  = folderino_usage_css_absolute( $body, $url );
		$found = folderino_usage_extract( $body, $maps, 'html' );
		if ( $found && ! ( count( $found ) >= 20 && count( $found ) > 0.6 * max( 1, (int) $maps['total'] ) ) ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$qs   = (string) wp_parse_url( $url, PHP_URL_QUERY );
			$src  = 'r:' . ( '' !== $path ? $path : '/' ) . ( '' !== $qs ? '?' . $qs : '' );
			foreach ( $found as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
		}
	} else {
		$state['phase'] = 'done';
	}

	folderino_usage_flush( $state['token'], $hits );
	return $state;
}

/** Stamp the used files with the scan token and remember where they are used (max 20 places). */
function folderino_usage_flush( $token, $hits ) {
	foreach ( $hits as $att => $sources ) {
		$att     = (int) $att;
		$current = get_post_meta( $att, '_folderino_scan', true );
		if ( $current !== $token ) {
			update_post_meta( $att, '_folderino_scan', $token );
			$list = array();
		} else {
			$list = get_post_meta( $att, '_folderino_used_in', true );
			$list = is_array( $list ) ? $list : array();
		}
		$list = array_slice( array_values( array_unique( array_merge( $list, array_map( 'strval', array_keys( $sources ) ) ) ) ), 0, 20 );
		update_post_meta( $att, '_folderino_used_in', $list );
	}
}

function folderino_usage_percent( $state ) {
	$maps = get_option( 'folderino_scan_map' );
	$c    = (int) $state['cursor'];
	switch ( $state['phase'] ) {
		case 'tables':
			$list = ( is_array( $maps ) && isset( $maps['tables'] ) ) ? (array) $maps['tables'] : array();
			$ti   = (int) $state['ti'];
			$part = isset( $list[ $ti ] ) ? min( 1, $c / max( 1, (int) $list[ $ti ]['max'] ) ) : 0;
			return (int) round( 60 * min( 1, ( $ti + $part ) / max( 1, count( $list ) ) ) );
		case 'files':
			$total = ( is_array( $maps ) && isset( $maps['files'] ) ) ? count( (array) $maps['files'] ) : 0;
			return 60 + (int) round( 10 * min( 1, $c / max( 1, $total ) ) );
		case 'render':
			$total = ( is_array( $maps ) && isset( $maps['urls'] ) ) ? count( (array) $maps['urls'] ) : 0;
			return 70 + (int) round( 29 * min( 1, $c / max( 1, $total ) ) );
	}
	return 100;
}

/**
 * Run the scan for a few seconds. $start begins a new scan (or joins one that is already running).
 * Returns array( done, percent ) and, when done, the usage counts.
 */
function folderino_usage_run_step( $start ) {
	wp_raise_memory_limit( 'admin' );
	$state = get_option( 'folderino_scan_state' );
	if ( $start && ( ! is_array( $state ) || ( time() - (int) $state['touched'] ) > 30 ) ) {
		$state = folderino_usage_begin();
	}
	if ( ! is_array( $state ) ) {
		// Another tab finished the scan in the meantime.
		return array(
			'done'    => true,
			'percent' => 100,
			'usage'   => folderino_usage_status(),
		);
	}
	$t0 = microtime( true );
	do {
		$state = folderino_usage_batch( $state );
	} while ( 'done' !== $state['phase'] && ( microtime( true ) - $t0 ) < 3 );
	$state['touched'] = time();
	if ( 'done' === $state['phase'] ) {
		update_option(
			'folderino_scan_done',
			array(
				'token'   => $state['token'],
				'time'    => $state['started'],
				'render'  => $state['render'],
				'skipped' => $state['skipped'],
			),
			false
		);
		delete_option( 'folderino_scan_state' );
		delete_option( 'folderino_scan_map' );
		delete_option( 'folderino_scan_pending' );
		return array(
			'done'    => true,
			'percent' => 100,
			'usage'   => folderino_usage_status(),
		);
	}
	update_option( 'folderino_scan_state', $state, false );
	return array(
		'done'    => false,
		'percent' => folderino_usage_percent( $state ),
	);
}

function folderino_ajax_usage_step() {
	folderino_ajax_guard();
	$start = ! empty( $_POST['start'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in folderino_ajax_guard().
	wp_send_json_success( folderino_usage_run_step( $start ) );
}

/* ==================================================================
 * 4. "USED IN" ON THE FILE DETAILS (media modal and attachment screen)
 * ================================================================== */

function folderino_usage_field( $fields, $post ) {
	$done = folderino_usage_done();
	if ( ! $done || ! current_user_can( 'upload_files' ) ) {
		return $fields;
	}
	$id    = (int) $post->ID;
	$items = array();
	if ( get_post_meta( $id, '_folderino_scan', true ) === $done['token'] ) {
		$list = get_post_meta( $id, '_folderino_used_in', true );
		foreach ( is_array( $list ) ? array_slice( $list, 0, 10 ) : array() as $src ) {
			if ( ! is_string( $src ) || '' === $src ) {
				continue;
			}
			$type = $src[0];
			$rest = substr( $src, 1 );
			if ( 'p' === $type && ctype_digit( $rest ) ) {
				$pid    = (int) $rest;
				$title  = get_the_title( $pid );
				$link   = get_edit_post_link( $pid, 'raw' );
				$label  = ( '' !== $title ) ? $title : '#' . $pid;
				$text   = $link ? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>' : esc_html( $label );
				$status = get_post_status( $pid );
				$obj    = ( $status && ! in_array( $status, array( 'publish', 'inherit' ), true ) ) ? get_post_status_object( $status ) : null;
				if ( $obj ) {
					$text .= ' <span style="color:#646970">(' . esc_html( strtolower( $obj->label ) ) . ')</span>';
				}
				$items[] = $text;
			} elseif ( 't' === $type && ctype_digit( $rest ) ) {
				$term = get_term( (int) $rest );
				if ( $term && ! is_wp_error( $term ) ) {
					$tax     = get_taxonomy( $term->taxonomy );
					$label   = ( $tax ? $tax->labels->singular_name . ': ' : '' ) . $term->name;
					$link    = get_edit_term_link( $term, $term->taxonomy );
					$items[] = $link ? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>' : esc_html( $label );
				}
			} elseif ( 'u' === $type && ctype_digit( $rest ) ) {
				$user = get_userdata( (int) $rest );
				if ( $user ) {
					/* translators: %s: user name */
					$label   = sprintf( __( 'User profile: %s', 'folderino' ), $user->display_name );
					$link    = get_edit_user_link( $user->ID );
					$items[] = $link ? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>' : esc_html( $label );
				}
			} elseif ( 'c' === $type && ctype_digit( $rest ) ) {
				/* translators: %d: comment ID */
				$items[] = '<a href="' . esc_url( admin_url( 'comment.php?action=editcomment&c=' . (int) $rest ) ) . '" target="_blank" rel="noopener">' . esc_html( sprintf( __( 'Comment #%d', 'folderino' ), (int) $rest ) ) . '</a>';
			} elseif ( 0 === strpos( $src, 'f:' ) ) {
				/* translators: %s: theme file path, like my-theme/style.css */
				$items[] = esc_html( sprintf( __( 'Theme file: %s', 'folderino' ), substr( $src, 2 ) ) );
			} elseif ( 0 === strpos( $src, 'g:' ) ) {
				/* translators: %s: file path, like uploads/my-builder/css/post-12.css */
				$items[] = esc_html( sprintf( __( 'File: %s', 'folderino' ), substr( $src, 2 ) ) );
			} elseif ( 0 === strpos( $src, 'o:' ) ) {
				/* translators: %s: option name */
				$items[] = esc_html( sprintf( __( 'Site setting: %s', 'folderino' ), substr( $src, 2 ) ) );
			} elseif ( 0 === strpos( $src, 'd:' ) ) {
				/* translators: %s: database table name */
				$items[] = esc_html( sprintf( __( 'Database table: %s', 'folderino' ), substr( $src, 2 ) ) );
			} elseif ( 0 === strpos( $src, 'r:' ) ) {
				$path = substr( $src, 2 );
				/* translators: %s: page address, like /about/ */
				$items[] = '<a href="' . esc_url( home_url( $path ) ) . '" target="_blank" rel="noopener">' . esc_html( sprintf( __( 'Seen on the site: %s', 'folderino' ), $path ) ) . '</a>';
			}
		}
	}

	$html = '<div style="max-width:420px;font-size:13px;line-height:1.5"><p style="margin:7px 0 6px">' . esc_html__( 'Used in', 'folderino' ) . '</p>';
	if ( $items ) {
		$html .= '<ul style="margin:0;padding:0;list-style:none">';
		foreach ( $items as $item ) {
			$html .= '<li style="display:flex;gap:8px;align-items:baseline;margin:0 0 4px;padding:0"><span aria-hidden="true">&bull;</span><span>' . $item . '</span></li>';
		}
		$html .= '</ul>';
	} else {
		$html .= esc_html__( 'No use found at the last check, so this file is probably unused. Check before you delete it.', 'folderino' );
	}

	$html .= '</div>';

	// The label is the plugin name, like other plugins do on this screen.
	$fields['folderino_usage'] = array(
		'label' => 'Folderino',
		'input' => 'html',
		'html'  => $html,
	);
	return $fields;
}
