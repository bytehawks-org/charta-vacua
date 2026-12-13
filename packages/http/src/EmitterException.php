<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * The response cannot be emitted (output already started). A programming or
 * front-controller fault, never a client error.
 */
final class EmitterException extends \RuntimeException {}
