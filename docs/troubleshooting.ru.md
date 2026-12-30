[English](troubleshooting.md) | **Русский**

# Диагностика

| Симптом | Причина | Что делать |
|---|---|---|
| warning `SWOOLE_HOOK_PDO_PGSQL не включён` в HTTP-воркере | хук pdo_pgsql не в `hook_flags` или Swoole собран без `--enable-swoole-pgsql` — PDO блокирует воркер на каждом запросе | `SWOOLE_HOOK_ALL` в `hook_flags`; `php --ri swoole` должен показывать `coroutine_pgsql => enabled`. В консоли и в master warning ожидаем |
| warning `соединения на один DSN заданы с разными настройками пула` | два DBAL-соединения с одинаковыми параметрами подключения и разными ключами `swoole_doctrine_pool`: пул общий, действуют настройки того, что обратилось к БД первым (в контексте — `used` и `ignored`) | выровнять настройки или развести DSN (`application_name`) |
| warning `таймер connect_timeout не взведён` | Swoole не поставил таймер срока подключения: коннект ждёт без срока | проверить, что воркер работает в event loop Swoole; `php --ri swoole` |
| `PoolExhaustedException` | все `size` соединений заняты дольше `acquire_timeout` | поднять `size`, укоротить удержание (закрывать соединение раньше — `close()`), проверить `rollbacks_on_release_total` и долгие запросы |
| `PoolConnectTimeoutException` (`ConnectionException`), внутри `ConnectTimeoutException` | Postgres/pgbouncer не завершил подключение за `connect_timeout` | метрики БД и баунсера на это время (CPU, очередь клиентов), сеть; счётчик `connect_timeouts_total`. Поднимать `size` бесполезно |
| `PoolConnectTimeoutException` с текстом `DNS не разобрал имя сервера`, внутри `HostNotResolvedException` | DNS не ответил за `connect_timeout`, а прежнего адреса воркер ещё не знает. Если у воркера есть IPv6, прежний адрес не берётся и для имени, у которого адреса и IPv4, и IPv6 или про одно из семейств DNS ещё ни разу не ответил | доступность DNS и `resolv.conf` контейнера |
| warning `DNS не ответил на запрос имени …` | DNS недоступен, новые подключения идут по последнему известному адресу — не дольше суток | доступность DNS; запросы при этом работают |
| `forced termination` на рецикле, в дампе корутин — `System::getaddrinfo()` | DNS молчит, запрос к нему ещё не завершён | доступность DNS; меньше `timeout` и `attempts` в `resolv.conf` (срок умножается на число `nameserver`, с `search` ещё больше — хватит одного молчащего домена) |
| `worker exit timeout, forced termination` и `all coroutines are asleep - deadlock`, в дампе корутин — `PDO->__construct()` | коннект к зависшему Postgres/pgbouncer ждёт ответа без срока (версии до 4.0) или слишком долго (большой `connect_timeout`, при `.inf` — `PDO::ATTR_TIMEOUT`, 30 с на хост), воркер на рецикле не укладывается в `max_wait_time` | `connect_timeout` и `acquire_timeout + connect_timeout` < `max_wait_time` Swoole |
| Корутина висит в `PDO->query()`/`PDO->exec()`/`PDOStatement->execute()`, на рецикле — `forced termination` | сервер перестал отвечать посреди запроса; `connect_timeout` тут не действует | `Coroutine::cancel()` из приложения (прерывает ожидание, но не сам запрос на сервере: запись может закоммититься); `statement_timeout` для долгих запросов, `query_wait_timeout` pgbouncer; причину зависания искать на стороне БД и сети |
| Запросы под нагрузкой идут последовательно, воркер «замирает» | PDO без хука блокирует воркер | см. первую строку; `HookSanityTest` проверяет именно это |
| `LeaseViolationException: … принадлежит корутине N` | `Statement` создан в одной корутине, выполнен в другой (например, из `go()` в обработчике) | брать соединение в той корутине, где выполняется запрос |
| `LeaseViolationException: … уже освобождён` | `Statement`/`Result` пережил запрос (сохранён в сервисе) | не кэшировать statement между запросами |
| `LeaseViolationException: … нет lease пула` | middleware изменил параметры соединения, драйвер и обёртка считают разные ключи пула | не переписывать `host/port/dbname/user/password` в middleware |
| warning `соединение возвращено с открытой транзакцией` | обработчик вышел между `beginTransaction()` и `commit()` без `rollBack()` (исключение) | `transactional()` или `try/finally`; данные откачены, ничего не потеряно |
| warning `пулы созданы в процессе … отброшены` | обращение к БД до fork (при загрузке ядра в master) | не ходить в БД при boot; прогрев — на `worker_start` |
| `InvalidConfigurationException: wrapperClass …` | `wrapper_class` не `CoroutineSafeConnection` или отсутствует (standalone) | указать `wrapperClass` |
| `InvalidConfigurationException: … только PostgreSQL-драйверы` | `url: mysql://` или `driver: pdo_mysql` (значение по умолчанию DoctrineBundle без `url`) | указать драйвер/схему Postgres |
| Воркер при reload ждёт `max_wait_time` | жив таймер обслуживания пула (`maintenance_interval > 0`) | бандл делает drain на `worker_exit`; со своим рантаймом зовите там `drainAll()` или оставьте `maintenance_interval` = 0 |
| Консольная команда или демон не завершается | таймер пула держит event loop | `maintenance_interval: 0` (по умолчанию) или `closeAll()` перед выходом; бандл закрывает пулы на `console.terminate` |
| Всплески 5xx на каждом рецикле воркера (`max_request`) | на `worker_exit` пулы закрыли вместо drain | бандл делает drain на `worker_exit`, close на `worker_stop`; проверьте теги слушателей, если переопределяли |
| `DISCARD ALL cannot run inside a transaction block` в логе | не должно случаться: откат идёт раньше; значит транзакция открылась между ними | сообщите с логом |
| `SET`/advisory lock/temp-таблица «переехали» в другой запрос | `reset_on_release: rollback_only` | вернуть `discard` или `RESET` вручную в конце запроса |
| ORM: сущности «чужого» запроса во flush | один `EntityManager` на несколько корутин | EntityManager на корутину |
| `Class "Pdo\Pgsql" not found` | штатный `Driver\PDO\PgSQL\Driver` DBAL используется напрямую со встроенным в Swoole pdo_pgsql | ходите через драйвер пула (`PoolDriverMiddleware` подменяет штатный) или `PgsqlDriver` |
| `Swoole\Error: API must be called in the coroutine` из PDO | хуки включены глобально, PDO вызван вне корутины | задавайте хуки через `Coroutine::set(['hook_flags' => …])`, PDO — внутри `Coroutine\run()` |

Полезные запросы:

```sql
SELECT pid, state, application_name, xact_start FROM pg_stat_activity WHERE datname = current_database();
```

`state = 'idle in transaction'` после ответа клиенту — соединение вернулось без отката: этого пул не допускает,
ищите обход пула (сырой PDO).
