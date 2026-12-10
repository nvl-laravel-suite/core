---
name: nvl-support
description: Use when integrating or reviewing the native Support namespace in nvl/core on PHP 8.4 and Laravel 13, including errors, locale state, owner identity, infrastructure configuration and package boundaries.
---

# NVL Light Support

Core discovers Support and Locale providers. It supplies narrow shared contracts, safe defaults and lightweight opt-in soft-ownership helpers. It does not activate a Data/TypeScript runtime, generic HTTP renderer, routes, Doctor/schema/install commands, consumer-policy analyzer or multi-tenant ownership runtime.

## Read by task

- [Installation and publication](references/installation.md): Composer discovery, exact config/migration/skill tags and the opt-in adoption migration.
- [Consumer recipes](references/usage.md): owner registration, locale state, safe errors, commit-aware events, required bindings, package adoption runs and soft-ownership helpers.
- [Public API](references/api.md): exact namespaces, arguments, generic/array contracts, defaults and return values. Search the relevant capability rather than loading the whole catalog.

The host must choose its model classes, policy and storage connection. Identity registration and actor normalization supply facts, not authorization. Read the complete operation's owning package skill when composing domain changes.

## Package and consumer ownership

Package services own complete domain operations: validation, authorization seams, ownership, transactions, concurrency, idempotency and recovery. Consumers own DTOs, Actions, controllers, requests, routes, resources and frontend types. Use native typed arguments and documented arrays; keep useful models available through their documented safe-read contract. Do not add a generic DTO/Result framework or a forwarding Action layer.

Preserve omitted versus explicit null. Validate every service call and reject unknown/protected input. Consumer validation never supplies a missing domain guarantee. Domain effects follow the actual outer transaction commit; preserve durable recovery where external effects need it.

## Errors and identity

Use stable backed ResponseCode values and BusinessException for safe code/message/public context. Preserve previous exceptions internally; never serialize traces, SQL, tokens, paths or arbitrary diagnostic context. Suggested presentation status is adapter guidance; the consumer owns rendering.

Register owner classes in `nvl-core.owners` and retain Laravel morph identities. Identity registration does not authorize access or enforce a morph map. `PublicActor::Anonymous` and `SystemActor::Background` are separate explicit identities; neither grants access automatically and null never grants privileged execution.

Use LocaleCatalog and scoped locale state; restore nested state after exceptions and job completion. Constructor-inject domain collaborators. Core preserves conditional host bindings and native Laravel bus/batch defaults.

## Lightweight soft ownership

Core provides an opt-in, explicit helper for verifying record ownership on fetch or mutation via `Nvl\Support\Ownership\SoftOwnership`, `Nvl\Support\Ownership\Contracts\SoftOwnable`, `Nvl\Support\Ownership\Contracts\OwnershipGate` and `Nvl\Support\Ownership\Exceptions\OwnershipViolation`. It installs no global Eloquent scopes, database triggers or queue interceptors.

Implement `SoftOwnable::softOwner()` on host models, or register custom resolvers via `SoftOwnership::resolveUsing()`, or register a Laravel Policy (checked automatically through `Gate`). Call `authorize()`, `authorizeMany()`, `allows()`, `owns()` or `filter()` explicitly at host/service boundaries; unauthorized access fails closed with `OwnershipViolation` (HTTP 403) without leaking foreign record details. When multiple `Authenticatable` model classes exist with overlapping primary keys, avoid returning raw scalar IDs from `softOwner()` — return the owner `Model` instance (checked via `$actor->is($owner)`) or use a custom resolver / Policy to prevent cross-model ID collisions. Empty-string and null scalar IDs never match.

## Configuration and verification

Use canonical `nvl-core` configuration and `nvl-core-config`, `nvl-core-migrations`, `nvl-core-translations`, `nvl-core-skills` publication tags. Resolve shared storage/options through PackageStorage and PackageOptions where supported. Keep authorization/capability decisions separate from infrastructure defaults.

Core's auto-discovered providers do not register `nvl:doctor`, `nvl:install`, schema or Data commands. For optional combined diagnostics (`nvl:doctor`) and guided configuration publication (`nvl:install`), explicitly register `Nvl\Support\Providers\DoctorServiceProvider` in `bootstrap/providers.php`. Otherwise use normal Laravel discovery, config/route caches and explicit migrations; do not install a host analyzer or HTTP renderer from an old Core runbook.

Verify production archives with optional libraries physically absent, native bus/batch defaults, explicit soft-ownership checks, safe exception serialization and worker state restoration. Use instance-owned Testing\FakeCalls for supported leaf fakes; retain real persistence/authorization/recovery tests. Package-local evidence does not certify the whole suite.
