<?php

declare(strict_types=1);

namespace Nvl\Support\Owners;

use InvalidArgumentException;

/**
 * Normalizes scalar owner and actor identifiers, canonicalizing UUIDs to lowercase.
 *
 * @api
 */
final class OwnerIdentifier
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * Normalize an integer or string identifier to text, lowercasing canonical UUID strings.
     */
    public static function normalize(mixed $identifier, string $label = 'Owner'): ?string
    {
        if ($identifier === null) {
            return null;
        }

        if (is_int($identifier)) {
            return (string) $identifier;
        }

        if (! is_string($identifier)) {
            throw new InvalidArgumentException("{$label} identifiers must be integers or strings.");
        }

        $trimmed = trim($identifier);
        if ($trimmed !== '' && self::isUuid($trimmed)) {
            return strtolower($trimmed);
        }

        return $identifier;
    }

    /**
     * Determine whether a string matches canonical 36-character UUID syntax.
     */
    public static function isUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, $value) === 1;
    }
}
