<?php

declare(strict_types=1);

namespace Nvl\Support\Locales;

use Exception;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Nvl\Support\Contracts\LocaleCatalog;

/**
 * Reports legacy locale configuration and conflicts without changing stored content.
 *
 * @api
 */
final readonly class LocaleCatalogDiagnostics
{
    /** Create read-only locale compatibility diagnostics. */
    public function __construct(private Repository $config, private LocaleCatalog $catalog) {}

    /**
     * Inspect the selected catalog and deprecated Primitives configuration.
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public function inspect(): array
    {
        $errors = [];
        $warnings = [];

        try {
            $supported = $this->catalog->supported();
            $this->catalog->default();
            $this->catalog->fallbacks();
        } catch (Exception $exception) {
            $errors[] = $exception->getMessage();
            $supported = [];
        }

        $legacy = $this->config->get('nvl-primitives.locales.supported');

        if ($legacy !== null) {
            $warnings[] = 'nvl-primitives.locales is deprecated; bind LocaleCatalog or configure nvl-core.locales.supported.';

            try {
                $legacyLocales = $this->normalizeLegacyLocales($legacy);
                sort($legacyLocales);
                $selectedLocales = $supported;
                sort($selectedLocales);

                if ($legacyLocales !== $selectedLocales) {
                    $errors[] = 'nvl-primitives.locales.supported conflicts with the selected LocaleCatalog.';
                }
            } catch (InvalidArgumentException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        return ['errors' => array_values(array_unique($errors)), 'warnings' => $warnings];
    }

    /**
     * Normalize deprecated Primitives locales for read-only conflict diagnostics.
     *
     * @return list<string>
     */
    private function normalizeLegacyLocales(mixed $configured): array
    {
        if (! is_array($configured) || $configured === []) {
            throw new InvalidArgumentException('nvl-primitives.locales.supported must be an array containing at least one locale.');
        }

        $locales = [];

        foreach ($configured as $locale) {
            if (! is_string($locale)) {
                throw new InvalidArgumentException('Every nvl-primitives.locales.supported value must be a string.');
            }

            $normalized = (new LocaleCode($locale))->value;

            if (in_array($normalized, $locales, true)) {
                throw new InvalidArgumentException("Duplicate normalized locale [{$normalized}] in nvl-primitives.locales.supported.");
            }

            $locales[] = $normalized;
        }

        return $locales;
    }
}
