[English](events.md) | **Русский**

# События

Неизменяемые объекты `SwooleDoctrinePool\Event\*`, все реализуют `PoolEvent::poolLabel()`. Отправляются
через `Psr\EventDispatcher\EventDispatcherInterface` (диспетчер Symfony его реализует — подписка
`#[AsEventListener]` по классу события). Без диспетчера события не создаются вовсе. Исключение слушателя
логируется и не прерывает release.

| Событие | Поля | Когда |
|---|---|---|
| `PoolCreated` | `poolLabel`, `config: PoolConfig` | пул создан (первый запрос в воркере) |
| `PoolClosed` | `poolLabel`, `stats: PoolStats` | `closeAll()` завершён |
| `ConnectionOpened` | `poolLabel`, `connectionId`, `openSeconds` | открыто физическое соединение |
| `ConnectionClosed` | `poolLabel`, `connectionId`, `reason: CloseReason`, `ageSeconds`, `uses` | закрыто; `reason`: `max_lifetime`, `max_uses`, `idle_timeout`, `broken`, `validation_failed`, `rollback_failed`, `reset_failed`, `pool_closed`, `drained` |
| `LeaseAcquired` | `poolLabel`, `cid`, `connectionId`, `waitedSeconds`, `fromIdle` | корутина получила соединение |
| `LeaseReleased` | `poolLabel`, `cid`, `connectionId`, `heldSeconds`, `rolledBack`, `viaDefer` | соединение вернулось в idle |
| `RolledBackOnRelease` | `poolLabel`, `cid`, `connectionId`, `viaDefer` | при возврате была открытая транзакция — откачена. Почти всегда баг обработчика |
| `AcquireTimedOut` | `poolLabel`, `cid`, `waitedSeconds`, `stats` | `acquire_timeout` истёк |
| `ConnectTimedOut` | `poolLabel`, `cid`, `waitedSeconds`, `stats` | подключение прервано по `connect_timeout`; `stats` — уже после возврата слота |

`poolLabel` — `user@host:port/dbname`, без пароля; с `?application_name=…`, если он задан.

`LeaseAcquired` не обязательно парен `LeaseReleased`: соединение, закрытое при возврате (сломано, просрочено, пул
закрывается) или отозванное, когда слушатель `LeaseAcquired` закрыл пул, даёт только `ConnectionClosed`. Число
занятых соединений берите из `PoolStats::$inUse`, а не из разности событий.

Пример подписчика (Symfony):

```php
#[AsEventListener]
final class PoolAudit
{
    public function __invoke(RolledBackOnRelease $event): void
    {
        $this->logger->warning('транзакция не закрыта обработчиком', ['pool' => $event->poolLabel, 'cid' => $event->cid]);
    }
}
```
