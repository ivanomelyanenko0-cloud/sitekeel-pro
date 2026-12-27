<?php
/**
 * Multisite: one timeline for the whole network, under Network Admin >
 * Sitekeel, and a CSV export with the site of every change.
 *
 * Every site keeps its own journal table; nothing is copied. This screen
 * reads them together, in chunks of sites, and only for super admins.
 *
 * @package SitekeelPro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SKEELP_NETWORK_CHUNK', 40 );

function skeelp_network_menu() {
	add_menu_page(
		__( 'Sitekeel: all sites', 'sitekeel-pro' ),
		__( 'Sitekeel', 'sitekeel-pro' ),
		'manage_network_options',
		'sitekeel-network',
		'skeelp_render_network_page',
		'dashicons-networking',
		58
	);
}
add_action( 'network_admin_menu', 'skeelp_network_menu' );

/**
 * @param string $hook Admin page hook.
 */
function skeelp_network_assets( $hook ) {
	if ( 'toplevel_page_sitekeel-network' === $hook ) {
		wp_enqueue_style( 'skeel-admin', SKEEL_PLUGIN_URL . 'assets/css/admin.css', array(), SKEEL_VERSION );
	}
}
add_action( 'admin_enqueue_scripts', 'skeelp_network_assets' );

/**
 * Sites of this network that have a journal.
 *
 * @return array<int, array{table: string, name: string, url: string}> Site ID => details.
 */
function skeelp_network_sites() {
	global $wpdb;
	static $sites = null;
	if ( null !== $sites ) {
		return $sites;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- which sites have a journal; one query per page.
	$tables = array_flip( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( 'cljournal_events' ) ) ) );
	$sites  = array();
	foreach ( get_sites(
		array(
			'number'     => 0,
			'network_id' => get_current_network_id(),
			'deleted'    => 0,
			'orderby'    => 'id',
		)
	) as $site ) {
		$table = $wpdb->get_blog_prefix( (int) $site->blog_id ) . 'cljournal_events';
		if ( isset( $tables[ $table ] ) ) {
			$sites[ (int) $site->blog_id ] = array(
				'table' => $table,
				'name'  => (string) $site->blogname,
				'url'   => untrailingslashit( $site->domain . $site->path ),
			);
		}
	}
	return $sites;
}

/**
 * Filters of the network screen: those of the timeline plus the site.
 *
 * @return array{site: int, source: string, days: int, important: bool, search: string}
 */
function skeelp_network_filters() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
	$site   = isset( $_REQUEST['site'] ) ? absint( $_REQUEST['site'] ) : 0;
	$days   = isset( $_REQUEST['days'] ) ? absint( $_REQUEST['days'] ) : 7;
	$source = isset( $_REQUEST['source'] ) ? sanitize_key( wp_unslash( $_REQUEST['source'] ) ) : '';
	$search = isset( $_REQUEST['search'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['search'] ) ) : '';
	$out    = array(
		'site'      => isset( skeelp_network_sites()[ $site ] ) ? $site : 0,
		'source'    => $source,
		'days'      => in_array( $days, skeelp_network_periods(), true ) ? $days : 7,
		'important' => ! empty( $_REQUEST['important'] ),
		'search'    => mb_substr( trim( $search ), 0, 100 ),
	);
	// phpcs:enable
	return $out;
}

/**
 * @return int[] Days; 0 is all time. Each site keeps its changes for as long as it is set to.
 */
function skeelp_network_periods() {
	return array( 1, 7, 30, 90, 365, 0 );
}

/**
 * Changes of all chosen sites, newest first.
 *
 * @param array $filters From skeelp_network_filters().
 * @param int   $limit   Rows.
 * @param int   $offset  Offset.
 * @return array[] Journal rows with 'blog_id', and 'description' and 'link' worked out on their own site.
 */
function skeelp_network_query( array $filters, $limit, $offset = 0 ) {
	global $wpdb;
	$sites = skeelp_network_sites();
	if ( $filters['site'] ) {
		$sites = array_intersect_key( $sites, array( $filters['site'] => true ) );
	}

	$where = array( '1=1' );
	$vals  = array();
	if ( $filters['days'] ) {
		$where[] = 'occurred_at >= %s';
		$vals[]  = gmdate( 'Y-m-d H:i:s', time() - $filters['days'] * DAY_IN_SECONDS );
	}
	if ( '' !== $filters['source'] ) {
		$where[] = 'source = %s';
		$vals[]  = $filters['source'];
	}
	if ( $filters['important'] ) {
		$pairs = array();
		foreach ( array_keys( skeel_important_events() ) as $pair ) {
			$parts   = explode( '/', $pair, 2 );
			$pairs[] = '(source = %s AND event = %s)';
			array_push( $vals, $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
		}
		$where[] = '(' . implode( ' OR ', $pairs ) . ')';
	}

	$rows = array();
	$need = $limit + $offset;
	foreach ( array_chunk( $sites, SKEELP_NETWORK_CHUNK, true ) as $chunk ) {
		$parts = array();
		$args  = array();
		foreach ( $chunk as $blog_id => $site ) {
			list( $extra, $extra_vals ) = skeelp_network_search_sql( $filters['search'], $blog_id );
			// Each table is already limited, so the union stays small however long the journals are.
			$parts[] = '(SELECT %d AS blog_id, id, occurred_at, source, event, object_type, object_id, actor_id, data FROM %i WHERE ' . implode( ' AND ', array_merge( $where, $extra ) ) . ' ORDER BY occurred_at DESC, id DESC LIMIT %d)';
			$args    = array_merge( $args, array( $blog_id, $site['table'] ), $vals, $extra_vals, array( $need ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed strings with placeholders; every value is passed separately.
		$found = (array) $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $parts ) . ' ORDER BY occurred_at DESC, blog_id, id DESC LIMIT %d', array_merge( $args, array( $need ) ) ), ARRAY_A );
		$rows  = array_merge( $rows, $found );
		if ( count( $sites ) > SKEELP_NETWORK_CHUNK ) {
			usort(
				$rows,
				static function ( $a, $b ) {
					return strcmp( $b['occurred_at'], $a['occurred_at'] ) ? strcmp( $b['occurred_at'], $a['occurred_at'] ) : ( $a['blog_id'] - $b['blog_id'] ? $a['blog_id'] - $b['blog_id'] : $b['id'] - $a['id'] );
				}
			);
			$rows = array_slice( $rows, 0, $need );
		}
	}
	return skeelp_network_describe( array_slice( $rows, $offset, $limit ) );
}

/**
 * Search conditions for one site: titles differ from site to site.
 *
 * @param string $search  What was typed.
 * @param int    $blog_id Site.
 * @return array{0: string[], 1: array} Conditions and values.
 */
function skeelp_network_search_sql( $search, $blog_id ) {
	$sql  = array();
	$vals = array();
	if ( '' !== $search && function_exists( 'cljournal_search_sql' ) ) {
		switch_to_blog( $blog_id );
		foreach ( skeel_search_words( $search ) as $word ) {
			list( $condition, $condition_vals ) = cljournal_search_sql( $word );
			$sql[]                              = $condition;
			$vals                               = array_merge( $vals, $condition_vals );
		}
		restore_current_blog();
	}
	return array( $sql, $vals );
}

/**
 * Adds the wording and the edit link, which depend on the site's own posts.
 *
 * @param array[] $rows Rows.
 * @return array[]
 */
function skeelp_network_describe( array $rows ) {
	$by_site = array();
	foreach ( $rows as $i => $row ) {
		$data               = json_decode( (string) $row['data'], true );
		$rows[ $i ]['data'] = is_array( $data ) ? $data : array();
		$by_site[ (int) $row['blog_id'] ][] = $i;
	}
	$posts = skeel_post_object_types();
	foreach ( $by_site as $blog_id => $indexes ) {
		switch_to_blog( $blog_id );
		foreach ( $indexes as $i ) {
			$id                        = (int) $rows[ $i ]['object_id'];
			$rows[ $i ]['description'] = skeel_describe_event( $rows[ $i ] );
			// Built by hand: a post type of a plugin that is active on that site only is unknown here.
			$rows[ $i ]['link'] = $id && in_array( $rows[ $i ]['object_type'], $posts, true ) && get_post( $id ) ? admin_url( 'post.php?post=' . $id . '&action=edit' ) : '';
		}
		restore_current_blog();
	}
	return $rows;
}

function skeelp_render_network_page() {
	if ( ! current_user_can( 'manage_network_options' ) ) {
		return;
	}
	$sites    = skeelp_network_sites();
	$filters  = skeelp_network_filters();
	$per_page = 50;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
	$paged = isset( $_GET['paged'] ) ? min( 200, max( 1, absint( $_GET['paged'] ) ) ) : 1;
	$rows  = $sites ? skeelp_network_query( $filters, $per_page + 1, ( $paged - 1 ) * $per_page ) : array();
	$more  = count( $rows ) > $per_page;
	$rows  = array_slice( $rows, 0, $per_page );
	$url   = add_query_arg( array_filter( array( 'page' => 'sitekeel-network' ) + array_map( 'strval', $filters ), 'strlen' ), network_admin_url( 'admin.php' ) );
	$total = (int) get_sites(
		array(
			'count'      => true,
			'network_id' => get_current_network_id(),
			'deleted'    => 0,
		)
	);
	?>
	<div class="wrap skeel-wrap">
		<h1><?php esc_html_e( 'Sitekeel: all sites', 'sitekeel-pro' ); ?></h1>
		<p class="description">
			<?php
			/* translators: 1: sites with a timeline, 2: sites in the network. */
			echo esc_html( sprintf( __( 'What changed anywhere on the network. %1$d of %2$d sites have a timeline: a site gets one when Sitekeel is active on it and it is visited for the first time.', 'sitekeel-pro' ), count( $sites ), $total ) );
			?>
		</p>
		<form method="get" class="skeel-filters">
			<input type="hidden" name="page" value="sitekeel-network" />
			<label>
				<?php esc_html_e( 'Search', 'sitekeel-pro' ); ?>
				<input type="search" name="search" value="<?php echo esc_attr( $filters['search'] ); ?>" />
			</label>
			<label>
				<?php esc_html_e( 'Site', 'sitekeel-pro' ); ?>
				<select name="site">
					<option value=""><?php esc_html_e( 'All sites', 'sitekeel-pro' ); ?></option>
					<?php foreach ( $sites as $blog_id => $site ) : ?>
						<option value="<?php echo esc_attr( (string) $blog_id ); ?>" <?php selected( $filters['site'], $blog_id ); ?>><?php echo esc_html( $site['name'] . ' (' . $site['url'] . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<?php esc_html_e( 'Source', 'sitekeel-pro' ); ?>
				<select name="source">
					<option value=""><?php esc_html_e( 'All', 'sitekeel-pro' ); ?></option>
					<?php foreach ( array( 'wordpress', 'woocommerce', 'heralda', 'proofblocks', 'filigrane', 'tillkeeper', 'note' ) as $source ) : ?>
						<option value="<?php echo esc_attr( $source ); ?>" <?php selected( $filters['source'], $source ); ?>><?php echo esc_html( $source ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<?php esc_html_e( 'Period', 'sitekeel-pro' ); ?>
				<select name="days">
					<?php foreach ( skeelp_network_periods() as $days ) : ?>
						<?php /* translators: %d: number of days. */ ?>
						<option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( $filters['days'], $days ); ?>><?php echo esc_html( 0 === $days ? __( 'All time', 'sitekeel-pro' ) : sprintf( _n( 'Last %d day', 'Last %d days', $days, 'sitekeel-pro' ), $days ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><input type="checkbox" name="important" value="1" <?php checked( $filters['important'] ); ?> /> <?php esc_html_e( 'Important changes only', 'sitekeel-pro' ); ?></label>
			<?php submit_button( __( 'Filter', 'sitekeel-pro' ), 'secondary', '', false ); ?>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="skeelp_network_export" />
			<?php foreach ( $filters as $key => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
			<?php endforeach; ?>
			<?php wp_nonce_field( 'skeelp_network_export' ); ?>
			<?php submit_button( $filters['site'] ? __( 'Export this site (CSV)', 'sitekeel-pro' ) : __( 'Export these changes (CSV)', 'sitekeel-pro' ), 'secondary', 'submit', false ); ?>
		</form>
		<br />
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No changes for this choice.', 'sitekeel-pro' ); ?></p>
		<?php else : ?>
			<table class="widefat striped skeel-timeline">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'When', 'sitekeel-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Site', 'sitekeel-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'What changed', 'sitekeel-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Source', 'sitekeel-pro' ); ?></th>
						<th scope="col"><?php esc_html_e( 'By', 'sitekeel-pro' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr class="<?php echo skeel_is_important( $row ) ? 'skeel-important' : ''; ?>">
							<td><?php echo esc_html( get_date_from_gmt( $row['occurred_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
							<td><a href="<?php echo esc_url( get_admin_url( (int) $row['blog_id'], 'admin.php?page=sitekeel' ) ); ?>"><?php echo esc_html( '' !== $sites[ (int) $row['blog_id'] ]['name'] ? $sites[ (int) $row['blog_id'] ]['name'] : $sites[ (int) $row['blog_id'] ]['url'] ); ?></a></td>
							<td>
								<?php if ( '' !== $row['link'] ) : ?>
									<a href="<?php echo esc_url( $row['link'] ); ?>"><?php echo esc_html( $row['description'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $row['description'] ); ?>
								<?php endif; ?>
							</td>
							<td><span class="skeel-source skeel-source-<?php echo esc_attr( $row['source'] ); ?>"><?php echo esc_html( $row['source'] ); ?></span></td>
							<td><?php echo esc_html( skeel_actor_name( $row ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="skeel-pager">
				<?php if ( $paged > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $paged - 1, $url ) ); ?>"><?php esc_html_e( 'Newer', 'sitekeel-pro' ); ?></a>
				<?php endif; ?>
				<?php if ( $more ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $paged + 1, $url ) ); ?>"><?php esc_html_e( 'Older', 'sitekeel-pro' ); ?></a>
				<?php endif; ?>
			</p>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * CSV of the chosen sites: same columns as the export of one site, after the site itself.
 */
function skeelp_handle_network_export() {
	if ( ! is_multisite() || ! current_user_can( 'manage_network_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'sitekeel-pro' ) );
	}
	check_admin_referer( 'skeelp_network_export' );

	$filters = skeelp_network_filters();
	$sites   = skeelp_network_sites();
	$chosen  = $filters['site'] ? array( $filters['site'] ) : array_keys( $sites );

	$out = skeelp_csv_start( $filters['site'] ? 'sitekeel-site-' . $filters['site'] : 'sitekeel-network' );
	fputcsv( $out, array_merge( array( 'site_id', 'site', 'site_name' ), skeelp_csv_columns() ) );
	// Site by site, so memory does not depend on the size of the network.
	foreach ( $chosen as $blog_id ) {
		$offset = 0;
		do {
			$batch = skeelp_network_query( array_merge( $filters, array( 'site' => $blog_id ) ), 500, $offset );
			foreach ( $batch as $row ) {
				fputcsv( $out, array_map( 'skeelp_csv_cell', array_merge( array( $blog_id, $sites[ $blog_id ]['url'], $sites[ $blog_id ]['name'] ), skeelp_csv_row( $row, $row['description'] ) ) ) );
			}
			$offset += 500;
		} while ( 500 === count( $batch ) && $offset < 50000 );
	}
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming a download.
	exit;
}
add_action( 'admin_post_skeelp_network_export', 'skeelp_handle_network_export' );
