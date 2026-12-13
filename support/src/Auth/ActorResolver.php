<?php

declare(strict_types=1);

namespace Nvl\Support\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use InvalidArgumentException;
use Nvl\Support\Enums\SystemActor;

/**
 * Consumer-invoked helper that resolves an authenticated actor across configured Laravel guards.
 *
 * Package services never call this helper implicitly. Returning null on unauthenticated requests
 * prevents accidental privilege escalation; CLI and queue callers can opt into resolveOrBackground().
 *
 * @api
 */
final readonly class ActorResolver
{
    /**
     * @param  list<string|null>  $guards  Ordered guard names to inspect; null inspects the default guard.
     */
    public function __construct(
        private AuthFactory $auth,
        private array $guards = ['sanctum', 'web', null],
    ) {}

    /**
     * Resolve the first authenticated user across the given or configured guards, or null when unauthenticated.
     *
     * @param  list<string|null>|null  $guards
     */
    public function resolve(?array $guards = null): ?Authenticatable
    {
        foreach ($guards ?? $this->guards as $guard) {
            try {
                $user = $this->auth->guard($guard)->user();
            } catch (InvalidArgumentException) {
                continue;
            }

            if ($user instanceof Authenticatable) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Resolve an authenticated user or explicitly fall back to a SystemActor for trusted background flows.
     *
     * @param  list<string|null>|null  $guards
     */
    public function resolveOrBackground(
        ?array $guards = null,
        SystemActor $fallback = SystemActor::Background,
    ): Authenticatable|SystemActor {
        return $this->resolve($guards) ?? $fallback;
    }
}
