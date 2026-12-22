<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Proxy\RandomSource;

final class FixedRandomSource implements RandomSource
{
    /** @var float[] */
    private array $values;
    private int $index = 0;

    /**
     * @param float[] $values
     */
    public function __construct(array $values)
    {
        $this->values = array_values($values);
    }

    public function nextFloat(): float
    {
        if (!$this->values) {
            return 0.5;
        }

        $value = $this->values[$this->index % count($this->values)];
        $this->index++;

        return $value;
    }
}
