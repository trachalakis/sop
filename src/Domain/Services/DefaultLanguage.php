<?php

declare(strict_types=1);

namespace Domain\Services;

/** The language whose name is mandatory on items and sections (settings['defaultLanguage']). */
final class DefaultLanguage
{
    public function __construct(private string $code)
    {
    }

    public function code(): string
    {
        return $this->code;
    }
}
