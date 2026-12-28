<?php
/**
 * Atomic write failure-mode tests (PC-7 / LC-8).
 *
 * A failed flock, a partial fwrite or a failed flush must never publish a
 * truncated/empty file over the previous target.
 *
 * @package cosmic-cache
 */

namespace { // phpcs:ignore

	/**
	 * Minimal in-memory stream wrapper to inject write/lock failures.
	 */
	class CosmicCache_AtomicWrite_FakeStream {
		/** @var array<string,string> */
		public static $files = array();
		/** @var bool */
		public static $fail_lock = false;
		/** @var int|null */
		public static $write_limit = null;
		/** @var bool */
		public static $fail_flush = false;

		/** @var resource|null */
		public $context;

		/** @var string */
		private $path = '';

		public function stream_open( $path, $mode, $options, &$opened_path ) {
			$this->path = (string) $path;
			if ( false !== strpos( $mode, 'x' ) && array_key_exists( $this->path, self::$files ) ) {
				return false;
			}
			if ( 0 === strpos( $mode, 'r' ) && ! array_key_exists( $this->path, self::$files ) ) {
				return false;
			}
			if ( 0 !== strpos( $mode, 'r' ) ) {
				self::$files[ $this->path ] = '';
			}
			return true;
		}

		public function stream_write( $data ) {
			$current = self::$files[ $this->path ] ?? '';
			if ( null !== self::$write_limit && strlen( $current ) >= self::$write_limit ) {
				return 0;
			}
			if ( null !== self::$write_limit ) {
				$data = substr( (string) $data, 0, self::$write_limit - strlen( $current ) );
			}
			self::$files[ $this->path ] = $current . $data;
			return strlen( $data );
		}

		public function stream_flush() {
			return ! self::$fail_flush;
		}

		public function stream_lock( $operation ) {
			return ! self::$fail_lock;
		}

		public function stream_stat() {
			return array(
				'mode' => 0100644,
				'size' => strlen( self::$files[ $this->path ] ?? '' ),
			);
		}

		public function url_stat( $path, $flags ) {
			$path = (string) $path;
			if ( isset( self::$files[ $path ] ) ) {
				return array(
					'mode' => 0100644,
					'size' => strlen( self::$files[ $path ] ),
				);
			}
			if ( 'cosmicvfs://root' === $path ) {
				return array( 'mode' => 0040755 );
			}
			return false;
		}

		public function unlink( $path ) {
			unset( self::$files[ (string) $path ] );
			return true;
		}

		public function stream_eof() {
			return true;
		}

		public function stream_close() {}
	}
}

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Config;
	use PHPUnit\Framework\TestCase;

	class AtomicWriteTest extends TestCase {

		private const SCHEME = 'cosmicvfs';

		protected function setUp(): void {
			\CosmicCache_AtomicWrite_FakeStream::$files      = array( 'cosmicvfs://root/config.php' => 'previous' );
			\CosmicCache_AtomicWrite_FakeStream::$fail_lock  = false;
			\CosmicCache_AtomicWrite_FakeStream::$write_limit = null;
			\CosmicCache_AtomicWrite_FakeStream::$fail_flush = false;
			if ( ! in_array( self::SCHEME, stream_get_wrappers(), true ) ) {
				stream_wrapper_register( self::SCHEME, '\CosmicCache_AtomicWrite_FakeStream' );
			}
		}

		protected function tearDown(): void {
			if ( in_array( self::SCHEME, stream_get_wrappers(), true ) ) {
				stream_wrapper_unregister( self::SCHEME );
			}
		}

		private function tmpKeys(): array {
			return array_values( array_filter(
				array_keys( \CosmicCache_AtomicWrite_FakeStream::$files ),
				static function ( $key ) {
					return false !== strpos( $key, '.tmp' );
				}
			) );
		}

		public function test_failed_lock_does_not_publish_target(): void {
			\CosmicCache_AtomicWrite_FakeStream::$fail_lock = true;

			$ok = Config::atomicWrite( 'cosmicvfs://root/config.php', 'new content' );

			$this->assertFalse( $ok );
			$this->assertSame( 'previous', \CosmicCache_AtomicWrite_FakeStream::$files['cosmicvfs://root/config.php'] );
			$this->assertSame( array(), $this->tmpKeys() );
		}

		public function test_partial_write_does_not_publish_truncated_target(): void {
			\CosmicCache_AtomicWrite_FakeStream::$write_limit = 3;

			$ok = Config::atomicWrite( 'cosmicvfs://root/config.php', '0123456789' );

			$this->assertFalse( $ok );
			$this->assertSame( 'previous', \CosmicCache_AtomicWrite_FakeStream::$files['cosmicvfs://root/config.php'] );
			$this->assertSame( array(), $this->tmpKeys() );
		}

		public function test_failed_flush_does_not_publish_target(): void {
			\CosmicCache_AtomicWrite_FakeStream::$fail_flush = true;

			$ok = Config::atomicWrite( 'cosmicvfs://root/config.php', 'new content' );

			$this->assertFalse( $ok );
			$this->assertSame( 'previous', \CosmicCache_AtomicWrite_FakeStream::$files['cosmicvfs://root/config.php'] );
			$this->assertSame( array(), $this->tmpKeys() );
		}

		public function test_success_and_empty_content_on_real_filesystem(): void {
			$dir  = sys_get_temp_dir() . '/cosmic-aw-' . bin2hex( random_bytes( 4 ) );
			$file = $dir . '/file.php';

			try {
				$this->assertTrue( Config::atomicWrite( $file, 'hello' ) );
				$this->assertSame( 'hello', file_get_contents( $file ) );
				$this->assertTrue( Config::atomicWrite( $file, '' ) );
				$this->assertSame( '', file_get_contents( $file ) );
				$this->assertSame( array(), glob( $dir . '/*.tmp' ) ?: array() );
			} finally {
				@unlink( $file );
				@rmdir( $dir );
			}
		}
	}
}
