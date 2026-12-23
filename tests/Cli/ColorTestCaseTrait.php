<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use function preg_replace;

trait ColorTestCaseTrait
{
    protected function withoutAnsi(string $value): string
    {
        return (string) preg_replace('/\e\[[0-9;]*m/', '', $value);
    }
}
