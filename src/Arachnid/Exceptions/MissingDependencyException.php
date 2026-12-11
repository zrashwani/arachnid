<?php

declare(strict_types=1);

namespace Arachnid\Exceptions;

/**
 * Thrown when an optional feature is used without the package it needs.
 */
class MissingDependencyException extends \LogicException
{
}
