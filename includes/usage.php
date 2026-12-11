<?php
/**
 * Folderino. Media usage: which files are used somewhere, and where.
 *
 * A scan reads posts, post meta, term meta, theme files and options in small batches, finds the files they use
 * (by file name, by attachment ID, and by ACF image fields) and stamps each used file
 * with the scan token. A file is "used" when its stamp matches the last finished scan.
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
	// Stale: something was saved or uploaded since the scan, or the scan is over a day old (options can change quietly).
	$out['stale'] = ( null !== $changed ) || ( time() - $started ) > DAY_IN_SECONDS;
	return $out;
}

function folderino_ajax_usage_status() {
	folderino_ajax_guard();
	wp_send_json_success( array( 'usage' => folderino_usage_status() ) );
}

/* ==================================================================
 * 3. THE SCAN (one small batch per request)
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
 */
function folderino_usage_key( $path, $strip_ext ) {
	$bs   = chr( 92 );
	$path = strtolower( ltrim( str_replace( $bs, '/', (string) $path ), '/' ) );
	if ( $strip_ext ) {
		$path = preg_replace( '#[.][a-z0-9]{2,5}$#', '', $path );
	}
	do {
		$new  = preg_replace( '#-(?:scaled|rotated|e[0-9]{10,}|[0-9]{1,5}x[0-9]{1,5})$#', '', $path );
		$done = ( $new === $path );
		$path = $new;
	} while ( ! $done );
	return $path;
}

/** Whole numbers inside a meta value: "12", "12,13" or a serialized array. */
function folderino_usage_ints( $value ) {
	$out = array();
	if ( ! is_string( $value ) || '' === $value ) {
		return $out;
	}
	if ( preg_match( '/^[0-9]+(,[0-9]+)*$/', $value ) ) {
		return array_map( 'intval', explode( ',', $value ) );
	}
	if ( is_serialized( $value ) ) {
		$data = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore
		if ( is_array( $data ) ) {
			array_walk_recursive(
				$data,
				function ( $v ) use ( &$out ) {
					if ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) {
						$out[] = (int) $v;
					}
				}
			);
		}
	}
	return $out;
}

/** Attachment IDs that a piece of text (content, meta value, option) uses. */
function folderino_usage_extract( $text, $maps, $names_only = false ) {
	$found = array();
	if ( ! is_string( $text ) || '' === $text ) {
		return $found;
	}
	$bs   = chr( 92 );
	$q    = chr( 39 );
	$text = str_replace( $bs . '/', '/', $text );
	$map  = $maps['map'];
	$ids  = $maps['ids'];
	$seg  = folderino_usage_segment();

	// 1. File names inside .../uploads/...
	if ( false !== stripos( $text, $seg . '/' ) ) {
		$pattern = '#' . preg_quote( $seg, '#' ) . '/([^[:space:]"' . $q . '<>(),;|' . $bs . $bs . ']+?)[.](?:jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|heic|pdf|docx?|xlsx?|pptx?|zip|mp3|m4a|wav|ogg|mp4|m4v|mov|webm)(?![A-Za-z0-9])#i';
		if ( preg_match_all( $pattern, $text, $m ) ) {
			foreach ( array_unique( $m[1] ) as $path ) {
				$key = folderino_usage_key( rawurldecode( $path ), false );
				if ( isset( $map[ $key ] ) ) {
					$found[ $map[ $key ] ] = $map[ $key ];
				}
			}
		}
	}

	if ( $names_only ) {
		return array_values( $found );
	}

	// 2. Attachment IDs: wp-image-12, "id":12, "mediaId":12, "id":"12", "ids":[1,2], ids="1,2".
	$candidates = array();
	if ( false !== strpos( $text, 'wp-image-' ) && preg_match_all( '#wp-image-([0-9]+)#', $text, $m ) ) {
		$candidates = array_merge( $candidates, $m[1] );
	}
	if ( preg_match_all( '#"(?:id|mediaId|attachment_id|attachmentId|image_id|imageId|bg_image_id)"[[:space:]]*:[[:space:]]*"?([0-9]{1,9})"?[[:space:]]*[,}\]]#', $text, $m ) ) {
		$candidates = array_merge( $candidates, $m[1] );
	}
	if ( preg_match_all( '#"ids"[[:space:]]*:[[:space:]]*\[([^\]]*)\]#', $text, $m ) ) {
		foreach ( $m[1] as $list ) {
			if ( preg_match_all( '#[0-9]+#', $list, $n ) ) {
				$candidates = array_merge( $candidates, $n[0] );
			}
		}
	}
	if ( preg_match_all( '#(?<![A-Za-z])ids=' . $bs . $bs . '?["' . $q . ']([0-9,[:space:]]+)#', $text, $m ) ) {
		foreach ( $m[1] as $list ) {
			if ( preg_match_all( '#[0-9]+#', $list, $n ) ) {
				$candidates = array_merge( $candidates, $n[0] );
			}
		}
	}
	foreach ( $candidates as $id ) {
		$id = (int) $id;
		if ( isset( $ids[ $id ] ) ) {
			$found[ $id ] = $id;
		}
	}
	return array_values( $found );
}

/**
 * Text files of the active theme (and its parent theme) that can hold file URLs,
 * such as a background image in style.css or a hard-coded image in a template.
 */
function folderino_usage_theme_files() {
	$files = array();
	$roots = array_unique( array( get_stylesheet_directory(), get_template_directory() ) );
	foreach ( $roots as $root ) {
		if ( ! $root || ! is_dir( $root ) ) {
			continue;
		}
		try {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		} catch ( Exception $e ) {
			continue;
		}
		foreach ( $it as $file ) {
			$path = wp_normalize_path( $file->getPathname() );
			if ( ! $file->isFile() || preg_match( '#/(?:node_modules|vendor|[.]git)/#', $path ) ) {
				continue;
			}
			if ( ! preg_match( '#[.](?:css|scss|less|php|html|json|js)$#i', $path ) || $file->getSize() > MB_IN_BYTES ) {
				continue;
			}
			$files[] = $path;
			if ( count( $files ) >= 3000 ) {
				break 2;
			}
		}
	}
	return $files;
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
	$map = array();
	$ids = array();
	foreach ( (array) $rows as $row ) {
		$ids[ (int) $row[0] ] = 1;
		$key = folderino_usage_key( $row[1], true );
		if ( '' !== $key ) {
			$map[ $key ] = (int) $row[0];
		}
	}
	update_option(
		'folderino_scan_map',
		array(
			'map'   => $map,
			'ids'   => $ids,
			'files' => folderino_usage_theme_files(),
		),
		false
	);
	$state = array(
		'token'     => wp_generate_password( 12, false, false ),
		'started'   => gmdate( 'Y-m-d H:i:s' ),
		'phase'     => 'posts',
		'cursor'    => 0,
		'touched'   => time(),
		'posts_max' => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ),
		'meta_max'  => (int) $wpdb->get_var( "SELECT MAX(meta_id) FROM {$wpdb->postmeta}" ),
		'terms_max' => (int) $wpdb->get_var( "SELECT MAX(meta_id) FROM {$wpdb->termmeta}" ),
		'opts_max'  => (int) $wpdb->get_var( "SELECT MAX(option_id) FROM {$wpdb->options}" ),
	);
	// phpcs:enable
	update_option( 'folderino_scan_state', $state, false );
	return $state;
}

/** Run one batch of the current phase. Returns the new state. */
function folderino_usage_batch( $state ) {
	global $wpdb;
	$maps = get_option( 'folderino_scan_map' );
	if ( ! is_array( $maps ) || ! isset( $maps['map'], $maps['ids'] ) ) {
		$maps = array(
			'map' => array(),
			'ids' => array(),
		);
	}
	$hits   = array();
	$cursor = (int) $state['cursor'];
	$like   = '%' . $wpdb->esc_like( folderino_usage_segment() ) . '%';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
	if ( 'posts' === $state['phase'] ) {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND post_type NOT IN ('attachment','revision','nav_menu_item','customize_changeset','oembed_cache') AND post_status NOT IN ('trash','auto-draft') ORDER BY ID ASC LIMIT 100",
				$cursor
			)
		);
		if ( ! $rows ) {
			$state['phase']  = 'meta';
			$state['cursor'] = 0;
		}
		foreach ( (array) $rows as $row ) {
			$state['cursor'] = (int) $row->ID;
			foreach ( folderino_usage_extract( $row->post_content . "\n" . $row->post_excerpt, $maps ) as $id ) {
				$hits[ $id ][ 'p' . $row->ID ] = 1;
			}
		}
	} elseif ( 'meta' === $state['phase'] ) {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_id > %d AND p.post_type NOT IN ('attachment','revision','nav_menu_item','customize_changeset','oembed_cache') AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_key NOT IN ('_edit_lock','_edit_last','_wp_page_template','_wp_old_slug','_folderino_scan','_folderino_used_in') AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_key IN ('_thumbnail_id','_product_image_gallery') OR ( LEFT(m.meta_key,1) <> '_' AND ( m.meta_value LIKE %s OR m.meta_value REGEXP '^[0-9]+(,[0-9]+)*$' ) ) ) ORDER BY m.meta_id ASC LIMIT 60",
				$cursor,
				$like,
				'%' . $wpdb->esc_like( '"id"' ) . '%',
				'%' . $wpdb->esc_like( '"ids"' ) . '%',
				'%' . $wpdb->esc_like( 'wp-image-' ) . '%',
				'a:%'
			)
		);
		if ( ! $rows ) {
			$state['phase']  = 'terms';
			$state['cursor'] = 0;
		}
		$cands = array();
		foreach ( (array) $rows as $row ) {
			$state['cursor'] = (int) $row->meta_id;
			$src             = 'p' . (int) $row->post_id;
			$key             = (string) $row->meta_key;
			$val             = (string) $row->meta_value;
			if ( '_thumbnail_id' === $key || '_product_image_gallery' === $key ) {
				foreach ( folderino_usage_ints( $val ) as $id ) {
					if ( isset( $maps['ids'][ $id ] ) ) {
						$hits[ $id ][ $src ] = 1;
					}
				}
				continue;
			}
			foreach ( folderino_usage_extract( $val, $maps ) as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
			if ( '' !== $key && '_' !== $key[0] && ( 'a:' === substr( $val, 0, 2 ) || preg_match( '/^[0-9]+(,[0-9]+)*$/', $val ) ) ) {
				$cands[] = array( (int) $row->post_id, $key, $val );
			}
		}
		// Image fields from ACF: a value counts only when the post also stores the "field_..." reference for that key.
		if ( $cands ) {
			$cpost = array();
			$ckeys = array();
			foreach ( $cands as $c ) {
				$cpost[ $c[0] ]        = 1;
				$ckeys[ '_' . $c[1] ] = 1;
			}
			$args = array_merge( array( $wpdb->esc_like( 'field_' ) . '%' ), array_keys( $ckeys ) );
			$refs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key FROM {$wpdb->postmeta} WHERE meta_value LIKE %s AND post_id IN (" . implode( ',', array_map( 'intval', array_keys( $cpost ) ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $ckeys ), '%s' ) ) . ')',
					$args
				)
			);
			$ok = array();
			foreach ( (array) $refs as $r ) {
				$ok[ $r->post_id . '|' . $r->meta_key ] = 1;
			}
			foreach ( $cands as $c ) {
				if ( isset( $ok[ $c[0] . '|_' . $c[1] ] ) ) {
					foreach ( folderino_usage_ints( $c[2] ) as $id ) {
						if ( isset( $maps['ids'][ $id ] ) ) {
							$hits[ $id ][ 'p' . $c[0] ] = 1;
						}
					}
				}
			}
		}
	} elseif ( 'terms' === $state['phase'] ) {
		// Term meta: category and tag images (WooCommerce thumbnail_id, ACF image fields on terms, URLs).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE meta_id > %d AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_key = 'thumbnail_id' OR ( LEFT(meta_key,1) <> '_' AND ( meta_value LIKE %s OR meta_value REGEXP '^[0-9]+(,[0-9]+)*$' ) ) ) ORDER BY meta_id ASC LIMIT 100",
				$cursor,
				$like,
				'%' . $wpdb->esc_like( '"id"' ) . '%',
				'a:%'
			)
		);
		if ( ! $rows ) {
			$state['phase']  = 'files';
			$state['cursor'] = 0;
		}
		$cands = array();
		foreach ( (array) $rows as $row ) {
			$state['cursor'] = (int) $row->meta_id;
			$src             = 't' . (int) $row->term_id;
			$key             = (string) $row->meta_key;
			$val             = (string) $row->meta_value;
			if ( 'thumbnail_id' === $key ) {
				$id = (int) $val;
				if ( isset( $maps['ids'][ $id ] ) ) {
					$hits[ $id ][ $src ] = 1;
				}
				continue;
			}
			foreach ( folderino_usage_extract( $val, $maps ) as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
			if ( '' !== $key && '_' !== $key[0] && ( 'a:' === substr( $val, 0, 2 ) || preg_match( '/^[0-9]+(,[0-9]+)*$/', $val ) ) ) {
				$cands[] = array( (int) $row->term_id, $key, $val );
			}
		}
		// Same ACF rule as for posts: a number counts only when the term stores the "field_..." reference for that key.
		if ( $cands ) {
			$cterm = array();
			$ckeys = array();
			foreach ( $cands as $c ) {
				$cterm[ $c[0] ]        = 1;
				$ckeys[ '_' . $c[1] ] = 1;
			}
			$args = array_merge( array( $wpdb->esc_like( 'field_' ) . '%' ), array_keys( $ckeys ) );
			$refs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT term_id, meta_key FROM {$wpdb->termmeta} WHERE meta_value LIKE %s AND term_id IN (" . implode( ',', array_map( 'intval', array_keys( $cterm ) ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $ckeys ), '%s' ) ) . ')',
					$args
				)
			);
			$ok = array();
			foreach ( (array) $refs as $r ) {
				$ok[ $r->term_id . '|' . $r->meta_key ] = 1;
			}
			foreach ( $cands as $c ) {
				if ( isset( $ok[ $c[0] . '|_' . $c[1] ] ) ) {
					foreach ( folderino_usage_ints( $c[2] ) as $id ) {
						if ( isset( $maps['ids'][ $id ] ) ) {
							$hits[ $id ][ 't' . $c[0] ] = 1;
						}
					}
				}
			}
		}
	} elseif ( 'files' === $state['phase'] ) {
		// Theme files: only real file URLs count here, never bare numbers.
		$files = ( isset( $maps['files'] ) && is_array( $maps['files'] ) ) ? $maps['files'] : array();
		$slice = array_slice( $files, $cursor, 25 );
		if ( ! $slice ) {
			$state['phase']  = 'options';
			$state['cursor'] = 0;
		} else {
			$state['cursor'] = $cursor + count( $slice );
		}
		$root = trailingslashit( wp_normalize_path( get_theme_root() ) );
		$seg  = folderino_usage_segment() . '/';
		foreach ( $slice as $path ) {
			$text = is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( '' === $text || false === stripos( $text, $seg ) ) {
				continue;
			}
			$src = 'f:' . ( 0 === strpos( $path, $root ) ? substr( $path, strlen( $root ) ) : basename( $path ) );
			foreach ( folderino_usage_extract( $text, $maps, true ) as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
		}
	} else {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id > %d AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN ('cron','rewrite_rules') AND ( option_value LIKE %s OR option_value LIKE %s OR option_name IN ('site_icon','site_logo') OR option_name LIKE %s ) ORDER BY option_id ASC LIMIT 100",
				$cursor,
				$wpdb->esc_like( '_transient_' ) . '%',
				$wpdb->esc_like( '_site_transient_' ) . '%',
				$wpdb->esc_like( 'folderino_scan' ) . '%',
				$like,
				'%' . $wpdb->esc_like( '"id"' ) . '%',
				$wpdb->esc_like( 'theme_mods_' ) . '%'
			)
		);
		if ( ! $rows ) {
			$state['phase'] = 'done';
		}
		foreach ( (array) $rows as $row ) {
			$state['cursor'] = (int) $row->option_id;
			$src             = 'o:' . $row->option_name;
			$val             = (string) $row->option_value;
			if ( 'site_icon' === $row->option_name || 'site_logo' === $row->option_name ) {
				$id = (int) $val;
				if ( isset( $maps['ids'][ $id ] ) ) {
					$hits[ $id ][ $src ] = 1;
				}
				continue;
			}
			foreach ( folderino_usage_extract( $val, $maps ) as $id ) {
				$hits[ $id ][ $src ] = 1;
			}
			if ( 0 === strpos( $row->option_name, 'theme_mods_' ) && is_serialized( $val ) ) {
				$mods = @unserialize( $val, array( 'allowed_classes' => false ) ); // phpcs:ignore
				if ( is_array( $mods ) && isset( $mods['custom_logo'] ) && isset( $maps['ids'][ (int) $mods['custom_logo'] ] ) ) {
					$hits[ (int) $mods['custom_logo'] ][ $src ] = 1;
				}
			}
		}
	}
	// phpcs:enable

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
	$c = (int) $state['cursor'];
	switch ( $state['phase'] ) {
		case 'posts':
			return (int) round( 30 * min( 1, $c / max( 1, (int) $state['posts_max'] ) ) );
		case 'meta':
			return 30 + (int) round( 45 * min( 1, $c / max( 1, (int) $state['meta_max'] ) ) );
		case 'terms':
			return 75 + (int) round( 7 * min( 1, $c / max( 1, isset( $state['terms_max'] ) ? (int) $state['terms_max'] : 1 ) ) );
		case 'files':
			$maps  = get_option( 'folderino_scan_map' );
			$total = ( is_array( $maps ) && isset( $maps['files'] ) && is_array( $maps['files'] ) ) ? count( $maps['files'] ) : 0;
			return 82 + (int) round( 10 * min( 1, $c / max( 1, $total ) ) );
		case 'options':
			return 92 + (int) round( 7 * min( 1, $c / max( 1, (int) $state['opts_max'] ) ) );
	}
	return 100;
}

/** One request = one batch. "start" begins a new scan (or joins one that is already running). */
function folderino_ajax_usage_step() {
	folderino_ajax_guard();
	wp_raise_memory_limit( 'admin' );
	$start = ! empty( $_POST['start'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in folderino_ajax_guard().
	$state = get_option( 'folderino_scan_state' );
	if ( $start && ( ! is_array( $state ) || ( time() - (int) $state['touched'] ) > 30 ) ) {
		$state = folderino_usage_begin();
	}
	if ( ! is_array( $state ) ) {
		// Another tab finished the scan in the meantime.
		wp_send_json_success(
			array(
				'done'    => true,
				'percent' => 100,
				'usage'   => folderino_usage_status(),
			)
		);
	}
	$state            = folderino_usage_batch( $state );
	$state['touched'] = time();
	if ( 'done' === $state['phase'] ) {
		update_option(
			'folderino_scan_done',
			array(
				'token' => $state['token'],
				'time'  => $state['started'],
			),
			false
		);
		delete_option( 'folderino_scan_state' );
		delete_option( 'folderino_scan_map' );
		wp_send_json_success(
			array(
				'done'    => true,
				'percent' => 100,
				'usage'   => folderino_usage_status(),
			)
		);
	}
	update_option( 'folderino_scan_state', $state, false );
	wp_send_json_success(
		array(
			'done'    => false,
			'percent' => folderino_usage_percent( $state ),
		)
	);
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
			if ( 'p' === $src[0] ) {
				$pid    = (int) substr( $src, 1 );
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
			} elseif ( 't' === $src[0] && ctype_digit( substr( $src, 1 ) ) ) {
				$term = get_term( (int) substr( $src, 1 ) );
				if ( $term && ! is_wp_error( $term ) ) {
					$tax     = get_taxonomy( $term->taxonomy );
					$label   = ( $tax ? $tax->labels->singular_name . ': ' : '' ) . $term->name;
					$link    = get_edit_term_link( $term, $term->taxonomy );
					$items[] = $link ? '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>' : esc_html( $label );
				}
			} elseif ( 0 === strpos( $src, 'f:' ) ) {
				/* translators: %s: theme file path, like my-theme/style.css */
				$items[] = esc_html( sprintf( __( 'Theme file: %s', 'folderino' ), substr( $src, 2 ) ) );
			} elseif ( 0 === strpos( $src, 'o:' ) ) {
				/* translators: %s: option name */
				$items[] = esc_html( sprintf( __( 'Site setting: %s', 'folderino' ), substr( $src, 2 ) ) );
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
		$html .= esc_html__( 'No use found at the last check.', 'folderino' );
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
