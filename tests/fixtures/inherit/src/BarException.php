<?php
namespace App;
final class BarException extends BaseException
{
    public function __construct(string $m) { parent::__construct($m); }
}
