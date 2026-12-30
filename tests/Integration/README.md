# Интеграционные тесты

Настоящий Swoole (с `--enable-swoole-pgsql`) и настоящий Postgres 17. Без `ext-swoole` набор скипается;
без `POOL_TEST_DSN` — тоже, а не падает.

## Запуск

```bash
composer up              # Postgres 17 в docker (порт 5433 на хосте)
composer integration     # tests/Integration/run.sh: собирает образ на каждом BASE_IMAGE, гоняет набор
composer down
```

Любые аргументы уходят в phpunit: `tests/Integration/run.sh --filter Lease`.

Внутри контейнера с Swoole: `POOL_TEST_DSN=pgsql://pool:pool@postgres:5432/pool composer test-integration`.

## Матрица образов

| Образ | PHP | Swoole | Роль |
|---|---|---|---|
| `phpswoole/swoole:6.3.3-php8.5-zts` | 8.5 ZTS | 6.3.3 | по умолчанию — рабочая сборка под Swoole |
| `phpswoole/swoole:6.3.3-php8.5` | 8.5 NTS | 6.3.3 | `SWOOLE_IMAGES="phpswoole/swoole:6.3.3-php8.5" composer integration`; в CI — второй элемент матрицы |
| `phpswoole/swoole:6.3.3-php8.5-alpine` | 8.5 NTS | 6.3.3 | так же через `SWOOLE_IMAGES`; в CI — третий. У musl свой `getaddrinfo()` |

`docker/prepare.sh` проверяет: Swoole ≥ 6.3.3, `SWOOLE_HOOK_PDO_PGSQL` определён, PDO-драйвер `pgsql` есть,
хук включается. Матрица дублируется в `run.sh`, `.github/workflows/ci.yml` и этой таблице.

## Что и от чего защищает

| Тест | Гарантия | Сломай — покраснеет |
|---|---|---|
| `HookSanityTest` | pdo_pgsql под хуком уступает планировщику | убрать `SWOOLE_HOOK_PDO_PGSQL` из bootstrap |
| `LeaseTest::…ReusesOneBackend` | одна корутина — одна сессия | брать lease на каждый запрос |
| `LeaseTest::…NeverShareABackend` | PDO не делится между корутинами; ≤ `size` соединений | ключ контекста без cid |
| `LeaseTest::…OutsideTheParentTransaction` | дочерняя корутина — свой lease | наследовать lease родителя |
| `LeaseTest::…LastInsertId…` | `lastInsertId()` на сессии INSERT | statement-scoped lease |
| `LeaseTest::…RolledBackWhenTheCoroutineEnds` | незакоммиченное откатывается через defer; бэкенд `idle`, не `idle in transaction` | убрать `ROLLBACK` из `Pool::release()` |
| `LeaseTest::…RawBegin…` | серверное состояние транзакции (`PDO::inTransaction()`) | проверять уровень DBAL вместо PDO |
| `LeaseTest::…DoesNotLeak…Discard` / `…DoesLeak…RollbackOnly` | `DISCARD ALL` сбрасывает сессию; `rollback_only` — честно нет | убрать `DISCARD ALL` |
| `LeaseTest::…FromAnotherCoroutineIsRejected` | `LeaseViolationException`, транзакция владельца цела | убрать проверку cid в `LeaseAwareStatement` |
| `LeaseTest::…TwoDsns…` | пул на DSN | один пул в реестре |
| `ResilienceTest::…KilledBackend…` | `ConnectionLost`, соединение не переиспользуется, состояние транзакции сброшено | не помечать broken / не апгрейдить 08006 |
| `ResilienceTest::…ExhaustionTimesOut…` | `PoolExhaustedException` по `acquire_timeout`, реактор не заблокирован | `usleep` вместо `Channel::pop` |
| `ResilienceTest::…NeverAnswers…ConnectTimeout…` | коннект к молчащему серверу прерывается по `connect_timeout`, слот возвращается, реактор не заблокирован, корутина дальше работает с БД | убрать таймер из `Pool::open()` или не возвращать токен при ошибке коннекта |
| `ResilienceTest::…StalledSetNames…` | зависший `SET NAMES` держит слот не дольше `connect_timeout` | снимать таймер до `SET NAMES` |
| `ResilienceTest::…QueryWasCancelled…` | соединение с прерванным запросом не возвращается в пул | не считать 08006 потерей соединения |
| `ResilienceTest::…CancelledQueryIsDistinguishable…` | отменённый приложением запрос отличим от обрыва, в том числе после `cancel($cid, true)`; соединение закрывается | убрать `CancelledException` из `PoolExceptionConverter` или `catch (CanceledException)` из `VirtualConnection` и `LeaseAwareStatement` |
| `ResilienceTest::…WhileWaitingForAConnection` | `cancel($cid, true)` в ожидании DNS или слота выглядит так же, как посреди запроса; слот не теряется | убрать `catch (CanceledException)` из `VirtualConnection::lease()` |
| `HostResolutionTest::…RealSilentDnsServer…` | молчащий DNS держит подключение не дольше `connect_timeout`, реактор не заблокирован | убрать `ResolvingCoroutineApi` у `SwooleCoroutineApi` |
| `HostResolutionTest::…FromTheResolverAndNotFromLibpq` / `…EveryAddress…` | адреса уходят в `hostaddr`, имя libpq не разбирает; перебираются все адреса | не передавать `hostaddr`; не повторять имя на каждый адрес |
| `HostResolutionTest::…BothFamiliesIsLeftToLibpq` / `…OneFamilyIsLate…` | подключение идёт туда же, куда его увела бы libpq, и опоздавший ответ его не держит | взять адреса самим; ждать второе семейство без срока |
| `HostResolutionTest::…NotGivenToLibpqWhileDnsIsSilent` | имя с обоими семействами при молчащем DNS не блокирует воркер | отдать его libpq без нового ответа |
| `HostResolutionTest::…KnownToBeAbsent…` | семейство, которого у имени нет, не задерживает подключение | ждать оба ответа всегда |
| `HostResolutionTest::…LateAnswer…` / `…KnownAddressIsUsedAtOnce…` | опоздавший ответ достаётся следующему подключению; при молчащем DNS известный адрес берётся сразу | забывать ответ, пришедший после срока; спрашивать DNS при незавершённом запросе |
| `HostResolutionTest::…LostAnswer…` / `…LostRetry…` / `…ShortDnsOutageUnderLoad…` / `…RetriedTogether…` | потерянный ответ держит только своё подключение: запрос повторяется, не дожидаясь libc, и сразу для обоих семейств | убрать повторы; повторять семейства порознь |
| `HostResolutionTest::…BoundedNumberOfRequests` / `…RetriesStop…` / `…ConfiguredNumberOfThreads` / `…ThreadsTakenByOthers` / `…BelowTheKnownLimit` | ждущие делят один запрос; повторы не занимают больше трёх четвертей потоков Swoole | свой запрос у каждого подключения; без предела |
| `HostResolutionTest::…DeadDns…` / `…StartedAfterAFailure…` / `…SomeoneElsesRequest…` / `…AfterALongOutage…` | когда сдалась libc — отказ, а не ожидание без конца; подключение, начатое после отказа, не ждёт чужих потерянных запросов | ждать самый новый запрос; считать отказ общим для всех ждущих; увеличивать интервал повторов без предела |
| `HostResolutionTest::…PostponedByBusyThreads…` | повтор, отложенный из-за занятых потоков, уходит, когда они освободились | не просыпаться до ответа |
| `HostResolutionTest::…ShortDeadlineOfOnePool…` | короткий `connect_timeout` одного пула не отправляет другие на прежний адрес | считать DNS молчащим для всех сразу |
| `HostResolutionTest::…WithoutIpv6OnTheWorker…` / `…StuckFamily…` | про IPv6 не спрашивают, когда он не нужен или запрос о нём застрял на молчащем домене `search` | всегда спрашивать оба семейства |
| `HostResolutionTest::…FailedAtOnce…` / `…SecondFamilyTakes…` / `…RetriedWhenIpv4Fails` | мгновенный отказ DNS не отдаёт имя libpq надолго; ожидание второго семейства не съедает короткий срок; потерянный ответ про него повторяют, если про первое отказ | считать застрявшим любой отказ; ждать 50 мс при любом `connect_timeout` |
| `HostResolutionTest::…LinkLocal…` / `…TooManyAddresses…` | неполный ответ Swoole достаётся libpq | брать его как есть |
| `HostResolutionTest::…LongSilence…` / `…OtherFamilyDoesNotEndTheSilence` | о прежнем адресе предупреждают и при перекрывающихся запросах; ответ про другое семейство не возвращает ожидание | предупреждать только об окончательном отказе; снимать `silent` любым ответом |
| `HostResolutionTest::…CancellingTheDnsRequest…` / `…CoroutineLimit…` | прерванный или не созданный запрос к DNS не роняет воркер и не выдаётся за отказ DNS | убрать `catch` в `HostResolver::ask()` |
| `HostResolutionTest::…ForkedWorker…` | воркер не наследует запросы родителя | убрать `reset()` из `PoolRegistry::guardProcess()` |
| `HostResolutionTest::…SilentDnsIsAskedAgain…` | потерянный ответ не держит прежний адрес до отказа libc | не спрашивать молчащий DNS повторно |
| `HostResolutionTest::…LateFailureOfAnOldRequest…` | поздний отказ старого запроса не отменяет найденный адрес | принимать результат запроса старше принятого ответа |
| `HostResolutionTest::…OnlyFamilyFails…` | отказ про единственное семейство не заставляет ждать второе | ждать оба ответа |
| `HostResolutionTest::…DecoratorThatReplacesTheHost…` / `…ParametersReachADecorator…` | разбирается имя, с которым подключается драйвер, а не то, что пришло в пул; параметры доходят до декоратора без лишнего | разбирать имя в `DbalConnectionFactory`; передавать замыкание в параметрах |
| `HostResolutionTest::…RealAnswer…` / `…RealDnsAnswers…` | коды отказа настоящего `getaddrinfo()` (glibc и musl) отличают «адреса нет» от отказа DNS | убрать любой код из `SwooleCoroutineApi::NO_ADDRESS_LINUX` |
| `HostResolutionTest::…AddressChanges…` | после смены адреса одновременные подключения уходят на новый сервер | брать прежний адрес, как только запрос к DNS в пути |
| `HostResolutionTest::…AfterAShortOutage…` | сразу после короткого сбоя DNS подключения дают ответить новому запросу, а не уходят на старый адрес; при настоящем молчании это стоит миллисекунды | убрать `sinceAsked()` из срока в `HostResolver::await()` |
| `HostResolutionTest::…ShortConnectTimeoutIsEnough…` / `…RetriesLastUntilLibc…` | подключение с коротким сроком сразу после сбоя дожидается своего запроса; повторов хватает, пока libc не повторит сама | `MIN_LAST_RETRY = 0.5`; один предел `MAX_PENDING` при любом сроке |
| `HostResolutionTest::…LostRequestsOfOnePool…` / `…WithoutAConnectTimeout…` | потерянные запросы одного пула не запрещают спросить другому; при `connect_timeout: .inf` известный адрес не ждёт отказа libc | предел `maxPending` и для первого запроса или свой у каждого срока; убрать `MAX_SILENCE` |
| `HostResolutionTest::…AfterAnIdlePeriod…` | после простоя DNS спрашивают заново, даже если libc ещё держит старый потерянный запрос | сбрасывать `silentSince` в `forgetOutdated()`, только когда запроса в пути нет |
| `HostResolutionTest::…WhileNoMoreRequestsFit…` | предел запросов выбран — подключения не ждут, а сразу берут известный адрес | не смотреть в `forgetOutdated()` на `canRepeat` |
| `HostResolutionTest::…WithoutAnAddress…` | имя без адреса — отказ сразу, прежний адрес не действует | хранить адрес после ответа «адреса нет» |
| `HostResolutionTest::…ShareOneDeadline` | разбор имени и подключение — в одном `connect_timeout` | удвоить срок таймера в `Pool::open()` |
| `ResilienceTest::…WaiterIsWoken…` | release будит ожидающего | не возвращать токен при release |
| `ResilienceTest::…KilledWhileIdle` | `validate_idle_after` ловит мёртвое idle-соединение | убрать `SELECT 1` |
| `ResilienceTest::…ClosedByMaintenance` | обслуживание закрывает сверх `min_idle` | сломать `maintain()` |
| `ResilienceTest::…MaxLifetime…` | пересоздание без ошибок и без превышения `size` | `expiredReason()` без `max_lifetime` |
| `ResilienceTest::…ClosingThePool…` | close ждёт занятых; запрос после close получает новый пул, а не закрытый | не ждать `inUse`; не перепроверять `isClosed()` в `VirtualConnection` |
| `SymfonyDoctrineTest` | контейнер Symfony + DoctrineBundle + ORM: общий сервис `Connection` под конкурентными корутинами — изолированные транзакции и savepoint'ы, rollback через `transactional()`/ORM, откат пулом брошенной транзакции на `kernel.terminate`, rollback-only per request, уникальные IDENTITY-id при 12 конкурентных flush, исчерпание → `PoolExhaustedException`, `ConnectionLost` внутри запроса, `console.terminate` закрывает пулы, `worker_exit` drain / `worker_stop` close | любой из соответствующих механизмов |
| `ResilienceTest::…DirectMode` | вне корутины — прямое PDO без пула | создавать пул при cid −1 |
| `OrmTest` | IDENTITY-id уникальны при 20 конкурентных flush (EM на корутину) | statement-scoped lease |
| `SymfonyLifecycleTest` | `url:` → middleware подставляет пул; `kernel.terminate` возвращает; `swoole.worker_stop` закрывает | убрать тег middleware / слушатели |

Новый регрессионный тест — новая строка в этой таблице.

## Что не покрыто

- fork из master с уже созданным пулом (pid-guard) — проверяется юнит-логикой `PoolRegistry::guardProcess()`;
- HTTP-сервер под нагрузкой (worker restart, `reload_async`) — запланировано.
