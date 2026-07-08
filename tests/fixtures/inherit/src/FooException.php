<?php
namespace App;
final class FooException extends BaseException
{
    public function __construct(string $m) { parent::__construct($m); }
}
