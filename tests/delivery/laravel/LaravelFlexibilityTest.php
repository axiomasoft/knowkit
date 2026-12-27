<?php

declare(strict_types=1);

namespace KnowKit\Tests\Delivery\Laravel;

require_once __DIR__ . '/Fixture.php';

use Illuminate\Http\Request;
use KnowKit\Application\Runtime\KnowledgeFacade;
use KnowKit\Domain as D;
use KnowKit\Domain\Access\PolicyContext;
use KnowKit\Laravel\Http\{ContextFactory, HttpIdentity};
use KnowKit\Laravel\KnowKitManager;
use KnowKit\Port\Clock;
use KnowKit\Registry\{AdapterRegistry, Factory, HostProfile, HostProfileBuilder, ReadinessReport};
use KnowKit\Tooling\Qa;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('delivery:laravel')]
final class LaravelFlexibilityTest extends TestCase
{
    public function testPerInstanceAdapterRegistryFlexibleProfilesBindingsAndRealReadiness(): void
    {
        $temporary = Qa::temporary();
        try {
            $profileJson = (string) file_get_contents(__DIR__ . '/fixtures/v1/profile.json');
            $profileArray = json_decode($profileJson, true, 512, JSON_THROW_ON_ERROR);

            $clockA = $this->createMock(Clock::class);
            $clockB = $this->createMock(Clock::class);
            $factoryA = $this->createMock(Factory::class);
            $factoryA->method('create')->willReturn($clockA);
            $factoryB = $this->createMock(Factory::class);
            $factoryB->method('create')->willReturn($clockB);

            $registryA = Fixture::registry($factoryA);
            $registryB = Fixture::registry($factoryB);
            $profileObj = HostProfile::fromJson($profileJson, $registryA);
            $profileBuilder = HostProfileBuilder::fromProfile($profileObj);

            $app = Fixture::app($temporary, [
                'default' => 'inst_json',
                'instances' => [
                    'inst_json' => [
                        'profile' => $profileJson,
                        'preset' => 'single_local',
                        'verified_profile_digest' => $profileObj->digest()->value,
                    ],
                    'inst_array' => [
                        'profile' => $profileArray,
                        'preset' => 'single_local',
                        // Mismatched verified digest -> real ReadinessReport must report NOT ready!
                        'verified_profile_digest' => str_repeat('0', 64),
                    ],
                    'inst_builder' => [
                        'profile' => $profileBuilder,
                        'preset' => 'single_local',
                        'readiness_resolver' => static fn (D\InstanceId $id, HostProfile $p): ReadinessReport =>
                            new ReadinessReport(true, true, true, true, false, false),
                    ],
                    'inst_closure' => [
                        'profile' => static fn (AdapterRegistry $reg): HostProfile => HostProfile::fromJson($profileJson, $reg),
                        'preset' => 'single_local',
                        'adapter_registry' => $registryB,
                    ],
                    'inst_profile_obj' => [
                        'profile' => $profileObj,
                        'preset' => 'single_local',
                    ],
                ],
            ]);
            $app->instance(AdapterRegistry::class, $registryA);
            $app->instance('knowkit.instances.inst_array.adapter_registry', $registryB);

            foreach (['inst_json', 'inst_array', 'inst_builder', 'inst_closure', 'inst_profile_obj'] as $name) {
                $facade = (new \ReflectionClass(KnowledgeFacade::class))->newInstanceWithoutConstructor();
                $app->instance("knowkit.instances.{$name}.facade", $facade);
            }

            Fixture::boot($app);

            // Per-instance adapter bindings registered independently alongside default!
            self::assertSame($clockA, $app->make('knowkit.instances.inst_json.adapter.clock'));
            self::assertSame($clockB, $app->make('knowkit.instances.inst_closure.adapter.clock'));
            self::assertSame($clockB, $app->make('knowkit.instances.inst_array.adapter.clock'));
            self::assertSame($clockA, $app->make(Clock::class));

            // Real readiness evaluation!
            $manager = $app->make(KnowKitManager::class);
            $readiness = $manager->readinessAll();
            self::assertTrue($readiness['inst_json']->ready);
            self::assertFalse($readiness['inst_array']->ready, 'Mismatched verified_profile_digest must report not ready');
            self::assertTrue($readiness['inst_builder']->ready);
            self::assertTrue($readiness['inst_closure']->ready);
            self::assertTrue($readiness['inst_profile_obj']->ready);
        } finally {
            Qa::remove($temporary);
        }
    }

    public function testHttpGuardConfigFlowsToContextFactory(): void
    {
        $observedGuards = [];
        $request = Request::create('/knowkit/v1/search', 'POST');
        $user = new class () implements \Illuminate\Contracts\Auth\Authenticatable {
            public function getAuthIdentifierName(): string { return 'id'; }
            public function getAuthIdentifier(): mixed { return 'user-1'; }
            public function getAuthPasswordName(): string { return 'password'; }
            public function getAuthPassword(): string { return ''; }
            public function getRememberToken(): string { return ''; }
            public function setRememberToken($value): void {}
            public function getRememberTokenName(): string { return ''; }
        };
        $request->setUserResolver(static function (?string $guard = null) use (&$observedGuards, $user): object {
            $observedGuards[] = $guard;
            return $user;
        });

        $identity = new class () implements HttpIdentity {
            public function forUser(\Illuminate\Contracts\Auth\Authenticatable $user): \KnowKit\Application\Access\HostIdentity
            {
                return new class () implements \KnowKit\Application\Access\HostIdentity {
                    public function current(): PolicyContext
                    {
                        return new PolicyContext(
                            new D\Scope(
                                new D\TenantId('01J00000000000000000000001'),
                                new D\KbId('01J00000000000000000000002'),
                                new D\ActorId('01J00000000000000000000003'),
                                'http.search',
                                new D\Decimal('0'),
                                new D\Sha256(str_repeat('a', 64)),
                            ),
                            'member',
                        );
                    }
                };
            }
        };

        $factory = new ContextFactory($identity, guard: 'sanctum');
        $factory->fromRequest($request);
        self::assertSame(['sanctum'], $observedGuards);
    }
}
