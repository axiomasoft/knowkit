<?php

declare(strict_types=1);

return [
    'default' => 'default',
    // Each instance: name => ['profile' => string|HostProfile|HostProfileBuilder|array|Closure|null, 'preset' => string, 'credentials' => array<string, string>, 'adapter_registry' => AdapterRegistry|Closure|null, 'verified_profile_digest' => ?string, 'readiness_resolver' => ?Closure, 'http' => ['enabled' => bool, 'registrar' => ?class-string, 'guard' => ?string], 'jobs' => ['enabled' => bool]]
    'instances' => [],
    'http' => ['guard' => null],
    'migrations' => ['publish' => false],
    'commands' => ['enabled' => false],
];
