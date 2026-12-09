<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nvl\Support\Auth\CanonicalActorResolver;
use Nvl\Support\Tests\Fixtures\PostgreSqlCorePersistenceActor;
use Nvl\Support\Tests\SupportedSchemaDatabaseTestCase;

/** Open an independent PostgreSQL session on the same disposable database. */
function postgreSqlCoreObserver(): Connection
{
    config(['database.connections.pgsql_core_observer' => config('database.connections.pgsql')]);

    return DB::connection('pgsql_core_observer');
}

it('holds the canonical actor lock until transaction completion', function (): void {
    $connection = DB::connection();
    if ($connection->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Canonical actor row locks are proven on the disposable PostgreSQL Core database.');
    }
    SupportedSchemaDatabaseTestCase::validateDatabase($connection->getDriverName(), $connection->getDatabaseName());
    Schema::create('core_postgresql_actor_users', static function (Blueprint $table): void {
        $table->id();
    });
    $actor = PostgreSqlCorePersistenceActor::query()->create();
    $observer = postgreSqlCoreObserver();
    $observer->statement("set lock_timeout = '300ms'");
    $observerLocks = static fn (): bool => $observer->transaction(static fn (): bool => $observer->table('core_postgresql_actor_users')->where('id', $actor->id)->lockForUpdate()->exists());

    try {
        DB::transaction(function () use ($actor, $observerLocks): void {
            app(CanonicalActorResolver::class)->resolve($actor);
            expect($observerLocks())->toBeTrue();
            app(CanonicalActorResolver::class)->resolve($actor, lock: true);
            expect($observerLocks)->toThrow(QueryException::class);
        });
        expect($observerLocks())->toBeTrue();
    } finally {
        DB::purge('pgsql_core_observer');
    }
});
