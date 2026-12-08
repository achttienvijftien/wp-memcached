<?php
/**
 * Behavior tests for WP_Object_Cache against the real memcached server.
 *
 * @package WP_Memcached
 */

use PHPUnit\Framework\TestCase;

/**
 * Tests the drop-in cache class directly, using a raw client for server-side assertions.
 */
class WPObjectCacheTest extends TestCase {

	/**
	 * Cache instance under test.
	 *
	 * @var WP_Object_Cache
	 */
	private $cache;

	/**
	 * Raw ext-memcached client for assertions behind the drop-in's back.
	 *
	 * @var Memcached
	 */
	private $raw;

	/**
	 * Flushes the server and creates fresh instances before each test.
	 */
	protected function setUp(): void {
		$this->raw = new Memcached();
		$this->raw->addServer( '127.0.0.1', 11211 );
		$this->raw->flush();

		// The flush wiped the shared daemon; drop the WordPress-booted instance's now-stale runtime cache too.
		$GLOBALS['wp_object_cache']->cache = [];

		$this->cache = new WP_Object_Cache();
	}

	/**
	 * Computes the expected blog-prefixed key.
	 *
	 * @param string $id    Cache key.
	 * @param string $group Cache group.
	 *
	 * @return string
	 */
	private function expected_key( $id, $group ) {
		return WP_CACHE_KEY_SALT . $GLOBALS['table_prefix'] . ":$group:$id";
	}

	/**
	 * Returns the default bucket's Memcached client of a cache instance.
	 *
	 * @param WP_Object_Cache $cache Cache instance.
	 *
	 * @return Memcached
	 */
	private function default_client( WP_Object_Cache $cache ) {
		$prop = new ReflectionProperty( WP_Object_Cache::class, 'mc' );
		$prop->setAccessible( true );

		return $prop->getValue( $cache )['default'];
	}

	public function test_key_applies_salt_and_blog_prefix() {
		$this->assertSame( $this->expected_key( 'key', 'group' ), $this->cache->key( 'key', 'group' ) );
	}

	public function test_key_defaults_to_default_group() {
		$this->assertSame( $this->expected_key( 'key', 'default' ), $this->cache->key( 'key', '' ) );
	}

	public function test_key_strips_whitespace() {
		$this->assertSame( $this->expected_key( 'akey', 'group' ), $this->cache->key( 'a key', 'group' ) );
	}

	public function test_key_uses_global_prefix_for_global_groups() {
		$this->cache->add_global_groups( [ 'testglobal' ] );

		$this->assertSame(
			WP_CACHE_KEY_SALT . $GLOBALS['table_prefix'] . 'testglobal:key',
			$this->cache->key( 'key', 'testglobal' )
		);
	}

	public function test_set_and_get_roundtrip_persists_to_server() {
		$this->cache->set( 'id', [ 'a' => 1 ], 'grp' );

		$this->assertSame( [ 'a' => 1 ], $this->raw->get( $this->cache->key( 'id', 'grp' ) ), 'Value must reach the server.' );

		$fresh = new WP_Object_Cache();
		$this->assertSame( [ 'a' => 1 ], $fresh->get( 'id', 'grp', false, $found ) );
		$this->assertTrue( $found );
	}

	public function test_get_miss_returns_false_and_found_false() {
		$this->assertFalse( $this->cache->get( 'nope', 'grp', false, $found ) );
		$this->assertFalse( $found );
	}

	public function test_stored_false_reports_found() {
		$this->cache->set( 'lit', false, 'grp' );

		$fresh = new WP_Object_Cache();
		$this->assertFalse( $fresh->get( 'lit', 'grp', false, $found ) );
		$this->assertTrue( $found, 'A stored false is found, not a miss.' );
	}

	public function test_stored_empty_values_are_hits_and_returned_as_stored() {
		$empties = [
			'arr'  => [],
			'zero' => 0,
			'str'  => '',
			'neg'  => -1,
		];
		$this->cache->set_multiple( $empties, 'grp' );

		// Core caches empty values on purpose; returning false for them forces a database query on every request.
		$fresh = new WP_Object_Cache();
		$this->assertSame( $empties, $fresh->get_multiple( array_keys( $empties ), 'grp' ) );

		foreach ( $empties as $id => $value ) {
			$fresh = new WP_Object_Cache();
			$this->assertSame( $value, $fresh->get( $id, 'grp', false, $found ) );
			$this->assertTrue( $found, "A stored empty value ($id) is found, not a miss." );
		}
	}

	public function test_a_server_failure_is_a_miss() {
		$backup                       = $GLOBALS['memcached_servers'];
		$GLOBALS['memcached_servers'] = [ '127.0.0.1:11299' ];

		try {
			$broken = new WP_Object_Cache();

			$this->assertFalse( $broken->get( 'k', 'grp', false, $found ) );
			$this->assertFalse( $found, 'An unreachable server must not report the key as found.' );
		} finally {
			$GLOBALS['memcached_servers'] = $backup;
		}
	}

	public function test_runtime_cache_serves_without_server_round_trip() {
		$this->cache->set( 'rt', 'value', 'grp' );
		$this->raw->delete( $this->cache->key( 'rt', 'grp' ) );

		$this->assertSame( 'value', $this->cache->get( 'rt', 'grp' ), 'Runtime cache must serve after a server-side delete.' );
		$this->assertFalse( $this->cache->get( 'rt', 'grp', true, $found ), 'Force must bypass the runtime cache.' );
		$this->assertFalse( $found );
	}

	public function test_non_persistent_group_never_touches_server() {
		$this->cache->add_non_persistent_groups( [ 'np' ] );

		$this->cache->set( 'id', 'local', 'np' );
		$this->assertFalse( $this->raw->get( $this->cache->key( 'id', 'np' ) ), 'Non-persistent values must not reach the server.' );
		$this->assertSame( 'local', $this->cache->get( 'id', 'np' ) );

		$this->assertTrue( $this->cache->delete( 'id', 'np' ) );
		$this->assertFalse( $this->cache->get( 'id', 'np' ) );
	}

	public function test_add_does_not_overwrite_existing_value() {
		$this->assertNotFalse( $this->cache->add( 'k', 'first', 'grp' ) );
		$this->assertFalse( $this->cache->add( 'k', 'second', 'grp' ) );
		$this->assertSame( 'first', $this->cache->get( 'k', 'grp' ) );
	}

	public function test_add_is_blocked_by_existing_server_value() {
		$this->raw->set( $this->cache->key( 'k', 'grp' ), 'server' );

		$this->assertFalse( $this->cache->add( 'k', 'other', 'grp' ) );
	}

	public function test_delete_removes_from_server_and_runtime() {
		$this->cache->set( 'gone', 'v', 'grp' );
		$this->assertTrue( $this->cache->delete( 'gone', 'grp' ) );

		$this->assertFalse( $this->raw->get( $this->cache->key( 'gone', 'grp' ) ) );
		$this->assertFalse( $this->cache->get( 'gone', 'grp', false, $found ) );
		$this->assertFalse( $found );
	}

	public function test_incr_and_decr() {
		$this->cache->set( 'count', 5, 'grp' );

		$this->assertSame( 7, $this->cache->incr( 'count', 2, 'grp' ) );
		$this->assertSame( 6, $this->cache->decr( 'count', 1, 'grp' ) );
	}

	public function test_replace_only_replaces_existing_keys() {
		$this->assertFalse( $this->cache->replace( 'missing', 'v', 'grp' ) );

		$this->cache->set( 'present', 'old', 'grp' );
		$this->assertNotFalse( $this->cache->replace( 'present', 'new', 'grp' ) );

		$fresh = new WP_Object_Cache();
		$this->assertSame( 'new', $fresh->get( 'present', 'grp' ) );
	}

	public function test_expiration_is_respected_by_the_server() {
		$this->cache->set( 'shortlived', 'v', 'grp', 1 );

		sleep( 2 );

		$this->assertFalse( $this->cache->get( 'shortlived', 'grp', true, $found ) );
		$this->assertFalse( $found );
	}

	public function test_zero_expiration_stores_without_expiry() {
		$this->cache->set( 'forever', 'v', 'grp', 0 );

		sleep( 2 );

		$this->assertSame( 'v', $this->cache->get( 'forever', 'grp', true ) );
	}

	public function test_expiration_above_30_days_is_stored() {
		// Memcached reads more than 30 days as a Unix timestamp, so a raw one-year TTL would expire at once.
		$this->cache->set( 'longlived', 'v', 'grp', YEAR_IN_SECONDS );
		$this->cache->set_multiple( [ 'longlived-batch' => 'v' ], 'grp', YEAR_IN_SECONDS );

		$this->assertSame( 'v', $this->raw->get( $this->cache->key( 'longlived', 'grp' ) ) );
		$this->assertSame( 'v', $this->raw->get( $this->cache->key( 'longlived-batch', 'grp' ) ) );

		// A caller-supplied future timestamp must pass through unchanged.
		$this->cache->set( 'absolute', 'v', 'grp', time() + 60 );
		$this->assertSame( 'v', $this->raw->get( $this->cache->key( 'absolute', 'grp' ) ) );
	}

	public function test_sentinel_value_is_not_cached_and_blocks_set() {
		$key = $this->cache->key( 'sent', 'grp' );
		$this->raw->set( $key, 'checkthedatabaseplease' );

		$this->assertFalse( $this->cache->get( 'sent', 'grp' ) );

		// The sentinel must not poison the runtime cache: after a server-side delete the next read is a true miss.
		$this->raw->delete( $key );
		$this->assertFalse( $this->cache->get( 'sent', 'grp', false, $found ) );
		$this->assertFalse( $found, 'Second read must consult the server again.' );

		// A sentinel sitting in the runtime cache blocks set().
		$this->cache->cache[ $key ] = 'checkthedatabaseplease';
		$this->assertFalse( $this->cache->set( 'sent', 'new', 'grp' ) );
	}

	public function test_set_multi_stores_triplets_with_group_fallback() {
		$this->cache->add_non_persistent_groups( [ 'np' ] );

		$this->cache->set_multi(
			[
				[ 'a', 'value-a', 'grp' ],
				[ 'b', 'value-b' ],
				[ 'c', 'value-c', 'np' ],
			]
		);

		$this->assertSame( 'value-a', $this->raw->get( $this->cache->key( 'a', 'grp' ) ) );
		$this->assertSame( 'value-b', $this->raw->get( $this->cache->key( 'b', 'default' ) ) );
		$this->assertFalse( $this->raw->get( $this->cache->key( 'c', 'np' ) ), 'Non-persistent items must stay local.' );
		$this->assertSame( 'value-c', $this->cache->get( 'c', 'np' ) );
	}

	public function test_get_multiple_serves_runtime_server_and_misses_keyed_by_input() {
		$this->cache->set( 'rt', 'v-runtime', 'grp' );
		$this->raw->set( $this->cache->key( 'srv', 'grp' ), 'v-server' );
		$this->raw->set( $this->cache->key( 42, 'grp' ), 'v-int-key' );

		$result = $this->cache->get_multiple( [ 'srv', 'rt', 42, 'missing' ], 'grp' );

		$this->assertSame(
			[
				'srv'     => 'v-server',
				'rt'      => 'v-runtime',
				42        => 'v-int-key',
				'missing' => false,
			],
			$result,
			'Values must be keyed by the given keys, in input order, false for misses.'
		);

		// Fetched values must land in the runtime cache.
		$this->raw->delete( $this->cache->key( 'srv', 'grp' ) );
		$this->assertSame( 'v-server', $this->cache->get( 'srv', 'grp' ) );
	}

	public function test_get_multiple_respects_non_persistent_groups_and_force() {
		$this->cache->add_non_persistent_groups( [ 'np' ] );
		$this->cache->set( 'local', 'lv', 'np' );

		$this->assertSame(
			[
				'local' => 'lv',
				'nope'  => false,
			],
			$this->cache->get_multiple( [ 'local', 'nope' ], 'np' )
		);

		// Force must bypass the runtime cache and consult the server.
		$this->cache->set( 'f', 'stale', 'grp' );
		$this->raw->set( $this->cache->key( 'f', 'grp' ), 'fresh' );
		$this->assertSame( [ 'f' => 'fresh' ], $this->cache->get_multiple( [ 'f' ], 'grp', true ) );

		// A forced miss must also evict the stale runtime value.
		$this->raw->delete( $this->cache->key( 'f', 'grp' ) );
		$this->assertSame( [ 'f' => false ], $this->cache->get_multiple( [ 'f' ], 'grp', true ) );
		$this->assertFalse( $this->cache->get( 'f', 'grp' ), 'A value gone from the server must not be served from the runtime cache.' );
	}

	public function test_get_multiple_clears_a_runtime_sentinel_like_get() {
		$key = $this->cache->key( 'sent', 'grp' );

		$this->cache->cache[ $key ] = 'checkthedatabaseplease';

		$this->assertSame( [ 'sent' => false ], $this->cache->get_multiple( [ 'sent' ], 'grp' ) );
		$this->assertArrayNotHasKey( $key, $this->cache->cache, 'The sentinel must be evicted from the runtime cache.' );
	}

	public function test_set_multiple_reports_failure_and_rolls_back_the_runtime_cache() {
		$backup                       = $GLOBALS['memcached_servers'];
		$GLOBALS['memcached_servers'] = [ '127.0.0.1:11299' ];

		try {
			$broken = new WP_Object_Cache();

			// 'a b' and 'ab' collide after key() whitespace stripping; both must still be reported as failed.
			$result = $broken->set_multiple(
				[
					'x'   => 'v',
					'a b' => 'first',
					'ab'  => 'second',
				],
				'grp'
			);

			$this->assertSame(
				[
					'x'   => false,
					'a b' => false,
					'ab'  => false,
				],
				$result
			);
			$this->assertArrayNotHasKey( $broken->key( 'x', 'grp' ), $broken->cache, 'Rejected values must not linger in the runtime cache.' );
			$this->assertArrayNotHasKey( $broken->key( 'ab', 'grp' ), $broken->cache );
		} finally {
			$GLOBALS['memcached_servers'] = $backup;
		}
	}

	public function test_set_multiple_reports_a_result_per_key() {
		// Memcached rejects keys over 250 bytes, whatever their position in the batch.
		$long = str_repeat( 'k', 300 );

		$this->assertSame(
			[
				$long => false,
				'ok'  => true,
			],
			$this->cache->set_multiple(
				[
					$long => 'v',
					'ok'  => 'v',
				],
				'grp'
			)
		);
		$this->assertSame(
			[
				'ok'  => true,
				$long => false,
			],
			$this->cache->set_multiple(
				[
					'ok'  => 'v',
					$long => 'v',
				],
				'grp'
			)
		);
		$this->assertArrayNotHasKey( $this->cache->key( $long, 'grp' ), $this->cache->cache, 'A rejected value must not linger in the runtime cache.' );
		$this->assertSame( 'v', $this->raw->get( $this->cache->key( 'ok', 'grp' ) ) );
	}

	public function test_set_multiple_stores_values_on_the_server() {
		$this->cache->add_non_persistent_groups( [ 'np' ] );

		$result = $this->cache->set_multiple(
			[
				'a' => 'va',
				'b' => [ 'nested' => true ],
			],
			'grp'
		);
		$this->assertSame( [ 'a' => true, 'b' => true ], $result );
		$this->assertSame( 'va', $this->raw->get( $this->cache->key( 'a', 'grp' ) ) );
		$this->assertSame( [ 'nested' => true ], $this->raw->get( $this->cache->key( 'b', 'grp' ) ) );

		$this->cache->set_multiple( [ 'c' => 'local' ], 'np' );
		$this->assertFalse( $this->raw->get( $this->cache->key( 'c', 'np' ) ), 'Non-persistent values must not reach the server.' );
		$this->assertSame( 'local', $this->cache->get( 'c', 'np' ) );
	}

	public function test_add_multiple_respects_existing_keys() {
		$this->cache->set( 'taken', 'orig', 'grp' );

		$result = $this->cache->add_multiple( [ 'taken' => 'other', 'free' => 'nv' ], 'grp' );

		$this->assertSame( [ 'taken' => false, 'free' => true ], $result );
		$this->assertSame( 'orig', $this->cache->get( 'taken', 'grp' ) );
	}

	public function test_delete_multiple_removes_keys() {
		$this->cache->set( 'd1', 'v', 'grp' );
		$this->cache->set( 'd2', 'v', 'grp' );

		$result = $this->cache->delete_multiple( [ 'd1', 'd2', 'd3' ], 'grp' );

		$this->assertSame( [ 'd1' => true, 'd2' => true, 'd3' => false ], $result );
		$this->assertFalse( $this->raw->get( $this->cache->key( 'd1', 'grp' ) ) );
	}

	public function test_flush_runtime_clears_only_the_runtime_cache() {
		$this->cache->set( 'kept', 'v', 'grp' );
		$this->raw->delete( $this->cache->key( 'kept', 'grp' ) );
		$this->raw->set( $this->cache->key( 'srv-only', 'grp' ), 'sv' );

		$this->assertTrue( $this->cache->flush_runtime() );

		$this->assertFalse( $this->cache->get( 'kept', 'grp' ), 'Runtime-only value must be gone after flush_runtime.' );
		$this->assertSame( 'sv', $this->cache->get( 'srv-only', 'grp' ), 'Server values must survive flush_runtime.' );
	}

	public function test_flush_runtime_clears_the_debug_log() {
		$this->cache->debug = true;
		$this->cache->set( 'logged', 'v', 'grp' );
		$this->cache->get( 'logged', 'grp' );
		$this->assertNotSame( [], $this->cache->group_ops );

		$this->cache->flush_runtime();

		$this->assertSame( [], $this->cache->group_ops, 'Long-running processes rely on flush_runtime to release the op log.' );
	}

	public function test_wp_cache_supports_reports_the_implemented_features() {
		foreach ( [ 'get_multiple', 'set_multiple', 'add_multiple', 'delete_multiple', 'flush_runtime' ] as $feature ) {
			$this->assertTrue( wp_cache_supports( $feature ), "$feature must be supported" );
		}

		$this->assertFalse( wp_cache_supports( 'flush_group' ) );
	}

	public function test_wp_cache_set_multi_passes_the_caller_expiration_through() {
		wp_cache_init();
		wp_cache_set_multi( [ [ 'ttl-multi', 'v', 'grp' ] ], 1 );

		$this->assertSame( 'v', $GLOBALS['wp_object_cache']->get( 'ttl-multi', 'grp' ) );

		sleep( 2 );

		$fresh = new WP_Object_Cache();
		$this->assertFalse( $fresh->get( 'ttl-multi', 'grp', true, $found ), 'The one-second expiration must reach the server.' );
		$this->assertFalse( $found );
	}

	public function test_flush_clears_the_server() {
		$this->cache->set( 'wipe', 'v', 'grp' );

		$this->cache->flush();

		$this->assertFalse( $this->raw->get( $this->cache->key( 'wipe', 'grp' ) ) );
	}

	public function test_get_multi_mixes_runtime_and_server_hits_with_false_for_misses() {
		$this->cache->set( 'a', 'va', 'grp' );
		$this->raw->set( $this->cache->key( 'b', 'other' ), 'vb' );

		$result = $this->cache->get_multi(
			[
				[ 'a', 'grp' ],
				[ 'b', 'other' ],
				[ 'missing', 'grp' ],
				'bare-key',
			]
		);

		$this->assertSame( [ 'va', 'vb', false, false ], $result );

		// Fetched values must land in the runtime cache.
		$this->assertSame( 'vb', $this->cache->get( 'b', 'other' ) );

		// Order contract: runtime-cache hits come first, then fetched keys, regardless of request order.
		$this->raw->set( $this->cache->key( 'server-side', 'grp' ), 'vs' );
		$this->assertSame(
			[ 'va', 'vs' ],
			$this->cache->get_multi( [ [ 'server-side', 'grp' ], [ 'a', 'grp' ] ] )
		);
	}

	public function test_client_is_persistent_and_tuned() {
		new WP_Object_Cache();
		$mc = $this->default_client( new WP_Object_Cache() );

		$this->assertTrue( $mc->isPersistent(), 'The connection must use a persistent id.' );
		$this->assertCount( 1, $mc->getServerList(), 'Reconfiguring a persistent instance must not duplicate servers.' );
		$this->assertSame( 1, (int) $mc->getOption( Memcached::OPT_TCP_NODELAY ) );
		$this->assertSame( 1, (int) $mc->getOption( Memcached::OPT_LIBKETAMA_COMPATIBLE ) );
		$this->assertSame( 500, (int) $mc->getOption( Memcached::OPT_CONNECT_TIMEOUT ) );

		// Configure-once proof: a changed option on the persistent handle must survive another construction.
		$mc->setOption( Memcached::OPT_CONNECT_TIMEOUT, 750 );

		try {
			new WP_Object_Cache();
			$this->assertSame( 750, (int) $mc->getOption( Memcached::OPT_CONNECT_TIMEOUT ), 'Options must not be reapplied on reuse.' );
		} finally {
			$mc->setOption( Memcached::OPT_CONNECT_TIMEOUT, 500 );
		}
	}

	public function test_filtered_client_options_get_their_own_handle() {
		$override = static function ( $options ) {
			$options[ Memcached::OPT_CONNECT_TIMEOUT ] = 650;

			return $options;
		};
		add_filter( 'wp_memcached/client_options', $override );

		try {
			$filtered = $this->default_client( new WP_Object_Cache() );
		} finally {
			remove_filter( 'wp_memcached/client_options', $override );
		}

		$this->assertSame( 650, (int) $filtered->getOption( Memcached::OPT_CONNECT_TIMEOUT ) );

		// Same server list, other options: the unfiltered handle must be untouched by the filtered one.
		$default = $this->default_client( new WP_Object_Cache() );
		$this->assertSame( 500, (int) $default->getOption( Memcached::OPT_CONNECT_TIMEOUT ) );
	}

	public function test_client_options_filter_returning_a_non_array_keeps_the_defaults() {
		add_filter( 'wp_memcached/client_options', '__return_null' );

		try {
			$mc = $this->default_client( new WP_Object_Cache() );
		} finally {
			remove_filter( 'wp_memcached/client_options', '__return_null' );
		}

		$this->assertSame( 500, (int) $mc->getOption( Memcached::OPT_CONNECT_TIMEOUT ) );
		$this->assertSame( 1, (int) $mc->getOption( Memcached::OPT_TCP_NODELAY ) );
	}

	public function test_a_string_server_list_is_accepted() {
		$backup                       = $GLOBALS['memcached_servers'];
		$GLOBALS['memcached_servers'] = [ 'default' => '127.0.0.1:11211' ];

		try {
			$cache = new WP_Object_Cache();
		} finally {
			$GLOBALS['memcached_servers'] = $backup;
		}

		$this->assertTrue( $cache->set( 'string-config', 'v', 'grp' ) );
	}

	public function test_group_ops_are_only_recorded_when_debugging() {
		$this->cache->debug = false;
		$this->cache->set( 'quiet', 'v', 'grp' );
		$this->cache->get( 'quiet', 'grp' );
		$this->cache->delete( 'quiet', 'grp' );

		$this->assertSame( [], $this->cache->group_ops, 'No op log must be recorded with debugging off.' );
		$this->assertSame( 1, $this->cache->stats['get'], 'Stats counters must still be recorded.' );

		$this->cache->debug = true;
		$this->cache->set( 'loud', 'v', 'grp' );
		$this->cache->get( 'loud', 'grp' );

		$this->assertArrayHasKey( 'grp', $this->cache->group_ops );
		$this->assertContains( 'get loud', $this->cache->group_ops['grp'] );
	}

	public function test_global_group_roundtrip() {
		$this->cache->add_global_groups( [ 'site-options-test' ] );
		$this->cache->set( 'k', 'v', 'site-options-test' );

		$fresh = new WP_Object_Cache();
		$fresh->add_global_groups( [ 'site-options-test' ] );

		$this->assertSame( 'v', $fresh->get( 'k', 'site-options-test' ) );
	}
}
