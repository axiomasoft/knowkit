<?php
declare(strict_types=1);

namespace KnowKit\Registry;

use KnowKit\Domain\EffectiveProfile;

/**
 * Lightweight closure-backed Factory avoiding boilerplate classes for host wiring.
 *
 * @template-covariant T of object
 * @implements Factory<T>
 */
final readonly class ClosureFactory implements Factory
{
    /** @param \Closure(EffectiveProfile): T $factory */
    public function __construct(private \Closure $factory)
    {
    }

    /** @return T */
    public function create(EffectiveProfile $profile): object
    {
        return ($this->factory)($profile);
    }
}
