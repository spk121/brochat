<?php

declare(strict_types=1);

namespace BroChat\Auth;

enum LoginResult
{
    case Success;
    case Failed;
    case Throttled;
}
