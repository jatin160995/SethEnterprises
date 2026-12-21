<?php

namespace App\Support;

class Access
{
    /** True when the logged-in user is the owner (can see purchase prices and edit). */
    public static function owner(): bool
    {
        return (bool) auth()->user()?->isOwner();
    }
}
