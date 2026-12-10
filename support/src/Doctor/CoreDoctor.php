<?php

declare(strict_types=1);

namespace Nvl\Support\Doctor;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Nvl\Support\Config\PackageOptions;
use Nvl\Support\Globals\GlobalNames;
use Nvl\Support\Integrations\PostgresSearchCollation;
use Nvl\Support\Locales\LocaleCatalogDiagnostics;
use Nvl\Support\OwnerRegistry;
use Throwable;

/**
 * Reports native configuration and identity conflicts without mutation.
 */
final readonly class CoreDoctor
{
    /**
     * Retain the shared configuration diagnostic boundaries.
     */
    public function __construct(
        private OwnerRegistry $owners,
        private LocaleCatalogDiagnostics $locales,
        private Repository $config,
        private OwnerIdentityDiagnostics $ownerRows,
        private DatabaseManager $database,
        private GlobalNames $globalNames,
        private PostgresSearchCollation $collation,
    ) {}

    /**
     * Inspect shared identity, locales and infrastructure.
     *
     * @return list<DoctorCheck>
     */
    public function inspect(): array
    {
        $checks = [...$this->infrastructureChecks(), ...$this->databasePlatformChecks(), ...$this->searchChecks()];
        try {
            $checks = [...$checks, ...$this->globalNames->diagnostics()];
        } catch (Throwable $exception) {
            $checks[] = new DoctorCheck('globals.configuration', 'error', false, $exception->getMessage());
        }

        try {
            $this->owners->all();
            foreach ($this->owners->errors() as $source => $message) {
                $checks[] = new DoctorCheck('owners.identity.'.substr(hash('sha256', $source), 0, 16), 'error', false, $message);
            }
            $checks = [...$checks, ...$this->ownerRows->inspect()];
        } catch (Throwable $exception) {
            $checks[] = new DoctorCheck('owners.configuration', 'error', false, $exception->getMessage());
        }

        $diagnostics = $this->locales->inspect();
        foreach (['error' => $diagnostics['errors'], 'warning' => $diagnostics['warnings']] as $severity => $messages) {
            foreach ($messages as $message) {
                $checks[] = new DoctorCheck('locales.'.$severity.'.'.substr(hash('sha256', $message), 0, 16), $severity, false, $message);
            }
        }

        return $checks;
    }

    /**
     * Validate effective shared names against configured backends without opening connections.
     *
     * @return list<DoctorCheck>
     */
    private function infrastructureChecks(): array
    {
        $settings = [
            'connection' => [static fn (): string => PackageOptions::connection('nvl-core'), 'database.connections'],
            'queue.connection' => [static fn (): string => PackageOptions::queueConnection('nvl-core'), 'queue.connections'],
            'queue.name' => [static fn (): string => PackageOptions::queueName('nvl-core'), null],
            'locks.store' => [static fn (): string => PackageOptions::lockStore('nvl-core'), 'cache.stores'],
            'authorization.guard' => [static fn (): string => PackageOptions::authGuard('nvl-core'), 'auth.guards'],
        ];
        $checks = [];

        foreach ($settings as $key => [$resolve, $backend]) {
            try {
                $name = $resolve();
                if ($backend !== null) {
                    $configuration = $this->config->get($backend.'.'.$name);
                    if (! is_array($configuration)
                        || ! is_string($configuration['driver'] ?? null)
                        || trim($configuration['driver']) === '') {
                        throw new InvalidArgumentException("Core [{$key}] selects an unconfigured backend [{$name}].");
                    }
                }
                $checks[] = new DoctorCheck('configuration.'.$key, 'info', true, "Effective Core [{$key}] is [{$name}].");
            } catch (Throwable $exception) {
                $checks[] = new DoctorCheck('configuration.'.$key, 'error', false, $exception->getMessage());
            }
        }

        return $checks;
    }

    /**
     * Reject unsupported selected database drivers without opening a connection.
     *
     * @return list<DoctorCheck>
     */
    private function databasePlatformChecks(): array
    {
        try {
            $connection = PackageOptions::connection('nvl-core');
            $driver = $this->config->get('database.connections.'.$connection.'.driver');
            if (! in_array($driver, ['sqlite', 'pgsql'], true)) {
                $platform = $driver === 'sqlsrv' ? 'SQL Server' : (is_string($driver) ? $driver : 'The selected database driver');

                return [new DoctorCheck('database.platform', 'error', false,
                    $platform.' is unsupported. Select SQLite or PostgreSQL for a supported NVL database profile.')];
            }

            return [new DoctorCheck('database.platform', 'info', true, 'The selected database driver is supported.')];
        } catch (Throwable $exception) {
            return [new DoctorCheck('database.platform', 'error', false, $exception->getMessage())];
        }
    }

    /** @return list<DoctorCheck> Diagnostics for the effective PostgreSQL search collation. */
    private function searchChecks(): array
    {
        try {
            $name = PackageOptions::connection('nvl-core');
            if ($this->config->get('database.connections.'.$name.'.driver') !== 'pgsql') {
                return [];
            }

            $collation = $this->collation->verify($this->database->connection($name));

            return [new DoctorCheck('search.postgres_collation', 'info', true, "PostgreSQL text search uses [{$collation}].")];
        } catch (Throwable $exception) {
            return [new DoctorCheck('search.postgres_collation', 'error', false, $exception->getMessage())];
        }
    }
}
