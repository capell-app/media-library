<?php

declare(strict_types=1);

namespace Capell\MediaLibrary\Data;

use Spatie\LaravelData\Data;

final class RestoreQuarantinedMediaResult extends Data
{
    public function __construct(
        public readonly int $restored,
        public readonly int $withoutFile,
    ) {}
}
