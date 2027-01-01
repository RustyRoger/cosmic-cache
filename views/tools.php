<?php
/**
 * Tools tab: purge, purge URLs, preload, debug log viewer.
 *
 * @var array<string,mixed> $settings
 * @package cosmic-cache
 */

$debug_active    = ! empty( $settings['debug'] ) || ( defined( 'COSMIC_CACHE_DEBUG' ) && COSMIC_CACHE_DEBUG );
$debug_file      = \CosmicCache\Config::cacheDir() . '/' . \CosmicCache\Config::DEBUG_FILE;
$cache_enabled   = ! empty( $settings['enabled'] );
$preload_blocked = \CosmicCache\Cache\Preloader::bypass_user_agent_patterns( $settings );

require __DIR__ . '/field-helpers.php';

?>
<div class="cosmic-tool-result" role="status" aria-live="polite" aria-atomic="true"></div>
<noscript>
	<div class="notice notice-warning inline">
		<p><?php esc_html_e( 'These tools need JavaScript. If JavaScript is disabled, use WP-CLI instead: wp cosmic purge, wp cosmic preload and wp cosmic debug on.', 'cosmic-cache' ); ?></p>
	</div>
</noscript>
<?php cosmic_field_group_start( __( 'Cache actions', 'cosmic-cache' ) ); ?>
	<tr>
		<th scope="row"><?php esc_html_e( 'Purge cache', 'cosmic-cache' ); ?></th>
		<td>
			<button type="button" class="button" data-cosmic-action="purge_all"><?php esc_html_e( 'Purge all', 'cosmic-cache' ); ?></button>
			<p class="description"><?php esc_html_e( 'Delete every cached page everywhere on the site.', 'cosmic-cache' ); ?></p>
		</td>
	</tr>
	<tr>
		<th scope="row"><label for="cosmic-purge-urls"><?php esc_html_e( 'Purge URL(s)', 'cosmic-cache' ); ?></label></th>
		<td>
			<textarea id="cosmic-purge-urls" name="cosmic_purge_urls" rows="4" class="large-text" placeholder="https://example.com/page/" aria-describedby="cosmic-purge-urls-description"></textarea>
			<p>
				<button type="button" class="button" data-cosmic-action="purge_urls"><?php esc_html_e( 'Purge URLs', 'cosmic-cache' ); ?></button>
			</p>
			<p class="description" id="cosmic-purge-urls-description"><?php esc_html_e( 'Remove a specific page from the cache. One URL per line.', 'cosmic-cache' ); ?></p>
		</td>
	</tr>
	<tr>
		<th scope="row"><?php esc_html_e( 'Preload', 'cosmic-cache' ); ?></th>
		<td>
			<button type="button" class="button" data-cosmic-action="preload"<?php echo $cache_enabled ? '' : ' disabled="disabled"'; ?>><?php esc_html_e( 'Preload now', 'cosmic-cache' ); ?></button>
			<p class="description"><?php esc_html_e( 'Crawl the sitemap (or homepage + links) and rebuild every page so visitors never hit a cold miss.', 'cosmic-cache' ); ?></p>
			<?php if ( ! $cache_enabled ) : ?>
				<p class="description"><?php esc_html_e( 'Enable the page cache to use Preload.', 'cosmic-cache' ); ?></p>
			<?php endif; ?>
			<?php if ( $preload_blocked ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: comma-separated bypass user-agent patterns matching the preloader. */
								__( 'Preload cannot cache pages while these bypass user-agent patterns match the preloader user agent (Cosmic Cache Preloader/1.0): %s', 'cosmic-cache' ),
								implode( ', ', $preload_blocked )
							)
						);
						?>
					</p>
				</div>
			<?php endif; ?>
		</td>
	</tr>
</table></fieldset>

<h2><?php esc_html_e( 'Debug log', 'cosmic-cache' ); ?></h2>
<?php if ( $debug_active ) : ?>
	<?php $debug_tail = \CosmicCache\Config::debugLogTail( 100 ); ?>
	<?php if ( '' !== $debug_tail ) : ?>
		<label for="cosmic-debug-log" class="screen-reader-text"><?php esc_html_e( 'Debug log', 'cosmic-cache' ); ?></label>
		<textarea id="cosmic-debug-log" readonly rows="14" class="large-text code"><?php echo esc_textarea( $debug_tail ); ?></textarea>
		<p class="description"><?php echo esc_html( $debug_file ); ?></p>
		<p class="description"><?php esc_html_e( 'Debug logging is on. Disable it with "wp cosmic debug off" or by removing the COSMIC_CACHE_DEBUG constant.', 'cosmic-cache' ); ?></p>
	<?php else : ?>
		<p class="description"><?php esc_html_e( 'No debug log yet.', 'cosmic-cache' ); ?></p>
	<?php endif; ?>
<?php else : ?>
	<p class="description"><?php esc_html_e( 'Debug logging is off. Enable it with "wp cosmic debug on" or by defining COSMIC_CACHE_DEBUG as true in wp-config.php.', 'cosmic-cache' ); ?></p>
<?php endif; ?>
