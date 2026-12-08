**English** | [Русский](events.ru.md)

# Events

Immutable `SwooleDoctrinePool\Event\*` objects, all implementing `PoolEvent::poolLabel()`. Dispatched through
`Psr\EventDispatcher\EventDispatcherInterface` (Symfony's dispatcher implements it — subscribe with
`#[AsEventListener]` by event class). Without a dispatcher no event is even constructed. A listener exception
is logged and does not interrupt the release.

| Event | Fields | When |
|---|---|---|
| `PoolCreated` | `poolLabel`, `config: PoolConfig` | the pool was created (first query in the worker) |
| `PoolClosed` | `poolLabel`, `stats: PoolStats` | `closeAll()` finished |
| `ConnectionOpened` | `poolLabel`, `connectionId`, `openSeconds` | a physical connection was opened |
| `ConnectionClosed` | `poolLabel`, `connectionId`, `reason: CloseReason`, `ageSeconds`, `uses` | closed; `reason`: `max_lifetime`, `max_uses`, `idle_timeout`, `broken`, `validation_failed`, `rollback_failed`, `reset_failed`, `pool_closed`, `drained` |
| `LeaseAcquired` | `poolLabel`, `cid`, `connectionId`, `waitedSeconds`, `fromIdle` | a coroutine received a connection |
| `LeaseReleased` | `poolLabel`, `cid`, `connectionId`, `heldSeconds`, `rolledBack`, `viaDefer` | the connection went back to idle |
| `RolledBackOnRelease` | `poolLabel`, `cid`, `connectionId`, `viaDefer` | there was an open transaction on release — rolled back. Almost always a handler bug |
| `AcquireTimedOut` | `poolLabel`, `cid`, `waitedSeconds`, `stats` | `acquire_timeout` expired |
| `ConnectTimedOut` | `poolLabel`, `cid`, `waitedSeconds`, `stats` | a connect was cancelled at `connect_timeout`; `stats` is taken after the slot was returned |

`poolLabel` is `user@host:port/dbname`, without the password; with `?application_name=…` when one is set.

`LeaseAcquired` is not necessarily paired with `LeaseReleased`: a connection closed on release (broken, expired,
pool closing) or revoked because a `LeaseAcquired` listener closed the pool yields only `ConnectionClosed`. Take
the number of leased connections from `PoolStats::$inUse`, not from the difference of events.

A subscriber example (Symfony):

```php
#[AsEventListener]
final class PoolAudit
{
    public function __invoke(RolledBackOnRelease $event): void
    {
        $this->logger->warning('transaction left open by a handler', ['pool' => $event->poolLabel, 'cid' => $event->cid]);
    }
}
```
