<?php
namespace App;
abstract class BaseException extends \RuntimeException
{
    public function __construct(string $m) { parent::__construct($m); }
}
