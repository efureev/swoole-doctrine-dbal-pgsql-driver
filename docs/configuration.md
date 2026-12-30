**English** | [Русский](configuration.ru.md)

# Configuration

There is one source of defaults — `SwooleDoctrinePool\Config\PoolConfig::DEFAULT_*`; the Symfony tree and
standalone mode read the same keys.

## Symfony

```yaml
swoole_doctrine_pool:
  connections:
    default:                      # a name from doctrine.dbal.connections
      enabled: true
      size: 10
      min_idle: 0
      acquire_timeout: 5.0
      connect_timeout: 2.0
      max_lifetime: 3600
      idle_timeout: 300
      max_uses: 0
      validate_idle_after: 5.0
      reset_on_release: discard
      maintenance_interval: 0
    analytics: ~                  # every value at its default
    legacy:
      enabled: false              # stays on plain pdo_pgsql
```

## Without Symfony

The same keys under `driverOptions['pool']` of the DBAL parameters:

```php
'driverOptions' => [
    'pool' => ['size' => 10, 'connect_timeout' => 1.0, 'reset_on_release' => 'discard'],
],
```

Integer keys of `driverOptions` (`PDO::ATTR_*`) go to PDO untouched. `PDO::ATTR_TIMEOUT` is PDO's own connect
deadline: whole seconds per host, 30 by default. It also applies outside a coroutine, where the pool key
`connect_timeout` does not; inside a coroutine use `connect_timeout`. When `connect_timeout` is 30 s or more and
`PDO::ATTR_TIMEOUT` is not set, the pool raises the PDO deadline itself inside a coroutine. It never changes the one you
set: if the PDO deadline expires first, the application gets `ConnectionLost`, not `PoolConnectTimeoutException`. Only
outside a coroutine does libpq move on to the next host when the PDO deadline expires; under the Swoole hook the connect
ends there. `PDO::ATTR_PREFETCH => 0` is not supported: with it the second query on the same connection already fails.

## Keys

| Key | Type | Default | Meaning |
|---|---|---|---|
| `enabled` | bool | `true` | `false` leaves the connection on DoctrineBundle's stock driver |
| `size` | int ≥ 1 | 10 | Maximum number of simultaneously open pool connections **in one worker**. It is also the cap on concurrent DB requests per worker: a lease is held until the end of the HTTP request. `size × workers ≤ max_connections` |
| `min_idle` | int 0..size | 0 | How many idle connections to keep open. Opened on `swoole.worker_start` (Symfony) or `PoolRegistry::warmUpAll()`; maintained by the reaper |
| `acquire_timeout` | float > 0, s | 5.0 | How long to wait for a free connection when all `size` are busy. Afterwards — `PoolExhaustedException` (extends `Doctrine\DBAL\Exception\ConnectionException`), no lease is handed out |
| `connect_timeout` | float ≥ 0.001, s | 2.0 | How long establishing a physical connection may take: host name lookup, TCP, TLS, authentication, `SET NAMES` when `charset` is set. Afterwards the wait is cancelled (`Coroutine::cancel()`), the slot goes back to the pool, the application gets `PoolConnectTimeoutException` (a `Doctrine\DBAL\Exception\ConnectionException`, not a `ConnectionLost`) wrapping `ConnectTimeoutException`. Without it a connect to a stalled Postgres/pgbouncer waits for `PDO::ATTR_TIMEOUT` (30 s per host): it holds the slot and keeps the worker from exiting on recycle. Applies in coroutines only and to the connect only. The deadline covers the whole connect, not each address of a multi-host DSN (`host=a,b`): libpq moves to the next host on an error, not on a deadline, so a first host that hangs without a RST never lets it reach the second. Names in such a list are resolved by libpq itself, blocking the worker: with a silent DNS the deadline does not apply, so list addresses there. The same goes for a name with 16 addresses or more and, when the worker has IPv6, for a name that has both IPv4 and IPv6 addresses or whose DNS does not answer about one of the families. `.inf` leaves only the PDO deadline |
| `max_lifetime` | int ≥ 0, s | 3600 | Lifetime of a physical connection; older ones are closed on release or by maintenance. Survives failover, pgbouncer restarts, backend memory growth. `0` — unlimited |
| `idle_timeout` | int ≥ 0, s | 300 | Idle longer than this — closed by maintenance, but never below `min_idle`. `0` — never |
| `max_uses` | int ≥ 0 | 0 | After how many leases to close the connection forcibly. A safety net against session-state leaks under `rollback_only`. `0` — unlimited |
| `validate_idle_after` | float ≥ 0 \| `~`, s | 5.0 | Before handing out a connection idle longer than this, run `SELECT 1`; a dead one is silently replaced. `0` — always (a round-trip on every acquire from idle), `~` — never |
| `reset_on_release` | `discard` \| `rollback_only` | `discard` | `discard` — `DISCARD ALL` on every release: resets `SET`, the session isolation level, temp tables, advisory locks, LISTEN. `rollback_only` — only the rollback; one round-trip cheaper, session state survives the request. **The `ROLLBACK` of an unfinished transaction happens in both modes** |
| `maintenance_interval` | int ≥ 0, s | 0 | `0` — no timer: expired idle connections are closed lazily when a connection is returned (nothing closes during total silence — until the next release). A positive value adds a `Swoole\Timer` that also sweeps during silence and keeps `min_idle` topped up. A live timer keeps a console command or a custom daemon from exiting and makes `reload_async` wait — enable it only in HTTP workers |

## Values from env

Symfony: numeric nodes accept typed placeholders — `size: '%env(int:DB_POOL_SIZE)%'`,
`acquire_timeout: '%env(float:DB_POOL_ACQUIRE)%'`. `validate_idle_after` accepts any placeholder;
`PoolConfig` parses it at runtime (`""`, `null`, `~` → "never").

Standalone: `PoolConfig::fromArray()` coerces strings itself: `"10"` → 10, `"2.5"` → 2.5, `""`/`"null"`/`"~"` → null.
An unknown key is an `InvalidConfigurationException` (protection against typos like `poolSize`).

## Sizing

The right pool is a **small** one. Postgres throughput is bounded by cores and disks, not by connections:
the practical optimum of *active* connections per instance is about `2 × cores + disks` (≈ 16–20 on an
8-core SSD box) — for the whole cluster, not per worker. Above that, context switches and lock contention
make throughput fall.

### Formula

```
size                          = ceil(rps_per_worker × avg_hold_seconds) + headroom
size × worker_num × instances ≤ ~2 × cores of Postgres        (otherwise: pgBouncer, see below)
size × worker_num × instances ≤ max_connections − headroom for console, migrations, monitoring
```

`avg_hold_seconds` is how long a request **holds** the connection — from its first query until
`kernel.terminate` (or an explicit `close()`), not only the SQL time. It is reported by
`LeaseReleased::heldSeconds`.

Example: 10 workers, 300 RPS per instance, 20 ms hold → 6 busy connections per instance, i.e. less than one
per worker. `size: 10` would keep 100 connections per instance — 15× more than needed, and 500 with five
instances: bad for Postgres.

### Starting profile for high load

```yaml
swoole_doctrine_pool:
  connections:
    default:
      size: 4                  # 4 × 10 workers = 40 per instance; raise only on acquire_timeouts_total
      min_idle: 2              # warm after worker start/recycle (max_request makes recycles frequent)
      acquire_timeout: 2.0     # below the load balancer timeout: a fast 503 beats a queue
      connect_timeout: 0.5     # an in-network connect takes milliseconds; a stalled Postgres must fail fast
      max_lifetime: 1800
      idle_timeout: 60         # give capacity back after a burst
      validate_idle_after: 5.0
      reset_on_release: discard
      maintenance_interval: 10 # HTTP workers only: keeps min_idle and sweeps during silence
```

Swoole side: `worker_num` ≈ CPU cores of the instance (PHP is CPU-bound), a large `max_request`
(each recycle rebuilds the pool).

### What matters more than `size`

1. **Hold time.** The connection is held until `terminate`, including outbound HTTP calls, rendering and
   serialisation after the last query. If a handler does long work after its last SQL, call
   `$connection->close()` right after it — `size` can then be halved.
2. **`rollback_only`** removes one round-trip per request (~0.1–0.3 ms + RTT) — only if the code never touches
   session state (`SET`, `SET SESSION CHARACTERISTICS`, `setTransactionIsolation()`, temp tables, advisory
   locks). A safety net for that mode: `max_uses: 1000`.
3. **`server_version`** in the DBAL configuration: the platform is built without a connection.
4. **Do not raise `size` reactively** on exhaustion. First look at why the hold is long (a slow query, an N+1,
   waiting on an external service while holding the connection). A big pool with slow queries only moves the
   queue into Postgres, where it is more expensive.
5. **Separate pools for separate workloads.** Long analytical queries get their own DBAL connection and pool
   (`analytics: { size: 2, acquire_timeout: 30 }`) so they cannot eat the OLTP slots.

### Tune by these metrics

| Signal | Meaning |
|---|---|
| `waiting > 0` persistently | `size` is too small — or the hold is too long |
| `acquire_timeouts_total` grows | same; clients get `PoolExhaustedException` (503) |
| `connect_timeouts_total` grows | Postgres/pgbouncer does not accept connections in time: overload, network. An exhausted `max_connections` is refused at once (`53300`), and an exhausted pgbouncer pool holds the first query rather than the connect. A bigger `size` will not help |
| `idle ≈ size` all the time | `size` is oversized; lower it and free Postgres memory |
| `created_total` grows fast | worker recycles or a short `max_lifetime` |
| `rollbacks_on_release_total > 0` | handlers leave transactions open — fix the code |

### When a small pool is not enough

- **Many instances/pods.** The pool bounds connections per worker, not per cluster: 20 pods × 10 workers ×
  4 = 800 connections. Put **pgBouncer in transaction mode** (or PgCat/Odyssey) between the application and
  Postgres; `size` may stay as is — the bouncer holds the real limit. The pool is already compatible:
  server-side prepared statements are disabled, `DISCARD ALL` is what the bouncer expects. Transaction-mode
  limits still apply (`LISTEN`, session advisory locks, temp tables across transactions).
- **Failover without restarts** — pgBouncer's `PAUSE/RESUME` is smoother than waiting for
  `ConnectionLost` + `max_lifetime`.

Otherwise pgBouncer is not needed: the pool already reuses connections, resets sessions and bounds their number.

### Other keys

- `acquire_timeout` below the load balancer / client timeout, otherwise the client leaves before the server
  answers 503.
- `acquire_timeout + connect_timeout` is the worst-case wait for a slot plus a new connection, service queries
  excluded (the `SELECT 1` check of a connection that sat idle — see below). Keep
  the sum below
  Swoole's `max_wait_time` (3 s by default): otherwise a recycling worker is killed forcibly together with the
  requests still waiting for the database. The defaults (5 + 2 s) do not meet this rule — set both in HTTP workers.
  An unfinished DNS request keeps the worker beyond `connect_timeout`, until libc gives up: `timeout` × `attempts` from
  `resolv.conf` for every `nameserver`, and longer still with `search`. On glibc images, when the worker has IPv6, a
  single silent domain in `search` is enough: looking for an IPv6 address, libc walks all of them even though the IPv4
  address has been found. Remove such a domain, or end the name with a dot (`db.example.com.`) — `search` does not apply
  to it, but with `sslmode=verify-full` the dot keeps the name from matching the certificate.
- A worker without IPv6 takes the first IPv4 address found through `search`. libpq differs in one case: when the name has
  only an IPv6 address in the first domain, it stops there and fails to connect, while the pool takes the IPv4 address
  from the next domain. If different databases share a short name across `search` domains, use the full name.
- DNS requests take the threads Swoole also uses for files: `aio_worker_num`, 8 per CPU by default. While DNS is silent,
  requests are retried, at most once every 0.25 s, so a shorter `connect_timeout` may not be enough right after a DNS
  outage. Retries stop once three quarters of the threads are taken. The first request about each name
  always goes out: with many servers and few threads, use addresses. Under SWOOLE_THREAD the whole process shares these
  threads, while every worker thread sends its own first request about a name: size `aio_worker_num` for all of them.
  Set it with `Server::set()`. In Swoole 6.3.3 `Coroutine::set()` does not change the number of threads, and the pool
  cannot see a limit set with `swoole_async_set()`: retries then stop only when all the threads are taken.
- While DNS is unavailable, connects use the last address it confirmed, for up to a day. The first one waits for an
  answer for half of `connect_timeout` (1.8 s at most), the next ones for up to 50 ms. If DNS is back but answers slower
  than that, a connect may still go to the previous address during the first seconds. If the database has moved in the
  meantime, the address may belong to another server; `sslmode=verify-full` protects from connecting to a wrong one.
- The pool does not bound the answer to a query already sent. This includes the service queries — the `SELECT 1`
  check, `ROLLBACK` and `DISCARD ALL` on release. The application may interrupt its own query with
  `Coroutine::cancel()`: it ends in `ConnectionLost` with a `CancelledException` in `getPrevious()`, and the connection
  is closed. `cancel($cid, true)` in the middle of a query, or while the pool is getting a connection, gives the same rather than
  `Swoole\Coroutine\CanceledException`: otherwise DBAL would try to roll the transaction back on a busy connection. Only
  the wait is interrupted, though; Postgres keeps running the query: a write may commit after `ConnectionLost`, and its
  backend stays on top of `size` until the query ends. To stop it on the server, use `statement_timeout` or
  `pg_cancel_backend()` from another connection. Long queries are bounded by `statement_timeout`,
  waiting for a server in pgbouncer by its `query_wait_timeout`; a server that stops answering mid-query holds the
  coroutine until TCP breaks.
- Leave `charset` unset if the database encoding is already the one you need: it is an extra query on every
  connect, and it uses up `connect_timeout`.
- `connect_timeout` — with headroom over the usual connect time (single to tens of milliseconds inside one
  network, up to a hundred with TLS and SCRAM), but well below `acquire_timeout`: while the database is down
  every attempt holds a slot for the whole deadline.
- `idle_timeout` below `max_lifetime`; `min_idle` — how many connections you want hot after an idle period.
