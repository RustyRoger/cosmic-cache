<?php
/**
 * Object Cache settings tab.
 *
 * @var array<string,mixed> $settings
 * @package cosmic-cache
 */

require __DIR__ . '/field-helpers.php';

$available = \CosmicCache\ObjectCache\Status::available_backends();
$active    = \CosmicCache\ObjectCache\Status::active_backend();

?>
<?php if ( ! $available ) : ?>
	<div class="notice notice-error"><p>
		<?php esc_html_e( 'No object-cache backend is available. Install ext-redis or ext-apcu to enable the Cosmic Cache object-cache drop-in.', 'cosmic-cache' ); ?>
	</p></div>
<?php endif; ?>
<?php cosmic_field_group_start( __( 'Object cache', 'cosmic-cache' ) ); ?>
	<?php
	cosmic_field_checkbox( 'object_cache_enabled', __( 'Enable object cache', 'cosmic-cache' ), __( 'Generate the object-cache.php drop-in. Recommend enabling only when a backend is available below.', 'cosmic-cache' ), $settings );
	cosmic_field_select(
		'object_cache_backend',
		__( 'Backend', 'cosmic-cache' ),
		__( 'redis works locally or over TCP; apcu is a per-process in-memory cache best for single-server PHP-FPM.', 'cosmic-cache' ),
		array(
			'redis' => __( 'Redis (ext-redis)', 'cosmic-cache' ),
			'apcu'  => __( 'APCu', 'cosmic-cache' ),
		),
		$settings
	);
	?>
</table></fieldset>
<?php cosmic_field_group_start( __( 'Redis connection', 'cosmic-cache' ) ); ?>
	<?php
	cosmic_field_text( 'object_cache_host', __( 'Redis host', 'cosmic-cache' ), __( 'The Redis server address. Use 127.0.0.1 for a local Redis. Only used when Backend is redis.', 'cosmic-cache' ), $settings );
	cosmic_field_text( 'object_cache_port', __( 'Redis port', 'cosmic-cache' ), __( 'Default 6379. Only used when Backend is redis.', 'cosmic-cache' ), $settings, 'number', array( 'min' => '1', 'max' => '65535', 'step' => '1' ) );
	cosmic_field_text( 'object_cache_database', __( 'Redis database', 'cosmic-cache' ), __( 'Optional database index (default 0). Can be overridden by COSMIC_CACHE_REDIS_DATABASE in wp-config.php. Only used when Backend is redis.', 'cosmic-cache' ), $settings, 'number', array( 'min' => '0', 'max' => '65535', 'step' => '1' ) );
	cosmic_field_text( 'object_cache_timeout', __( 'Redis timeout (s)', 'cosmic-cache' ), __( 'Connect and read timeout in seconds (default 0.2, range 0.05–10). Keep it low so a stalled Redis never blocks PHP.', 'cosmic-cache' ), $settings, 'number', array( 'min' => '0.05', 'max' => '10', 'step' => '0.05' ) );
	cosmic_field_password(
		'object_cache_password',
		__( 'Redis password', 'cosmic-cache' ),
		__( 'Read from the COSMIC_CACHE_REDIS_PASSWORD constant or environment variable in wp-config.php (never stored in plugin settings). Use COSMIC_CACHE_REDIS_USERNAME for ACL users, COSMIC_CACHE_REDIS_TLS for TLS, and COSMIC_CACHE_REDIS_DATABASE to override the database index.', 'cosmic-cache' ),
		\CosmicCache\ObjectCache\RedisConnection::passwordConfigured()
	);
	?>
</table></fieldset>
<?php cosmic_field_group_start( __( 'Key naming', 'cosmic-cache' ) ); ?>
	<?php
	cosmic_field_text( 'object_cache_prefix', __( 'Key prefix override', 'cosmic-cache' ), __( 'Optional. Defaults to a versioned prefix derived from the database name and table prefix to keep keys unique per site.', 'cosmic-cache' ), $settings );
	?>
</table></fieldset>
<p>
	<strong><?php esc_html_e( 'Active drop-in:', 'cosmic-cache' ); ?></strong>
	<?php echo esc_html( $active['type'] ); ?>
	<?php if ( $active['version'] ) : ?>
		(<?php echo esc_html( $active['version'] ); ?>)
	<?php endif; ?>
	&middot;
	<strong><?php esc_html_e( 'Available:', 'cosmic-cache' ); ?></strong>
	<?php echo esc_html( $available ? implode( ', ', $available ) : __( 'none', 'cosmic-cache' ) ); ?>
</p>
