<?php
declare(strict_types=1);

namespace KnowKit\Registry;

use KnowKit\Domain\EffectiveProfile;

/** @template-covariant T of object */
interface Factory
{
    /** @return T */
    public function create(EffectiveProfile $profile): object;
}
