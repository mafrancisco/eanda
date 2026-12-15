<?php

namespace App\Enums;

enum LoginStatus: string
{
    case Success = 'success';
    case Failed = 'failed';
    case Inactive = 'inactive';
    case NoBranch = 'no_branch';
    case LockedOut = 'locked_out';
    case Logout = 'logout';
}
