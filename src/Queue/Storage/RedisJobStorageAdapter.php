<?php
/**
 * Redis storage adapter.
 *
 * @package Callismart\Background
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Background\Queue\Storage;

use Callismart\Background\Exceptions\StorageException;
use Callismart\Background\Queue\JobDTO;
use DateTimeImmutable;
use JsonException;
use Redis;
use RedisException;
use RuntimeException;

/**
 * Keeps jobs in Redis (requires the phpredis extension).
 *
 *   $redis = new Redis();
 *   $redis->connect( '127.0.0.1', 6379 );
 *   $storage = new RedisJobStorageAdapter( $redis, 'myapp:jobs:' );
 *
 * Every change runs as one Lua script, so it is atomic: two workers never
 * claim the same job, and the indexes always agree with the jobs.
 *
 * Keys, all under the prefix:
 *   job:<id>         hash   the job's fields (payload and result as JSON; null fields left out)
 *   seq, failed_seq  string the last job ID and archive ID given out
 *   jobs             zset   every active job, by ID
 *   status:<status>  zset   active jobs by status, by ID
 *   waiting:<queue>  zset   pending and retrying jobs, by available_at
 *   ready:<queue>    zset   jobs that became available, in claim order
 *   completed        zset   completed jobs, by completed_at (for purging)
 *   failed           zset   the archive, by failed_at
 *   failed:<id>      hash   an archived job
 *
 * Claiming a job and writing one are O(log n). Listings that filter by
 * more than a status read the matching jobs and filter them in PHP, so
 * they suit admin screens rather than very large queues.
 *
 * The connection may use a key prefix (Redis::OPT_PREFIX) but no
 * serializer or compression: the scripts store plain strings. Redis
 * Cluster is not supported.
 */
class RedisJobStorageAdapter implements JobStorageAdapterInterface {

	/**
	 * Hash fields of a job, in JobDTO order.
	 */
	private const FIELDS = [
		JobDTO::KEY_JOB_CLASS, JobDTO::KEY_QUEUE, JobDTO::KEY_PRIORITY, JobDTO::KEY_STATUS, JobDTO::KEY_PAYLOAD,
		JobDTO::KEY_ATTEMPTS, JobDTO::KEY_MAX_ATTEMPTS, JobDTO::KEY_AVAILABLE_AT, JobDTO::KEY_CREATED_AT,
		JobDTO::KEY_STARTED_AT, JobDTO::KEY_COMPLETED_AT, JobDTO::KEY_RESULT, JobDTO::KEY_ERROR_MESSAGE,
	];

	/**
	 * Lua shared by every script: the index helpers.
	 *
	 * ARGV[1] is always the key prefix.
	 */
	private const LUA_LIB = <<<'LUA'
local p = ARGV[1]
-- Sorted set members are IDs zero-padded to 20 digits, so equal scores fall back to ID order.
local function pad( id ) return string.format( '%020d', tonumber( id ) ) end
local function unindex( id )
	local key = p .. 'job:' .. id
	local status = redis.call( 'HGET', key, 'status' )
	local queue = redis.call( 'HGET', key, 'queue' )
	local member = pad( id )
	redis.call( 'ZREM', p .. 'jobs', member )
	redis.call( 'ZREM', p .. 'completed', member )
	if status then redis.call( 'ZREM', p .. 'status:' .. status, member ) end
	if queue then
		redis.call( 'ZREM', p .. 'waiting:' .. queue, member )
		redis.call( 'ZREM', p .. 'ready:' .. queue, member )
	end
end
local function index( id, status, queue, available_ts, completed_ts )
	local member = pad( id )
	redis.call( 'ZADD', p .. 'jobs', tonumber( id ), member )
	redis.call( 'ZADD', p .. 'status:' .. status, tonumber( id ), member )
	if status == 'pending' or status == 'retrying' then
		redis.call( 'ZADD', p .. 'waiting:' .. queue, tonumber( available_ts ), member )
	end
	if status == 'completed' and completed_ts ~= '' then
		redis.call( 'ZADD', p .. 'completed', tonumber( completed_ts ), member )
	end
end
LUA;

	/**
	 * Insert or update a job.
	 *
	 * ARGV: prefix, mode (insert|update), id (update), expected status ('' = any),
	 * status, queue, available_ts, completed_ts, then field/value pairs.
	 * Returns the job ID, or 0 when an update found no job (or another status).
	 */
	private const LUA_SAVE = <<<'LUA'
local mode, id, expected = ARGV[2], ARGV[3], ARGV[4]
local status, queue, available_ts, completed_ts = ARGV[5], ARGV[6], ARGV[7], ARGV[8]
local created
if mode == 'insert' then
	id = tostring( redis.call( 'INCR', p .. 'seq' ) )
else
	local key = p .. 'job:' .. id
	if redis.call( 'EXISTS', key ) == 0 then return 0 end
	if expected ~= '' and redis.call( 'HGET', key, 'status' ) ~= expected then return 0 end
	created = redis.call( 'HGET', key, 'created_at' )
	unindex( id )
	redis.call( 'DEL', key )
end
local key = p .. 'job:' .. id
local fields = {}
for i = 9, #ARGV, 2 do
	if not ( created and ARGV[i] == 'created_at' ) then
		fields[#fields + 1] = ARGV[i]
		fields[#fields + 1] = ARGV[i + 1]
	end
end
if created then
	fields[#fields + 1] = 'created_at'
	fields[#fields + 1] = created
end
redis.call( 'HSET', key, unpack( fields ) )
index( id, status, queue, available_ts, completed_ts )
return tonumber( id )
LUA;

	/**
	 * Claim the next job.
	 *
	 * ARGV: prefix, now_ts, now (Y-m-d H:i:s), then the queues in claim order.
	 * Returns { id, HGETALL } of the claimed job, or false.
	 */
	private const LUA_CLAIM = <<<'LUA'
local now_ts, now = ARGV[2], ARGV[3]
for i = 4, #ARGV do
	local queue = ARGV[i]
	local waiting, ready = p .. 'waiting:' .. queue, p .. 'ready:' .. queue
	-- Every due job moves to ready once, so claims keep the full priority order.
	local due = redis.call( 'ZRANGEBYSCORE', waiting, '-inf', now_ts, 'WITHSCORES' )
	for j = 1, #due, 2 do
		local priority = tonumber( redis.call( 'HGET', p .. 'job:' .. tonumber( due[j] ), 'priority' ) or 5 )
		redis.call( 'ZADD', ready, priority * 10000000000 + tonumber( due[j + 1] ), due[j] )
		redis.call( 'ZREM', waiting, due[j] )
	end
	local top = redis.call( 'ZRANGE', ready, 0, 0 )
	if top[1] then
		local id = tostring( tonumber( top[1] ) )
		local key = p .. 'job:' .. id
		local old = redis.call( 'HGET', key, 'status' )
		redis.call( 'ZREM', ready, top[1] )
		redis.call( 'HSET', key, 'status', 'running', 'started_at', now )
		redis.call( 'HINCRBY', key, 'attempts', 1 )
		if old then redis.call( 'ZREM', p .. 'status:' .. old, top[1] ) end
		redis.call( 'ZADD', p .. 'status:running', tonumber( id ), top[1] )
		return { id, redis.call( 'HGETALL', key ) }
	end
end
return false
LUA;

	/**
	 * Remove a job.
	 *
	 * ARGV: prefix, id. Returns 1 when it was there, else 0.
	 */
	private const LUA_REMOVE = <<<'LUA'
local id = ARGV[2]
if redis.call( 'EXISTS', p .. 'job:' .. id ) == 0 then return 0 end
unindex( id )
redis.call( 'DEL', p .. 'job:' .. id )
return 1
LUA;

	/**
	 * Archive a job.
	 *
	 * ARGV: prefix, id, expected status ('' = any), failed_ts, then field/value pairs.
	 * Returns 1, or 0 when the job is not in the expected status.
	 */
	private const LUA_ARCHIVE = <<<'LUA'
local id, expected, failed_ts = ARGV[2], ARGV[3], ARGV[4]
local key = p .. 'job:' .. id
if expected ~= '' and redis.call( 'HGET', key, 'status' ) ~= expected then return 0 end
local archive_id = redis.call( 'INCR', p .. 'failed_seq' )
local fields = {}
for i = 5, #ARGV do fields[#fields + 1] = ARGV[i] end
redis.call( 'HSET', p .. 'failed:' .. archive_id, unpack( fields ) )
redis.call( 'ZADD', p .. 'failed', tonumber( failed_ts ), pad( archive_id ) )
if redis.call( 'EXISTS', key ) == 1 then
	unindex( id )
	redis.call( 'DEL', key )
end
return 1
LUA;

	/**
	 * Purge completed jobs.
	 *
	 * ARGV: prefix, cutoff_ts. Returns the number purged.
	 */
	private const LUA_PURGE_COMPLETED = <<<'LUA'
local ids = redis.call( 'ZRANGEBYSCORE', p .. 'completed', '-inf', ARGV[2] )
local purged = 0
for _, member in ipairs( ids ) do
	local id = tostring( tonumber( member ) )
	if redis.call( 'HGET', p .. 'job:' .. id, 'status' ) == 'completed' then
		unindex( id )
		redis.call( 'DEL', p .. 'job:' .. id )
		purged = purged + 1
	else
		redis.call( 'ZREM', p .. 'completed', member )
	end
end
return purged
LUA;

	/**
	 * Purge archived jobs.
	 *
	 * ARGV: prefix, cutoff_ts. Returns the number purged.
	 */
	private const LUA_PURGE_FAILED = <<<'LUA'
local ids = redis.call( 'ZRANGEBYSCORE', p .. 'failed', '-inf', ARGV[2] )
for _, member in ipairs( ids ) do
	redis.call( 'DEL', p .. 'failed:' .. tonumber( member ) )
	redis.call( 'ZREM', p .. 'failed', member )
end
return #ids
LUA;

	/**
	 * SHA1 of each loaded script.
	 *
	 * @var array<string, string>
	 */
	private array $shas = [];

	/**
	 * The prefix as Redis sees it (the connection's OPT_PREFIX, then ours),
	 * for keys built inside the scripts.
	 *
	 * @var string
	 */
	private string $lua_prefix;

	/**
	 * Constructor.
	 *
	 * @param Redis  $redis  A connected phpredis client, without a serializer or compression.
	 * @param string $prefix Prefix of every key this adapter uses.
	 * @throws StorageException When the connection uses a serializer or compression.
	 */
	public function __construct(
		private Redis $redis,
		private string $prefix = 'background:'
	) {
		if ( Redis::SERIALIZER_NONE !== $redis->getOption( Redis::OPT_SERIALIZER ) ) {
			throw new StorageException( 'RedisJobStorageAdapter: the Redis connection must not use a serializer (Redis::OPT_SERIALIZER).' );
		}

		if ( defined( 'Redis::OPT_COMPRESSION' ) && defined( 'Redis::COMPRESSION_NONE' ) && Redis::COMPRESSION_NONE !== $redis->getOption( Redis::OPT_COMPRESSION ) ) {
			throw new StorageException( 'RedisJobStorageAdapter: the Redis connection must not use compression (Redis::OPT_COMPRESSION).' );
		}

		$this->lua_prefix = (string) $redis->getOption( Redis::OPT_PREFIX ) . $prefix;
	}

	/*
	|------------------
	| Write operations
	|------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function enqueue( JobDTO $job ) : JobDTO {
		$id = (int) $this->run( self::LUA_SAVE, array_merge( [ 'insert', '0', '' ], $this->index_args( $job ), $this->pairs( $job ) ) );

		if ( $id < 1 ) {
			throw new StorageException( sprintf( 'RedisJobStorageAdapter: failed to enqueue job "%s".', $job->get_job_class() ) );
		}

		return $job->with( JobDTO::KEY_ID, $id );
	}

	/**
	 * {@inheritdoc}
	 */
	public function dequeue( ?string $queue = null ) : ?JobDTO {
		$queues = null === $queue ? [ JobDTO::QUEUE_CRITICAL, JobDTO::QUEUE_DEFAULT, JobDTO::QUEUE_LOW ] : [ $queue ];
		$now    = time();
		$result = $this->run( self::LUA_CLAIM, array_merge( [ (string) $now, gmdate( 'Y-m-d H:i:s', $now ) ], $queues ) );

		if ( ! is_array( $result ) ) {
			return null;
		}

		return $this->hash_to_dto( (int) $result[0], $this->pairs_to_hash( $result[1] ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function update_job( JobDTO $job ) : JobDTO {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			throw new RuntimeException( 'RedisJobStorageAdapter: cannot update a job that has no ID.' );
		}

		$this->run( self::LUA_SAVE, array_merge( [ 'update', (string) $id, '' ], $this->index_args( $job ), $this->pairs( $job ) ) );

		return clone $job;
	}

	/**
	 * {@inheritdoc}
	 */
	public function remove_job( JobDTO $job ) : bool {
		$id = (int) $job->get( JobDTO::KEY_ID );

		return $id > 0 && 1 === (int) $this->run( self::LUA_REMOVE, [ (string) $id ] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function archive_failed_job( JobDTO $job ) : bool {
		return $this->archive( $job, '' );
	}

	/*
	|-----------------------
	| Single-record lookups
	|-----------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_job_by_id( int $id ) : ?JobDTO {
		if ( $id < 1 ) {
			return null;
		}

		$hash = $this->call( fn () => $this->redis->hGetAll( $this->prefix . 'job:' . $id ) );

		return is_array( $hash ) && [] !== $hash ? $this->hash_to_dto( $id, $hash ) : null;
	}

	/*
	|--------------------
	| Listing operations
	|--------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_jobs_by_status( int $page, int $limit, string $status, ?string $queue = null ) : array {
		return $this->get_jobs( $page, $limit, $queue, $status );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_jobs( int $page, int $limit, ?string $queue = null, ?string $status = null, ?string $job_class = null ) : array {
		$jobs = $this->matching_jobs( $queue, $status, $job_class );

		usort(
			$jobs,
			static fn ( JobDTO $a, JobDTO $b ) : int => [ $a->to_array()['created_at'], $a->get( JobDTO::KEY_ID ) ] <=> [ $b->to_array()['created_at'], $b->get( JobDTO::KEY_ID ) ]
		);

		return array_slice( $jobs, $this->offset( $page, $limit ), max( 0, $limit ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_failed_jobs( int $page, int $limit, ?string $queue = null, ?string $job_class = null ) : array {
		$limit = max( 0, $limit );

		if ( 0 === $limit ) {
			return [];
		}

		// Without filters, page in Redis; with filters, read all and filter.
		$members = null === $queue && null === $job_class
			? $this->call( fn () => $this->redis->zRevRange( $this->prefix . 'failed', $this->offset( $page, $limit ), $this->offset( $page, $limit ) + $limit - 1 ) )
			: $this->call( fn () => $this->redis->zRevRange( $this->prefix . 'failed', 0, -1 ) );

		$jobs = [];

		foreach ( (array) $members as $member ) {
			$hash = $this->call( fn () => $this->redis->hGetAll( $this->prefix . 'failed:' . (int) $member ) );

			if ( ! is_array( $hash ) || [] === $hash ) {
				continue;
			}

			if ( ( null !== $queue && ( $hash['queue'] ?? null ) !== $queue ) || ( null !== $job_class && ( $hash['job_class'] ?? null ) !== $job_class ) ) {
				continue;
			}

			$hash['status']       = JobDTO::STATUS_FAILED;
			$hash['available_at'] = $hash['failed_at'];

			$jobs[] = $this->hash_to_dto( (int) $hash['id'], $hash );
		}

		return null === $queue && null === $job_class ? $jobs : array_slice( $jobs, $this->offset( $page, $limit ), $limit );
	}

	/*
	|---------------------
	| Counting operations
	|---------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function count_jobs_by_status( string $status, ?string $queue = null ) : int {
		return $this->count_jobs( $queue, $status );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_jobs( ?string $queue = null, ?string $status = null, ?string $job_class = null ) : int {
		if ( null === $queue && null === $job_class ) {
			return (int) $this->call( fn () => $this->redis->zCard( $this->prefix . ( null === $status ? 'jobs' : 'status:' . $status ) ) );
		}

		return count( $this->matching_jobs( $queue, $status, $job_class ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function count_failed_jobs( ?string $queue = null, ?string $job_class = null ) : int {
		if ( null === $queue && null === $job_class ) {
			return (int) $this->call( fn () => $this->redis->zCard( $this->prefix . 'failed' ) );
		}

		return count( $this->get_failed_jobs( 1, PHP_INT_MAX, $queue, $job_class ) );
	}

	/*
	|-----------------------
	| Maintenance operations
	|-----------------------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function release_stale_running_jobs( int $timeout_seconds = 300 ) : int {
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - $timeout_seconds );
		$released = 0;

		foreach ( $this->jobs_in( 'status:' . JobDTO::STATUS_RUNNING ) as $job ) {
			$started = $job->to_array()['started_at'];

			if ( null === $started || $started > $cutoff ) {
				continue;
			}

			if ( $job->has_exceeded_max_attempts() ) {
				$job = $job->set( JobDTO::KEY_ERROR_MESSAGE, 'Worker timeout — max attempts exceeded.' )
					->set( JobDTO::KEY_STATUS, JobDTO::STATUS_FAILED );

				$released += $this->archive( $job, JobDTO::STATUS_RUNNING ) ? 1 : 0;
				continue;
			}

			// Only if no worker finished it in the meantime.
			$retry = $job->with( JobDTO::KEY_STATUS, JobDTO::STATUS_RETRYING );

			$released += (int) $this->run(
				self::LUA_SAVE,
				array_merge( [ 'update', (string) $job->get( JobDTO::KEY_ID ), JobDTO::STATUS_RUNNING ], $this->index_args( $retry ), $this->pairs( $retry ) )
			) > 0 ? 1 : 0;
		}

		return $released;
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_completed_jobs( int $older_than_days = 7 ) : int {
		return (int) $this->run( self::LUA_PURGE_COMPLETED, [ (string) ( time() - $older_than_days * 86400 ) ] );
	}

	/**
	 * {@inheritdoc}
	 */
	public function purge_failed_jobs( int $older_than_days = 30 ) : int {
		return (int) $this->run( self::LUA_PURGE_FAILED, [ (string) ( time() - $older_than_days * 86400 ) ] );
	}

	/*
	|----------
	| Identity
	|----------
	*/

	/**
	 * {@inheritdoc}
	 */
	public function get_adapter_id() : string {
		return 'redis';
	}

	/*
	|---------
	| Helpers
	|---------
	*/

	/**
	 * Archive a job, optionally only while it has a given status.
	 *
	 * @param JobDTO $job
	 * @param string $expected_status '' for any.
	 * @return bool
	 */
	private function archive( JobDTO $job, string $expected_status ) : bool {
		$id = (int) $job->get( JobDTO::KEY_ID );

		if ( $id < 1 ) {
			return false;
		}

		$now   = time();
		$pairs = array_merge(
			$this->pairs( $job->with( JobDTO::KEY_STATUS, JobDTO::STATUS_FAILED ) ),
			[ 'id', (string) $id, 'failed_at', gmdate( 'Y-m-d H:i:s', $now ) ]
		);

		return 1 === (int) $this->run( self::LUA_ARCHIVE, array_merge( [ (string) $id, $expected_status, (string) $now ], $pairs ) );
	}

	/**
	 * Active jobs matching the filters, read from the narrowest index.
	 *
	 * @return JobDTO[]
	 */
	private function matching_jobs( ?string $queue, ?string $status, ?string $job_class ) : array {
		$jobs = $this->jobs_in( null === $status ? 'jobs' : 'status:' . $status );

		return array_values(
			array_filter(
				$jobs,
				static fn ( JobDTO $job ) : bool => ( null === $queue || $job->get( JobDTO::KEY_QUEUE ) === $queue )
					&& ( null === $job_class || $job->get_job_class() === $job_class )
			)
		);
	}

	/**
	 * Every job listed in an index.
	 *
	 * @param string $index Key without the prefix.
	 * @return JobDTO[]
	 */
	private function jobs_in( string $index ) : array {
		$members = (array) $this->call( fn () => $this->redis->zRange( $this->prefix . $index, 0, -1 ) );
		$jobs    = [];

		foreach ( array_chunk( $members, 200 ) as $chunk ) {
			$hashes = $this->call(
				function () use ( $chunk ) : array {
					$pipe = $this->redis->multi( Redis::PIPELINE );

					foreach ( $chunk as $member ) {
						$pipe->hGetAll( $this->prefix . 'job:' . (int) $member );
					}

					return (array) $pipe->exec();
				}
			);

			foreach ( $chunk as $i => $member ) {
				if ( is_array( $hashes[ $i ] ?? null ) && [] !== $hashes[ $i ] ) {
					$jobs[] = $this->hash_to_dto( (int) $member, $hashes[ $i ] );
				}
			}
		}

		return $jobs;
	}

	/**
	 * Index arguments of the save script: status, queue, available_ts, completed_ts.
	 *
	 * @param JobDTO $job
	 * @return string[]
	 */
	private function index_args( JobDTO $job ) : array {
		$completed = $job->get( JobDTO::KEY_COMPLETED_AT );

		return [
			(string) $job->get( JobDTO::KEY_STATUS ),
			(string) $job->get( JobDTO::KEY_QUEUE ),
			(string) $job->get( JobDTO::KEY_AVAILABLE_AT )->getTimestamp(),
			$completed instanceof DateTimeImmutable ? (string) $completed->getTimestamp() : '',
		];
	}

	/**
	 * A job as hash field/value pairs; null fields are left out.
	 *
	 * @param JobDTO $job
	 * @return string[]
	 * @throws StorageException When the payload or result cannot be encoded.
	 */
	private function pairs( JobDTO $job ) : array {
		$row   = $job->to_array();
		$pairs = [];

		foreach ( self::FIELDS as $field ) {
			$value = $row[ $field ] ?? null;

			if ( null === $value ) {
				continue;
			}

			if ( JobDTO::KEY_PAYLOAD === $field || JobDTO::KEY_RESULT === $field ) {
				try {
					$value = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
				} catch ( JsonException $e ) {
					throw new StorageException( 'RedisJobStorageAdapter: a job payload or result cannot be stored as JSON: ' . $e->getMessage(), 0, $e );
				}
			}

			$pairs[] = $field;
			$pairs[] = (string) $value;
		}

		return $pairs;
	}

	/**
	 * Turn a flat HGETALL reply from Lua into a field => value array.
	 *
	 * @param array<int, string> $pairs
	 * @return array<string, string>
	 */
	private function pairs_to_hash( array $pairs ) : array {
		$hash = [];

		for ( $i = 0, $n = count( $pairs ); $i + 1 < $n; $i += 2 ) {
			$hash[ (string) $pairs[ $i ] ] = (string) $pairs[ $i + 1 ];
		}

		return $hash;
	}

	/**
	 * Build a JobDTO from a stored hash.
	 *
	 * @param int                   $id
	 * @param array<string, string> $hash
	 * @return JobDTO
	 */
	private function hash_to_dto( int $id, array $hash ) : JobDTO {
		$payload = isset( $hash['payload'] ) ? json_decode( $hash['payload'], true ) : [];

		return new JobDTO(
			[
				JobDTO::KEY_ID            => $id,
				JobDTO::KEY_JOB_CLASS     => $hash['job_class'] ?? '',
				JobDTO::KEY_QUEUE         => $hash['queue'] ?? JobDTO::QUEUE_DEFAULT,
				JobDTO::KEY_PRIORITY      => (int) ( $hash['priority'] ?? 5 ),
				JobDTO::KEY_STATUS        => $hash['status'] ?? JobDTO::STATUS_PENDING,
				JobDTO::KEY_PAYLOAD       => is_array( $payload ) ? $payload : [],
				JobDTO::KEY_ATTEMPTS      => (int) ( $hash['attempts'] ?? 0 ),
				JobDTO::KEY_MAX_ATTEMPTS  => (int) ( $hash['max_attempts'] ?? 3 ),
				JobDTO::KEY_AVAILABLE_AT  => $hash['available_at'] ?? JobDTO::now(),
				JobDTO::KEY_CREATED_AT    => $hash['created_at'] ?? JobDTO::now(),
				JobDTO::KEY_STARTED_AT    => $hash['started_at'] ?? null,
				JobDTO::KEY_COMPLETED_AT  => $hash['completed_at'] ?? null,
				JobDTO::KEY_RESULT        => isset( $hash['result'] ) ? json_decode( $hash['result'], true ) : null,
				JobDTO::KEY_ERROR_MESSAGE => $hash['error_message'] ?? null,
			]
		);
	}

	/**
	 * Run one of the scripts, loading it once per connection.
	 *
	 * @param string   $script One of the LUA_* constants (without the library).
	 * @param string[] $args   Arguments after the prefix.
	 * @return mixed
	 * @throws StorageException On a Redis error.
	 */
	private function run( string $script, array $args ) : mixed {
		$source = self::LUA_LIB . "\n" . $script;
		$sha    = $this->shas[ $script ] ??= sha1( $source );
		$args   = array_merge( [ $this->lua_prefix ], $args );

		return $this->call(
			function () use ( $sha, $source, $args ) : mixed {
				$this->redis->clearLastError();

				$result = $this->redis->evalSha( $sha, $args, 0 );

				if ( false === $result && null !== ( $error = $this->redis->getLastError() ) && str_starts_with( $error, 'NOSCRIPT' ) ) {
					$this->redis->clearLastError();
					$result = $this->redis->eval( $source, $args, 0 );
				}

				if ( null !== ( $error = $this->redis->getLastError() ) ) {
					$this->redis->clearLastError();
					throw new StorageException( 'RedisJobStorageAdapter: ' . $error );
				}

				return $result;
			}
		);
	}

	/**
	 * Run a Redis call, turning connection errors into StorageException.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 * @throws StorageException
	 */
	private function call( callable $callback ) : mixed {
		try {
			return $callback();
		} catch ( RedisException $e ) {
			throw new StorageException( 'RedisJobStorageAdapter: ' . $e->getMessage(), 0, $e );
		}
	}

	/**
	 * Offset of a page.
	 *
	 * @param int $page  1-indexed; values below 1 count as 1.
	 * @param int $limit
	 * @return int
	 */
	private function offset( int $page, int $limit ) : int {
		return ( max( 1, $page ) - 1 ) * max( 0, $limit );
	}
}
