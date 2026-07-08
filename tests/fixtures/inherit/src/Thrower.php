<?php
namespace App;
final class Thrower
{
    public function boom(): void
    {
        throw new FooException('x');
    }
}
