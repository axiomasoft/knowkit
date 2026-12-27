<?php

declare(strict_types=1);

namespace KnowKit\Laravel;

use Illuminate\Contracts\Container\Container;
use KnowKit\Domain\AdapterId;
use KnowKit\Domain\AdapterKind;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\Outcome;
use KnowKit\Registry\AdapterRegistry;
use KnowKit\Registry\HostProfile;
use KnowKit\Registry\PortContracts;

/** Registration performs only offline validation; adapter factories stay lazy. */
final class AdapterBindings
{
    public static function register(Container $container, HostProfile $profile, ?AdapterRegistry $registry = null): void
    {
        $effective = $profile->effectiveProfile();
        foreach ($effective->adapterBindings as $kind => $id) {
            $port = is_string($kind) ? AdapterKind::tryFrom($kind) : null;
            if ($port === null || !$id instanceof AdapterId) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
            }
            $contract = PortContracts::interfaceFor($port);
            $container->singleton(
                abstract: $contract,
                concrete: static fn (Container $app): object => ($registry ?? $app->make(AdapterRegistry::class))
                    ->resolve(id: $id, profile: $effective),
            );
        }
    }

    public static function registerForInstance(
        Container $container,
        InstanceId $instanceId,
        HostProfile $profile,
        ?AdapterRegistry $registry = null,
    ): void {
        $effective = $profile->effectiveProfile();
        $name = $instanceId->value;
        foreach ($effective->adapterBindings as $kind => $id) {
            $port = is_string($kind) ? AdapterKind::tryFrom($kind) : null;
            if ($port === null || !$id instanceof AdapterId) {
                throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'host_profile_invalid');
            }
            $key = "knowkit.instances.{$name}.adapter.{$port->value}";
            $container->singleton(
                abstract: $key,
                concrete: static fn (Container $app): object => ($registry ?? $app->make(AdapterRegistry::class))
                    ->resolve(id: $id, profile: $effective),
            );
        }
    }
}
