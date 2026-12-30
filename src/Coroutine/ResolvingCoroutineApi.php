<?php

declare(strict_types=1);

namespace SwooleDoctrinePool\Coroutine;

/**
 * Рантайм, умеющий разбирать имя сервера, не останавливая воркер. Внутри libpq это блокирующий getaddrinfo(), хук
 * pdo_pgsql его не видит: пока DNS молчит, стоит весь воркер, а с ним и таймер connect_timeout.
 * С реализацией одного CoroutineApi имя разбирает libpq.
 */
interface ResolvingCoroutineApi extends CoroutineApi
{
    /**
     * Уступает управление до ответа DNS. Только внутри корутины; исключений не бросает.
     *
     * @param int $family STREAM_PF_INET или STREAM_PF_INET6
     *
     * @return list<string>|null [] — адресов этого семейства у имени нет, null — DNS отказал или не ответил
     */
    public function resolveHost(string $host, int $family): ?array;
}
