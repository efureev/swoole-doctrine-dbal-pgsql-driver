**English** | [Русский](troubleshooting.ru.md)

# Troubleshooting

| Symptom | Cause | What to do |
|---|---|---|
| warning `SWOOLE_HOOK_PDO_PGSQL не включён` in an HTTP worker | the pdo_pgsql hook is not in `hook_flags`, or Swoole was built without `--enable-swoole-pgsql` — PDO blocks the worker on every query | `SWOOLE_HOOK_ALL` in `hook_flags`; `php --ri swoole` must show `coroutine_pgsql => enabled`. In a console command or the master the warning is expected |
| warning `соединения на один DSN заданы с разными настройками пула` | two DBAL connections with identical connection parameters but different `swoole_doctrine_pool` keys: the pool is shared, and the settings of whichever reached the database first apply (`used` and `ignored` in the context) | align the settings or make the DSNs differ (`application_name`) |
| warning `таймер connect_timeout не взведён` | Swoole did not arm the connect deadline timer: the connect waits with no deadline | check that the worker runs inside the Swoole event loop; `php --ri swoole` |
| `PoolExhaustedException` | all `size` connections busy for longer than `acquire_timeout` | raise `size`, shorten holding (release earlier with `close()`), check `rollbacks_on_release_total` and slow queries |
| Requests under load run sequentially, the worker "freezes" | PDO without the hook blocks the worker | see the first row; `HookSanityTest` checks exactly this |
| `LeaseViolationException: … belongs to coroutine N` | a `Statement` created in one coroutine executed in another (e.g. from `go()` inside a handler) | take the connection in the coroutine that executes the query |
| `LeaseViolationException: … already released` | a `Statement`/`Result` outlived the request (stored in a service) | do not cache statements across requests |
| `LeaseViolationException: … no lease for pool` | a middleware changed the connection parameters, so the driver and the wrapper compute different pool keys | do not rewrite `host/port/dbname/user/password` in a middleware |
| warning `connection returned with an open transaction` | the handler left between `beginTransaction()` and `commit()` without `rollBack()` (an exception) | `transactional()` or `try/finally`; the data was rolled back, nothing lost |
| warning `pools created in process … discarded` | the database was touched before fork (during kernel boot in the master) | no DB access at boot; warm up on `worker_start` |
| `InvalidConfigurationException: wrapperClass …` | `wrapper_class` is not `CoroutineSafeConnection` or is missing (standalone) | set `wrapperClass` |
| `InvalidConfigurationException: … PostgreSQL drivers only` | `url: mysql://` or `driver: pdo_mysql` (DoctrineBundle's default without `url`) | specify a Postgres driver/scheme |
| The worker waits `max_wait_time` on reload | a pool maintenance timer is alive (`maintenance_interval > 0`) | the bundle drains on `worker_exit`; with your own runtime call `drainAll()` there, or leave `maintenance_interval` at 0 |
| A console command or daemon never exits | a pool timer keeps the event loop alive | `maintenance_interval: 0` (default), or `closeAll()` before returning; the bundle closes pools on `console.terminate` |
| 5xx bursts on every worker recycle (`max_request`) | pools closed on `worker_exit` instead of drained | the bundle drains on `worker_exit` and closes on `worker_stop`; check the listener tags if you rewired them |
| `DISCARD ALL cannot run inside a transaction block` in the log | should never happen: the rollback runs first; a transaction opened in between | report it with the log |
| `SET`/advisory lock/temp table "moved" into another request | `reset_on_release: rollback_only` | go back to `discard`, or `RESET` manually at the end of the request |
| ORM: entities of a "foreign" request in flush | one `EntityManager` shared by several coroutines | an EntityManager per coroutine |
| `Class "Pdo\Pgsql" not found` | DBAL's stock `Driver\PDO\PgSQL\Driver` is used directly with Swoole's pdo_pgsql | go through the pool driver (`PoolDriverMiddleware` replaces the stock driver) or `PgsqlDriver` |
| `PoolConnectTimeoutException` (a `ConnectionException`) wrapping `ConnectTimeoutException` | Postgres/pgbouncer did not finish the connect within `connect_timeout` | database and bouncer metrics for that moment (CPU, client queue), network; the `connect_timeouts_total` counter. Raising `size` does not help |
| `PoolConnectTimeoutException` saying `DNS не разобрал имя сервера`, wrapping `HostNotResolvedException` | DNS did not answer within `connect_timeout`, and the worker does not know an earlier address yet. When the worker has IPv6, an earlier address is also not used for a name that has both IPv4 and IPv6 addresses, or if DNS has never answered about one of the families | DNS availability and the container's `resolv.conf` |
| warning `DNS не ответил на запрос имени …` | DNS is unavailable, new connects use the last known address, for up to a day | DNS availability; queries keep working |
| `forced termination` on recycle, the coroutine dump shows `System::getaddrinfo()` | DNS is silent and the request to it has not finished | DNS availability; lower `timeout` and `attempts` in `resolv.conf` (the period is multiplied by the number of `nameserver` lines and grows with `search` — one silent domain is enough) |
| `worker exit timeout, forced termination` and `all coroutines are asleep - deadlock`, the coroutine dump shows `PDO->__construct()` | a connect to a stalled Postgres/pgbouncer waits for an answer without a deadline (versions before 4.0) or for too long (a large `connect_timeout`; with `.inf` — `PDO::ATTR_TIMEOUT`, 30 s per host), a recycling worker does not fit into `max_wait_time` | `connect_timeout`, and `acquire_timeout + connect_timeout` < Swoole's `max_wait_time` |
| A coroutine hangs in `PDO->query()`/`PDO->exec()`/`PDOStatement->execute()`, recycling ends in `forced termination` | the server stopped answering mid-query; `connect_timeout` does not apply | `Coroutine::cancel()` from the application (it interrupts the wait, not the query on the server: a write may still commit); `statement_timeout` for long queries, pgbouncer's `query_wait_timeout`; look for the stall on the database and network side |
| `Swoole\Error: API must be called in the coroutine` from PDO | hooks enabled globally, PDO used outside a coroutine | set hooks via `Coroutine::set(['hook_flags' => …])`, use PDO inside `Coroutine\run()` |

Useful queries:

```sql
SELECT pid, state, application_name, xact_start FROM pg_stat_activity WHERE datname = current_database();
```

`state = 'idle in transaction'` after the client got its response means a connection came back without a
rollback: the pool does not allow that, so look for code bypassing the pool (raw PDO).
