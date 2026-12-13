<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

enum MatchKind
{
    case Found;
    case NotFound;
    case MethodNotAllowed;
}
