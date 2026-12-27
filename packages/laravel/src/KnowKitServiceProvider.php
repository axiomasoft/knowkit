<?php

declare(strict_types=1);

namespace KnowKit\Laravel;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use KnowKit\Application\Access\HostIdentity;
use KnowKit\Application\Runtime\InstanceRegistry;
use KnowKit\Application\Runtime\KnowledgeFacade;
use KnowKit\Application\Runtime\KnowledgeInstance;
use KnowKit\Domain\DomainFailure;
use KnowKit\Domain\InstanceId;
use KnowKit\Domain\IsolationPreset;
use KnowKit\Domain\Outcome;
use KnowKit\Laravel\Http\AuthenticateContext;
use KnowKit\Laravel\Http\RouteRegistrar;
use KnowKit\Laravel\Jobs\JobHandler;
use KnowKit\Laravel\Jobs\JobIdentity;
use KnowKit\Laravel\Jobs\Jobs;
use KnowKit\Registry\AdapterRegistry;
use KnowKit\Registry\HostProfile;
use KnowKit\Registry\ReadinessReport;

final class KnowKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(path: __DIR__ . '/../config/knowkit.php', key: 'knowkit');
        if (!$this->app->bound(AdapterRegistry::class)) {
            $this->app->singleton(abstract: AdapterRegistry::class, concrete: static function (): AdapterRegistry {
                $registry = new AdapterRegistry();
                $registry->boot();

                return $registry;
            });
        }

        $manager = $this->buildManager();
        $this->app->instance(abstract: KnowKitManager::class, instance: $manager);
        $this->app->instance(abstract: InstanceRegistry::class, instance: $manager->registry());

        $this->app->bind(abstract: EnvironmentCredentials::class, concrete: function (): EnvironmentCredentials {
            return $this->app->make(KnowKitManager::class)->credentials();
        });
        $this->app->bind(abstract: Jobs::class, concrete: function (): Jobs {
            return $this->app->make(KnowKitManager::class)->jobs();
        });
        $this->app->bind(abstract: ConsoleKernel::class, concrete: function (): ConsoleKernel {
            return $this->app->make(KnowKitManager::class)->console();
        });
    }

    public function boot(): void
    {
        $this->publishMigrations();
        if ($this->enabled('commands.enabled')) {
            $this->commands([KnowKitCommand::class]);
        }
        $manager = $this->app->make(KnowKitManager::class);
        foreach ($manager->enabledHttpRegistrars() as $entry) {
            $this->registerRoutes($entry['id'], $entry['registrar']);
        }
    }

    private function buildManager(): KnowKitManager
    {
        $loaded = (new InstanceConfigLoader())->load(
            $this->config(),
            fn (): AdapterRegistry => $this->app->make(AdapterRegistry::class),
        );
        $defaultName = $loaded['defaultName'];
        $configs = $loaded['instances'];

        $instanceRegistry = new InstanceRegistry();
        foreach ($configs as $name => $instanceConfig) {
            if ($instanceConfig->profile === null) {
                continue;
            }
            $profile = $instanceConfig->profile;
            $instanceRegistry->register(
                id: $instanceConfig->id,
                profile: $profile,
                preset: $instanceConfig->preset,
                factory: fn (): KnowledgeInstance => $this->resolveKnowledgeInstance(
                    $name,
                    $instanceConfig->id,
                    $profile,
                    $instanceConfig->preset,
                    $defaultName,
                ),
            );
            if ($name === $defaultName) {
                $this->app->instance(abstract: HostProfile::class, instance: $profile);
                AdapterBindings::register(container: $this->app, profile: $profile);
            }
        }

        $instanceRegistry->boot();

        return new KnowKitManager(
            registry: $instanceRegistry,
            defaultName: $defaultName,
            configs: $configs,
            jobsFactory: function (string $name, InstanceId $id) use ($defaultName): Jobs {
                /** @var JobIdentity $identity */
                $identity = $this->resolveInstanceBinding($name, 'job_identity', JobIdentity::class, $defaultName);
                /** @var JobHandler $handler */
                $handler = $this->resolveInstanceBinding($name, 'job_handler', JobHandler::class, $defaultName);

                return new Jobs(
                    enabled: true,
                    dispatcher: $this->app->make(Dispatcher::class),
                    identity: $identity,
                    handler: $handler,
                    instanceId: $id,
                );
            },
            consoleFactory: function (string $name) use ($defaultName): ConsoleKernel {
                /** @var HostIdentity $identity */
                $identity = $this->resolveInstanceBinding($name, 'host_identity', HostIdentity::class, $defaultName);
                /** @var HostApplication $application */
                $application = $this->resolveInstanceBinding($name, 'host_application', HostApplication::class, $defaultName);

                return new ConsoleKernel(
                    identity: $identity,
                    application: $application,
                );
            },
        );
    }

    private function resolveInstanceBinding(
        string $name,
        string $suffix,
        string $defaultAbstract,
        string $defaultName,
        string $missingCode = 'instance_not_found',
        bool $requireDefaultBound = false,
    ): mixed {
        $key = "knowkit.instances.{$name}.{$suffix}";
        if ($this->app->bound($key)) {
            return $this->app->make($key);
        }
        if ($name === $defaultName && (!$requireDefaultBound || $this->app->bound($defaultAbstract))) {
            return $this->app->make($defaultAbstract);
        }

        throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: $missingCode);
    }

    private function resolveKnowledgeInstance(
        string $name,
        InstanceId $instanceId,
        HostProfile $profile,
        IsolationPreset $preset,
        string $defaultName,
    ): KnowledgeInstance {
        $facade = $this->resolveInstanceBinding(
            $name,
            'facade',
            KnowledgeFacade::class,
            $defaultName,
            'facade_unconfigured',
            true,
        );
        if (!$facade instanceof KnowledgeFacade) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'facade_unconfigured');
        }

        return new KnowledgeInstance(
            id: $instanceId,
            profile: $profile,
            preset: $preset,
            facade: $facade,
            readiness: new ReadinessReport(
                installed: true,
                enabled: true,
                configured: true,
                verified: true,
                failed: false,
                unknown: false,
            ),
        );
    }

    private function enabled(string $key): bool
    {
        $value = $this->config()->get('knowkit.' . $key);
        if (!is_bool($value)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'invalid_enable_flag');
        }

        return $value;
    }

    private function publishMigrations(): void
    {
        if (!$this->enabled('migrations.publish')) {
            return;
        }
        $file = (new \ReflectionClass(AdapterRegistry::class))->getFileName();
        if ($file === false) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'core_path_unavailable');
        }
        $core = dirname($file, 3);
        $this->publishes(
            paths: [$core . '/migrations/postgres' => $this->app->databasePath('knowkit/postgres')],
            groups: 'knowkit-migrations',
        );
    }

    private function registerRoutes(InstanceId $instanceId, mixed $class): void
    {
        if (!is_string($class) || !is_a($class, RouteRegistrar::class, true)) {
            throw new DomainFailure(outcome: Outcome::Incompatible, errorCode: 'http_registrar_required');
        }
        $registrar = $this->app->make($class);
        $router = $this->app->make(Router::class);
        $existing = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $existing[spl_object_id($route)] = true;
        }
        $registrar->register($router);
        // Append, do not prepend: host auth on the route must run before this guard.
        // Priority only sorts routes that already include this class; it is not global middleware.
        $seen = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $id = spl_object_id($route);
            if (isset($existing[$id]) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $route->defaults['knowkit_instance'] = $instanceId->value;
            $route->middleware(AuthenticateContext::class);
        }
        if (!in_array(AuthenticateContext::class, $router->middlewarePriority, true)) {
            $router->middlewarePriority[] = AuthenticateContext::class;
        }
    }

    private function config(): Repository
    {
        return $this->app->make(Repository::class);
    }
}
